<?php
return [
 'db_host' => getenv('HR_DB_HOST') ?: '127.0.0.1',
 'db_port' => getenv('HR_DB_PORT') ?: '3306',
 'db_name' => getenv('HR_DB_NAME') ?: 'havenreserve_billing',
 'db_user' => getenv('HR_DB_USER') ?: 'root',
 'db_pass' => getenv('HR_DB_PASS') ?: '',
 'deposit_percent' => 30,
 'tax_percent' => 12,
 'service_percent' => 5,
 'demo_mode' => true,
 'refund_full_hours' => 48,
 'refund_partial_hours' => 24,
 'refund_partial_percent' => 50,
 'reminder_hours' => [24],
 'mail_enabled' => false,
 'mail_from' => 'reservations@havenreserve.com',
 'dispatch_max_attempts' => 3,
];
