<?php
/*
 * 3.6 Refund Management (additive module)
 *   3.6.1 Refund Calculation      -> refund_quote(), request_refund()
 *   3.6.2 Refund Status Tracking  -> refund_transition(), refund_for(), refund_history()
 *
 * Uses the existing `refunds` table and adds `refund_events` for the status history.
 * Policy values come from config.php (refund_full_hours / refund_partial_hours / refund_partial_percent);
 * the defaults below match the policy documented in README.md.
 */

const REFUND_FLOW = [
    'requested'  => ['reviewing', 'rejected'],
    'reviewing'  => ['processing', 'rejected'],
    'processing' => ['refunded'],
    'refunded'   => [],
    'rejected'   => [],
];

function refund_policy(): array
{
    global $config;
    return [
        'full_hours'      => (int) ($config['refund_full_hours'] ?? 48),
        'partial_hours'   => (int) ($config['refund_partial_hours'] ?? 24),
        'partial_percent' => (int) ($config['refund_partial_percent'] ?? 50),
    ];
}

/** 3.6.1 Pure calculation. $paid and results are in centavos. */
function refund_quote(int $paid, string $checkIn, ?int $now = null): array
{
    $p = refund_policy();
    $hours = (strtotime($checkIn) - ($now ?? time())) / 3600;
    if ($hours >= $p['full_hours']) {
        [$percent, $tier] = [100, 'full'];
    } elseif ($hours >= $p['partial_hours']) {
        [$percent, $tier] = [$p['partial_percent'], 'partial'];
    } else {
        [$percent, $tier] = [0, 'none'];
    }
    $amount = (int) floor(max(0, $paid) * $percent / 100);
    return ['paid' => max(0, $paid), 'hours' => $hours, 'percent' => $percent, 'tier' => $tier, 'amount' => $amount, 'fee' => max(0, $paid) - $amount];
}

function refund_for(int $bookingId): ?array
{
    $r = query('SELECT * FROM refunds WHERE booking_id=?', [$bookingId])->fetch();
    return $r ?: null;
}

function refund_history(int $refundId): array
{
    return query('SELECT * FROM refund_events WHERE refund_id=? ORDER BY id', [$refundId])->fetchAll();
}

function refund_event(int $refundId, string $status, string $note, string $actor): void
{
    query('INSERT INTO refund_events (refund_id,status,note,actor) VALUES (?,?,?,?)', [$refundId, $status, $note !== '' ? mb_substr($note, 0, 255) : null, $actor]);
}

/**
 * Cancels the reservation and records the refund calculated from the policy.
 * Must run inside a transaction with the booking row locked (booking(true)).
 * $quoted is the refund amount the guest was shown; if the policy tier has changed since, the request is refused.
 */
