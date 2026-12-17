<?php
require __DIR__.'/app.php';
try{
 $b=booking();$p=query("SELECT * FROM payments WHERE id=? AND booking_id=? AND status='completed'",[(int)($_GET['id']??0),$b['id']])->fetch();
 if(!$p){http_response_code(404);exit('Receipt not found.');}
 $s=json_decode($p['snapshot'],true,512,JSON_THROW_ON_ERROR);$t=$s['items'];
 $lines=['HAVENRESERVE','PAYMENT RECEIPT',$b['status']==='cancelled'?'CANCELLED':'CONFIRMED','', 'Receipt: '.$p['reference'],'Booking: '.$s['reference'],'Guest: '.$s['guest_name'],'Email: '.$s['email'],'Mobile: '.$s['mobile'],'Room: '.$s['room'],'Stay: '.$s['check_in'].' to '.$s['check_out'],'Issued: '.$p['created_at'],'','Room rate: PHP '.number_format($s['rate']/100,2).' x '.$s['nights'].' nights','Room subtotal: PHP '.number_format($t['subtotal']/100,2),'Discount '.($s['promo']??'None').': PHP '.number_format($t['discount']/100,2),'Tax: PHP '.number_format($t['tax']/100,2),'Service charge: PHP '.number_format($t['service']/100,2),'Booking total: PHP '.number_format($s['total']/100,2),'','This payment: PHP '.number_format($p['amount']/100,2),'Total paid at issue: PHP '.number_format($s['paid_after']/100,2),'Balance at issue: PHP '.number_format($s['balance_after']/100,2),'Method: '.$p['masked'],'','DEMO TRANSACTION - no actual funds transferred.','Thank you for choosing HavenReserve.'];
 if($b['status']==='cancelled'&&($rf=refund_for((int)$b['id'])))array_splice($lines,3,0,['Refund '.$rf['reference'].': '.$rf['status'].' - PHP '.number_format($rf['amount']/100,2)]); // 3.6.2
 $bytes=pdf($lines);header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="'.$p['reference'].'.pdf"');header('Content-Length: '.strlen($bytes));echo $bytes;
}catch(Throwable $ex){http_response_code(503);echo 'Receipt unavailable. Check database configuration.';}
