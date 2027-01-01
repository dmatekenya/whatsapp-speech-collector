<?php
declare(strict_types=1);


/* MSK1502_AUDIO_JS_CACHE: Scoped cache-bust of the already installed V1501
 * player on the actual rendered recording page, never API/media responses.
 * The original user/session/supervisor checks are unchanged.
 */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && (string)($_GET['page'] ?? 'overview') === 'voice') {
 ob_start(static function (string $html): string {
  if (stripos($html, '</html') === false) return $html;
  foreach (headers_list() as $header) {
   if (stripos($header, 'Content-Type:') === 0
       && stripos($header, 'text/html') === false) return $html;
  }
  $updated = preg_replace_callback(
   '~(<script\\b[^>]*\\bsrc\\s*=\\s*)(["\\\'])(?:\\./)?/?(?:masakhane/)?assets/app\\.js(?:\\?[^"\\\']*)?\\2~i',
   static function (array $m): string {
    return $m[1].$m[2].'assets/app.js?v=1502-20261210-1'.$m[2];
   },
   $html
  );
  return is_string($updated) ? $updated : $html;
 });
}

/**
 * Masakhane V72 — unified sitewide and sentence-review counters for text fields with declared limits.
 * Preserve original application routes and PHP validators. HTML-only response
 * enhancement, scoped to authenticated GET UI pages; audio, API and exports
 * never enter the buffer. The output is unchanged unless it contains HTML.
 */
$sqmLiveCountersPage = (string)($_GET['page'] ?? 'overview');
$sqmLiveCountersUiPages = [
 'overview','production','recordings','voices','review','review_submissions',
 'reconciliation','queue','notifications','contributors','contributor',
 'voice','followups','reports','supervisors','assignments','audit','feedback',
 'integration','settings','profile','qc_sampling','prompt_review','text_review',
 'prompt_annotations'
];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && in_array($sqmLiveCountersPage, $sqmLiveCountersUiPages, true)) {
 ob_start(static function (string $html): string {
  // Some annotation routes also return JSON; never modify non-HTML payloads.
  foreach (headers_list() as $header) {
   if (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false) return $html;
  }
  if (stripos($html, '</body') === false) return $html;
  if (stripos($html, '<html') === false) return $html;
  if (stripos($html, 'live-field-counters-v72.js') !== false) return $html;
  $css = '<link rel="stylesheet" href="assets/live-field-counters-v72.css?v=72-20261122-1">';
  $js  = '<script src="assets/live-field-counters-v72.js?v=72-20261122-1" defer></script>';
  $updated = preg_replace('~</head\s*>~i', $css.'$0', $html, 1);
  if (!is_string($updated)) return $html;
  $result = preg_replace('~</body\s*>~i', $js.'$0', $updated, 1);
  return is_string($result) ? $result : $html;
 });
}

/* MSK1505_BACKGROUND_POLL_CACHE: cache-bust only the dashboard's app.js on HTML UI pages.
 * Strictly leaves API/audio, media, and exports unchanged. */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && in_array((string)($_GET['page'] ?? 'overview'), $sqmLiveCountersUiPages, true)) {
    ob_start(static function (string $html): string {
        foreach (headers_list() as $h) {
            if (stripos($h, 'Content-Type:') === 0 && stripos($h, 'text/html') === false) return $html;
        }
        if (stripos($html, '</html') === false) return $html;
        return preg_replace_callback(
            '~(<script\b[^>]*\bsrc\s*=\s*["\'])(assets/app\.js)(?:\?[^"\'<>]*)?(["\'])~i',
            static fn(array $m): string => $m[1].$m[2].'?v=1505-session-stability'.$m[3],
            $html
        ) ?? $html;
    });
}