function request_refund(array $b, string $reason, ?int $quoted = null): array
{
    if (!db()->inTransaction())
        throw new LogicException('request_refund() must run inside a transaction.');
    if ($b['status'] === 'cancelled')
        throw new RuntimeException('This reservation is already cancelled.');
    if (strtotime($b['check_in']) <= time())
        throw new RuntimeException('Check-in has already started, so this reservation can no longer be cancelled online. Please contact the hotel.');
    $reason = trim($reason);
    if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000)
        throw new RuntimeException('Tell us briefly why you are cancelling (3 to 1000 characters).');

    $q = refund_quote((int) $b['paid'], $b['check_in']);
    if ($quoted !== null && $quoted !== $q['amount'])
        throw new RuntimeException('The refund amount changed since you last viewed it. Please review the new amount and confirm again.');

    query("UPDATE bookings SET status='cancelled' WHERE id=?", [$b['id']]);
    $b['status'] = 'cancelled';

    if ($q['paid'] <= 0) {
        notify($b, 'cancel-' . $b['id'], 'Reservation cancelled', $b['reference'] . ' · ' . $b['guest_name'] . ' · No payment was recorded, so no refund is due.');
        return ['refund' => null, 'quote' => $q, 'message' => 'Reservation cancelled. No payment was recorded, so there is nothing to refund.'];
    }

    $ref = 'RF-' . strtoupper(bin2hex(random_bytes(5)));
    $status = $q['amount'] > 0 ? 'requested' : 'rejected';
    query('INSERT INTO refunds (booking_id,reference,amount,fee,reason,status) VALUES (?,?,?,?,?,?)', [$b['id'], $ref, $q['amount'], $q['fee'], $reason, $status]);
    $id = (int) db()->lastInsertId();
    refund_event($id, 'requested', 'Cancellation requested by guest. Policy: ' . $q['percent'] . '% of ' . money($q['paid']) . '.', 'guest');

    if ($status === 'rejected') {
        $note = 'No refund is due under the cancellation policy (arrival in less than ' . refund_policy()['partial_hours'] . ' hours).';
        refund_event($id, 'rejected', $note, 'system');
        notify($b, 'refund-' . $id . '-rejected', 'Reservation cancelled · no refund due', $ref . ' · ' . $note);
        $message = 'Reservation cancelled. ' . $note;
    } else {
        notify($b, 'refund-' . $id . '-requested', 'Refund requested', $ref . ' · ' . money($q['amount']) . ' to be refunded (' . $q['percent'] . '% of ' . money($q['paid']) . ') · Status: requested');
        $message = 'Reservation cancelled. Refund ' . $ref . ' for ' . money($q['amount']) . ' is now awaiting review.';
    }
    query('INSERT INTO staff_alerts (booking_id,message) VALUES (?,?)', [$b['id'], 'Refund ' . $ref . ' ' . $status . ' · ' . money($q['amount']) . ' of ' . money($q['paid']) . ' paid']);
    return ['refund' => query('SELECT * FROM refunds WHERE id=?', [$id])->fetch(), 'quote' => $q, 'message' => $message];
}

/** 3.6.2 Moves a refund through the allowed workflow, records history and notifies the guest. */
function refund_transition($idOrReference, string $to, string $note = '', string $actor = 'finance'): array
{
    global $config;
    if (!$config['demo_mode'])
        throw new RuntimeException('Refund provider adapter is not configured; status changes are disabled outside demo mode.');
    if ($to === 'rejected' && trim($note) === '')
        throw new RuntimeException('A reason is required when rejecting a refund.');
    $own = !db()->inTransaction();
    if ($own)
        db()->beginTransaction();
    try {
        $col = ctype_digit((string) $idOrReference) ? 'id' : 'reference';
        $r = query("SELECT * FROM refunds WHERE $col=? FOR UPDATE", [$idOrReference])->fetch();
        if (!$r)
            throw new RuntimeException('Refund not found.');
        if (!in_array($to, REFUND_FLOW[$r['status']] ?? [], true))
            throw new RuntimeException("A refund that is {$r['status']} cannot move to $to.");
        query('UPDATE refunds SET status=? WHERE id=?', [$to, $r['id']]);
        refund_event((int) $r['id'], $to, $note, $actor);
        $b = query('SELECT * FROM bookings WHERE id=?', [$r['booking_id']])->fetch();
        $amt = money($r['amount']);
        $demo = $config['demo_mode'] ? ' (demo: no funds moved)' : '';
        $copy = [
            'reviewing'  => ['Refund under review', "{$r['reference']} · $amt · Our team is reviewing your refund request."],
            'processing' => ['Refund being processed', "{$r['reference']} · $amt · Your refund has been approved and is being processed."],
            'refunded'   => ['Refund completed', "{$r['reference']} · $amt · Refunded to your original payment method$demo."],
            'rejected'   => ['Refund declined', "{$r['reference']} · " . trim($note)],
        ][$to];
        notify($b, 'refund-' . $r['id'] . '-' . $to, $copy[0], $copy[1]);
        if ($own)
            db()->commit();
    } catch (Throwable $ex) {
        if ($own && db()->inTransaction())
            db()->rollBack();
        throw $ex;
    }
    if ($own)
        dispatch_safe();
    $r['status'] = $to;
    return $r;
}
