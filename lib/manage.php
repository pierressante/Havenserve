<?php
/*
 * Editable booking + multiple stored transactions (additive module)
 *
 *  - update_booking():      edit guest / room / dates / rate while nothing has been paid.
 *  - new_transaction():     add another booking and make it active. Old transactions are NEVER deleted.
 *  - switch_booking():      reopen any earlier transaction (receipts, refund status, notifications).
 *  - booking_list():        history of all transactions.
 * Everything runs inside the transaction index.php already opened (booking row locked).
 */

/** Room presets offered in the editor (rate in centavos). Guests may also type any room name and rate. */
function room_presets(): array
{
    global $config;
    return $config['rooms'] ?? ['Garden Suite' => 320000, 'Deluxe Room' => 250000, 'Family Villa' => 480000, 'Standard Room' => 180000];
}

/** The sample booking restored by "Restore sample booking". */
function booking_defaults(): array
{
    global $config;
    $rate = 320000;
    $nights = 3;
    $checkIn = date('Y-m-d', strtotime('+7 days')) . ' 14:00:00';
    return [
        'reference'  => 'HR-2026-0108',
        'guest_name' => 'Alex Morgan',
        'email'      => 'alex@example.com',
        'mobile'     => '09171234567',
        'room'       => 'Garden Suite',
        'check_in'   => $checkIn,
        'nights'     => $nights,
        'rate'       => $rate,
    ];
}

/** Can the booking details still be changed? Only before any money is recorded and while not cancelled. */
function booking_editable(array $b): bool
{
    return (int) $b['paid'] === 0 && $b['status'] !== 'cancelled';
}

