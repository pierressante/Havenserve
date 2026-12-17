<?php
// Finance review CLI for refund status tracking (3.6.2).
// Usage: php finance.php <refund id or RF-reference> <reviewing|processing|refunded|rejected> ["note (required for rejected)"]
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require __DIR__ . '/app.php';
if ($argc < 3) {
    fwrite(STDERR, "Usage: php finance.php <refund id|reference> <reviewing|processing|refunded|rejected> [note]\n");
    exit(1);
}
try {
    $r = refund_transition($argv[1], $argv[2], $argv[3] ?? '', 'finance');
    echo "Refund {$r['reference']} is now {$r['status']}.\n";
} catch (Throwable $ex) {
    fwrite(STDERR, $ex->getMessage() . "\n");
    exit(1);
}
