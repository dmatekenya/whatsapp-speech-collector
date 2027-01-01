<?php
/** Read-only Hostinger automatic synchronization diagnostic (CLI only). */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/integration.php';
function show(string $label, callable $get): void {
 try{$value=$get();echo $label.': '.(is_scalar($value)?$value:'unknown').PHP_EOL;}
 catch(Throwable $e){echo $label.': unavailable ('.get_class($e).')'.PHP_EOL;}
}
function age(?string $date): string {
 if(!$date)return 'never';$t=strtotime($date);return $t===false?'invalid':max(0,time()-$t).' seconds ago';
}
echo "===== MASAKHANE LIVE SYNC STATUS (READ ONLY) =====".PHP_EOL;
show('Configured gateway',fn()=>sync_ready()?'yes':'no');
show('Browser check attempt',fn()=>age(setting('live_last_probe')));
show('Last verified gateway check',fn()=>age(setting('live_last_verified_probe')));
show('Last completed metadata sync',fn()=>age(sync_timestamp()));
show('Last sync mode',fn()=>setting('live_last_sync_mode','not recorded'));
show('Cached recordings',fn()=>count_value('SELECT COUNT(*) FROM recordings'));
show('Source reported stored',fn()=>setting('stored','not recorded'));
show('Most recent sync run',function(){
 $row=query('SELECT status,started_at FROM sync_runs ORDER BY id DESC LIMIT 1')->fetch();
 return $row?$row['status'].' at '.$row['started_at']:'no sync run rows';
});
echo 'Note: this diagnostic does not contact the gateway or modify any database records.'.PHP_EOL;
echo 'Live checks require a visible authenticated browser tab. Background sync requires Hostinger cron.'.PHP_EOL;
