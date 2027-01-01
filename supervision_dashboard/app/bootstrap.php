<?php
declare(strict_types=1);
require_once __DIR__.'/qc_sampling_v1470.php';
const APP_VERSION = '0.0.0.12';
const APP_TARGET_HOURS = 500;
const APP_TIMEZONE = 'Africa/Blantyre';
ini_set('display_errors','0');
ini_set('log_errors','1');
date_default_timezone_set('UTC');
if (PHP_SAPI !== 'cli') {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: DENY');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; media-src 'self'; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode','1');
        session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off'), 'httponly'=>true,'samesite'=>'Lax']);
        session_start();
    }
}
function cfg(): array {
 static $conf=null;
 if($conf===null){
  $base=dirname(__DIR__).'/private';$config=$base.'/config.php';
  if(!is_file($config))throw new RuntimeException('Not installed');
  $conf=require $config;
  if(!is_array($conf))throw new RuntimeException('Invalid private configuration');
  // Separate, protected QC credential. Existing database/API settings stay untouched.
  $secretFile=$base.'/qc_review_token.php';
  if(is_file($secretFile) && !is_link($secretFile)){
   $token=require $secretFile;
   if(is_string($token)&&preg_match('/^[a-f0-9]{96}$/D',$token))$conf['review_api_token']=$token;
  }
  // Operational override stored outside deployable source: no secrets in Git.
  $stateFile=$base.'/qc_writeback_state.php';
  if(is_file($stateFile) && !is_link($stateFile)){
   $flag=require $stateFile;
   if(is_bool($flag))$conf['qc_writeback_enabled']=$flag;
  }
 }
 return $conf;
}
/** V140: optional reconnect resets this request's PDO; never persists connection across requests. */
function db(bool $reconnect=false): PDO {
 static $pdo=null;
 if($reconnect) $pdo=null;
 if($pdo===null){
  $c=cfg();
  $pdo=new PDO('mysql:host='.$c['db_host'].';port='.((int)($c['db_port']??3306)).';dbname='.$c['db_name'].';charset=utf8mb4',
   $c['db_user'],$c['db_pass'],[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,
   ]);
 }
 return $pdo;
}

require_once __DIR__.'/main_study_scope.php';
/** V140: retry one transient connection failure for read-only GET queries only.
 * Never retry writes, POST submissions, transactions, locking SELECTs, or
 * non-connection errors. The original main-study SQL guard always runs.
 */
function sqm_v140_safe_read(string $sql, ?string $method=null): bool {
 $method=$method??(string)($_SERVER['REQUEST_METHOD']??'GET');
 return $method==='GET' && preg_match('/^\s*(?:SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i',$sql)===1
  && preg_match('/\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i',$sql)!==1;
}
function sqm_v140_transient_connection_error(Throwable $e): bool {
 if(!$e instanceof PDOException) return false;
 $state=(string)$e->getCode();
 if(preg_match('/^08[A-Z0-9]{3}$/i',$state)) return true;
 $info=$e->errorInfo??[];
 $number=(int)($info[1]??0);
 if(in_array($number,[2002,2003,2006,2013,2055,1040,1203],true)) return true;
 // PDO may provide the native MySQL error in its message rather than errorInfo.
 $message=$e->getMessage();
 return in_array((int)$state,[2002,2003,2006,2013,2055,1040,1203],true)
  || preg_match('/\[(?:2002|2003|2006|2013|2055|1040|1203)\]/',$message)===1;
}
/** MSK_V1522_SAFE_PREPARE_RECONNECT: complete, source-compatible query() replacement.
 * The SQL guard remains mandatory. Never replay a write after its execution
 * has started because its outcome may be unknown. Retry once at connection or
 * statement preparation (neither phase has executed SQL), and retry a failed
 * execution only for V140-approved read-only GET queries outside transactions.
 * No persistent PDO and no cross-request connection state are introduced.
 */
