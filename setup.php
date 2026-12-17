<?php
if(PHP_SAPI!=='cli'){http_response_code(403);exit('Run setup from the command line.');}
$c=require __DIR__.'/config.php';
$pdo=new PDO("mysql:host={$c['db_host']};port={$c['db_port']};charset=utf8mb4",$c['db_user'],$c['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec(file_get_contents(__DIR__.'/schema.sql'));echo "Database installed. Open index.php.\n";
