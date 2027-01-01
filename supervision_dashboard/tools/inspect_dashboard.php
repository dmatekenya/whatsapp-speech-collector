<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/integration.php';
require dirname(__DIR__).'/app/reviews.php';
function report(string $name, callable $run): void {
 try { $value=$run(); echo $name.': '.(is_scalar($value)?$value:json_encode($value)).PHP_EOL; }
 catch(Throwable $e){echo $name.': ERROR ('.get_class($e).') '.preg_replace('/[\r\n]/',' ',$e->getMessage()).PHP_EOL;}
}
report('Database', fn()=> (string)db()->query('SELECT DATABASE()')->fetchColumn());
foreach(['prompt_type','qc_tier2','qc_tier3','qc_final','source_updated_at'] as $c){report('recordings.'.$c,fn()=>cache_column('recordings',$c)?'present':'missing');}
report('Last successful sync',fn()=>sync_timestamp()??'none');
report('Cached recordings',fn()=>count_value('SELECT COUNT(*) FROM recordings'));
report('Cached contributors',fn()=>count_value('SELECT COUNT(*) FROM contributors'));
report('Gateway configured',fn()=>sync_ready()?'yes':'no');
report('CLI PHP version',fn()=>PHP_VERSION);
// Never output secrets, API tokens, or personal contributor details.

echo "=== Pilot review read-only checks ===".PHP_EOL;
foreach(['review_drafts'=>['id','recording_id','reviewer_id','decision','created_at','reason_code','production_state'],
           'audit_log'=>['id','actor_id','action','subject_type','subject_id','created_at'],
           'sync_runs'=>['id','status','started_at']] as $table=>$columns){
 try {
  $st=query('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table]);
  $present=array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN),true);
  echo $table.': '.($present?'present':'absent').PHP_EOL;
  foreach($columns as $column)echo '  '.$column.': '.(isset($present[$column])?'present':'absent').PHP_EOL;
  if($present)report($table.' rows',fn()=>count_value('SELECT COUNT(*) FROM `'.$table.'`'));
 }catch(Throwable $e){echo $table.': inaccessible ('.get_class($e).')'.PHP_EOL;}
}
report('Hostinger Tier 3 submission switch',fn()=>production_write_configured()?'enabled in private config (gateway status still required)':'disabled by default');