function query(string $sql,array $params=[]): PDOStatement {
 $guarded=main_study_guard_sql($sql);
 $readExecutionMayRetry=sqm_v140_safe_read($guarded);
 for($attempt=0;$attempt<2;$attempt++){
  $phase='connect';
  $connection=null;
  try {
   $connection=db();
   $phase='prepare';
   $statement=$connection->prepare($guarded);
   $phase='execute';
   $statement->execute($params);
   return $statement;
  } catch(PDOException $e) {
   if($attempt!==0 || !sqm_v140_transient_connection_error($e))throw $e;
   // On execute, POST and every write can already have modified the DB:
   // never submit them again automatically, even if MySQL disconnected.
   if($phase==='execute' && !$readExecutionMayRetry)throw $e;
   // A reconnect abandons an active transaction, even for a SELECT.
   if($connection!==null && $connection->inTransaction())throw $e;
   error_log('Masakhane V1522: retrying one transient MySQL failure before SQL execution or for safe GET read; phase='.$phase);
   try {db(true);} catch(PDOException $reconnectError) {
    if(!sqm_v140_transient_connection_error($reconnectError))throw $reconnectError;
   }
   usleep(120000);
  }
 }
 throw new RuntimeException('Database connection retry exhausted');
}

/** Check optional Hostinger cache schema without mutating any database table. */
function cache_column(string $table, string $column): bool {
 static $columns=[];
 if(!in_array($table,['recordings','review_drafts'],true))throw new InvalidArgumentException('Unsupported table');
 if(!isset($columns[$table])){
   $st=query('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table]);
   $columns[$table]=array_fill_keys($st->fetchAll(PDO::FETCH_COLUMN),true);
 }
 return isset($columns[$table][$column]);
}
function recording_cache_sql(string $column,string $alias='r'): string {
 if(!in_array($column,['qc_tier2','qc_tier3','qc_final','source_updated_at'],true))throw new InvalidArgumentException('Unsupported QC column');
 return cache_column('recordings',$column)?$alias.'.'.$column:'NULL';
}
function setting(string $name, ?string $default=null): ?string { $s=query('SELECT setting_value FROM app_settings WHERE setting_key=?',[$name])->fetchColumn(); return $s===false?$default:(string)$s; }
function set_setting(string $name,string $value): void { query('INSERT INTO app_settings(setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)',[$name,$value]); }
function h(mixed $s): string {return htmlspecialchars((string)($s??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function linkto(string $page,array $params=[]): string {return 'index.php?'.http_build_query(array_merge(['page'=>$page],$params), '', '&', PHP_QUERY_RFC3986);}
function csrf(): string {if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32)); return $_SESSION['csrf'];}
function csrf_input(): string {return '<input type="hidden" name="csrf" value="'.h(csrf()).'">';}
function check_csrf(): void {if(!isset($_POST['csrf'])||!hash_equals(csrf(),(string)$_POST['csrf'])){http_response_code(419);exit('Security check failed. Refresh and retry.');}}
function redirect(string $page,array $params=[]): never {header('Location: '.linkto($page,$params),true,303); exit;}
function viewer(): ?array {
 if(empty($_SESSION['uid'])) return null;
 static $v=null;
 if($v===null){
  $record=query('SELECT id,display_name,email,role,active,password_hash,last_login_at FROM supervisors WHERE id=?',[(int)$_SESSION['uid']])->fetch()?:null;
  $good=$record && (int)$record['active']===1 && isset($_SESSION['pwd_fp']) && hash_equals((string)$_SESSION['pwd_fp'],hash('sha256',(string)$record['password_hash']));
  if(!$good){ unset($_SESSION['uid'],$_SESSION['pwd_fp']);return null; }
  unset($record['password_hash']);$v=$record;
 }
 return $v;
}
function require_user(): array { $u=viewer();if(!$u) redirect('login');return $u; }
function require_admin(): array { $u=require_user(); if($u['role']!=='admin'){http_response_code(403);exit('Access denied.');}return $u; }
function audit(string $action,?string $type=null,?string $id=null,string $details=''): void { $u=viewer(); query('INSERT INTO audit_log(actor_id,action,subject_type,subject_id,details) VALUES (?,?,?,?,?)',[$u['id']??null,$action,$type,$id,mbcut($details,250)]); }
function mbcut(string $str,int $max): string {return function_exists('mb_substr')?mb_substr($str,0,$max):substr($str,0,$max);}
function notify(string $type,string $message): void {$_SESSION['flash'][]=[$type,$message];}
function flash_html(): string { $list=$_SESSION['flash']??[];unset($_SESSION['flash']);$out='';foreach($list as [$type,$msg])$out.='<div class="notice '.h($type).'">'.h($msg).'</div>';return $out; }
function date_ml(?string $utc, bool $withTime=true): string {if(!$utc)return '—';try{$t=new DateTimeImmutable($utc,new DateTimeZone('UTC'));return $t->setTimezone(new DateTimeZone(APP_TIMEZONE))->format($withTime?'d M Y, H:i':'d M Y');}catch(Throwable){return '—';}}
function ml_day_bounds(string $date): array {if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)||!($dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone(APP_TIMEZONE)))||$dt->format('Y-m-d')!==$date) throw new InvalidArgumentException('Invalid date'); return [$dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),$dt->modify('+1 day')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')];}
function ml_today(): string { return (new DateTimeImmutable('now',new DateTimeZone(APP_TIMEZONE)))->format('Y-m-d'); }
function msk14991_original_allowed_record(int $id,array $user): bool {
 if(msk1470_active_batch_id()>0){
  if(($user['role']??'')==='admin')return (bool)query('SELECT 1 FROM recordings WHERE id=?',[$id])->fetchColumn();
  return msk1470_can_review($user,$id);
 }
if($user['role']==='admin')return (bool)query('SELECT 1 FROM recordings WHERE id=?',[$id])->fetchColumn(); return (bool)query('SELECT 1 FROM recordings r JOIN supervisor_assignments a ON a.participant_id=r.participant_id AND a.supervisor_id=? WHERE r.id=?',[(int)$user['id'],$id])->fetchColumn();
}
function msk14991_original_scope_sql(array $u,string $alias='r'): array {
 if(msk1470_active_batch_id()>0 && ($u['role']??'')!=='admin'){
  if(!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new InvalidArgumentException('Invalid recording alias');
  return [' AND EXISTS (SELECT 1 FROM qc_sample_items_v1470 si WHERE si.batch_id='.(int)msk1470_active_batch_id().' AND si.supervisor_id=? AND si.recording_id='.$alias.'.id)',[(int)$u['id']]];
 }
return $u['role']==='admin'?['',[]]:[' AND EXISTS (SELECT 1 FROM supervisor_assignments sa WHERE sa.supervisor_id=? AND sa.participant_id='.$alias.'.participant_id)',[(int)$u['id']]];
}
function count_value(string $sql,array $p=[]): int {return (int)query($sql,$p)->fetchColumn();}
function status_label(?string $status): string {return match($status){'needs_review'=>'Needs review','pending'=>'Pending','accepted'=>'Accepted','rejected'=>'Rejected',default=>ucfirst((string)$status)};}
function duration(int|float|null $ms): string {if($ms===null)return '—';$sec=(float)$ms/1000;return number_format($sec,1).' s';}
function sync_ready(): bool {$c=cfg(); return !empty($c['api_url'])&&!empty($c['api_token']);}
function sync_timestamp(): ?string{return setting('last_successful_sync');}
function sync_fresh(): bool { $s=sync_timestamp();return $s!==null && strtotime($s)>=time()-900; }
function require_setup(): void {if(!is_file(dirname(__DIR__).'/private/config.php')){header('Location: install.php',true,302);exit;}}

// V1499.1 — complete live-derived authorization wrappers.
require_once __DIR__.'/recording_access_v14991.php';
function allowed_record(int $id,array $user): bool {
    return msk14991_can_open_record($id,$user);
}
function scope_sql(array $u,string $alias='r'): array {
    return msk14991_scope_sql($u,$alias);
}