/** Validates the edit form and returns clean values. Throws RuntimeException with a guest-friendly message. */
function validate_booking_input(array $in): array
{
    $name = trim((string) ($in['guest_name'] ?? ''));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 120)
        throw new RuntimeException('Guest name must be 2 to 120 characters.');
    $email = trim((string) ($in['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190)
        throw new RuntimeException('Enter a valid email address.');
    $mobile = trim((string) ($in['mobile'] ?? ''));
    if (!preg_match('/^(09\d{9}|\+639\d{9})$/', $mobile))
        throw new RuntimeException('Enter a valid Philippine mobile number (09171234567 or +639171234567).');
    $room = trim((string) ($in['room'] ?? ''));
    if (mb_strlen($room) < 2 || mb_strlen($room) > 120)
        throw new RuntimeException('Room name must be 2 to 120 characters.');
    $date = (string) ($in['check_in'] ?? '');
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date)
        throw new RuntimeException('Choose a valid check-in date.');
    $checkIn = $date . ' 14:00:00';
    if (strtotime($checkIn) <= time())
        throw new RuntimeException('Check-in must be a future date (check-in time is 2:00 PM).');
    if (!preg_match('/^\d{1,2}$/', (string) ($in['nights'] ?? '')) || (int) $in['nights'] < 1 || (int) $in['nights'] > 30)
        throw new RuntimeException('Nights must be between 1 and 30.');
    $rate = cents((string) ($in['rate'] ?? ''));
    if ($rate < 100 || $rate > 100000000)
        throw new RuntimeException('Room rate must be at least PHP 1.00 per night.');
    return ['guest_name' => $name, 'email' => $email, 'mobile' => $mobile, 'room' => $room, 'check_in' => $checkIn, 'nights' => (int) $in['nights'], 'rate' => $rate];
}

/** Applies edited details. Removes any promo (it was validated against the old stay) and recalculates the total. */
function update_booking(array $b, array $in): string
{
    if (!db()->inTransaction())
        throw new LogicException('update_booking() must run inside a transaction.');
    if (!booking_editable($b))
        throw new RuntimeException('This booking already has a payment or is cancelled. Start a new transaction to enter different details.');
    $v = validate_booking_input($in);
    $t = totals($v['rate'], $v['nights'], 0);
    $checkOut = date('Y-m-d H:i:s', strtotime(substr($v['check_in'], 0, 10) . ' 12:00:00 +' . $v['nights'] . ' days'));
    // Changing the arrival date must give the reminder engine a fresh start; old notifications stay untouched (none exist before payment).
    query('UPDATE bookings SET guest_name=?,email=?,mobile=?,room=?,check_in=?,check_out=?,nights=?,rate=?,discount=0,promo=NULL,total=? WHERE id=?',
        [$v['guest_name'], $v['email'], $v['mobile'], $v['room'], $v['check_in'], $checkOut, $v['nights'], $v['rate'], $t['total'], $b['id']]);
    $msg = 'Booking updated. New total ' . money($t['total']) . '.';
    return $b['promo'] ? $msg . ' Your promo code was removed; apply it again if it still applies.' : $msg;
}

/** Every booking (= one transaction record) with its payment count, newest first. */
function booking_list(): array
{
    return query("SELECT b.*, (SELECT COUNT(*) FROM payments p WHERE p.booking_id=b.id) AS payment_count,
        (SELECT COUNT(*) FROM payments p WHERE p.booking_id=b.id AND p.status='completed') AS ok_count
        FROM bookings b ORDER BY b.id DESC")->fetchAll();
}

/** A booking nobody has touched yet: unpaid, not cancelled, no payment attempts. Editing it is better than adding another. */
function booking_untouched(array $b): bool
{
    return $b['status'] === 'awaiting_payment' && (int) $b['paid'] === 0
        && !query('SELECT 1 FROM payments WHERE booking_id=? LIMIT 1', [$b['id']])->fetchColumn();
}

/**
 * Starts another transaction: inserts a NEW booking and makes it the active one. Nothing existing is changed or deleted,
 * so earlier payments, receipts, refunds and notifications stay stored and can be reopened from the history list.
 * $mode 'same' -> same guest/room/rate/nights, dates moved to a week from today (if the old arrival has passed)
 *       'defaults' -> the sample booking (Alex Morgan, Garden Suite).
 */
function new_transaction(array $current, string $mode = 'same'): string
{
    if (!db()->inTransaction())
        throw new LogicException('new_transaction() must run inside a transaction.');
    if (booking_untouched($current))
        throw new RuntimeException('Your current booking has no payment yet. Edit it or make a payment before starting another transaction.');
    $d = booking_defaults();
    if ($mode === 'same') {
        $d = ['guest_name' => $current['guest_name'], 'email' => $current['email'], 'mobile' => $current['mobile'], 'room' => $current['room'],
              'nights' => (int) $current['nights'], 'rate' => (int) $current['rate'],
              'check_in' => strtotime($current['check_in']) > time() ? $current['check_in'] : date('Y-m-d', strtotime('+7 days')) . ' 14:00:00'];
    }
    $checkOut = date('Y-m-d H:i:s', strtotime(substr($d['check_in'], 0, 10) . ' 12:00:00 +' . $d['nights'] . ' days'));
    $t = totals((int) $d['rate'], (int) $d['nights'], 0);
    query("INSERT INTO bookings (reference,guest_name,email,mobile,room,check_in,check_out,nights,rate,total) VALUES (?,?,?,?,?,?,?,?,?,?)",
        ['TMP-' . bin2hex(random_bytes(6)), $d['guest_name'], $d['email'], $d['mobile'], $d['room'], $d['check_in'], $checkOut, $d['nights'], $d['rate'], $t['total']]);
    $id = (int) db()->lastInsertId();
    $ref = 'HR-' . date('Y') . '-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    query('UPDATE bookings SET reference=? WHERE id=?', [$ref, $id]);
    $_SESSION['booking_id'] = $id;
    unset($_SESSION['pending']);
    return "New transaction $ref started. Your previous transactions are still saved under History (New / History tab).";
}

/** Makes an existing booking the active one (to review its receipts, refund or notifications). */
function switch_booking(int $id): string
{
    $r = query('SELECT reference FROM bookings WHERE id=?', [$id])->fetchColumn();
    if (!$r)
        throw new RuntimeException('Transaction not found.');
    $_SESSION['booking_id'] = $id;
    unset($_SESSION['pending']);
    return "Opened transaction $r.";
}

/** First visit (no booking exists yet): validates the form and creates the first reservation. */
function create_first_booking(array $in): string
{
    if (!db()->inTransaction())
        throw new LogicException('create_first_booking() must run inside a transaction.');
    if (query('SELECT 1 FROM bookings LIMIT 1')->fetchColumn())
        throw new RuntimeException('A reservation already exists.');
    $v = validate_booking_input($in);
    $checkOut = date('Y-m-d H:i:s', strtotime(substr($v['check_in'], 0, 10) . ' 12:00:00 +' . $v['nights'] . ' days'));
    $t = totals($v['rate'], $v['nights'], 0);
    query('INSERT INTO bookings (reference,guest_name,email,mobile,room,check_in,check_out,nights,rate,total) VALUES (?,?,?,?,?,?,?,?,?,?)',
        ['TMP-' . bin2hex(random_bytes(6)), $v['guest_name'], $v['email'], $v['mobile'], $v['room'], $v['check_in'], $checkOut, $v['nights'], $v['rate'], $t['total']]);
    $id = (int) db()->lastInsertId();
    $ref = 'HR-' . date('Y') . '-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    query('UPDATE bookings SET reference=? WHERE id=?', [$ref, $id]);
    $_SESSION['booking_id'] = $id;
    return "Reservation $ref created. Choose how you'd like to pay.";
}
