<?php
declare(strict_types=1);
/** Masakhane V66: six-digit password recovery. Only active registered accounts are eligible.
 * Requires private/password_reset_v66_secret.php, private/password_reset_v66_mail.php,
 * and two MySQL tables installed by tools/install_database_v66.php.
 */
const SQM_RESET_TTL = 600;
const SQM_RESET_MAX_TRIES = 5;

function sqmResetSecret(): string {
    $f=dirname(__DIR__).'/private/password_reset_v66_secret.php';
    if (!is_file($f) || is_link($f)) throw new RuntimeException('Reset secret unavailable');
    $s=require $f;
    if (!is_string($s) || !preg_match('/^[a-f0-9]{64}$/D',$s)) throw new RuntimeException('Invalid reset secret');
    return hex2bin($s);
}
function sqmResetMailConfig(): ?array {
    $f=dirname(__DIR__).'/private/password_reset_v66_mail.php';
    if (!is_file($f) || is_link($f)) return null;
    $v=require $f;
    if (!is_array($v)) return null;
    if (!in_array(($v['security']??''),['starttls','tls'],true)) return null;
    if (!filter_var($v['from']??'',FILTER_VALIDATE_EMAIL) || !filter_var($v['username']??'',FILTER_VALIDATE_EMAIL)) return null;
    if (empty($v['host']) || empty($v['password'])) return null;
    if (!in_array((int)($v['port']??0),[465,587],true)) return null;
    return $v;
}
function sqmResetKey(string $kind,string $value): string {
    return hash_hmac('sha256',$kind.'|'.$value,sqmResetSecret());
}
function sqmResetDigest(int $userId,string $code): string {return sqmResetKey('code', $userId.'|'.$code);}
function sqmResetRate(string $kind,string $identity,int $limit,int $seconds): bool {
    $key=sqmResetKey('throttle-'.$kind,$identity);
    $pdo=db();
    $pdo->beginTransaction();
    try {
        $st=$pdo->prepare('SELECT hits,window_start FROM password_reset_v66_rate WHERE rate_key=? FOR UPDATE');
        $st->execute([$key]);$row=$st->fetch();$now=time();
        if (!$row) {
            $pdo->prepare('INSERT INTO password_reset_v66_rate(rate_key,hits,window_start) VALUES (?,1,?)')->execute([$key,$now]);
            $allow=true;
        } elseif ($now-(int)$row['window_start'] >= $seconds) {
            $pdo->prepare('UPDATE password_reset_v66_rate SET hits=1,window_start=? WHERE rate_key=?')->execute([$now,$key]);
            $allow=true;
        } elseif ((int)$row['hits'] < $limit) {
            $pdo->prepare('UPDATE password_reset_v66_rate SET hits=hits+1 WHERE rate_key=?')->execute([$key]);
            $allow=true;
        } else $allow=false;
        $pdo->commit();return $allow;
    } catch(Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function sqmResetSMTPRead($stream,int $expected): void {
    $line='';$code=0;
    do {
        $line=fgets($stream,1024);
        if ($line===false) throw new RuntimeException('SMTP connection closed');
        if (!preg_match('/^(\d{3})([ -])/',$line,$m)) throw new RuntimeException('SMTP response invalid');
        $code=(int)$m[1];
    } while($m[2]==='-');
    if($code!==$expected) throw new RuntimeException('SMTP returned '.(string)$code);
}
function sqmResetSMTPWriteAll($stream,string $data): void {
    $length=strlen($data);$offset=0;
    while($offset<$length){
        $written=fwrite($stream,substr($data,$offset));
        if($written===false || $written===0)throw new RuntimeException('SMTP write failed');
        $offset+=$written;
    }
}
function sqmResetSMTPWrite($stream,string $command,int $expected): void {
    sqmResetSMTPWriteAll($stream,$command."\r\n");
    sqmResetSMTPRead($stream,$expected);
}
function sqmResetSendEmail(string $to,string $code): void {
    $cfg=sqmResetMailConfig();if($cfg===null) throw new RuntimeException('Reset SMTP not configured');
    $host=(string)$cfg['host'];$port=(int)$cfg['port'];
    if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,252}$/iD',$host)) throw new RuntimeException('Invalid SMTP host');
    $context=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host,'allow_self_signed'=>false]]);
    $scheme=$cfg['security']==='tls'?'tls':'tcp';
    $stream=@stream_socket_client($scheme.'://'.$host.':'.$port,$err,$msg,12,STREAM_CLIENT_CONNECT,$context);
    if (!$stream) throw new RuntimeException('SMTP connection unavailable');
    stream_set_timeout($stream,12);
    try {
        sqmResetSMTPRead($stream,220);
        sqmResetSMTPWrite($stream,'EHLO masakhane.zazoai.com',250);
        if ($cfg['security']==='starttls') {
            sqmResetSMTPWrite($stream,'STARTTLS',220);
            if (!stream_socket_enable_crypto($stream,true,STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT|STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('SMTP TLS negotiation failed');
            sqmResetSMTPWrite($stream,'EHLO masakhane.zazoai.com',250);
        }
        sqmResetSMTPWrite($stream,'AUTH LOGIN',334);
        sqmResetSMTPWrite($stream,base64_encode((string)$cfg['username']),334);
        sqmResetSMTPWrite($stream,base64_encode((string)$cfg['password']),235);
        sqmResetSMTPWrite($stream,'MAIL FROM:<'.$cfg['from'].'>',250);
        sqmResetSMTPWrite($stream,'RCPT TO:<'.$to.'>',250);
        sqmResetSMTPWrite($stream,'DATA',354);
        $subject='Speech Quality Check - password reset code';
        $body="Your Speech Quality Check password reset code is: $code\n\nThis code expires in 10 minutes and can only be used once.\n\nIf you did not request it, you can ignore this email. Never share the code with anyone.";
        $data='From: Speech Quality Check <'.$cfg['from'].">\r\n".'To: <'.$to.">\r\n".'Subject: '.$subject."\r\n".'Date: '.gmdate('D, d M Y H:i:s +0000')."\r\n"."MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n".str_replace("\n","\r\n",str_replace(["\r\n","\r"],"\n",$body));
        $data=str_replace("\r\n.","\r\n..",$data);
        sqmResetSMTPWriteAll($stream,$data."\r\n.\r\n");
        sqmResetSMTPRead($stream,250);
        @fwrite($stream,"QUIT\r\n");
    } finally {fclose($stream);}
}
function sqmResetRequest(string $email): void {
    // Uniform user-facing result; no account existence disclosure.
    $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
    if(!sqmResetRate('request-ip',$ip,20,3600))return;
    if(!sqmResetRate('request-account',$email,3,3600))return;
    $rows=query('SELECT id,email FROM supervisors WHERE LOWER(email)=? AND active=1 LIMIT 2',[$email])->fetchAll();
    if(count($rows)!==1 || sqmResetMailConfig()===null) return;
    $row=$rows[0];$id=(int)$row['id'];
    $prior=query('SELECT created_at FROM password_reset_v66_codes WHERE supervisor_id=?',[$id])->fetch();
    if($prior && time()-strtotime((string)$prior['created_at'].' UTC') < 60) return;
    $code=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
    $digest=sqmResetDigest($id,$code);
    // Persist first, then send. On mail error the unused challenge is cleared.
    query('INSERT INTO password_reset_v66_codes(supervisor_id,code_digest,expires_at,attempts,verified_digest,verified_at,created_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE),0,NULL,NULL,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE code_digest=VALUES(code_digest),expires_at=VALUES(expires_at),attempts=0,verified_digest=NULL,verified_at=NULL,created_at=UTC_TIMESTAMP()',[$id,$digest]);
    try {sqmResetSendEmail((string)$row['email'],$code);}
    catch(Throwable $e){
        query('DELETE FROM password_reset_v66_codes WHERE supervisor_id=? AND code_digest=?',[$id,$digest]);
        error_log('Masakhane reset email delivery failed (no credentials or code logged): '.get_class($e));
    }
}
function sqmResetVerify(string $email,string $code): bool {
    $ip=(string)($_SERVER['REMOTE_ADDR']??'unknown');
    if(!sqmResetRate('verify-ip',$ip,50,900))return false;
    $rows=query('SELECT id FROM supervisors WHERE LOWER(email)=? AND active=1 LIMIT 2',[$email])->fetchAll();
    if(count($rows)!==1)return false;
    $id=(int)$rows[0]['id'];$pdo=db();$pdo->beginTransaction();
    try {
        $st=$pdo->prepare('SELECT code_digest,expires_at,attempts FROM password_reset_v66_codes WHERE supervisor_id=? FOR UPDATE');$st->execute([$id]);$row=$st->fetch();
        if(!$row || strtotime($row['expires_at'].' UTC')<=time() || (int)$row['attempts']>=SQM_RESET_MAX_TRIES){$pdo->commit();return false;}
        $match=hash_equals($row['code_digest'],sqmResetDigest($id,$code));
        if(!$match){$pdo->prepare('UPDATE password_reset_v66_codes SET attempts=attempts+1 WHERE supervisor_id=?')->execute([$id]);$pdo->commit();return false;}
        $nonce=bin2hex(random_bytes(32));$digest=sqmResetKey('verified',$id.'|'.$nonce);
        $pdo->prepare('UPDATE password_reset_v66_codes SET verified_digest=?,verified_at=UTC_TIMESTAMP(),code_digest=REPEAT(\'0\',64),attempts=? WHERE supervisor_id=?')->execute([$digest,SQM_RESET_MAX_TRIES,$id]);
        $pdo->commit();$_SESSION['reset_verified_id']=$id;$_SESSION['reset_verified_nonce']=$nonce;return true;
    } catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
/** Count Unicode characters for the 8–128 character reset policy. */
function sqmResetPasswordCharacterCount(string $password): int {
    if (!preg_match('//u', $password)) return -1;
    if (function_exists('mb_strlen')) return mb_strlen($password, 'UTF-8');
    return preg_match_all('/./us', $password);
}
function sqmResetFinish(string $pass): bool {
    $id=(int)($_SESSION['reset_verified_id']??0);$nonce=(string)($_SESSION['reset_verified_nonce']??'');
    if(!$id||!preg_match('/^[a-f0-9]{64}$/D',$nonce)) return false;
    $pdo=db();$pdo->beginTransaction();
    try {
        $st=$pdo->prepare('SELECT c.verified_digest,c.verified_at,c.expires_at,s.password_hash FROM password_reset_v66_codes c JOIN supervisors s ON s.id=c.supervisor_id AND s.active=1 WHERE c.supervisor_id=? FOR UPDATE');
        $st->execute([$id]);$row=$st->fetch();
        if(!$row || !$row['verified_at'] || strtotime($row['expires_at'].' UTC')<=time() || strtotime($row['verified_at'].' UTC') < time()-600 || !hash_equals((string)$row['verified_digest'],sqmResetKey('verified',$id.'|'.$nonce))){$pdo->commit();return false;}
        if(password_verify($pass,(string)$row['password_hash'])){$pdo->commit();notify('error','Choose a password you have not used before.');return false;}
        $newHash=password_hash($pass,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
        $up=$pdo->prepare('UPDATE supervisors SET password_hash=? WHERE id=? AND password_hash=? AND active=1');$up->execute([$newHash,$id,$row['password_hash']]);
        if($up->rowCount()!==1){$pdo->rollBack();return false;}
        $pdo->prepare('DELETE FROM password_reset_v66_codes WHERE supervisor_id=?')->execute([$id]);
        $pdo->commit();
        unset($_SESSION['reset_verified_id'],$_SESSION['reset_verified_nonce'],$_SESSION['reset_email'],$_SESSION['uid'],$_SESSION['pwd_fp']);
        session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(32));
        return true;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function sqmAuthPageV66(string $title,string $content): void {
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><meta name="robots" content="noindex,nofollow"><title><?=h($title)?> · </title><link rel="stylesheet" href="assets/app.css?v=dark-v24-20261120"><link rel="stylesheet" href="assets/masakhane-dark-v24.css?v=dark-v24-20261120"><link rel="stylesheet" href="assets/password-recovery-v66.css?v=66"><link rel="stylesheet" href="assets/password-reset-v68.css?v=68.0.0.1"></head><body class="auth-page"><div class="auth-card sqm-recovery-card"><h1><?=h($title)?></h1><p>Secure supervision portal</p><?=flash_html()?><?=$content?><div class="tiny">Masakhane · Ver. <?=h(APP_VERSION)?></div></div></body></html><?php
}
function sqmPasswordRecoveryPage(string $page): never {
    if(viewer())redirect('overview');
    header('Cache-Control: no-store, private');
    $method=(string)($_SERVER['REQUEST_METHOD']??'GET');
    if($method==='POST'){
        check_csrf();
        if($page==='forgot_password'){
            $email=strtolower(trim((string)($_POST['email']??'')));
            if(!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190){notify('error','Enter a valid email address.');redirect('forgot_password');}
            $_SESSION['reset_email']=$email;
            sqmResetRequest($email);
            notify('success','If an active account uses this email and email recovery is configured, a six-digit code will be sent. Check your inbox or spam folder.');
            redirect('verify_reset_code');
        }
        if($page==='verify_reset_code'){
            $email=(string)($_SESSION['reset_email']??'');$code=(string)($_POST['code']??'');
            if($email==='' || !preg_match('/^\d{6}$/D',$code) || !sqmResetVerify($email,$code)){
                notify('error','Invalid or expired code. Check the six digits or request a new code.');redirect('verify_reset_code');
            }
            notify('success','Code verified. Choose a new password.');redirect('reset_password');
        }
        if($page==='reset_password'){
            $p=(string)($_POST['password']??'');$confirm=(string)($_POST['confirm']??'');
            if(($length=sqmResetPasswordCharacterCount($p))<8 || $length>128 || !hash_equals($p,$confirm)){
                notify('error','Enter matching passwords of 8–128 characters.');redirect('reset_password');
            }
            if(!sqmResetFinish($p)){notify('error','Recovery expired or invalid. Request a new code if needed.');redirect('reset_password');}
            notify('success','Password updated. Sign in with your new password.');redirect('login');
        }
    }
    if($page==='forgot_password'){
        $notice=sqmResetMailConfig()===null?'<p class="sqm-mail-unavailable">Email recovery has not yet been configured by the administrator.</p>':'';
        $body=$notice.'<form method="post" class="stack" action="'.h(linkto('forgot_password')).'">'.csrf_input().'<label>Email address<input name="email" type="email" autocomplete="email" maxlength="190" required placeholder="Your registered email address"></label><button type="submit" class="btn primary">Send six-digit code</button></form><p class="sqm-auth-link"><a href="'.h(linkto('login')).'">Back to sign in</a></p>';
        sqmAuthPageV66('Forgot password?',$body);exit;
    }
    if($page==='verify_reset_code'){
        if(empty($_SESSION['reset_email']))redirect('forgot_password');
        $body='<p>Enter the six-digit code sent to your registered email. It expires after 10 minutes.</p><form method="post" class="stack" action="'.h(linkto('verify_reset_code')).'">'.csrf_input().'<label>Verification code<input name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" minlength="6" pattern="[0-9]{6}" required placeholder="000000" class="sqm-reset-code"></label><button type="submit" class="btn primary">Verify code</button></form><p class="sqm-auth-link"><a href="'.h(linkto('forgot_password')).'">Request another code</a> · <a href="'.h(linkto('login')).'">Back to sign in</a></p>';
        sqmAuthPageV66('Verify email code',$body);exit;
    }
    if($page==='reset_password'){
        if(empty($_SESSION['reset_verified_nonce']))redirect('forgot_password');
        $eyeOpen='<svg data-sqm-eye="show" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
        $eyeClosed='<svg data-sqm-eye="hide" hidden xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 3 18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.5 0 10 7 10 7a13.4 13.4 0 0 1-3.2 4.2"/><path d="M6.6 6.6C3.6 8.5 2 12 2 12s3.5 7 10 7c1.5 0 2.9-.4 4.1-1"/><path d="M10 10a3 3 0 0 0 4 4"/></svg>';
        $body='<p id="sqm-reset-rule">Use a new password of 8–128 characters.</p>'
            .'<form method="post" id="sqm-reset-form" class="stack" action="'.h(linkto('reset_password')).'">'.csrf_input()
            .'<div class="sqm-reset-field"><label for="sqm-reset-password">New password</label><div class="sqm-reset-input-wrap">'
            .'<input id="sqm-reset-password" class="sqm-reset-input" name="password" type="password" autocomplete="new-password" minlength="8" maxlength="128" aria-describedby="sqm-reset-rule" required>'
            .'<button type="button" class="sqm-reset-toggle" aria-controls="sqm-reset-password" aria-pressed="false" aria-label="Show new password" title="Show new password" data-label="new password">'.$eyeOpen.$eyeClosed.'</button>'
            .'</div></div>'
            .'<div class="sqm-reset-field"><label for="sqm-reset-confirm">Confirm password</label><div class="sqm-reset-input-wrap">'
            .'<input id="sqm-reset-confirm" class="sqm-reset-input" name="confirm" type="password" autocomplete="new-password" minlength="8" maxlength="128" aria-describedby="sqm-reset-rule sqm-reset-feedback" required>'
            .'<button type="button" class="sqm-reset-toggle" aria-controls="sqm-reset-confirm" aria-pressed="false" aria-label="Show confirmation password" title="Show confirmation password" data-label="confirmation password">'.$eyeOpen.$eyeClosed.'</button>'
            .'</div></div><p id="sqm-reset-feedback" class="sqm-reset-feedback" role="status" aria-live="polite"></p>'
            .'<button type="submit" class="btn primary">Reset password</button></form>'
            .'<p class="sqm-auth-link"><a href="'.h(linkto('login')).'">Back to sign in</a></p>'
            .'<script src="assets/password-reset-v68.js?v=68.0.0.1" defer></script>';
        sqmAuthPageV66('Set new password',$body);exit;
    }
    http_response_code(404);exit('Unknown recovery action');
}
