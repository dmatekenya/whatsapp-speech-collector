<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('Content-Type: application/json');
http_response_code(403);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||empty($_SERVER['HTTP_X_MSK_SIGNATURE'])||($_SERVER['CONTENT_LENGTH']??0)>12000000)exit;
$dir=dirname(__DIR__,4).'/.msk163';
if(!is_file($dir.'/enabled'))exit;
require_once $dir.'/engine.php';
try{
    $message=msk163Verify(file_get_contents('php://input',false,null,0,12000001),$_SERVER['HTTP_X_MSK_SIGNATURE'],file_get_contents($dir.'/verify.pem'));
}catch(Throwable $e){exit;}
define('MSK163_PUSH',true);
try{
    require_once __DIR__.'/app/bootstrap.php';
    require_once __DIR__.'/app/integration.php';
    $status=msk163Run($message);
    http_response_code($status['state']==='busy'?409:200);
    echo json_encode($status);
}catch(Throwable $e){
    http_response_code(503);
    error_log('R163 sync failed '.get_class($e).' line '.$e->getLine());
    echo '{"state":"failed"}';
}
