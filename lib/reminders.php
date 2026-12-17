<?php
/*
 * 3.8 Pre-Arrival Reminder Engine (additive module)
 *
 * Run by worker.php (every minute). For each confirmed booking (paid / partially_paid) that has not checked in yet,
 * it picks the reminder lead time that applies now and creates one notification for it.
 *  - Lead times come from config 'reminder_hours' (default [24]). With several (e.g. [72, 24]) a booking gets the
 *    reminder for the smallest window it is currently inside, so it is never sent two reminders at once.
 *  - The event key contains the check-in timestamp, so a changed arrival date produces a fresh reminder, while
 *    re-running the worker never duplicates one. The 24-hour key keeps the original 'arrival-<id>-<ts>' format.
 *  - Cancelled or unpaid bookings are never reminded.
 */

function reminder_leads(): array
{
    global $config;
    $leads = array_values(array_unique(array_filter(array_map('intval', (array) ($config['reminder_hours'] ?? [24])), fn($h) => $h > 0)));
    sort($leads);
    return $leads ?: [24];
}

/** Returns the lead (in hours) that applies to a check-in $hours away, or null if none does yet. */
function reminder_lead_for(float $hours, array $leads): ?int
{
    if ($hours <= 0)
        return null;
    foreach ($leads as $h) {
        if ($hours <= $h)
            return $h;
    }
    return null;
}

function reminder_copy(array $b, int $lead): array
{
    $title = $lead <= 24 ? 'Your stay begins tomorrow' : 'Your stay begins in ' . (int) ceil($lead / 24) . ' days';
    $message = $b['guest_name'] . ' · ' . $b['reference'] . ' · HavenReserve · Check-in ' . $b['check_in'] . ' · ' . $b['room'] . ' · Remaining balance ' . money($b['total'] - $b['paid']);
    return [$title, $message];
}

/** Creates every reminder that is due. Returns ['created'=>n,'existing'=>n,'errors'=>[..]]. */
function run_reminders(?int $now = null): array
{
    $now ??= time();
    $leads = reminder_leads();
    $res = ['created' => 0, 'existing' => 0, 'errors' => []];
    $rows = query("SELECT * FROM bookings WHERE status IN ('paid','partially_paid') AND check_in>? AND check_in<=?", [date('Y-m-d H:i:s', $now), date('Y-m-d H:i:s', $now + max($leads) * 3600)])->fetchAll();
    foreach ($rows as $b) {
        $lead = reminder_lead_for((strtotime($b['check_in']) - $now) / 3600, $leads);
        if ($lead === null)
            continue;
        $key = 'arrival-' . $b['id'] . '-' . strtotime($b['check_in']) . ($lead === 24 ? '' : '-' . $lead . 'h');
        try {
            if (query('SELECT 1 FROM notifications WHERE event_key=?', [$key])->fetchColumn()) {
                $res['existing']++;
                continue;
            }
            [$title, $message] = reminder_copy($b, $lead);
            db()->beginTransaction();
            notify($b, $key, $title, $message);
            db()->commit();
            $res['created']++;
        } catch (Throwable $ex) {
            if (db()->inTransaction())
                db()->rollBack();
            $res['errors'][] = $b['reference'] . ': ' . $ex->getMessage();
        }
    }
    return $res;
}
