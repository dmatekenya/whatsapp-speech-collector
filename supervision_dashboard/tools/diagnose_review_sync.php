<?php
/** CLI only: read-only Hostinger review ledger + metadata cursor inspection. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/integration.php';
require dirname(__DIR__).'/app/reviews.php';
function report(string $label,mixed $value): void {echo $label.': '.(is_scalar($value)?(string)$value:json_encode($value,JSON_UNESCAPED_SLASHES)).PHP_EOL;}
report('VERSION',APP_VERSION);
foreach(['mbstring','curl','pdo_mysql'] as $extension)report('PHP_EXTENSION '.$extension,extension_loaded($extension)?'ENABLED':'MISSING');
foreach(['recordings'=>['qc_tier2','qc_tier3','qc_final','source_updated_at','human_operation_key'],
         'review_drafts'=>['production_state','operation_key','expected_tier3','reason_code','production_message','confirmed_at']] as $table=>$names){
 foreach($names as $column)report('COLUMN '.$table.'.'.$column,cache_column($table,$column)?'YES':'MISSING');
}
foreach(['last_successful_sync','live_last_sync_mode','tier3_cursor_after','tier3_cursor_id','tier3_sync_until','qc_final_available','live_last_verified_probe'] as $key){
 report('SETTING '.$key,setting($key,'not set'));
}
report('NORMALIZED_SYNC_WATERMARK',tier3_normalize_until(setting('tier3_sync_until'))??'(new window)');
report('RECORDING_COUNT',count_value('SELECT COUNT(*) FROM recordings'));
report('REVIEW_STATES',query('SELECT production_state,decision,COUNT(*) AS n FROM review_drafts GROUP BY production_state,decision ORDER BY production_state,decision')->fetchAll());
report('LATEST_SUBMISSIONS',query('SELECT id,recording_id,decision,production_state,created_at FROM review_drafts ORDER BY id DESC LIMIT 10')->fetchAll());
report('LATEST_SYNC_RUNS',query('SELECT id,status,description,started_at FROM sync_runs ORDER BY id DESC LIMIT 5')->fetchAll());
// Authenticated GET only. No submission is replayed or mutated.
foreach(['/v1/supervision/health','/v1/supervision/summary'] as $uri){
 try{[$raw]=production_fetch($uri);$obj=json_decode($raw,true);report('GET '.$uri,'HTTP 200 '.(is_array($obj)?'valid JSON':'unexpected JSON'));}
 catch(Throwable $err){report('GET '.$uri,get_class($err).' '.mbcut($err->getMessage(),180));}
}
report('END','Read-only diagnostic complete. No QC decision was submitted.');
