<?php
declare(strict_types=1);
/** Authorized production connector. DigitalOcean needs a separate HTTPS endpoint approved by its operator. */
function production_url(string $path): string { $c=cfg();$base=rtrim((string)($c['api_url']??''),'/');if(!preg_match('~^https://[A-Za-z0-9._:-]+(?:/[^?#]*)?$~',$base))throw new RuntimeException('Production HTTPS API is not configured');return $base.$path; }
function production_fetch(string $path,?string $range=null): array {
 if(!extension_loaded('curl'))throw new RuntimeException('PHP cURL extension is unavailable');
 $c=cfg(); if(empty($c['api_token'])||strlen($c['api_token'])<24)throw new RuntimeException('Production API credential is not configured');
 $headers=['Authorization: Bearer '.$c['api_token'],str_contains($path,'/audio/')?'Accept: audio/*':'Accept: application/json'];
 $ch=curl_init(production_url($path));
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>(int)($c['api_timeout']??25),CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_USERAGENT=>'Masakhane-Supervision/0.0.0.1',CURLOPT_MAXREDIRS=>0]);
 $body=curl_exec($ch);$error=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$mime=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);curl_close($ch);
 if($body===false)throw new RuntimeException('Production connection failed: '.$error);
 if($code!==200 && $code!==206)throw new RuntimeException('Production API responded with HTTP '.$code);
 return [$body,$code,$mime];
}
function qc_clean(string $value): string {return in_array(strtolower($value),['accepted','pending','needs_review','rejected'],true)?strtolower($value):'pending';}
/** End of a completed incremental window: replay the previous 120 seconds.
 * Recording id upserts make replay safe; a late commit can have an older updated_at.
 */
/** An empty stored pagination marker means a completed window, not an active one. */
function tier3_normalize_until(?string $raw): ?string {
 $value=trim((string)($raw??''));
 return $value===''?null:$value;
}
function tier3_overlap_cursor(string $until): string {
 return (new DateTimeImmutable($until))->modify('-120 seconds')
   ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}
/** Dunstan contract: bounded keyset sync using recordings.updated_at; no catalogue cap.
 * Checkpoint every page in the SAME MySQL transaction as its recording upserts.
 * A fixed upper watermark avoids skipping concurrent source updates.
 */
