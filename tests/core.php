<?php
require dirname(__DIR__).'/app.php';
$count=0;
function check(bool $ok,string $name): void {global $count;if(!$ok)throw new RuntimeException('FAILED: '.$name);$count++;echo "PASS $name\n";}
function rejects(callable $fn,string $name): void {try{$fn();}catch(RuntimeException $e){check(true,$name);return;}check(false,$name);}
$t=totals(320000,3,0);check($t['total']===1123200,'tax and service charge total');
$t=totals(320000,3,96000);check($t['total']===1010880,'discount before tax and service');
check(totals(10000,1,99999)['total']===0,'discount cannot exceed room subtotal');
check(cents('100.01')===10001,'decimal payment conversion');
rejects(fn()=>cents('-10'),'negative payment rejected');rejects(fn()=>cents('10.001'),'three decimal places rejected');
check(luhn('4242424242424242'),'valid test card');check(!luhn('4242424242424241'),'invalid card checksum');
$p=['email'=>'a@example.com','method'=>'card','card_number'=>'4242 4242 4242 4242','expiry'=>'12/35','cvc'=>'123','country'=>'Philippines'];
check(validatePayment($p)[1]==='Card •••• 4242','masked card output');
rejects(fn()=>validatePayment(array_replace($p,['expiry'=>'01/20'])),'expired card rejected');
rejects(fn()=>validatePayment(array_replace($p,['cvc'=>'ab'])),'invalid CVC rejected');
rejects(fn()=>validatePayment(array_replace($p,['email'=>'bad'])),'invalid email rejected');
$w=['email'=>'a@example.com','method'=>'GCash','account_name'=>'Alex','mobile'=>'09171234567'];
check(validatePayment($w)[1]==='GCash •••• 4567','masked wallet output');
rejects(fn()=>validatePayment(array_replace($w,['mobile'=>'123'])),'invalid wallet mobile rejected');
rejects(fn()=>validatePayment(array_replace($w,['method'=>'unknown'])),'unknown wallet rejected');
$bytes=pdf(['HAVENRESERVE','PAYMENT RECEIPT','CANCELLED','Guest: Test (special) \\ value','Payment: PHP 3,032.64']);
check(strpos($bytes,'%PDF-1.4')===0&&strpos($bytes,'%%EOF')!==false,'valid PDF envelope');
if(isset($argv[1]))file_put_contents($argv[1],$bytes);
echo "$count core checks passed. Database and browser checks require a reachable MySQL service.\n";
