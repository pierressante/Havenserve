<?php
// Checks for features 3.6-3.8 that need no database. Run: php tests/extras.php
require dirname(__DIR__) . '/app.php';
$count = 0;
function check(bool $ok, string $name): void { global $count; if (!$ok) throw new RuntimeException('FAILED: ' . $name); $count++; echo "PASS $name\n"; }

// 3.6.1 refund calculation (default policy: 100% >=48h, 50% 24-48h, 0% <24h)
$now = strtotime('2026-11-01 12:00:00');
$in = fn(float $h) => date('Y-m-d H:i:s', (int) ($now + $h * 3600));
$q = refund_quote(1123200, $in(72), $now);   check($q['amount'] === 1123200 && $q['fee'] === 0 && $q['tier'] === 'full', 'full refund 72h before arrival');
$q = refund_quote(1123200, $in(48), $now);   check($q['tier'] === 'full', 'exactly 48h is still a full refund');
$q = refund_quote(1123200, $in(47.9), $now); check($q['amount'] === 561600 && $q['fee'] === 561600 && $q['tier'] === 'partial', '50% refund between 24h and 48h');
$q = refund_quote(1123200, $in(24), $now);   check($q['tier'] === 'partial', 'exactly 24h is a partial refund');
$q = refund_quote(1123200, $in(23.9), $now); check($q['amount'] === 0 && $q['fee'] === 1123200 && $q['tier'] === 'none', 'no refund inside 24h');
$q = refund_quote(1123200, $in(-5), $now);   check($q['amount'] === 0, 'no refund after check-in');
$q = refund_quote(0, $in(100), $now);        check($q['amount'] === 0 && $q['fee'] === 0, 'nothing paid, nothing refunded');
$q = refund_quote(1001, $in(30), $now);      check($q['amount'] === 500 && $q['fee'] === 501 && $q['amount'] + $q['fee'] === 1001, 'odd centavos round down and add back up');

// 3.6.2 workflow rules
check(REFUND_FLOW['requested'] === ['reviewing', 'rejected'] && REFUND_FLOW['processing'] === ['refunded'], 'status flow definition');
check(REFUND_FLOW['refunded'] === [] && REFUND_FLOW['rejected'] === [], 'final states have no exits');

// 3.8 reminder lead selection
check(reminder_lead_for(23.5, [24]) === 24 && reminder_lead_for(30, [24]) === null && reminder_lead_for(-1, [24]) === null, 'single 24h lead window');
check(reminder_lead_for(60, [24, 72]) === 72 && reminder_lead_for(10, [24, 72]) === 24 && reminder_lead_for(80, [24, 72]) === null, 'smallest applicable lead wins');

echo "$count extra checks passed (3.6-3.8 logic).\n";