function sync_production(): array {
 if(!sync_ready())throw new RuntimeException('Production gateway not configured');
 $lock=(int)db()->query("SELECT GET_LOCK('masakhane_tier3_metadata_cursor',0)")->fetchColumn();
 if($lock!==1)throw new RuntimeException('A production synchronization is already running');
 try {
 $after=setting('tier3_cursor_after','1970-01-01T00:00:00Z');
 $afterId=(int)setting('tier3_cursor_id','0');
 $until=tier3_normalize_until(setting('tier3_sync_until'));
 $imported=0;$partial=false;$contributorsSeen=[];
 $started=gmdate('Y-m-d H:i:s');
 // Limited time per invocation; continues from stored cursor on the next cron/probe.
 for($page=0;$page<8;$page++){
  $url='/v1/supervision/changes?'.http_build_query(['after'=>$after,'after_id'=>$afterId,'limit'=>500]+($until?['until'=>$until]:[]),'','&',PHP_QUERY_RFC3986);
  [$raw]=production_fetch($url);
  if(strlen($raw)>1800000)throw new RuntimeException('Incremental page exceeds safety budget');
  $payload=json_decode($raw,true,256,JSON_THROW_ON_ERROR);
  if(!is_array($payload)||!is_array($payload['recordings']??null)||!is_array($payload['contributors']??null)||!is_array($payload['cursor']??null)||!isset($payload['until'])||!is_bool($payload['has_more']??null))throw new RuntimeException('Invalid production changes payload');
  if(count($payload['recordings'])>500||count($payload['contributors'])>500)throw new RuntimeException('Incremental page too large');
  if($until!==null && !hash_equals($until,(string)$payload['until']))throw new RuntimeException('Production synchronization watermark changed');
  $until=(string)$payload['until'];
  $cursor=(string)($payload['cursor']['after']??'');$cursorId=$payload['cursor']['after_id']??null;
  if(!preg_match('/^\d{4}-\d{2}-\d{2}T/', $cursor) || !is_int($cursorId)||$cursorId<0)throw new RuntimeException('Invalid production cursor');
  $rows=[];$seen=[];
  foreach($payload['recordings'] as $rec){
   if(!is_array($rec))throw new RuntimeException('Invalid production recording');
   $id=filter_var($rec['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$pid=(string)($rec['participant_id']??'');
   if($id===false||!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$pid)||isset($seen[$id]))throw new RuntimeException('Invalid or duplicate recording ID');$seen[$id]=true;
   $created=$rec['received_at']??null;$updated=$rec['updated_at']??null;
   try{$received=(new DateTimeImmutable((string)$created))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
       $updatedDb=(new DateTimeImmutable((string)$updated))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');}
   catch(Throwable){throw new RuntimeException('Invalid production timestamp');}
   $ms=$rec['duration_ms']??null;
   if($ms!==null&&(!is_int($ms)||$ms<0||$ms>36000000))throw new RuntimeException('Invalid recorded duration');
   $file=(string)($rec['file_status']??'unknown');
   if(!in_array($file,['stored','missing','failed','deleted','pending','unknown'],true))$file='unknown';
   $dup=$rec['duplicate_of']??null;if($dup!==null&&(!is_int($dup)||$dup<1))throw new RuntimeException('Invalid duplicate ID');
   $prompt=$rec['prompt_type']??null;
   if($prompt!==null&&(!is_string($prompt)||!preg_match('/^[a-z0-9_-]{1,48}$/D',$prompt)))throw new RuntimeException('Invalid prompt type');
   $t2=$rec['qc_tier2']??null;
   if($t2!==null&&(!is_int($t2)||$t2<1||$t2>4))throw new RuntimeException('Invalid Tier 2 score');
   $t3=$rec['qc_tier3']??null;
   if($t3!==null&&!in_array($t3,['accept','reject'],true))throw new RuntimeException('Invalid Tier 3 decision');
   $final=$rec['qc_final']??null;
   if($final!==null&&!in_array($final,['bronze','silver','gold','rejected'],true))throw new RuntimeException('Invalid final QC label');
   $human=$rec['human_decision']??null;
   if($human!==null&&!in_array($human,['accept','reject'],true))throw new RuntimeException('Invalid human-review history');
   $key=$rec['human_operation_key']??null;
   if($key!==null && (!is_string($key)||!preg_match('/^[a-f0-9-]{36}$/D',$key)))throw new RuntimeException('Invalid human review key');
   $humanAt=null;
   if($rec['human_reviewed_at']??null){try{$humanAt=(new DateTimeImmutable($rec['human_reviewed_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}catch(Throwable){throw new RuntimeException('Invalid review timestamp');}}
   $rows[]=[$id,$pid,$ms,$file,qc_clean((string)($rec['qc_status']??'')),mbcut((string)($rec['qc_reason']??''),150),$prompt,$received,!empty($rec['is_test'])?1:0,$dup,$human,$key,$humanAt,
     $t2,$t3,mbcut((string)($rec['qc_tier3_reason']??''),80),$final,mbcut((string)($rec['band_reason']??''),200),$updatedDb];
  }
  $people=[];
  foreach($payload['contributors'] as $p){
   if(!is_array($p)||!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',(string)($p['participant_id']??'')))throw new RuntimeException('Invalid contributor metadata');
   $pid=(string)$p['participant_id'];$contributorsSeen[$pid]=1;
   $people[$pid]=[$pid,mbcut((string)($p['status']??'unknown'),40),!empty($p['is_test'])?'test':'real',mbcut((string)($p['batch']??''),80)];
  }
  $pdo=db();$pdo->beginTransaction();
  try {
   $addPerson=$pdo->prepare('INSERT INTO contributors(participant_id,status,contributor_type,batch) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),contributor_type=VALUES(contributor_type),batch=VALUES(batch)');
   foreach($people as $p)$addPerson->execute($p);
   $sql='INSERT INTO recordings(id,participant_id,duration_ms,file_status,qc_status,qc_reason,prompt_type,received_at,is_test,duplicate_of,human_decision,human_operation_key,human_reviewed_at,qc_tier2,qc_tier3,qc_tier3_reason,qc_final,band_reason,source_updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE participant_id=VALUES(participant_id),duration_ms=VALUES(duration_ms),file_status=VALUES(file_status),qc_status=VALUES(qc_status),qc_reason=VALUES(qc_reason),prompt_type=VALUES(prompt_type),received_at=VALUES(received_at),is_test=VALUES(is_test),duplicate_of=VALUES(duplicate_of),human_decision=VALUES(human_decision),human_operation_key=VALUES(human_operation_key),human_reviewed_at=VALUES(human_reviewed_at),qc_tier2=VALUES(qc_tier2),qc_tier3=VALUES(qc_tier3),qc_tier3_reason=VALUES(qc_tier3_reason),qc_final=VALUES(qc_final),band_reason=VALUES(band_reason),source_updated_at=VALUES(source_updated_at),imported_at=CURRENT_TIMESTAMP';
   $upsert=$pdo->prepare($sql);
   $receipt=$pdo->prepare("UPDATE review_drafts SET production_state='confirmed',production_qc=?,confirmed_at=?,production_message='Verified by the DigitalOcean append-only audit' WHERE recording_id=? AND operation_key=? AND decision=? AND production_state IN ('pending','failed','conflict')");
   foreach($rows as $r){$upsert->execute($r);if($r[10]!==null&&$r[11]!==null)$receipt->execute([$r[10],$r[12],$r[0],$r[11],$r[10]]);}
   if($payload['has_more']){
     // Continue identical fixed snapshot window without replay until final page.
     set_setting('tier3_cursor_after',$cursor);
     set_setting('tier3_cursor_id',(string)$cursorId);
     set_setting('tier3_sync_until',$until);
   }else{
     // Updated_at is transaction-start time, not commit time. Repeat the last
     // 120 seconds on every completed sync so late commits cannot disappear
     // behind the cursor. Recording upsert by ID makes replays idempotent.
     $overlap=tier3_overlap_cursor($until);
     set_setting('tier3_cursor_after',$overlap);
     set_setting('tier3_cursor_id','0');
     set_setting('tier3_sync_until','');
   }
   set_setting('last_successful_sync',gmdate('Y-m-d H:i:s'));
   $pdo->commit();
  }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
  $imported+=count($rows);$after=$cursor;$afterId=$cursorId;
  $partial=$payload['has_more'];if(!$partial)break;
 }
 // Aggregate is calculated by DigitalOcean, not by summing sparse incremental pages.
 try {
  [$raw]=production_fetch('/v1/supervision/summary');
  if(strlen($raw)>8192)throw new RuntimeException('Quality summary too large');
  $sum=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
  foreach(['stored','total_rows','collected_ms','qc_final_available','final_counts'] as $k)if(!array_key_exists($k,$sum))throw new RuntimeException('Invalid quality summary');
  if(!is_bool($sum['qc_final_available'])||!is_int($sum['collected_ms'])||$sum['collected_ms']<0||!is_int($sum['stored'])||$sum['stored']<0)throw new RuntimeException('Invalid quality aggregates');
  $settings=['stored'=>(string)$sum['stored'],'collected_ms'=>(string)$sum['collected_ms'],
    'qc_final_available'=>$sum['qc_final_available']?'1':'0',
    'usable_ms'=>$sum['qc_final_available']?(string)$sum['usable_ms']:'unknown',
    'bronze_ms'=>$sum['qc_final_available']?(string)$sum['bronze_ms']:'unknown',
    'rejected_final_ms'=>$sum['qc_final_available']?(string)$sum['rejected_ms']:'unknown',
    'hours_verified'=>$sum['qc_final_available']?'1':'0',
    'accepted_ms'=>$sum['qc_final_available']?(string)$sum['usable_ms']:'unknown'];
  // QC grants can arrive AFTER the pilot's initial read-only sync. Once
  // final QC becomes readable, replay the catalog so older clips gain labels.
  $becameAvailable=($sum['qc_final_available'] && setting('qc_final_available','0')!=='1');
  foreach($settings as $k=>$v)set_setting($k,$v);
  if($becameAvailable){
    set_setting('tier3_cursor_after','1970-01-01T00:00:00Z');
    set_setting('tier3_cursor_id','0');
    set_setting('tier3_sync_until','');
  }
 }catch(Throwable $e){error_log('DigitalOcean quality summary unavailable: '.$e->getMessage());}
 set_setting('live_last_sync_mode','incremental');
 set_setting('live_last_verified_probe',gmdate('Y-m-d H:i:s'));
 query('INSERT INTO sync_runs(status,description,started_at) VALUES (\'ok\',?,?)',[(string)('Imported '.$imported.' changed recordings'.($partial?' (more pending)':'')),$started]);
 return ['stored'=>(int)setting('stored','0'),'rows'=>$imported,'contributors'=>count($contributorsSeen),
    'accepted_ms'=>setting('usable_ms'),'more'=>$partial];
 }finally{db()->query("SELECT RELEASE_LOCK('masakhane_tier3_metadata_cursor')");}
}
/** Temporary compatibility for the currently running read-only snapshot gateway.
 * The approved paginated /changes endpoint takes precedence once deployed.
 * The legacy snapshot endpoint has a HARD 10,000-record cap; never hide it.
 */
function sync_production_snapshot(): array {
 if(!sync_ready())throw new RuntimeException('Production connection not configured');
 $lock=(int)db()->query("SELECT GET_LOCK('masakhane_legacy_snapshot_sync',0)")->fetchColumn();
 if($lock!==1)throw new RuntimeException('Synchronization already in progress');
 try {
  [$raw]=production_fetch('/v1/supervision/snapshot');
  if(strlen($raw)>12000000)throw new RuntimeException('Snapshot exceeds maximum response size');
  $payload=json_decode($raw,true,256,JSON_THROW_ON_ERROR);
  if(!is_array($payload)||!is_array($payload['recordings']??null)||!is_array($payload['contributors']??null)||!is_array($payload['snapshot']??null))throw new RuntimeException('Invalid legacy snapshot');
  if(count($payload['recordings'])>10000)throw new RuntimeException('Legacy gateway supports at most 10000 recordings. Owner paginated gateway upgrade required');
  $snapshot=$payload['snapshot'];
  if((int)($snapshot['total_rows']??-1)!==count($payload['recordings']))throw new RuntimeException('Incomplete legacy snapshot');
  $rows=[];$persons=[];$seen=[];
  foreach($payload['recordings'] as $rec){
   $id=filter_var($rec['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$pid=(string)($rec['participant_id']??'');
   if($id===false||!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$pid)||isset($seen[$id]))throw new RuntimeException('Invalid or repeated recording ID');
   $seen[$id]=true;
   $stamp=$rec['received_at']??null;
   try{$received=(new DateTimeImmutable((string)$stamp))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}catch(Throwable){throw new RuntimeException('Invalid recording timestamp');}
   $duration=$rec['duration_ms']??null;
   if($duration!==null&&(!is_int($duration)||$duration<0||$duration>36000000))throw new RuntimeException('Invalid recording duration');
   $file=(string)($rec['file_status']??'unknown');if(!in_array($file,['stored','missing','failed','deleted','pending','unknown'],true))$file='unknown';
   $dup=$rec['duplicate_of']??null;if($dup!==null&&(!is_int($dup)||$dup<1))throw new RuntimeException('Invalid duplicate marker');
   $prompt=$rec['prompt_type']??null;if($prompt!==null&&(!is_string($prompt)||!preg_match('/^[a-z0-9_-]{1,48}$/D',$prompt)))throw new RuntimeException('Invalid prompt metadata');
   $rows[]=[$id,$pid,$duration,$file,qc_clean((string)($rec['qc_status']??'pending')),mbcut((string)($rec['qc_reason']??''),150),$prompt,$received,!empty($rec['is_test'])?1:0,$dup];
  }
  foreach($payload['contributors'] as $p){
   $pid=(string)($p['participant_id']??'');
   if(!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$pid))throw new RuntimeException('Invalid contributor ID');
   $persons[$pid]=[$pid,mbcut((string)($p['status']??'unknown'),40),!empty($p['is_test'])?'test':'real',mbcut((string)($p['batch']??''),80)];
  }
  $pdo=db();$pdo->beginTransaction();$updated=0;
  try{
   $pstmt=$pdo->prepare('INSERT INTO contributors(participant_id,status,contributor_type,batch) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),contributor_type=VALUES(contributor_type),batch=VALUES(batch)');
   foreach($persons as $p)$pstmt->execute($p);
   // Only collector Tier 1 fields are copied. Tier 2/3, final QC, audit and supervisor notes are NEVER overwritten.
   $rstmt=$pdo->prepare('INSERT INTO recordings(id,participant_id,duration_ms,file_status,qc_status,qc_reason,prompt_type,received_at,is_test,duplicate_of) VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE participant_id=VALUES(participant_id),duration_ms=VALUES(duration_ms),file_status=VALUES(file_status),qc_status=VALUES(qc_status),qc_reason=VALUES(qc_reason),prompt_type=VALUES(prompt_type),received_at=VALUES(received_at),is_test=VALUES(is_test),duplicate_of=VALUES(duplicate_of)');
   foreach($rows as $r){$rstmt->execute($r);$updated+=(int)($rstmt->rowCount()>0);}
   $last=gmdate('Y-m-d H:i:s');
   set_setting('stored',(string)(int)($snapshot['stored']??0));
   set_setting('prompt_metadata_available',!empty($snapshot['prompt_metadata_available'])?'1':'0');
   set_setting('prompt_classified',(string)(int)($snapshot['classified_recordings']??0));
   set_setting('prompt_unclassified',(string)(int)($snapshot['unclassified_recordings']??0));
   if(!cache_column('recordings','qc_final'))set_setting('qc_final_available','0');
   set_setting('last_successful_sync',$last);
   set_setting('live_last_sync_mode','snapshot');
   set_setting('live_last_verified_probe',$last);
   $pdo->commit();
  }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
  // Keep the most recent historical audit; do not insert a sync_runs row on every 5-second poll.
  return ['stored'=>(int)($snapshot['stored']??0),'rows'=>count($rows),'updated'=>$updated,'contributors'=>count($persons),'legacy'=>true];
 }finally{db()->query("SELECT RELEASE_LOCK('masakhane_legacy_snapshot_sync')");}
}

/** Use approved incremental API where available, with read-only legacy gateway fallback. */
function sync_production_compatible(): array {
 try{$result=sync_production();}
 catch(RuntimeException $e){
  if(str_contains($e->getMessage(),'HTTP 404')||str_contains($e->getMessage(),'HTTP 405'))$result=sync_production_snapshot();
  else throw $e;
 }
 // R163: retry pending links against the newest authenticated snapshot.
 if(!defined('MSK163_PUSH')){
   try{
     $engine=dirname(__DIR__,5).'/.msk163/engine.php';
     if(is_file($engine)&&is_file(dirname($engine)."/enabled")){
       require_once $engine;
       $result['cohorts']=msk163Run(null);
     }
   }catch(Throwable $error){error_log('R163 cohort refresh failed: '.get_class($error));$result['cohorts']=['state'=>'failed'];}
 }
 // Public statistics are derived from confirmed local metadata only; no remote write-back.
 require_once __DIR__.'/public_progress.php';
 publish_public_progress_safe();
 return $result;
}
function sync_failed(string $detail): void {try{query("INSERT INTO sync_runs(status,description,started_at) VALUES ('failed',?,UTC_TIMESTAMP())",[mbcut($detail,490)]);}catch(Throwable $ignored){} }
/**
 * Automatic metadata checks for authenticated, visible browser sessions.
 * A successful *check* is not the same as a *catalogue synchronization*.
 * No QC write-back is enabled or invoked in this path.
 */
function live_sync_state(array $u): array {
 [$scope,$params]=scope_sql($u);
 $unread=count_value('SELECT COUNT(*) FROM recordings r WHERE r.id > COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)'.$scope,array_merge([(int)$u['id']],$params));
 $last=sync_timestamp();
 $verified=setting('live_last_verified_probe');
 $checkLocal=null;
 if($verified){
  try{$checkLocal=(new DateTimeImmutable($verified,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(APP_TIMEZONE))->format('H:i:s');}catch(Throwable){}
 }
 return [
  'unread'=>$unread,
  'last_sync'=>$last,
  'last_sync_ml'=>$last?date_ml($last):null,
  'last_checked'=>$verified,
  'last_checked_ml'=>$checkLocal,
  'stored'=>(int)setting('stored','0'),
  'revision'=>setting('live_revision_hash',''),
  'ready'=>sync_ready(),
  'sync_mode'=>setting('live_last_sync_mode','unknown'),
 ];
}
/** Pure decision helper: always run a bounded metadata reconciliation periodically. */
function live_sync_due(?string $lastSync, ?string $previous, ?string $current, bool $hasMore, int $maximumAge): bool {
 if(!$lastSync || !strtotime($lastSync) || strtotime($lastSync)<=time()-$maximumAge)return true;
 if($hasMore)return true;
 if($current!==null && ($previous===null || !hash_equals($previous,$current)))return true;
 return false;
}
/**
 * One global database lock prevents multiple browsers downloading the snapshot.
 * Lightweight revision probes run at most once per five seconds. The working
 * legacy snapshot is fetched at most every 30 seconds; a supported revision
 * endpoint gives ~5-second detection and a 30-60-second safety reconciliation.
 */
function live_refresh(array $u): array {
 $result=live_sync_state($u)+['changed'=>false,'checked'=>false];
 if(!sync_ready()){$result['error']='Production metadata gateway is not configured';return $result;}
 $pdo=db();
 $lock=(int)$pdo->query("SELECT GET_LOCK('masakhane_live_sync_v001',0)")->fetchColumn();
 if($lock!==1){$result['busy']=true;return $result;}
 try {
  $now=gmdate('Y-m-d H:i:s');
  $lastAttempt=setting('live_last_probe');
  if($lastAttempt && (int)strtotime($lastAttempt)>time()-5){
   return live_sync_state($u)+['changed'=>false,'checked'=>false,'throttled'=>true];
  }
  // Record the attempt, but do not call it a successful check until verified.
  set_setting('live_last_probe',$now);
  $previous=setting('live_revision_hash');
  $revisionHash=null;
  $revisionError=null;
  try {
   [$raw]=production_fetch('/v1/supervision/revision');
   if(strlen($raw)>4096)throw new RuntimeException('Revision response exceeded limit');
   $revision=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
   if(!is_array($revision)||!isset($revision['recordings'],$revision['newest_id'],$revision['latest_update'],$revision['participant_digest']))throw new RuntimeException('Revision response lacked the expected fields');
   $revisionHash=hash('sha256',json_encode($revision,JSON_THROW_ON_ERROR));
  }catch(Throwable $e){
   $revisionError=$e;
   // Auth/authz errors must not be treated as a recoverable gateway version.
   if(preg_match('/HTTP (?:401|403)(?:\\b|$)/',$e->getMessage()))throw $e;
   $logAt=setting('live_revision_error_logged');
   if(!$logAt||strtotime($logAt)<time()-60){
    error_log('Production revision probe unavailable; scheduling authenticated snapshot fallback: '.get_class($e));
    set_setting('live_revision_error_logged',$now);
   }
  }
  $lastFull=sync_timestamp();
  $lastMode=setting('live_last_sync_mode','unknown');
  // Existing production gateway may support /revision but not /changes.
  // A periodic snapshot protects against missed changes or legacy limitations.
  $maxAge=($revisionHash!==null && $lastMode==='incremental')?60:30;
  $hasMore=(string)setting('tier3_sync_until','')!=='';
  $needsFull=live_sync_due($lastFull,$previous,$revisionHash,$hasMore,$maxAge);
  if($needsFull){
   try{
    $beforeCount=count_value('SELECT COUNT(*) FROM recordings');
    $beforeStored=(int)setting('stored','0');
    $info=sync_production_compatible();
    set_setting('live_last_sync_mode',!empty($info['legacy'])?'snapshot':'incremental');
    if($revisionHash!==null)set_setting('live_revision_hash',$revisionHash);
    set_setting('live_last_verified_probe',gmdate('Y-m-d H:i:s'));
    $result['changed']=($previous===null || ($revisionHash!==null && !hash_equals($previous,$revisionHash)))
      || $beforeCount!==count_value('SELECT COUNT(*) FROM recordings')
      || $beforeStored!==(int)setting('stored','0');
    $result['checked']=true;
    $result['synced']=true;
   }catch(Throwable $e){
    if(str_contains($e->getMessage(),'already in progress')){
     return live_sync_state($u)+['changed'=>false,'checked'=>false,'busy'=>true];
    }
    error_log('Supervision automatic catalog sync failed: '.get_class($e).': '.$e->getMessage());
    $result['error']='Automatic production synchronization is delayed; cached recordings remain available';
   }
  }elseif($revisionHash!==null){
   // The source confirmed that the catalog revision is unchanged.
   set_setting('live_last_verified_probe',gmdate('Y-m-d H:i:s'));
   $result['checked']=true;
  }else{
   // No revision check was possible; the last successful snapshot remains
   // the only verified source state. Retry its reconciliation when due.
   $result['fallback_pending']=true;
  }
  $result=array_merge($result,live_sync_state($u));
 }catch(Throwable $e){
  error_log('Supervision automatic update check failed: '.get_class($e).': '.$e->getMessage());
  $result=array_merge($result,live_sync_state($u));
  $result['error']='Secure production update check failed; last synchronized data is retained';
 }finally{
  $pdo->query("SELECT RELEASE_LOCK('masakhane_live_sync_v001')");
 }
 return $result;
}
function audio_status_response(int $id,array $user): never {
 header('Content-Type: application/json; charset=utf-8');header('Cache-Control: private, no-store');
 if(!allowed_record($id,$user)){http_response_code(404);echo json_encode(['available'=>false,'message'=>'Recording is outside your assigned review access. Open the review queue to choose an assigned clip.']);exit;}
 if(!sync_ready()){http_response_code(503);echo json_encode(['available'=>false,'message'=>'Secure production gateway unavailable']);exit;}
 try{
   [$body]=production_fetch('/v1/supervision/audio/'.$id.'/status');
   $obj=json_decode($body,true,16,JSON_THROW_ON_ERROR);
   if(empty($obj['available'])||!in_array($obj['mime']??'', ['audio/mpeg','audio/ogg','audio/wav','audio/webm','audio/mp4','audio/aac','audio/amr'],true))throw new RuntimeException('Audio status invalid');
   echo json_encode(['available'=>true,'mime'=>$obj['mime'],'bytes'=>(int)($obj['bytes']??0)]);exit;
 }catch(Throwable $e){
   error_log('Supervision playback preflight recording #'.$id.': '.$e->getMessage());
   http_response_code(503);echo json_encode(['available'=>false,'message'=>'Audio is not available from production. The server administrator should check the audio gateway diagnostics.']);exit;
 }
}
/** MSK1502: validate a single byte range before passing it to the private API.
 * Limit open-ended browser ranges to 512 KiB, preserving HTTP 206 streaming.
 * No tokens or URLs appear in responses to the browser.
 */
function msk1502_range_header(string $raw): ?array {
 if($raw==='' ) return null;
 if(strlen($raw)>75 || !preg_match('/^bytes=(\\d*)-(\\d*)$/D',$raw,$m)
    || ($m[1]===''&&$m[2]===''))throw new InvalidArgumentException('Unsupported audio range');
 foreach([$m[1],$m[2]] as $n){
  if($n!=='' && strlen($n)>12)throw new InvalidArgumentException('Audio range too large');
 }
 $max=524288;
 if($m[1]===''){
  $length=(int)$m[2];
  if($length<1)throw new InvalidArgumentException('Invalid audio suffix');
  return ['upstream'=>'-'.min($length,$max),'start'=>null,'end'=>null];
 }
 $start=(int)$m[1];$end=$m[2]!==''?(int)$m[2]:($start+$max-1);
 if($start<0||$start>25000000||$end<$start)throw new InvalidArgumentException('Audio range invalid');
 $end=min($end,$start+$max-1);
 return ['upstream'=>$start.'-'.$end,'start'=>$start,'end'=>$end];
}

/** Check RFC-compliant upstream Content-Range before a 206 response. */
function msk1502_content_range(string $value,int $bytes): ?array {
 if(!preg_match('~^bytes\\s+(\\d+)-(\\d+)/(\\d+)$~iD',trim($value),$m))return null;
 $start=(int)$m[1];$end=(int)$m[2];$total=(int)$m[3];
 if($start<0||$end<$start||$total<1||$end>=$total||$bytes!==$end-$start+1)return null;
 return [$start,$end,$total];
}

/** Read an authenticated upstream media response into an ephemeral bounded
 * temporary file. Browser Range is forwarded to DigitalOcean, not ignored.
 */
function msk1502_fetch_media(int $id,?array $range): array {
 if(!extension_loaded('curl'))throw new RuntimeException('PHP cURL unavailable');
 $c=cfg();$token=(string)($c['api_token']??'');
 if(strlen($token)<24)throw new RuntimeException('Production API credential unavailable');
 $url=production_url('/v1/supervision/audio/'.$id);
 $temp=tmpfile();if($temp===false)throw new RuntimeException('Temporary audio buffer unavailable');
 $headers=['Authorization: Bearer '.$token,'Accept: audio/*','Accept-Encoding: identity'];
 $responseHeaders=[];$bytes=0;$overflow=false;
 $ch=curl_init($url);
 if($ch===false){fclose($temp);throw new RuntimeException('Unable to initialize audio gateway');}
 $settings=[
  CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,
  CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
  CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>max(30,min(75,(int)($c['api_timeout']??45))),
  CURLOPT_USERAGENT=>'Masakhane-Supervision/0.0.0.1',
  CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$responseHeaders):int{
   if(preg_match('~^HTTP/\\S+\\s+\\d+~i',$line))$responseHeaders=[];
   elseif(str_contains($line,':')){
    [$key,$value]=explode(':',$line,2);
    $key=strtolower(trim($key));
    if(in_array($key,['content-range','content-type','content-length'],true))
     $responseHeaders[$key]=trim($value);
   }
   return strlen($line);
  },
  CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use($temp,&$bytes,&$overflow):int{
   $n=strlen($chunk);$bytes+=$n;
   if($bytes>25000000){$overflow=true;return 0;}
   $written=fwrite($temp,$chunk);
   return $written===false?0:$written;
  },
 ];
 if($range!==null)$settings[CURLOPT_RANGE]=$range['upstream'];
 curl_setopt_array($ch,$settings);
 $ok=curl_exec($ch);
 $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 $mime=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
 $curlError=curl_errno($ch);
 curl_close($ch);
 if($ok!==true || $curlError!==0 || $overflow || $bytes<1 || !in_array($status,[200,206],true)){
  fclose($temp);
  throw new RuntimeException('Upstream audio delivery failed: HTTP '.$status.($overflow?' (size limit)':''));
 }
 $type=strtolower(trim(explode(';',$mime)[0]));
 if(!in_array($type,['audio/mpeg','audio/ogg','audio/wav','audio/webm','audio/mp4','audio/aac','audio/amr'],true)){
  fclose($temp);throw new RuntimeException('Unexpected upstream audio content type');
 }
 rewind($temp);
 return [$temp,$status,$type,$responseHeaders,$bytes];
}

/** Proxy private audio without changing existing authorization or QC storage. */
function audio_response(int $id,array $user): never {
 header('Cache-Control: private, no-store, max-age=0');
 if(!allowed_record($id,$user)){http_response_code(404);header('Content-Type: text/plain');exit('Recording is outside your assigned review access.');}
 if(!sync_ready()){http_response_code(503);header('Content-Type: text/plain');exit('Production audio service not configured');}
 try {$range=msk1502_range_header((string)($_SERVER['HTTP_RANGE']??''));}
 catch(InvalidArgumentException){http_response_code(416);header('Content-Type: text/plain');exit('Invalid audio range');}
 $temp=null;
 try {
  // Release the session lock after authorization, not before it.
  if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
  [$temp,$status,$type,$upHeaders,$bytes]=msk1502_fetch_media($id,$range);
  $from=0;$end=$bytes-1;$total=$bytes;$partial=($status===206);
  if($status===206){
   $bounds=msk1502_content_range((string)($upHeaders['content-range']??''),$bytes);
   if($bounds===null)throw new RuntimeException('Invalid upstream Content-Range');
   [$from,$end,$total]=$bounds;
   if($total>25000000)throw new RuntimeException('Upstream audio length exceeds existing safety limit');
   if($range!==null && $range['start']!==null
      && ($from!==$range['start']||$end>$range['end']))
    throw new RuntimeException('Upstream returned a different audio range');
  }elseif($range!==null){
   // Fallback for gateways ignoring Range: slice the validated full audio locally.
   $total=$bytes;
   if($range['start']===null){
    $wanted=(int)substr($range['upstream'],1);
    $from=max(0,$total-$wanted);$end=$total-1;
   }else{
    $from=$range['start'];$end=min($range['end'],$total-1);
   }
   if($from>$end||$from>=$total){
    fclose($temp);$temp=null;
    http_response_code(416);header('Content-Range: bytes */'.$total);
    exit;
   }
   $partial=true;
   fseek($temp,$from);
  }
  $toSend=$end-$from+1;
  if($toSend<1||$toSend>25000000)throw new RuntimeException('Invalid outgoing audio length');
  // Original audit remains mandatory, after verifying successful media delivery.
  audit('audio_play','recording',(string)$id,'Authorized HTTPS playback');
  http_response_code($partial?206:200);
  header('Content-Type: '.$type);
  header('X-Content-Type-Options: nosniff');
  header('Accept-Ranges: bytes');
  if($partial)header('Content-Range: bytes '.$from.'-'.$end.'/'.$total);
  header('Content-Length: '.$toSend);
  // No JSON, HTML, redirects, proxy URL or credentials are returned to clients.
  $remaining=$toSend;
  while($remaining>0){
   $chunk=fread($temp,min(65536,$remaining));
   if($chunk===false||$chunk==='')break;
   echo $chunk;$remaining-=strlen($chunk);
  }
  fclose($temp);
  exit;
 }catch(Throwable $e){
  if(is_resource($temp))fclose($temp);
  error_log('Masakhane V1502 audio #'.$id.': '.$e->getMessage());
  http_response_code(503);header('Content-Type: text/plain');
  exit('Audio unavailable. Contact the administrator to check the secure audio gateway.');
 }
}
