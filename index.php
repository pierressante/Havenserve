<?php
require __DIR__ . '/app.php';
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
$tab = $_GET['tab'] ?? 'payment';
if (!in_array($tab, ['payment', 'receipts', 'notifications', 'refunds', 'booking'], true))
    $tab = 'payment';
$error = '';
$success = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
$firstRun = false;
try {
    $firstRun = !query('SELECT 1 FROM bookings LIMIT 1')->fetchColumn();
    if ($firstRun && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? ''))
            throw new RuntimeException('Your session expired. Reload and try again.');
        if (($_POST['action'] ?? '') !== 'create_booking')
            throw new RuntimeException('Create your reservation first.');
        db()->beginTransaction();
        $_SESSION['flash'] = create_first_booking($_POST);
        db()->commit();
        header('Location: index.php?tab=payment');
        exit;
    }
    if (!$firstRun)
        $b = booking();
    if (!$firstRun && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? ''))
            throw new RuntimeException('Your session expired. Reload and try again.');
        $action = $_POST['action'] ?? '';
        db()->beginTransaction();
        $b = booking(true);
        if ($action === 'promo') {
            if ($b['paid'] > 0 || $b['status'] === 'cancelled')
                throw new RuntimeException('Discounts can only be changed before your first payment.');
            $code = strtoupper(trim($_POST['code'] ?? ''));
            $discount = 0;
            if ($code !== '') {
                $p = query('SELECT * FROM promos WHERE code=?', [$code])->fetch();
                if (!$p || !$p['active'] || strtotime($p['expires_at']) < time() || $b['rate'] * $b['nights'] < $p['min_subtotal'] || ($p['room'] && $p['room'] !== $b['room']))
                    throw new RuntimeException('This code is expired, inactive, or not eligible for your stay.');
                $discount = $p['type'] === 'percent' ? (int) round($b['rate'] * $b['nights'] * $p['value'] / 100) : (int) $p['value'];
            }
            $t = totals((int) $b['rate'], (int) $b['nights'], $discount);
            query('UPDATE bookings SET discount=?,promo=?,total=? WHERE id=?', [$t['discount'], $code ?: null, $t['total'], $b['id']]);
            unset($_SESSION['pending']);
            $success = $code ? 'Promo applied. Your total has been updated.' : 'Promo removed.';
        } elseif ($action === 'verify') {
            if (!$config['demo_mode'])
                throw new RuntimeException('Live payment adapter is not configured.');
            if ($b['status'] === 'cancelled' || $b['paid'] >= $b['total'])
                throw new RuntimeException('This reservation cannot accept another payment.');
            [$method, $masked] = validatePayment($_POST);
            $remaining = $b['total'] - $b['paid'];
            $minimum = max(0, (int) round($b['total'] * $config['deposit_percent'] / 100) - $b['paid']);
            $plan = $_POST['plan'] ?? 'deposit';
            $amount = $plan === 'full' ? $remaining : ($plan === 'partial' ? cents($_POST['amount'] ?? '') : min($remaining, $minimum));
            if ($amount <= 0 || $amount > $remaining || $amount < $minimum)
                throw new RuntimeException('Payment must cover the required deposit and must not exceed the remaining balance.');
            $_SESSION['pending'] = ['booking_id' => $b['id'], 'amount' => $amount, 'total' => $b['total'], 'method' => $method, 'masked' => $masked, 'email' => $_POST['email'], 'expires' => time() + 300, 'otp' => '123456', 'attempts' => 0, 'declined' => ($_POST['outcome'] ?? 'success') === 'declined'];
            $success = 'Details verified. Confirm the demo passcode below to complete your payment.';
        } elseif ($action === 'confirm') {
            $p = $_SESSION['pending'] ?? null;
            if (!$p || $p['expires'] < time() || $p['booking_id'] !== $b['id'] || $p['total'] !== $b['total']) {
                unset($_SESSION['pending']);
                throw new RuntimeException('Verification expired. Enter your payment details again.');
            }
            if (($_POST['otp'] ?? '') !== $p['otp'] || ($_POST['confirm_otp'] ?? '') !== $p['otp']) {
                $_SESSION['pending']['attempts']++;
                if ($_SESSION['pending']['attempts'] >= 3)
                    unset($_SESSION['pending']);
                throw new RuntimeException('Passcodes do not match. Verification expires after three incorrect attempts.');
            }
            if ($b['status'] === 'cancelled' || $p['amount'] > $b['total'] - $b['paid'])
                throw new RuntimeException('Balance changed. Verify your payment again.');
            $ref = 'TX-' . strtoupper(bin2hex(random_bytes(6)));
            $status = $p['declined'] ? 'failed' : 'completed';
            $paid = $b['paid'] + ($p['declined'] ? 0 : $p['amount']);
            $snapshot = $b;
            $snapshot['email'] = $p['email'];
            $snapshot['paid_after'] = $paid;
            $snapshot['balance_after'] = $b['total'] - $paid;
            $snapshot['items'] = totals((int) $b['rate'], (int) $b['nights'], (int) $b['discount']);
            query('INSERT INTO payments (booking_id,reference,amount,method,masked,status,snapshot) VALUES (?,?,?,?,?,?,?)', [$b['id'], $ref, $p['amount'], $p['method'], $p['masked'], $status, json_encode($snapshot, JSON_THROW_ON_ERROR)]);
            if (!$p['declined']) {
                query('UPDATE bookings SET paid=?,status=?,email=? WHERE id=?', [$paid, $paid === (int) $b['total'] ? 'paid' : 'partially_paid', $p['email'], $b['id']]);
                $b['email'] = $p['email'];
                notify($b, 'booking-' . $b['id'], 'Booking confirmed', $b['reference'] . ' · ' . $b['guest_name'] . ' · HavenReserve · ' . $b['check_in'] . ' to ' . $b['check_out'] . ' · Total ' . money($b['total']));
            }
            notify($b, $ref, $p['declined'] ? 'Payment failed' : 'Payment confirmed', $ref . ' · ' . money($p['amount']) . ' · ' . $p['masked'] . ' · ' . date('M d, Y H:i') . ($p['declined'] ? ' · No money recorded. Try again.' : ' · Balance ' . money($b['total'] - $paid)));
            if ($p['declined'] || $p['amount'] >= 5000000)
                query('INSERT INTO staff_alerts (booking_id,message) VALUES (?,?)', [$b['id'], $ref . ' ' . $status . ' ' . money($p['amount'])]);
            unset($_SESSION['pending']);
            $success = $p['declined'] ? 'Demo payment declined. Your balance is unchanged; try another payment.' : 'Payment confirmed. Your PDF receipt is ready in Receipts.';
        } elseif ($action === 'read') {
            query('UPDATE notifications SET is_read=1 WHERE booking_id=?', [$b['id']]);
            $success = 'All notifications marked as read.';
        } elseif ($action === 'cancel_verify') {
            unset($_SESSION['pending']);
            $success = 'Verification cancelled.';
        } elseif ($action === 'refund_request') {
            if (empty($_POST['confirm_cancel']))
                throw new RuntimeException('Please confirm that you want to cancel your reservation.');
            $success = request_refund($b, $_POST['reason'] ?? '', isset($_POST['quoted']) ? (int) $_POST['quoted'] : null)['message'];
            unset($_SESSION['pending']);
            $tab = 'refunds';
        } elseif ($action === 'booking_update') {
            $success = update_booking($b, $_POST);
            unset($_SESSION['pending']);
            $tab = 'booking';
        } elseif ($action === 'new_transaction') {
            $success = new_transaction($b, ($_POST['mode'] ?? 'same') === 'defaults' ? 'defaults' : 'same');
            $tab = 'booking';
        } elseif ($action === 'open_booking') {
            $success = switch_booking((int) ($_POST['id'] ?? 0));
            $tab = 'payment';
        } elseif ($action === 'prefs') {
            $success = save_preferences($b, $_POST);
            $tab = 'notifications';
        } else
            throw new RuntimeException('Unknown action.');
        db()->commit();
        dispatch_safe(); // 3.7: send external notifications immediately
        $_SESSION['flash'] = $success;
        header('Location: index.php?tab=' . urlencode($tab));
        exit;
    }
    if (!$firstRun) {
        $b = booking();
        $payments = query('SELECT * FROM payments WHERE booking_id=? ORDER BY id DESC', [$b['id']])->fetchAll();
        $notifications = query('SELECT * FROM notifications WHERE booking_id=? ORDER BY id DESC', [$b['id']])->fetchAll();
    }
} catch (Throwable $ex) {
    if (isset($config) && isset($b)) {
        try {
            if (db()->inTransaction())
                db()->rollBack();
        } catch (Throwable $ignored) {
        }
    }
    $error = $ex instanceof PDOException ? 'Database connection unavailable. Import schema.sql and check config.php.' : $ex->getMessage();
    // Validation failures should keep the payment page usable, with unchanged records.
    if (!($ex instanceof PDOException) && !$firstRun) {
        try {
            $b = booking();
            $payments = query('SELECT * FROM payments WHERE booking_id=? ORDER BY id DESC', [$b['id']])->fetchAll();
            $notifications = query('SELECT * FROM notifications WHERE booking_id=? ORDER BY id DESC', [$b['id']])->fetchAll();
        } catch (Throwable $ignored) {
        }
    }
}
$ready = isset($payments);
$t = $ready ? totals((int) $b['rate'], (int) $b['nights'], (int) $b['discount']) : ['total' => 0];
$refund = $ready ? refund_for((int) $b['id']) : null;
$deliveries = $ready ? delivery_map(array_column($notifications, 'id')) : [];
function csrf(): void
{
    echo '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}
function formStart(string $action): void
{
    echo '<form method="post">';
    csrf();
    echo '<input type="hidden" name="action" value="' . e($action) . '">';
}
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Billing & Communication | HavenReserve</title>
    <link rel="stylesheet" href="assets/style.css?v=<?= filemtime(__DIR__ . '/assets/style.css') ?>">
</head>

<body>
    <header><a class="brand" href="index.php" aria-label="HavenReserve home"><img class="header-logo" src="assets/header_logo.png" alt="HavenReserve" width="92" height="92"></a>
        <nav><span>My reservation</span><a href="?tab=notifications">Notifications
                <b><?= $ready ? count(array_filter($notifications, fn($n) => !$n['is_read'])) : 0 ?></b></a><span
                class="avatar"><?= $ready ? e(mb_strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($b['guest_name'])), 0, 2))))) : '·' ?></span></nav>
    </header>
    <main>
        <div class="breadcrumb">My reservation <span>/</span> Billing & communication</div>
        <section class="intro">
            <div>
                <div class="eyebrow">A LITTLE CLOSER TO YOUR GETAWAY</div>
                <h1>Your stay. All settled.</h1>
                <p>Manage your payments and keep every detail of your stay in one place.</p>
            </div>
            <div class="secure">◇ <span>Secure payment experience<small>All amounts in Philippine pesos</small></span>
            </div>
        </section>
        <div class="demo"><span>DEMO MODE</span> Payment verification is simulated. Use test details only. Email, SMS
            and push deliveries are simulated in a demo outbox until a provider is connected.</div>
        <?php if ($error): ?>
            <div class="alert error" role="alert"><?= e($error) ?></div><?php endif ?><?php if ($success): ?>
            <div class="alert" role="status"><?= e($success) ?></div><?php endif ?>
        <?php if ($firstRun): ?>
            <div class="layout">
                <div class="workspace"><?php include __DIR__ . '/views/first_booking.php'; ?></div>
                <aside>
                    <section class="card summary">
                        <div class="room-art"><span class="room-badge">YOUR NEXT ESCAPE</span>
                            <div class="arch"></div>
                            <div class="plant">❦</div>
                        </div>
                        <div class="summary-inner">
                            <div class="eyebrow">RESERVATION SUMMARY</div>
                            <h2>No reservation yet</h2>
                            <p class="location">⌖ HavenReserve · Tagaytay, Cavite</p><span class="booking-ref">—</span>
                            <div class="dates">
                                <div><small>CHECK-IN</small><strong>—</strong><span>From 2:00 PM</span></div>
                                <div><small>CHECK-OUT</small><strong>—</strong><span>Until 12:00 PM</span></div>
                            </div>
                            <div class="guest">♙ — <span>· 0 nights</span></div>
                            <div class="divider"></div>
                            <dl>
                                <div><dt>Room</dt><dd>—</dd></div>
                                <div><dt>Tax (<?= $config['tax_percent'] ?>%)</dt><dd>—</dd></div>
                                <div><dt>Service charge (<?= $config['service_percent'] ?>%)</dt><dd>—</dd></div>
                                <div class="total"><dt>Total amount</dt><dd><?= money(0) ?></dd></div>
                                <div><dt>Amount paid</dt><dd><?= money(0) ?></dd></div>
                            </dl>
                            <div class="balance"><span>Remaining balance</span><strong><?= money(0) ?></strong></div>
                            <div class="progress"><i style="width:0%"></i></div>
                            <p class="note">Payment status: none yet</p>
                        </div>
                    </section>
                </aside>
            </div>
        <?php elseif (!$ready): ?>
            <section class="card">
                <h2>Connect your database</h2>
                <p>Start MySQL in XAMPP, import <strong>schema.sql</strong> in phpMyAdmin, then reload this page. See
                    README.md for setup.</p>
            </section><?php else: ?>
            <div class="layout">
                <div class="workspace">
                    <div class="tabs">
                        <?php foreach (['payment' => 'Payment', 'receipts' => 'Receipts', 'refunds' => 'Refunds', 'notifications' => 'Notifications', 'booking' => 'New / History'] as $key => $label): ?><a
                                class="<?= $tab === $key ? 'active' : '' ?>" href="?tab=<?= $key ?>"><?= $label ?></a><?php endforeach ?>
                    </div>
                    <?php if ($tab === 'payment'): ?>
                        <section class="card">
                            <div class="section-head">
                                <div>
                                    <div class="eyebrow">01 / PAYMENT DETAILS</div>
                                    <h2>Make yourself at home.</h2>
                                </div><span class="pill"><?= e(str_replace('_', ' ', $b['status'])) ?></span>
                            </div>
                            <p class="muted">Choose how you’d like to pay for your reservation.</p>
                            <?php if ($b['status'] === 'cancelled' || $b['paid'] >= $b['total']): ?>
                                <div class="empty"><span>✓</span>
                                    <h3><?= $b['status'] === 'cancelled' ? 'Reservation cancelled' : 'You’re all paid up.' ?></h3>
                                    <p>Your payment history and receipts are available in Receipts.</p><a class="button"
                                        href="?tab=receipts">View receipts →</a>
                                </div>
                            <?php elseif (isset($_SESSION['pending'])):
                                $p = $_SESSION['pending']; ?>
                                <div class="verification"><span class="pill">Details verified</span>
                                    <h3>Confirm your payment</h3>
                                    <p><?= e($p['masked']) ?> · <strong><?= money($p['amount']) ?></strong></p>
                                    <p>Demo passcode: <strong>123456</strong>. Expires after five minutes.</p>
                                    <?php formStart('confirm'); ?>
                                    <div class="fields"><label>One-time passcode<input name="otp" inputmode="numeric" maxlength="6"
                                                required autocomplete="off"></label><label>Confirm passcode<input name="confirm_otp"
                                                inputmode="numeric" maxlength="6" required autocomplete="off"></label></div>
                                    <button>Confirm <?= money($p['amount']) ?> →</button></form>
                                    <?php formStart('cancel_verify'); ?><button class="text-button">Change payment details</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <?php formStart('verify'); ?>
                                <div class="method-grid">
                                    <?php foreach (['card' => 'Credit / debit card', 'GCash' => 'GCash', 'Maya' => 'Maya', 'PayPal' => 'PayPal'] as $key => $label): ?><label
                                            class="method"><input type="radio" name="method" value="<?= $key ?>"
                                                <?= $key === 'card' ? 'checked' : '' ?>><span
                                                class="method-icon"><?php if ($key === 'card'): ?><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="5" width="19" height="14" rx="3"/><path d="M2.5 10h19M6.5 15h4"/></svg><?php else:
                                                    $logos = ['GCash' => 'g-cash.png', 'Maya' => 'maya.png', 'PayPal' => 'paypal.png']; ?><img
                                                        class="wallet-logo" src="assets/<?= e($logos[$key]) ?>" alt="" width="76"
                                                        height="56"><?php endif ?></span><span><?= $label ?></span></label><?php endforeach ?>
                                </div>
                                <label>Email address<input type="email" name="email" value="<?= e($b['email']) ?>" required
                                        autocomplete="email"></label>
                                <div id="card-fields"><div class="card-preview" aria-hidden="true"><div class="cp-top"><span>HavenReserve</span><i class="cp-chip"></i></div><div class="cp-num" id="cp-num">•••• •••• •••• ••••</div><div class="cp-row"><span id="cp-name"><?= e(mb_strtoupper($b['guest_name'])) ?></span><span id="cp-exp">MM/YY</span></div></div><label>Card number<input name="card_number" placeholder="4242 4242 4242 4242"
                                            inputmode="numeric" autocomplete="off" maxlength="23"></label>
                                    <div class="fields"><label>Expiration date<input name="expiry" placeholder="MM/YY"
                                                autocomplete="off" maxlength="5"></label><label>Security code<input name="cvc"
                                                type="password" placeholder="CVC" inputmode="numeric" autocomplete="off"
                                                maxlength="4"></label></div><label>Country<select name="country">
                                            <option>Philippines</option>
                                            <option>United States</option>
                                            <option>Singapore</option>
                                            <option>Other</option>
                                        </select></label>
                                </div>
                                <div id="wallet-fields" hidden>
                                    <div class="wallet-banner" id="wallet-banner" data-m="GCash"><img src="assets/g-cash.png" alt="" width="64" height="32"><div><strong id="wb-title">Pay with GCash</strong><small id="wb-sub">Enter the details linked to your GCash account.</small></div></div>
                                    <div class="fields"><label><span id="lbl-acct">Account name</span><input name="account_name"
                                                value="<?= e($b['guest_name']) ?>" autocomplete="name"></label><label><span id="lbl-num">Account number</span><input name="mobile"
                                                placeholder="09171234567" value="<?= e($b['mobile']) ?>" inputmode="tel" autocomplete="tel"></label>
                                    </div>
                                    <p class="note" id="wb-note">Use the mobile number registered to your wallet, e.g. 09171234567. Demo wallet approval uses the same passcode confirmation. Live wallets require provider authorization.</p>
                                </div>
                                <div class="divider"></div>
                                <h3>Choose your payment amount</h3>
                                <div class="plans"><label><input type="radio" name="plan" value="deposit"
                                            <?= $b['paid'] == 0 ? 'checked' : 'disabled' ?>> <span>Pay
                                            deposit<small><?= $config['deposit_percent'] ?>% to secure your
                                                stay</small></span><strong><?= money(max(0, (int) round($b['total'] * $config['deposit_percent'] / 100) - $b['paid'])) ?></strong></label><label><input
                                            type="radio" name="plan" value="full" <?= $b['paid'] > 0 ? 'checked' : '' ?>> <span>Pay
                                            remaining balance<small>Settle everything
                                                today</small></span><strong><?= money($b['total'] - $b['paid']) ?></strong></label><label><input
                                            type="radio" name="plan" value="partial"> <span>Custom partial payment<small>At least
                                                the required deposit</small></span></label></div><label id="partial-field"
                                    hidden>Payment amount (PHP)<input name="amount" type="number" min="0.01" step="0.01"></label>
                                <details class="demo-tools">
                                    <summary>Demo test options</summary><label>Payment outcome<select name="outcome">
                                            <option value="success">Successful verification</option>
                                            <option value="declined">Declined payment</option>
                                        </select></label>
                                    <p>Test card: 4242 4242 4242 4242 · any future expiry · CVC 123.</p>
                                </details><button class="wide">Verify & review payment <span>→</span></button>
                                <p class="footnote">◇ Card numbers and CVC are never saved.</p>
                                </form><?php endif ?>
                        </section>
                        <section class="card compact">
                            <div class="section-head">
                                <div>
                                    <div class="eyebrow">02 / A LITTLE SOMETHING EXTRA</div>
                                    <h3>Have a promo code?</h3>
                                </div><span class="coupon" aria-hidden="true">%</span>
                            </div><?php formStart('promo'); ?>
                            <div class="inline"><input name="code" aria-label="Promo code" placeholder="Enter promo code"
                                    value="<?= e($b['promo']) ?>"
                                    <?= $b['paid'] > 0 || $b['status'] === 'cancelled' ? 'disabled' : '' ?>><button class="secondary"
                                    <?= $b['paid'] > 0 || $b['status'] === 'cancelled' ? 'disabled' : '' ?>>Apply code</button></div>
                            <p class="note">Try HAVEN10 for 10% off or WELCOME500 for ₱500 off. One code per stay.</p>
                            </form>
                        </section>
                    <?php elseif ($tab === 'receipts'): ?>
                        <section class="card">
                            <div class="eyebrow">YOUR PAYMENT RECORDS</div>
                            <h2>Every detail, accounted for.</h2>
                            <p class="muted">Receipts include your room, discounts, taxes, payment method and balance at the
                                time of payment.</p><?php if (!$payments): ?>
                                <div class="empty">
                                    <h3>Your receipts will appear here.</h3>
                                    <p>Complete a payment to generate your first PDF receipt.</p>
                                </div><?php endif ?><?php foreach ($payments as $p): ?>
                                <article class="transaction">
                                    <div><span class="pill <?= $p['status'] === 'failed' ? 'warning' : '' ?>"><?= e($p['status']) ?></span>
                                        <h3><?= money($p['amount']) ?></h3>
                                        <p><?= e($p['reference']) ?> · <?= e($p['masked']) ?></p><small><?= e($p['created_at']) ?></small>
                                    </div><?php if ($p['status'] === 'completed'): ?><a class="button secondary"
                                            href="receipt.php?id=<?= $p['id'] ?>">↓ PDF receipt</a><?php endif ?>
                                </article><?php endforeach ?>
                        </section>
                    <?php elseif ($tab === 'refunds'):
                        include __DIR__ . '/views/refunds.php'; ?>
                    <?php elseif ($tab === 'booking'):
                        include __DIR__ . '/views/booking.php'; ?>
                    <?php else: ?>
                        <section class="card">
                            <div class="section-head">
                                <div>
                                    <div class="eyebrow">ALWAYS IN THE KNOW</div>
                                    <h2>Your stay, in the loop.</h2>
                                </div><?php formStart('read'); ?><button class="text-button">Mark all read</button></form>
                            </div><?php if (!$notifications): ?>
                                <div class="empty">
                                    <h3>You’re all caught up.</h3>
                                    <p>Booking and payment updates will appear here.</p>
                                </div><?php endif ?><?php foreach ($notifications as $n): ?>
                                <article class="notification <?= $n['is_read'] ? 'read' : '' ?>"><span class="dot"></span>
                                    <div>
                                        <h3><?= e($n['title']) ?></h3>
                                        <p><?= e($n['message']) ?></p><small><?= e($n['created_at']) ?></small>
                                        <?= delivery_line($deliveries[$n['id']] ?? []) ?>
                                    </div>
                                </article><?php endforeach ?>
                        </section>
                        <?php include __DIR__ . '/views/preferences.php'; ?>
                        <section class="card compact">
                            <h3>Need assistance?</h3>
                            <p class="muted">For questions or assistance with your reservation, please send an email to <a href="mailto:reservations@havenreserve.com">reservations@havenreserve.com</a>, listed in the footer below.</p>
                        </section>
                    <?php endif ?>
                </div>
                <aside>
                    <section class="card summary">
                        <div class="room-art"><span class="room-badge">YOUR NEXT ESCAPE</span>
                            <div class="arch"></div>
                            <div class="plant">❦</div>
                        </div>
                        <div class="summary-inner">
                            <div class="eyebrow">RESERVATION SUMMARY</div>
                            <h2><?= e($b['room']) ?></h2>
                            <p class="location">⌖ HavenReserve · Tagaytay, Cavite</p><span
                                class="booking-ref"><?= e($b['reference']) ?></span>
                            <div class="dates">
                                <div>
                                    <small>CHECK-IN</small><strong><?= date('M d, Y', strtotime($b['check_in'])) ?></strong><span>From
                                        2:00 PM</span></div>
                                <div>
                                    <small>CHECK-OUT</small><strong><?= date('M d, Y', strtotime($b['check_out'])) ?></strong><span>Until
                                        12:00 PM</span></div>
                            </div>
                            <div class="guest">♙ <?= e($b['guest_name']) ?> <span>· <?= $b['nights'] ?> nights</span></div>
                            <div class="divider"></div>
                            <dl>
                                <div>
                                    <dt>Room · <?= money($b['rate']) ?> × <?= $b['nights'] ?></dt>
                                    <dd><?= money($t['subtotal']) ?></dd>
                                </div>
                                <div class="discount">
                                    <dt>Discount <?= e($b['promo']) ?></dt>
                                    <dd>− <?= money($t['discount']) ?></dd>
                                </div>
                                <div>
                                    <dt>Tax (<?= $config['tax_percent'] ?>%)</dt>
                                    <dd><?= money($t['tax']) ?></dd>
                                </div>
                                <div>
                                    <dt>Service charge (<?= $config['service_percent'] ?>%)</dt>
                                    <dd><?= money($t['service']) ?></dd>
                                </div>
                                <div class="total">
                                    <dt>Total amount</dt>
                                    <dd><?= money($b['total']) ?></dd>
                                </div>
                                <div>
                                    <dt>Amount paid</dt>
                                    <dd><?= money($b['paid']) ?></dd>
                                </div>
                            </dl>
                            <div class="balance">
                                <span><?= $b['status'] === 'cancelled' ? 'Booking cancelled' : 'Remaining balance' ?></span><strong><?= $b['status'] === 'cancelled' ? '—' : money($b['total'] - $b['paid']) ?></strong>
                            </div>
                            <div class="progress"><i
                                    style="width:<?= min(100, $b['total'] ? $b['paid'] / $b['total'] * 100 : 0) ?>%"></i></div>
                            <p class="note">Payment status: <?= e(str_replace('_', ' ', $b['status'])) ?></p>
                        </div>
                    </section>
                    <section class="reminder"><span>◷</span>
                        <div>
                            <h3>A warm welcome awaits.</h3>
                            <p>Your pre-arrival reminder is scheduled for
                                <?= date('M d, g:i A', strtotime($b['check_in'] . ' -24 hours')) ?>.</p>
                            <small><?= $b['status'] === 'cancelled' ? 'Reminder cancelled.' : 'Run the reminder worker to dispatch due alerts.' ?></small>
                        </div>
                    </section>
                </aside>
            </div>
        <?php endif ?>
    </main>
    <footer class="site-footer">
        <div class="footer-columns">
            <div class="footer-brand">
                <h2>HR | HavenReserve</h2>
                <p>&quot;Experience timeless comfort and refined elegance.&quot;</p>
            </div>
            <div class="footer-links">
                <h3>Quick Links</h3>
                <ul>
                    <li>Room Catalog</li>
                    <li>Booking</li>
                    <li>Payment</li>
                    <li>User</li>
                </ul>
            </div>
            <div class="footer-contact">
                <h3>Contact Us</h3>
                <ul>
                    <li><span aria-hidden="true">&#128205;</span>123 Haven Street, Manila, PH</li>
                    <li><span aria-hidden="true">&#128222;</span><a href="tel:+639123456789">+63 912 345 6789</a></li>
                    <li><span aria-hidden="true">&#9993;</span><a href="mailto:reservations@havenreserve.com">reservations@havenreserve.com</a></li>
                </ul>
            </div>
        </div>
        <div class="footer-copyright">&copy; <?= date('Y') ?> HavenReserve. All rights reserved. | Core Booking Engine Module</div>
    </footer>
    <script src="assets/app.js"></script>
</body>

</html>
