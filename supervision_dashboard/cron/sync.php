<?php
declare(strict_types=1);
// Hostinger cron PHP CLI only. Refuse execution from HTTP.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/integration.php';
try{$r=sync_production_compatible();echo 'OK '.gmdate('c').' stored='.$r['stored'].' imported='.$r['rows'].PHP_EOL;}
catch(Throwable $e){
 $safe=mbcut(preg_replace('~(?:Bearer\s+)?[A-Za-z0-9_-]{64,}~','[redacted]',$e->getMessage())??'Sync error',260);
 sync_failed('Production metadata sync: '.$safe);
 error_log('SpeechQuality cron sync: '.$safe);
 fwrite(STDERR,'FAIL: '.get_class($e).': '.$safe.PHP_EOL);exit(1);
}
