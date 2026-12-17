<?php
/*
 * 3.7 Instant Notification Dispatcher (additive module)
 *
 * notify() (app.php) records the notification and one delivery row per channel; in-app is delivered immediately.
 * This module takes the queued external deliveries (email / sms / push) and sends them:
 *   - instantly: index.php calls dispatch_safe() right after a request commits
 *   - as a safety net: worker.php calls dispatch_pending() every minute and retries failures
 * Delivery statuses: queued -> sent (accepted by a real provider) | simulated (demo outbox) | failed (after max attempts)
 *                    | skipped (guest switched that channel off). Nothing is ever marked delivered without acceptance.
 */

const DELIVERY_CHANNELS = ['email' => 'Email', 'sms' => 'SMS', 'push' => 'Push'];

function dispatch_max_attempts(): int
{
    global $config;
    return max(1, (int) ($config['dispatch_max_attempts'] ?? 3));
}

/** Sends one delivery. Returns the final status on success; throws RuntimeException when the channel cannot send. */
function deliver_channel(array $n, array $b, string $channel): string
{
    global $config;
    $to = $channel === 'email' ? $b['email'] : ($channel === 'sms' ? $b['mobile'] : 'booking-' . $b['id']);
    if ($channel === 'email' && !empty($config['mail_enabled'])) {
        $from = $config['mail_from'] ?? 'reservations@havenreserve.com';
        $ok = mail($to, '=?UTF-8?B?' . base64_encode($n['title']) . '?=', $n['message'], "From: HavenReserve <$from>\r\nContent-Type: text/plain; charset=UTF-8\r\nMIME-Version: 1.0");
        if (!$ok)
            throw new RuntimeException('Mail server rejected the message.');
        return 'sent';
    }
    if (!empty($config['demo_mode'])) {
        $dir = __DIR__ . '/../storage';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))
            throw new RuntimeException('Cannot create the storage folder for the demo outbox.');
        $line = json_encode(['at' => date('c'), 'channel' => $channel, 'to' => $to, 'title' => $n['title'], 'message' => $n['message']], JSON_UNESCAPED_UNICODE) . "\n";
        if (file_put_contents($dir . '/outbox.log', $line, FILE_APPEND | LOCK_EX) === false)
            throw new RuntimeException('Cannot write to the demo outbox.');
        return 'simulated';
    }
    throw new RuntimeException(DELIVERY_CHANNELS[$channel] . ' provider is not configured.');
}

/** Attempts every queued delivery once. Returns counts per outcome. */
function dispatch_pending(int $limit = 50): array
{
    $out = ['sent' => 0, 'simulated' => 0, 'skipped' => 0, 'retry' => 0, 'failed' => 0];
    $max = dispatch_max_attempts();
    $rows = query("SELECT d.id,d.channel,d.attempts,n.id AS nid,n.title,n.message,n.booking_id FROM deliveries d JOIN notifications n ON n.id=d.notification_id WHERE d.status='queued' ORDER BY d.id LIMIT " . max(1, $limit))->fetchAll();
    foreach ($rows as $d) {
        // Claim this attempt; if the web request and the worker race, only one wins.
        $claim = query("UPDATE deliveries SET attempts=attempts+1 WHERE id=? AND status='queued' AND attempts=?", [$d['id'], $d['attempts']]);
        if ($claim->rowCount() !== 1)
            continue;
        $attempt = (int) $d['attempts'] + 1;
        $b = query('SELECT * FROM bookings WHERE id=?', [$d['booking_id']])->fetch();
        try {
            if (!in_array($d['channel'], array_merge(['in_app'], explode(',', (string) $b['channels'])), true)) {
                query("UPDATE deliveries SET status='skipped',last_error=NULL WHERE id=?", [$d['id']]);
                $out['skipped']++;
                continue;
            }
            $status = deliver_channel(['title' => $d['title'], 'message' => $d['message']], $b, $d['channel']);
            query('UPDATE deliveries SET status=?,last_error=NULL WHERE id=?', [$status, $d['id']]);
            $out[$status]++;
        } catch (Throwable $ex) {
            $final = $attempt >= $max;
            query('UPDATE deliveries SET status=?,last_error=? WHERE id=?', [$final ? 'failed' : 'queued', mb_substr($ex->getMessage(), 0, 255), $d['id']]);
            if ($final) {
                // Escalation: the in-app copy already exists; alert staff that the external copy could not be sent.
                query('INSERT INTO staff_alerts (booking_id,message) VALUES (?,?)', [$d['booking_id'], DELIVERY_CHANNELS[$d['channel']] . ' delivery #' . $d['id'] . ' failed after ' . $attempt . ' attempts: ' . $ex->getMessage()]);
                $out['failed']++;
            } else {
                $out['retry']++;
            }
        }
    }
    return $out;
}

/** Instant dispatch for web requests: never lets a delivery problem break the page. */
function dispatch_safe(): void
{
    try {
        dispatch_pending(20);
    } catch (Throwable $ignored) {
    }
}

/** Saves the guest's channel preferences. In-app notifications are always on. */
function save_preferences(array $b, array $post): string
{
    $channels = ['in_app'];
    foreach (array_keys(DELIVERY_CHANNELS) as $ch) {
        if (!empty($post['ch_' . $ch]))
            $channels[] = $ch;
    }
    if (in_array('email', $channels, true) && !filter_var($b['email'], FILTER_VALIDATE_EMAIL))
        throw new RuntimeException('Add a valid email address (make a payment or contact the hotel) before turning on email notifications.');
    if (in_array('sms', $channels, true) && !preg_match('/^(09\d{9}|\+639\d{9})$/', (string) $b['mobile']))
        throw new RuntimeException('Your mobile number on file is not a valid Philippine number, so SMS cannot be turned on.');
    $channels = array_values(array_filter(['email', 'sms', 'push', 'in_app'], fn($c) => in_array($c, $channels, true)));
    query('UPDATE bookings SET channels=?,promotional=? WHERE id=?', [implode(',', $channels), empty($post['promotional']) ? 0 : 1, $b['id']]);
    return 'Notification preferences saved.';
}

/** [notification_id => [[channel,status], ...]] for the notifications list. */
function delivery_map(array $ids): array
{
    $ids = array_values(array_map('intval', $ids));
    if (!$ids)
        return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $map = [];
    foreach (query("SELECT notification_id,channel,status FROM deliveries WHERE notification_id IN ($in) ORDER BY id", $ids)->fetchAll() as $r)
        $map[$r['notification_id']][] = $r;
    return $map;
}

function delivery_line(array $rows): string
{
    if (!$rows)
        return '';
    $names = ['in_app' => 'In-app'] + DELIVERY_CHANNELS;
    $labels = ['simulated' => 'simulated (demo)'];
    $parts = array_map(fn($r) => e(($names[$r['channel']] ?? $r['channel']) . ': ' . ($labels[$r['status']] ?? $r['status'])), $rows);
    return '<small class="deliv">' . implode(' · ', $parts) . '</small>';
}