/* MASAKHANE DEMOGRAPHICS V8 BOOTSTRAP */
require_once __DIR__ . '/dashboard-demographics/boot-overview-v8.php';
require __DIR__.'/app/bootstrap.php';
require_setup();
require __DIR__.'/app/integration.php';
require __DIR__.'/app/reviews.php';
require __DIR__.'/app/profile.php';
require __DIR__.'/app/view.php';
require __DIR__.'/app/pages.php';
require_once __DIR__.'/app/admin_assessments_v1498.php';
require_once __DIR__.'/app/audio_library_v1497.php';
require __DIR__.'/app/speaker_stats.php';
require __DIR__.'/app/daily_reports.php';
require __DIR__.'/app/reconciliation.php';
require __DIR__.'/app/admin_pages.php';
require __DIR__.'/app/actions.php';
require_once __DIR__.'/app/staff_roles_v119.php';
require __DIR__.'/app/notifications_v50.php';
require_once __DIR__.'/app/prompt_review.php';
require_once __DIR__.'/app/r1_integration.php';
require_once __DIR__.'/app/prompt_annotation_overview.php';
require_once __DIR__.'/app/annotation_ui_v79.php';
require_once __DIR__.'/app/password_recovery_v66.php';
$page=(string)($_GET['page']??'overview');
if($page==='health'){header('Content-Type: application/json');echo json_encode(['ok'=>true,'application'=>'Speech Quality','version'=>APP_VERSION]);exit;}
if(in_array($page,['forgot_password','verify_reset_code','reset_password'],true)){sqmPasswordRecoveryPage($page);}
if($page==='login'){
 if(viewer())redirect(sqm_v79_landing_user(viewer()));
 if($_SERVER['REQUEST_METHOD']==='POST'){
  check_csrf();
  require_once __DIR__.'/app/login_guard_v33.php';
  sqmHandleLoginV33();
 }
 // V65: complete login form with accessible, client-side-only password visibility.
 $loginForm = '<form method="post" class="stack">'.csrf_input()
  .'<label>Email address<input type="email" name="email" autocomplete="username" required></label>'
  .'<div class="sqm-login-password-field">'
  .'<label for="sqm-login-password">Password</label>'
  .'<div class="password-input">'
  .'<input id="sqm-login-password" type="password" name="password" autocomplete="current-password" required>'
  .'<button id="sqm-login-password-toggle" class="password-toggle" type="button" aria-label="Show password" aria-pressed="false" aria-controls="sqm-login-password" title="Show password">'
  .'<svg data-password-icon="show" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>'
  .'<svg data-password-icon="hide" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><path d="m3 3 18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.5 0 10 7 10 7a13.4 13.4 0 0 1-3.2 4.2"/><path d="M6.6 6.6C3.6 8.5 2 12 2 12s3.5 7 10 7c1.5 0 2.9-.4 4.1-1"/><path d="M10 10a3 3 0 0 0 4 4"/></svg>'
  .'</button></div></div>'
  .'<button class="btn primary" type="submit">Sign in</button></form>'
  .'<p class="sqm-auth-link"><a href="'.h(linkto('forgot_password')).'">Forgot password?</a></p>'
  .'<script src="assets/login-password-v65.js" defer></script>';
 sqmAuthPageV66('Sign in', $loginForm);exit;
}
/* MSK1497_MEDIA_AUTH: audio errors are 401/503, never a login HTML redirect. */
if(($_SERVER['REQUEST_METHOD']??'GET')==='GET' && in_array($page,['audio','audio_status'],true)){
    try {
        $msk1497CurrentViewer=viewer();
        if(!$msk1497CurrentViewer) {
            http_response_code(401);header('Cache-Control: private, no-store');
            if($page==='audio_status') {header('Content-Type: application/json; charset=utf-8');echo json_encode(['available'=>false,'message'=>'Session expired. Sign in again to listen.']);}
            else {header('Content-Type: text/plain; charset=utf-8');echo 'Audio unavailable: authentication is required.';}
            exit;
        }
    }catch(Throwable $msk1497AuthError){
        error_log('Masakhane audio auth check failed; route='.$page.'; class='.get_class($msk1497AuthError));
        http_response_code(503);header('Cache-Control: private, no-store');
        if($page==='audio_status'){header('Content-Type: application/json; charset=utf-8');echo json_encode(['available'=>false,'message'=>'Audio authentication check unavailable. Retry without leaving this page.']);}
        else {header('Content-Type: text/plain; charset=utf-8');echo 'Audio authentication check unavailable.';}
        exit;
    }
}
if($page==='logout'){
 if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('POST required');}
 check_csrf();
 // V95.9: release this browser's unfinished PRIMARY reservation before
 // clearing its PHP session. Network failure must never prevent logout;
 // the existing lease expiry remains the safety fallback.
 try {
     require_once __DIR__.'/app/text_review_logout_v959.php';
     sqm_v959_release_on_logout(viewer());
 } catch (Throwable $e) {
     error_log('Masakhane logout release deferred: application unavailable');
 }
 $_SESSION=[];
 session_regenerate_id(true);
 redirect('login');
}
try{
 $u=require_user();
 // R157: active supervisor sample queues change with allocation; avoid stale
 // browser/proxy HTML containing links assigned to a different supervisor.
 // Scope this header to UI GET routes only, not audio/media, exports, or API.
 if(($_SERVER['REQUEST_METHOD']??'GET')==='GET'
     && ($u['role']??'')==='supervisor'
     && in_array($page,['review','queue','voices','recordings','notifications','contributor','contributors','voice','followups','review_submissions'],true)){
  header('Cache-Control: private, no-store, max-age=0');
  header('Pragma: no-cache');
 }
 // V1498: independent admin assessment is isolated from post_action() and every production QC route.
 // Explicit admin guard + CSRF on POST; no writes to the production database.
 if($page==='admin_assessment_save')msk1498_admin_assessment_post($u);
 if($page==='admin_assessment'){
   if(!msk1498_is_admin($u)){http_response_code(403);exit('Administrator access required');}
   app_layout('admin_assessment','Independent admin assessment',msk1498_admin_assessment_page($u,max(0,(int)($_GET['id']??0))),$u);
   exit;
 }

 // V119: central role restriction and administrator-managed accounts.
 if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
     && in_array($page,['staff119_create','staff119_role','staff119_reset','staff119_change_password'],true)) {
     staff119_post($page,$u);
 }
 staff119_guard($page,$u);
 if($page==='staff119_change_password') {
     app_layout($page,'Change temporary password',staff119_change_page(),$u); exit;
 }
 if($page==='staff119_reset') {
     require_admin(); app_layout($page,'Reset password',staff119_reset_page($u),$u); exit;
 }
 if($page==='supervisors') {
     require_admin(); app_layout($page,'Team accounts & roles',staff119_main_page($u),$u); exit;
 }

 /* MASAKHANE PICTURE REVIEW R1 RECONCILED HOOK */
 // V86: Picture-only users may reach their own profile and submit its guarded actions.
 // The profile form POSTs to individual routes, not to `profile`: blocking these
 // routes previously redirected password updates before post_action() could run.
 // For every permitted action, post_action() still checks CSRF and account identity.
 if (pr_only($u)) {
     $sqmV86ReadRoutes = ['prompt_review','prompt_media','text_review','prompt_annotations','profile','avatar'];
     $sqmV86ProfilePostRoutes = ['change_password','update_profile','profile_photo','remove_profile_photo'];
     $sqmV86IsProfilePost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
         && in_array($page,$sqmV86ProfilePostRoutes,true);
     if (!in_array($page,$sqmV86ReadRoutes,true) && !$sqmV86IsProfilePost) {
         // Block disallowed POSTs without creating redirect/re-submission loops.
         if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
             http_response_code(403);
             exit('This action is not available for your account.');
         }
         redirect('prompt_annotations');
     }
 }
 if ($page==='overview' && sqm_v79_annotation_only($u)) redirect('prompt_annotations');
 if ($page==='annotation_deadlines') { sqm_v79_deadline_admin_page($u); exit; }
 if ($page==='prompt_media') pr_media($u);
 if ($page==='text_review') { header('Cache-Control: private, no-store'); require __DIR__.'/app/text_review.php'; exit; }
 if ($page==='prompt_annotations') { pa_overview_page($u); exit; }
 if ($page==='prompt_payments') pr_payment_export($u);
 if ($page==='prompt_review') {
     // V43 integrated backend uses signed R1 HMAC, not the legacy bearer dashboard.
     if (array_key_exists('r1_api', $_GET)) pr_r1_api($u);
     if ($_SERVER['REQUEST_METHOD']==='POST') {
         // Retain only the existing admin-owned reviewer membership action.
         if ((string)($_POST['pr_operation']??'')==='member_set') pr_post($u);
         http_response_code(405); exit('Unsupported picture action');
     }
     header('Cache-Control: private, no-store');
     $prBody=pr_r1_page($u);
     // V79: one accessible layout, header, profile dropdown and domain navigation
     // for Picture, Sentence and Conversation Starter annotation.
     app_layout('prompt_review','Picture annotation',$prBody,$u);
     exit;
 }
 if($page==='live_refresh'){
  if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('POST required');}
  check_csrf();
  // Avoid holding the session file lock during the remote metadata request.
  if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
  header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
  echo json_encode(live_refresh($u),JSON_THROW_ON_ERROR);exit;
 }
 if($page==='audio_status'){audio_status_response(max(0,(int)($_GET['id']??0)),$u);}
 if($page==='api_status'){
  [$scope,$scopeArgs]=scope_sql($u);
  $n=count_value('SELECT COUNT(*) FROM recordings r WHERE r.id > COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)'.$scope,array_merge([(int)$u['id']],$scopeArgs));
  header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
  echo json_encode(['unread'=>$n,'last_sync'=>sync_timestamp(),'connector'=>sync_ready()]);exit;
 }
 if($page==='notifications_feed'){
  if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);header('Allow: GET');exit('GET required');}
  notifications_v50_feed($u);
 }
 if($page==='avatar'){profile_photo_serve($u,max(0,(int)($_GET['uid']??0)));}
 if($page==='audio'){audio_response(max(0,(int)($_GET['id']??0)),$u);}
 if($page==='export'){export_csv($u);}
 if($page==='audit_export'){audit_export_reviews();}
 if($_SERVER['REQUEST_METHOD']==='POST'){post_action($page,$u);}
 $title=ucwords(str_replace('_',' ',$page));$body='';
 switch($page){
  case 'overview':$title='Overview';$body=overview_page($u);break;
  case 'production':$title='Production snapshot';$body=production_page($u);break;
  case 'recordings':$title='Recording history';$body=record_listing($u,'recordings');break;
  case 'voices':$title='Production voices';$body=record_listing($u,'voices');break;
  case 'audio_library':require_admin();$title='Admin audio library';$body=msk1497_audio_library_page($u);break;
  case 'review':$title='Production review workspace';$body=record_listing($u,'review');break;
  case 'review_submissions':$title='Review submissions';$body=review_submissions_page($u);break;
  case 'reconciliation':$title='Reconciliation status';$body=reconciliation_page($u);break;
  case 'queue':$title='Review queue';$body=record_listing($u,'queue');break;
  case 'notifications':$title='New recordings';$body=record_listing($u,'notifications');break;
  case 'contributors':$title='Production contributors';$body=contributors_page($u);break;
  case 'contributor':$title='Contributor details';$body=contributor_detail_page($u,(string)($_GET['id']??''));break;
  case 'voice':$title='Production recording';$body=voice_page($u,max(0,(int)($_GET['id']??0)));break;
  case 'followups':$title='Follow-ups';$body=followups_page($u);break;
  case 'reports':$title='Daily reports';$body=report_page($u);break;
  case 'supervisors':$title='Supervisors';$body=supervisors_page($u);break;
  case 'assignments':if(msk1470_active_batch_id()>0)redirect('qc_sampling');$title='Supervisor assignments';$body=assignments_page($u);break;
  case 'qc_sampling':$title='Sampling & allocations';$body=msk1470_admin_page($u);break;
  case 'audit':$title='Action log';$body=audit_page($u);break;
  case 'feedback':$title='Feedback delivery';$body=feedback_page($u);break;
  case 'integration':$title='Integration status';$body=integration_page($u);break;
  case 'settings':$title='System settings';$body=settings_page($u);break;
  case 'profile':$title='Profile & security';$body=profile_page($u);break;
  default:http_response_code(404);$title='Page not found';$body=page_top('Page not found','The page you requested is not available.');break;
 }
 app_layout($page,$title,$body,$u);
}catch(Throwable $e){
 // V140: fail closed with a correlation ID, log details only outside public_html.
 $sqmErrorId=bin2hex(random_bytes(8));
 $sqmPrivateRoot=dirname(__DIR__,4).'/masakhane_contributor_v140_private';
 $sqmIsDb=$e instanceof PDOException;
 $sqmLogRow=[
  'time_utc'=>gmdate('c'),
  'request_id'=>$sqmErrorId,
  'route'=>preg_match('/^[a-z_]{1,60}$/D',$page)?$page:'invalid',
  'class'=>get_class($e),
  'code'=>(string)$e->getCode(),
  'transient_mysql'=>$sqmIsDb && sqm_v140_transient_connection_error($e),
  'message'=>substr(str_replace(["\r","\n"], ' ', $e->getMessage()),0,1500),
  'file'=>basename($e->getFile()),
  'line'=>$e->getLine(),
 ];
 if(is_dir($sqmPrivateRoot) && !is_link($sqmPrivateRoot)) {
  $sqmLogFile=$sqmPrivateRoot.'/request_errors.jsonl';
  if(!is_link($sqmLogFile)){
   @file_put_contents($sqmLogFile,json_encode($sqmLogRow,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES)."\n",FILE_APPEND|LOCK_EX);
   @chmod($sqmLogFile,0600);
  }
 }
 // A concise PHP server-log entry remains useful when the private log is unavailable.
 error_log('Speech Quality request failed; request_id='.$sqmErrorId.'; class='.get_class($e).'; code='.$e->getCode());
 http_response_code(500);
 header('Cache-Control: private, no-store');
 header('X-Masakhane-Request-ID: '.$sqmErrorId);
 $sqmRetryLink=linkto('overview');
 if(($_SERVER['REQUEST_METHOD']??'GET')==='GET' && $page==='contributor'
    && isset($_GET['id']) && is_string($_GET['id'])
    && preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$_GET['id'])) {
  $sqmRetryLink=linkto('contributor',['id'=>$_GET['id']]);
 }
 ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Dashboard unavailable</title><link rel="stylesheet" href="assets/app.css"><!-- MASAKHANE_V1500_1_ADMIN_ASSESSMENT_ASSETS -->
<link rel="stylesheet" href="assets/masakhane_admin_assessment_v1500_1.css?v=15001" />
<script src="assets/masakhane_admin_assessment_v1500_1.js?v=15001" defer></script>
<!-- /MASAKHANE_V1500_1_ADMIN_ASSESSMENT_ASSETS -->
</head><body class="auth-page"><main class="auth-card"><h1>Dashboard temporarily unavailable</h1><p>The request could not be completed. Please try again.</p><p><small>Support reference: <?=h($sqmErrorId)?></small></p><a class="btn outline" href="<?=h($sqmRetryLink)?>">Try again</a></main></body></html><?php }

