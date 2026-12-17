<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');
if (PHP_SAPI !== 'cli') { session_start(); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('Cache-Control: no-store'); }
$config = require __DIR__.'/config.php';
function db(): PDO {
 global $config; static $pdo;
 if (!$pdo) $pdo=new PDO("mysql:host={$config['db_host']};port={$config['db_port']};dbname={$config['db_name']};charset=utf8mb4",$config['db_user'],$config['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>3]);
 return $pdo;
}
function query(string $sql,array $args=[]): PDOStatement { $s=db()->prepare($sql);$s->execute($args);return $s; }
function e($s): string {return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
function money($c): string {return '₱'.number_format((int)$c/100,2);}
function cents(string $s): int {if(!preg_match('/^\d{1,8}(\.\d{1,2})?$/',$s))throw new RuntimeException('Enter a valid payment amount.');return (int)round((float)$s*100);}
function totals(int $rate,int $nights,int $discount): array {global $config;$subtotal=$rate*$nights;$discount=min($discount,$subtotal);$net=$subtotal-$discount;$tax=(int)round($net*$config['tax_percent']/100);$service=(int)round($net*$config['service_percent']/100);return compact('subtotal','discount','tax','service')+['total'=>$net+$tax+$service];}
function booking(bool $lock=false): array {
 // Replace this session mapping with your reservation module's authenticated guest mapping.
 $id=$_SESSION['booking_id']??query('SELECT MAX(id) FROM bookings')->fetchColumn();
 $b=query('SELECT * FROM bookings WHERE id=?'.($lock?' FOR UPDATE':''),[$id])->fetch();
 if(!$b)throw new RuntimeException('Reservation not found.');return $b;
}
function notify(array $b,string $key,string $title,string $message): void {
 query('INSERT IGNORE INTO notifications (booking_id,event_key,title,message) VALUES (?,?,?,?)',[$b['id'],$key,$title,$message]);
 $n=query('SELECT id FROM notifications WHERE event_key=?',[$key])->fetchColumn();
 foreach(array_unique(array_merge(['in_app'],explode(',',$b['channels']))) as $ch){if(in_array($ch,['in_app','email','sms','push'],true))query('INSERT IGNORE INTO deliveries (notification_id,channel,status) VALUES (?,?,?)',[$n,$ch,$ch==='in_app'?'delivered':'queued']);}
}
function luhn(string $n): bool {$sum=0;$alt=false;for($i=strlen($n)-1;$i>=0;$i--){$d=(int)$n[$i];if($alt){$d*=2;if($d>9)$d-=9;}$sum+=$d;$alt=!$alt;}return $sum%10===0;}
function validatePayment(array $p): array {
 if(!filter_var($p['email']??'',FILTER_VALIDATE_EMAIL))throw new RuntimeException('Enter a valid email address.');
 $method=$p['method']??'card';
 if($method==='card'){
 $n=preg_replace('/[ -]/','',$p['card_number']??'');
 if(!preg_match('/^\d{13,19}$/',$n)||!luhn($n))throw new RuntimeException('Check your card number.');
 if(!preg_match('/^(0[1-9]|1[0-2])\/(\d{2})$/',$p['expiry']??'',$m)||strtotime('20'.$m[2].'-'.$m[1].'-01 +1 month')<=time())throw new RuntimeException('The card expiry date is invalid or expired.');
 if(!preg_match('/^\d{3,4}$/',$p['cvc']??'')||trim($p['country']??'')==='')throw new RuntimeException('Enter CVC and country.');
 $masked='Card •••• '.substr($n,-4);
 } else {
 if(!in_array($method,['GCash','Maya','PayPal'],true))throw new RuntimeException('Choose a supported payment method.');
 if(trim($p['account_name']??'')===''||!preg_match('/^(09\d{9}|\+639\d{9})$/',$p['mobile']??''))throw new RuntimeException('Enter the wallet account name and a valid Philippine mobile number.');
 $masked=$method.' •••• '.substr($p['mobile'],-4);
 }
 return [$method,$masked];
}
function pdf(array $lines): string {
 $content='';
 if(strpos($lines[2]??'','CANCELLED')===0)$content="q 0.92 0.88 0.84 rg BT /F1 54 Tf 0.8 0.4 -0.4 0.8 85 350 Tm (CANCELLED) Tj ET Q\n";
 $content.="0.18 0.20 0.19 rg\nBT /F1 11 Tf 50 790 Td 14 TL\n";
 foreach($lines as $line){foreach(explode("\n",wordwrap(iconv('UTF-8','ASCII//TRANSLIT',(string)$line),76,"\n",true)) as $wrapped){$wrapped=str_replace(['\\','(',')'],['\\\\','\\(','\\)'],$wrapped);$content.='('.$wrapped.") Tj T*\n";}}$content.="ET";
 $objects=['<< /Type /Catalog /Pages 2 0 R >>','<< /Type /Pages /Kids [3 0 R] /Count 1 >>','<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>','<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>','<< /Length '.strlen($content).">>\nstream\n".$content."\nendstream"];
 $out="%PDF-1.4\n";$offset=[0];foreach($objects as $i=>$o){$offset[]=strlen($out);$out.=($i+1)." 0 obj\n".$o."\nendobj\n";}$xref=strlen($out);$out.="xref\n0 6\n0000000000 65535 f \n";for($i=1;$i<=5;$i++)$out.=sprintf("%010d 00000 n \n",$offset[$i]);return $out."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";
}
foreach(['refunds','dispatcher','reminders','manage'] as $m)require_once __DIR__.'/lib/'.$m.'.php'; // additive modules 3.6-3.8
