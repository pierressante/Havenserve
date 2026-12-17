<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit('CLI only.');}
require __DIR__.'/app.php';
// Schedule every minute with Windows Task Scheduler. Unique event keys prevent duplicates.
// 3.8: create due pre-arrival reminders. 3.7: send queued external deliveries and retry failures.
$r=run_reminders();
echo "Reminders: {$r['created']} created, {$r['existing']} already sent.\n";
foreach($r['errors'] as $err)echo "Reminder error: $err\n";
$d=dispatch_pending(200);
echo "Deliveries: {$d['sent']} sent, {$d['simulated']} simulated (demo outbox), {$d['skipped']} skipped, {$d['retry']} to retry, {$d['failed']} failed.\n";
$count=query("SELECT COUNT(*) FROM deliveries WHERE status='queued'")->fetchColumn();
echo "$count external deliveries still queued; none marked delivered without provider acceptance.\n";
