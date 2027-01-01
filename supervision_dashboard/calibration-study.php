<?php
/**
 * Self-contained trial-study workspace. Reads existing dashboard session and
 * uses existing DigitalOcean HTTPS gateway. Never writes Hostinger tables.
 */
declare(strict_types=1);
require __DIR__.'/app/bootstrap.php';
require_setup();
require __DIR__.'/app/integration.php';
require __DIR__.'/app/profile.php';
require __DIR__.'/app/view.php';
require __DIR__.'/app/calibration_admin_v90.php';

// ==========================
// CALIBRATION API TRANSPORT
// ==========================
function cal_api(string $path, ?array $data = null): array {
    if (!preg_match('~^/v1/supervision/calibration/(?:clips(?:\?[-A-Za-z0-9_=&%.:]*)?|enrollments|clip/[1-9][0-9]*|checks)$~D', $path)) {
        throw new RuntimeException('Unexpected study API path');
    }
    $conf = cfg();
    if ($data === null) {
        [$raw] = production_fetch($path);
    } else {
        $tokenFile = __DIR__.'/private/calibration_check_token.php';
        if (!is_file($tokenFile) || is_link($tokenFile)) {
            throw new RuntimeException('Study check credential is not configured');
        }
        $token = require $tokenFile;
        if (!is_string($token) || !preg_match('/^[a-f0-9]{96}$/D', $token)) {
            throw new RuntimeException('Study check credential has an invalid format');
        }
        $ch = curl_init(production_url($path));
        $payload = json_encode($data, JSON_THROW_ON_ERROR);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_MAXREDIRS => 0,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $mime = strtolower(trim(explode(';', (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE))[0]));
        $curlNo = (int)curl_errno($ch);
        curl_close($ch);
        if ($raw === false || $curlNo !== 0 || $code < 200 || $code >= 300 || $mime !== 'application/json') {
            // Metadata only. Never log the bearer token, notes, or response body.
            error_log('Calibration transport: HTTP '.$code.'; cURL '.$curlNo.'; JSON '.($mime === 'application/json'?'yes':'no'));
            throw new RuntimeException('Study check confirmation unavailable; the operation key remains safe for verification or retry.');
        }
    }
    if (!is_string($raw) || strlen($raw) > 650000) {
        throw new RuntimeException('Study API response exceeded the safety limit');
    }
    $result = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($result)) {
        throw new RuntimeException('Study API returned an invalid response');
    }
    return $result;
}

/** V103: strict receipt binding; never accept a merely successful HTTP status. */
function cal_receipt_matches(array $receipt, array $submitted): bool {
    return ($receipt['saved'] ?? null) === true
        && ($receipt['operation_key'] ?? null) === $submitted['operation_key']
        && ($receipt['recording_id'] ?? null) === $submitted['recording_id']
        && ($receipt['as_intended'] ?? null) === $submitted['as_intended']
        && is_int($receipt['id'] ?? null) && $receipt['id'] > 0;
}
/**
 * Production writer contract (unmodified read-only-rootfs container):
 * INSERT ... ON CONFLICT(operation_key) DO NOTHING, then SELECT existing row.
 * An exact same-key replay returns HTTP 200 with saved:true and replayed:true.
 * Never invent success; validate the entire returned receipt.
 */
function cal_save_with_recovery(array $submitted, bool $retrying): void {
    $attempts = 2;
    $failure = null;
    for ($attempt = 1; $attempt <= $attempts; $attempt++) {
        try {
            $receipt = cal_api('/v1/supervision/calibration/checks', $submitted);
            if (!cal_receipt_matches($receipt, $submitted)) {
                throw new RuntimeException('The study check receipt did not match the submitted key, recording, or decision');
            }
            return;
        } catch (Throwable $error) {
            $failure = $error;
            // Nothing private is logged: only the exception class and attempt number.
            error_log('Calibration check confirmation attempt '.$attempt.'/' . $attempts . ' unsuccessful: '.get_class($error));
            // A retry is safe because it sends the exact same operation key and payload.
            // A permanently unavailable service must not be reported as a saved check.
        }
    }
    throw new RuntimeException('The saved study check could not be verified after safe same-key retries', 0, $failure);
}

// ==========================
// REVIEWER ACCESS BOUNDARY
// ==========================
function cal_submit_configured(): bool {
    $path = __DIR__.'/private/calibration_check_token.php';
    if (!is_file($path) || is_link($path) || !is_readable($path)) return false;
    $token = require $path;
    return is_string($token) && preg_match('/^[a-f0-9]{96}$/D', $token) === 1;
}
/** V89: Reviewer-scoped saved notes via the existing private calibration checks gateway.
 * The Hostinger session determines the reviewer ID; browsers cannot submit another ID.
 * Requested recording IDs come exclusively from already authorized study inventory.
 * Notes never enter the shared read-only inventory or another reviewer's browser.
 */
function cal_my_saved_notes(array $u, array $ids): array {
    if (!$ids) return [];
    if (count($ids) > 40 || count(array_unique($ids)) !== count($ids))
        throw new RuntimeException('Invalid saved note request');
    foreach ($ids as $id) {
        if (!is_int($id) || $id < 1) throw new RuntimeException('Invalid study recording in note request');
    }
    $reviewer = 'dashboard-user:'.(int)$u['id'];
    $response = cal_api('/v1/supervision/calibration/checks', [
        'action' => 'get_my_notes', 'reviewer' => $reviewer, 'recording_ids' => array_values($ids),
    ]);
    if (($response['reviewer'] ?? null) !== $reviewer || !is_array($response['notes'] ?? null))
        throw new RuntimeException('Personal note reply not authenticated');
    $allowed = array_fill_keys($ids,true);
    $out = [];
    foreach ($response['notes'] as $row) {
        if (!is_array($row) || !is_int($row['recording_id'] ?? null))
            throw new RuntimeException('Invalid personal note record');
        $id = $row['recording_id'];
        $note = $row['note'] ?? null;
        if (!isset($allowed[$id]) || isset($out[$id]) ||
            !in_array($row['as_intended'] ?? null, ['yes','no','unclear'],true) ||
            ($note !== null && (!is_string($note) || strlen($note)>2000)))
            throw new RuntimeException('Invalid personal note scope or data');
        $out[$id] = ['as_intended' => $row['as_intended'],
                     'note' => $note ?? '', 'checked_at' => (string)($row['checked_at'] ?? '')];
    }
    return $out;
}
function cal_can_review(array $u, string $participant): bool {
    if ($u['role'] === 'admin') return true;
    if ($u['role'] !== 'supervisor') return false;
    static $assignmentsByUser = [];
    $id = (int)$u['id'];
    if (!isset($assignmentsByUser[$id])) {
        $ids = query('SELECT participant_id FROM supervisor_assignments WHERE supervisor_id=?', [$id])
             ->fetchAll(PDO::FETCH_COLUMN);
        $assignmentsByUser[$id] = array_fill_keys(array_map('strval', $ids), true);
    }
    return isset($assignmentsByUser[$id][$participant]);
}
function cal_clip_access(array $u, int $id): array {
    if ($id < 1) throw new RuntimeException('Invalid study recording');
    $clip = cal_api('/v1/supervision/calibration/clip/'.$id);
    if ((int)($clip['recording_id'] ?? 0) !== $id ||
        !cal90_can_clip($u, $clip)) {
        http_response_code(404);
        exit('Study clip is not available for this reviewer');
    }
    return $clip;
}

// ======================
// AUDIO PROXY (NO STORAGE)
// ======================
/* V27: fast audio from a server-side, page-scoped authorization snapshot.
 * Only IDs received from the authenticated calibration inventory and validated
 * against current local supervisor assignments may use the fast path.
 * Cold/stale/deep-link accesses retain the original gateway clip authorization.
 */
function cal_fast_audio_authorized(array $u, int $id): bool {
    if ($id < 1 || session_status() !== PHP_SESSION_ACTIVE) return false;
    $grant = $_SESSION['calibration_audio_v27'] ?? null;
    if (!is_array($grant) || (int)($grant['user_id'] ?? -1) !== (int)$u['id']
        || (int)($grant['expires_at'] ?? 0) < time()
        || !is_array($grant['clips'] ?? null)) return false;
    $pid = $grant['clips'][$id] ?? null;
    if (!is_string($pid) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $pid)) return false;
    // Recheck current supervisor assignment for every stream. Admin access is
    // constrained to the same IDs originally returned by the trial inventory.
    return cal90_can_clip($u, ['recording_id'=>$id,'participant_id'=>$pid]);
}

/* V32: pilot-style media delivery. Unlike the previous chunked flush relay,
 * retrieve the whole private trial WAV once and then apply browser byte ranges
 * locally. This is the same delivery design as production audio_response().
 * This route retains the calibration-only gateway, page-scoped authorization,
 * current supervisor assignment check, and zero persistence on Hostinger.
 */
function cal_stream_audio(array $u, int $id): never {
    if (!cal_fast_audio_authorized($u, $id)) cal_clip_access($u, $id);
    if (!sync_ready()) { http_response_code(503); exit('Gateway unavailable'); }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $c = cfg();
    $ch = curl_init(production_url('/v1/supervision/calibration/audio/'.$id));
    if ($ch === false) { http_response_code(503); exit('Study audio temporarily unavailable'); }
    $body = '';
    $maxBytes = 25000000;
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer '.$c['api_token'],
            'Accept: audio/wav',
            'Accept-Encoding: identity'
        ],
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_MAXREDIRS => 0,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $part) use (&$body, $maxBytes): int {
            $length = strlen($part);
            if (strlen($body) + $length > $maxBytes) return 0;
            $body .= $part;
            return $length;
        },
    ]);
    $done = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = strtolower(trim(explode(';',(string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE))[0]));
    $curlError = (int)curl_errno($ch);
    curl_close($ch);
    $size = strlen($body);
    if ($done === false || $curlError !== 0 || $code !== 200 ||
        !in_array($type, ['audio/wav', 'audio/x-wav'], true) ||
        $size < 44 || $size > $maxBytes ||
        substr($body,0,4) !== 'RIFF' || substr($body,8,4) !== 'WAVE') {
        error_log('Trial V32 audio: upstream rejected recording '.$id.'; HTTP '.$code.', cURL '.$curlError.', received '.$size.' bytes');
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: private, no-store');
        exit('Study audio currently unavailable. Retry playback.');
    }

    // Pilot-compatible browser Range semantics, with one complete response.
    $first = 0;
    $last = $size - 1;
    $partial = false;
    $requested = (string)($_SERVER['HTTP_RANGE'] ?? '');
    if ($requested !== '') {
        if (!preg_match('/^bytes=([0-9]*)-([0-9]*)$/D', $requested, $m) ||
            ($m[1] === '' && $m[2] === '')) {
            http_response_code(416);
            header('Content-Range: bytes */'.$size);
            exit;
        }
        if ($m[1] === '') {
            $suffix = (int)$m[2];
            if ($suffix < 1) {
                http_response_code(416);
                header('Content-Range: bytes */'.$size);
                exit;
            }
            $first = max(0,$size-$suffix);
        } else {
            $first = (int)$m[1];
            if ($m[2] !== '') $last = min($last,(int)$m[2]);
        }
        if ($first >= $size || $first > $last) {
            http_response_code(416);
            header('Content-Range: bytes */'.$size);
            exit;
        }
        $partial = true;
    }

    // Send the response only once the upstream WAV is complete and validated.
    while (ob_get_level() > 0) { if (!@ob_end_clean()) break; }
    @ini_set('zlib.output_compression', '0');
    http_response_code($partial ? 206 : 200);
    header('Content-Type: audio/wav');
    header('Content-Disposition: inline');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header('Accept-Ranges: bytes');
    if ($partial) header('Content-Range: bytes '.$first.'-'.$last.'/'.$size);
    header('Content-Length: '.($last-$first+1));
    echo $partial ? substr($body,$first,$last-$first+1) : $body;
    exit;
}

// =========================
// ISOLATED STUDY PAGE SHELL
// =========================
function cal_study_link(string $href,string $label,string $icon,bool $active=false): string {
    return '<a class="menu-link'.($active?' active':'').'" href="'.h($href).'"'.($active?' aria-current="page"':'').'>'.svg_icon($icon).'<span>'.h($label).'</span></a>';
}
function cal_render_page(string $content, array $u): never {
    // V16 uses the exact production dashboard SVG icons and profile avatar,
    // but a separate, passive JS controller; no production auto-sync/DOM polling.
    $admin = ($u['role'] ?? '') === 'admin';
    $monitor = $admin && (($_GET['mode'] ?? '') === 'monitor');
    $report = (($_GET['mode'] ?? '') === 'report');
    $adminQc = $admin && (($_GET['mode'] ?? '') === 'qc_admin');
    $section = $report ? cal_report_section($u) : 'conditions';
    $title = $adminQc ? 'QC Trial administration' : ($report ? cal_report_title($section) : ($monitor ? 'Contributor monitoring' : 'Recording checks')); 
    $last = sync_timestamp();
    $seen = 0;
    try {
        [$scopedSQL,$scopedParams] = scope_sql($u);
        $seen = count_value(
            'SELECT COUNT(*) FROM recordings r WHERE r.id > COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)'.$scopedSQL,
            array_merge([(int)$u['id']],$scopedParams)
        );
    } catch (Throwable $ignored) {
        // Study audio and review remain available if production notification metadata fails.
        $seen = 0;
    }
    // V28 permits in-memory WAV blobs for this authenticated calibration page only.
    // Reuse the exact existing bootstrap policy, changing only media-src.
    foreach (headers_list() as $securityHeader) {
        if (stripos($securityHeader, 'Content-Security-Policy:') !== 0) continue;
        $existingPolicy = trim(substr($securityHeader, strlen('Content-Security-Policy:')));
        $updatedPolicy = preg_replace("/(media-src\s+'self')(?=\s*(?:;|$))/i", '$1 blob:', $existingPolicy, 1);
        if (is_string($updatedPolicy) && $updatedPolicy !== $existingPolicy) {
            header('Content-Security-Policy: '.$updatedPolicy, true);
        }
        break;
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#f4f6fb">
<meta name="csrf-token" content="<?=h(csrf())?>">
<meta name="current-page" content="calibration_study">
<meta name="last-synced" content="<?=h($last??'')?>">
<title><?=h($title)?> · QC Calibration Trial · Speech Quality</title>
<link rel="stylesheet" href="assets/app.css?v=dark-v24-20261120">
<link rel="stylesheet" href="assets/upgrade.css?v=speaker-stats-v012-20261112">
<link rel="stylesheet" href="assets/calibration-study.css?v=dark-v24-20261120">
<link rel="stylesheet" href="assets/calibration-admin-v90.css?v=90.0">
<script defer src="assets/calibration-study-shell.js?v=17-study-reports"></script>
<link rel="stylesheet" href="assets/masakhane-dark-v24.css?v=dark-v24-20261120"></head>
<body class="cal-page">
<a class="cal-skip" href="#main-content">Skip to study content</a>
<div class="shell cal-shell">
<aside class="sidebar" id="sidebar">
 <a class="brand" href="<?=h(linkto('overview'))?>"><span class="brand-square">SQ</span><span><strong>Speech Quality</strong><small>SUPERVISION PORTAL</small></span></a>
 <div class="sidebar-scroller">
  <p class="menu-caption">WORKSPACE</p>
  <nav aria-label="Main navigation">
   <?=nav_item('overview','Overview','grid','calibration_study')?>
   <?=nav_item('notifications','New recordings','bell','calibration_study')?>
   <details class="nav-group"><summary><?=svg_icon('list')?><span>Production data</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
    <?=cal_study_link(linkto('recordings'),'Recording history','list')?>
    <?=cal_study_link(linkto('production'),'Production snapshot','chart')?>
    <?=cal_study_link(linkto('contributors'),'Contributors','users')?>
    <?=cal_study_link(linkto('voices'),'Voice recordings','list')?>
   </div></details>
   <details class="nav-group"><summary><?=svg_icon('shield')?><span>Audio quality control</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
    <?=cal_study_link(linkto('review'),'Review workspace','shield')?>
    <?=cal_study_link(linkto('review_submissions'),'Review submissions','history')?>
    <?=cal_study_link(linkto('queue'),'Review queue','list')?>
    <?=cal_study_link(linkto('followups'),'Follow-ups','follow')?>
   </div></details>
   <?php if ($admin): ?>
   <details class="nav-group"><summary><?=svg_icon('message')?><span>Prompt annotation</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
    <?=cal_study_link(linkto('prompt_review'),'Picture annotation','grid')?>
    <?=cal_study_link(linkto('text_review'),'Text prompt annotation','message')?>
   </div></details>
   <?php endif; ?>
   <details class="nav-group"><summary><?=svg_icon('chart')?><span>Reporting</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
    <?=cal_study_link(linkto('reports'),'Daily reports','chart')?>
   </div></details>
  </nav>
  <p class="menu-caption">RESEARCH STUDIES</p>
  <nav aria-label="Research studies">
   <details class="nav-group" open><summary><?=svg_icon('shield')?><span>QC Calibration Trial</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
    <?php if ($admin): ?><?=cal_study_link('calibration-study.php?mode=monitor','Contributor monitoring','chart',$monitor)?><?php endif; ?>
    <?=cal_study_link('calibration-study.php','Recording checks','list',!$monitor && !$report && !$adminQc)?>
    <?php if ($admin): ?><?=cal_study_link('calibration-study.php?mode=qc_admin','QC Trial administration','chart',$adminQc)?><?php endif; ?>
    <details class="nav-group cal-report-subnav"<?=($report?' open':'')?>><summary><?=svg_icon('chart')?><span>Trial reports</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
     <?=cal_study_link('calibration-study.php?mode=report&section=conditions','Condition summary','chart',$report && $section==='conditions')?>
     <?php if ($admin): ?><?=cal_study_link('calibration-study.php?mode=report&section=enrollment','Enrollment progress','users',$report && $section==='enrollment')?><?php endif; ?>
     <?=cal_study_link('calibration-study.php?mode=report&section=checks','Latest checks','history',$report && $section==='checks')?>
    </div></details>
   </div></details>
  </nav>
  <?php if ($admin): ?>
  <p class="menu-caption">ADMINISTRATION</p>
  <nav aria-label="Administration">
   <details class="nav-group"><summary><?=svg_icon('users')?><span>Team &amp; accountability</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
    <?=cal_study_link(linkto('supervisors'),'Supervisors','users')?>
    <?=cal_study_link(linkto('audit'),'Action log','history')?>
   </div></details>
   <details class="nav-group"><summary><?=svg_icon('sync')?><span>System operations</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
    <?=cal_study_link(linkto('reconciliation'),'Reconciliation status','sync')?>
    <?=cal_study_link(linkto('feedback'),'Feedback delivery','message')?>
    <?=cal_study_link(linkto('integration'),'Integration status','sync')?>
    <?=cal_study_link(linkto('settings'),'Settings','grid')?>
   </div></details>
  </nav>
  <?php endif; ?>
 </div>
 <a class="sidebar-account" href="<?=h(linkto('profile'))?>"><?=avatar_markup($u,'small')?><span><strong><?=h((string)$u['display_name'])?></strong><small><?=h(ucfirst((string)$u['role']))?> · Account</small></span></a>
</aside>
<div class="scrim" data-scrim></div>
<div class="main">
 <header class="topbar" aria-label="Dashboard header">
  <button class="icon-button" type="button" data-sidebar-toggle aria-label="Toggle navigation" aria-controls="sidebar" aria-expanded="false"><?=svg_icon('menu')?></button>
  <span class="breadcrumbs">Speech Collector <span>/</span> Research Studies <span>/</span> <a href="calibration-study.php?mode=monitor">QC Calibration Trial</a> <span>/</span> <?php if ($report): ?><a href="calibration-study.php?mode=report">Trial reports</a> <span>/</span> <?php endif; ?><strong><?=h($title)?></strong></span>
  <div class="top-spacer"></div>
  <form class="top-search top-search-form" method="get" action="index.php" role="search"><input type="hidden" name="page" value="contributors"><?=svg_icon('search')?><input type="search" name="search" placeholder="Search contributors" aria-label="Search production contributors" maxlength="80" autocomplete="off"><button type="submit" aria-label="Search contributors"><?=svg_icon('search')?></button></form>
  <?php if ($admin): ?><form method="post" action="<?=h(linkto('sync'))?>" class="sync-form"><?=csrf_input()?><button class="btn sync-button" type="submit"><?=svg_icon('sync')?> Sync now</button></form><?php endif; ?>
  <span class="sync-state <?=($last?'':'offline')?>" title="Latest authorized production metadata synchronization and Malawi local time"><span data-sync-time><?=($last?'Synced '.h(date_ml($last)):'Not yet synchronized')?></span><small data-current-time role="timer" aria-label="Current Malawi time" data-server-epoch-ms="<?=(int)round(microtime(true)*1000)?>">Current Time: <?=h((new DateTimeImmutable('now',new DateTimeZone(APP_TIMEZONE)))->format('d M Y, H:i:s'))?></small></span>
  <button class="icon-button" type="button" data-dark-toggle title="Toggle dark mode" aria-label="Toggle dark mode"><?=svg_icon('moon')?></button>
  <a class="bell-button" href="<?=h(linkto('notifications'))?>" title="New production recordings" aria-label="Production recording notifications"><?=svg_icon('bell')?><b class="badge-count" <?=($seen===0?'hidden':'')?>><?=h((string)min(99,$seen)).($seen>99?'+':'')?></b></a>
  <div class="account-dropdown"><button class="user-chip account-trigger" type="button" data-account-toggle aria-expanded="false" aria-haspopup="true" aria-controls="account-menu"><?=avatar_markup($u,'small')?><span><?=h((string)$u['display_name'])?><small><?=h(ucfirst((string)$u['role']))?></small></span><span class="chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg></span></button>
   <div class="account-menu" id="account-menu" hidden><div class="account-menu-header"><?=avatar_markup($u,'small')?><span><strong><?=h((string)$u['display_name'])?></strong><small><?=h((string)($u['email']??''))?></small></span></div><a href="<?=h(linkto('profile'))?>">Profile &amp; security</a><a href="<?=h(linkto('profile'))?>#change-password">Change password</a><form method="post" action="<?=h(linkto('logout'))?>"><?=csrf_input()?><button type="submit">Sign out</button></form></div>
  </div>
 </header>
 <main class="content cal-main" id="main-content" aria-label="Trial-study workspace"><?=flash_html()?><?=$content?></main>
 <footer class="footer"><span>QC Calibration Trial · Independent from production QC</span><span>Speech Quality · Africa/Blantyre</span></footer>
</div>
</div>
<script defer src="assets/calibration-native-audio-v30.js?v=30.0.0" data-calibration-native-audio-v30></script>
</body>
</html>
<?php
    exit;
}

// ====================== 
// CALIBRATION UUID SUPPORT (preserved)
// ======================
// ======================
// MAIN CALIBRATION PAGE
// ======================
function cal_uuid_v4(): string {
    $raw = random_bytes(16);
    $raw[6] = chr((ord($raw[6]) & 15) | 64);
    $raw[8] = chr((ord($raw[8]) & 63) | 128);
    $v = bin2hex($raw);
    return substr($v, 0, 8).'-'.substr($v, 8, 4).'-'.substr($v, 12, 4).'-'.substr($v, 16, 4).'-'.substr($v, 20, 12);
}
// =========================
// STUDY CONDITIONS & FILTERS
// =========================
function cal_conditions(): array {
    // The approved calibration study codes/names, matching the database view.
    return [
        'C1' => 'Good',
        'C2' => 'Too quiet',
        'C3' => "Arm's length",
        'C4' => 'Background voices',
        'C5' => 'Background music',
        'C6' => 'Noisy surroundings',
        'C7' => 'Echo',
        'C8' => 'Muffled microphone',
        'C9' => 'Silence in a quiet room',
        'C10' => 'Silence with speech',
    ];
}
function cal_condition_name(string $code): string {
    return cal_conditions()[$code] ?? 'Unclassified condition';
}
function cal_task_name(string $task): string {
    return match ($task) {
        'sentence' => 'Sentence',
        'conversation_starter' => 'Conversation starter',
        'free_speech' => 'Free speech',
        'image' => 'Image',
        default => ucwords(str_replace('_', ' ', $task)),
    };
}
function cal_filter_input(string $key, int $max = 80): string {
    $v = $_GET[$key] ?? '';
    if (!is_string($v)) return '';
    return substr(trim($v), 0, $max);
}
function cal_filter_select(string $name, string $selected, array $options, string $label, bool $disabled = false): string {
    $html = '<label>'.h($label).'<select name="'.h($name).'"'.($disabled?' disabled':'').'>';
    foreach ($options as $value => $text) {
        $html .= '<option value="'.h((string)$value).'"'.((string)$value===$selected?' selected':'').'>'.h((string)$text).'</option>';
    }
    return $html.'</select></label>';
}
function cal_url(bool $monitor, array $values = [], array $overrides = [], string $anchor = ''): string {
    $whitelist = $monitor ? ['mode','progress','pid','condition','state','round','sort','p']
                          : ['status','pid','condition','task','q','sort','p'];
    $query = array_merge($values, $overrides);
    $query = array_intersect_key($query, array_flip($whitelist));
    if ($monitor) $query['mode'] = 'monitor';
    // Never permit a URL or user-supplied fragment into the destination.
    foreach ($query as $k => $value) {
        if (!is_scalar($value) || strlen((string)$value) > 80 || (string)$value === '' || (string)$value === 'all') {
            unset($query[$k]);
        }
    }
    if ($monitor) $query['mode'] = 'monitor';
    $url = 'calibration-study.php';
    if ($query) $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    return $url.($anchor !== '' ? '#'.($monitor ? 'contributors' : 'recordings') : '');
}
function cal_kpi(string $label, string $value, ?string $url, bool $selected = false, string $hint = ''): string {
    $class = 'cal-kpi'.($url !== null ? ' cal-kpi-link' : ' cal-kpi-disabled').($selected?' is-selected':'');
    $tag = $url === null ? 'div' : 'a';
    $attrs = $url === null ? ' aria-disabled="true"' : ' href="'.h($url).'" aria-label="'.h('View '.$label).'"';
    return '<'.$tag.' class="'.$class.'"'.$attrs.'><span>'.h($label).'</span><strong>'.h($value).'</strong>'.
        ($hint !== ''?'<small>'.h($hint).'</small>':'').($url !== null?'<em>View records →</em>':'').'</'.$tag.'>';
}
function cal_condition_bar(string $code, array $counts, bool $monitor, array $params): string {
    // One primary condition selector. The full ten-condition distribution is
    // available on demand instead of occupying the page on every visit.
    $total = array_sum($counts);
    $activeCount = count(array_filter($counts, static fn($n) => $n > 0));
    $selected = $code !== 'all' ? $code.' — '.cal_condition_name($code) : 'All study conditions';
    $summary = $code !== 'all' ? (int)($counts[$code] ?? 0).' clips in this condition'
                                : $total.' clips across '.$activeCount.' recorded conditions';
    $html = '<section class="cal-condition-panel" aria-label="Recording condition navigator">';
    $html .= '<div class="cal-condition-head"><div><span class="cal-eyebrow">CONDITION FOCUS</span><h2>'.h($selected).'</h2><p>'.h($summary).'</p></div>';
    $html .= '<form method="get" action="calibration-study.php" class="cal-condition-form">';
    if ($monitor) $html .= '<input type="hidden" name="mode" value="monitor">';
    foreach ($params as $key => $value) {
        if (in_array($key, ['mode', 'condition', 'p'], true) || !is_scalar($value)) continue;
        $html .= '<input type="hidden" name="'.h($key).'" value="'.h((string)$value).'">';
    }
    $html .= '<label for="cal-condition-choice">Condition type<select id="cal-condition-choice" name="condition">';
    $html .= '<option value="all"'.($code==='all'?' selected':'').'>All 10 conditions ('.$total.')</option>';
    foreach (cal_conditions() as $key => $name) {
        $html .= '<option value="'.h($key).'"'.($code===$key?' selected':'').'>'.h($key.' — '.$name).' ('.(int)($counts[$key] ?? 0).')</option>';
    }
    $html .= '</select></label><button class="btn primary" type="submit">Show results</button></form></div>';
    $html .= '<details class="cal-condition-disclosure"><summary><span>Browse all 10 conditions</span><span class="cal-condition-summary-count">'.$activeCount.' / 10 have recordings <span aria-hidden="true">⌄</span></span></summary>';
    $html .= '<div class="cal-condition-grid">';
    $choices = ['all'=>'All conditions'] + cal_conditions();
    foreach ($choices as $key => $name) {
        $n = $key === 'all' ? $total : (int)($counts[$key] ?? 0);
        $url = cal_url($monitor, $params, ['condition'=>$key, 'p'=>1], 'results');
        $html .= '<a class="cal-condition-item'.($code === $key?' active':'').($n===0?' empty':'').'" href="'.h($url).'"'.($code===$key?' aria-current="true"':'').'>';
        $html .= '<span>'.($key==='all'?'':'<b>'.h($key).'</b> ').h($name).'</span><span class="cal-condition-count">'.$n.'</span></a>';
    }
    $html .= '</div></details></section>';
    return $html;
}
function cal_applied_filters(bool $monitor, array $params, array $active): string {
    $chips = [];
    foreach ($active as $key => $label) {
        if ($label === '' || !isset($params[$key]) || $params[$key] === '' || $params[$key] === 'all' || $params[$key] === 'default' || $params[$key] === 'id') continue;
        $clear = in_array($key, ['q'], true) ? '' : ($key === 'sort' ? ($monitor?'id':'default') : 'all');
        $url = cal_url($monitor, $params, [$key=>$clear, 'p'=>1], 'results');
        $chips[] = '<a class="cal-filter-chip" href="'.h($url).'" aria-label="Remove '.h($label).'"><span>'.h($label).'</span><b aria-hidden="true">×</b></a>';
    }
    if (!$chips) return '';
    return '<div class="cal-applied"><span class="cal-applied-label">Active filters:</span>'.implode('', $chips).'<a class="cal-clear-inline" href="'.($monitor?'calibration-study.php?mode=monitor#contributors':'calibration-study.php#recordings').'">Clear all</a></div>';
}

// ===========================================================
// V17 — READ-ONLY TRIAL REPORTING (EXISTING GATEWAY DATA ONLY)
// ===========================================================
// Report counts use the authorized viewer's accessible clips and latest
// personal check only. Other reviewers' ratings are never returned by the
// gateway and are not inferred. No direct database or writer access here.
function cal_export_cell($value): string {
    $value = (string)$value;
    // CSV is opened in spreadsheets: neutralize formula-leading characters.
    // Use the OWASP/ASVS safety rule, even though IDs/statuses are validated.
    if (preg_match('/^[=+\-@\x09\x0a\x0d\x00]/', $value)) $value = "'".$value;
    return $value;
}
function cal_report_csv(string $name, array $headers, array $rows): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="qc-calibration-'. $name .'-'.gmdate('Ymd').'.csv"');
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    $stream = fopen('php://output','wb');
    if (!$stream) throw new RuntimeException('Unable to start CSV report');
    fputcsv($stream, array_map('cal_export_cell',$headers), ',', '"', '');
    foreach ($rows as $row) fputcsv($stream, array_map('cal_export_cell',$row), ',', '"', '');
    fclose($stream);
    exit;
}
function cal_report_section(array $u): string {
    $section = cal_filter_input('section', 16);
    if ($section === '') $section = 'conditions';
    if (!in_array($section, ['conditions','enrollment','checks'], true)) {
        http_response_code(404);
        exit('Unknown trial report');
    }
    if ($section === 'enrollment' && ($u['role'] ?? '') !== 'admin') {
        http_response_code(403);
        exit('Enrollment report is restricted to administrators');
    }
    return $section;
}
function cal_report_title(string $section): string {
    return match($section) {
        'enrollment' => 'Enrollment & recording progress',
        'checks' => 'My latest checks',
        default => 'Condition checking summary',
    };
}
function cal_report_url(array $params = [], array $changes = []): string {
    $values = array_merge($params,$changes);
    $values = array_intersect_key($values,array_flip(['section','pid','condition','review','progress','p']));
    foreach ($values as $key=>$value) {
        if (!is_scalar($value) || $value==='' || $value==='all' || ($key==='p' && (int)$value<=1)) unset($values[$key]);
    }
    return 'calibration-study.php?'.http_build_query(['mode'=>'report']+$values,'','&',PHP_QUERY_RFC3986);
}
function cal_report_pager(int $page, int $pages, int $total, array $params): string {
    if ($pages <= 1) return '<p class="cal-report-summary">'. $total .' matching records · Page 1 of 1</p>';
    $prev=cal_report_url($params,['p'=>max(1,$page-1)]);
    $next=cal_report_url($params,['p'=>min($pages,$page+1)]);
    return '<nav class="cal-report-pagination" aria-label="Report pages"><span>'.$total.' matching records · Page '.$page.' of '.$pages.'</span><span class="cal-page-controls">'
       .'<a class="btn outline" href="'.h($prev).'"'.($page<=1?' aria-disabled="true" tabindex="-1"':'').'>Previous</a>'
       .'<a class="btn outline" href="'.h($next).'"'.($page>=$pages?' aria-disabled="true" tabindex="-1"':'').'>Next</a></span></nav>';
}
function cal_render_report(array $u, array $accessible, array $inventory, bool $historyAvailable): never {
    $section=cal_report_section($u);
    if ((int)($inventory['study_total']??0)>2000 || count($accessible)>=2000) {
        throw new RuntimeException('The report requires paginated inventory after 2000 clips; partial counts are not published');
    }
    // The enrollment register is deliberately accessed only on the admin view.
    $enrolled=[];
    if ($section==='enrollment') {
        $response=cal_api('/v1/supervision/calibration/enrollments');
        if (($response['study']??'')!=='qc_calibration' || !is_array($response['enrollments']??null) || count($response['enrollments'])>5000)
            throw new RuntimeException('Invalid study enrollment data');
        foreach ($response['enrollments'] as $e) {
            if (!is_array($e) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',(string)($e['participant_id']??'')))
                throw new RuntimeException('Invalid contributor ID in study register');
            if (!cal_can_review($u,(string)$e['participant_id'])) continue;
            $enrolled[]=$e;
        }
    }
    $availablePids=[];
    if ($section==='enrollment') {
        foreach ($enrolled as $e) $availablePids[(string)$e['participant_id']]=true;
    } else {
        foreach ($accessible as $r) $availablePids[(string)$r['participant_id']]=true;
    }
    ksort($availablePids);
    $pid=cal_filter_input('pid',80);
    if ($pid==='' || ($pid!=='all' && !isset($availablePids[$pid]))) $pid='all';
    $condition=cal_filter_input('condition',8);
    if (!isset(cal_conditions()[$condition])) $condition='all';
    $review=cal_filter_input('review',12);
    if (!in_array($review,['all','yes','no','unclear','unchecked'],true) || !$historyAvailable) $review='all';
    if ($section==='checks' && $review==='unchecked') $review='all';
    $progress=cal_filter_input('progress',20);
    if (!in_array($progress,['all','recorded','not_recorded','minimum_met'],true)) $progress='all';
    $params=['section'=>$section,'pid'=>$pid,'condition'=>$condition,'review'=>$review,'progress'=>$progress];
    $params=array_intersect_key($params, array_fill_keys($section==='enrollment'?['section','pid','progress']:['section','pid','condition','review'],true));

    $rows=[];
    $conditionRows=[];
    foreach (cal_conditions() as $code=>$title) {
        $conditionRows[$code]=['code'=>$code,'name'=>$title,'clips'=>0,'seconds'=>0.0,'globally_checked'=>0,'my_yes'=>0,'my_no'=>0,'my_unclear'=>0,'my_checked'=>0,'contributors'=>[]];
    }
    if ($section!=='enrollment') {
        foreach ($accessible as $r) {
            $owner=(string)$r['participant_id']; $code=(string)$r['condition_code'];
            if (!isset($conditionRows[$code])) continue;
            $mine=$historyAvailable?(string)($r['my_check']??''):'';
            $checked=in_array($mine,['yes','no','unclear'],true);
            if ($pid!=='all' && $pid!==$owner) continue;
            if ($condition!=='all' && $condition!==$code) continue;
            if ($review==='unchecked' && $checked) continue;
            if (in_array($review,['yes','no','unclear'],true) && $mine!==$review) continue;
            $rows[]=$r;
            $bucket=&$conditionRows[$code];
            $bucket['clips']++;
            $bucket['seconds']+=max(0,(float)($r['duration_s']??0));
            $bucket['globally_checked']+=!empty($r['globally_checked'])?1:0;
            $bucket['contributors'][$owner]=true;
            if ($checked) {$bucket['my_checked']++;$bucket['my_'.$mine]++;}
            unset($bucket);
        }
    }
    $allCount=count($rows);$myCount=0;$seconds=0.0;
    foreach ($conditionRows as $entry) {$myCount+=$entry['my_checked'];$seconds+=$entry['seconds'];}
    $enrollmentRows=[];
    if ($section==='enrollment') {
        foreach ($enrolled as $e) {
            $n=max(0,(int)($e['clips']??0));
            $c=max(0,(int)($e['conditions_started']??0));
            if ($pid!=='all' && $pid!==(string)$e['participant_id']) continue;
            if ($progress==='recorded' && $n===0) continue;
            if ($progress==='not_recorded' && $n>0) continue;
            if ($progress==='minimum_met' && !($n>=30 && $c>=10)) continue;
            $enrollmentRows[]=$e;
        }
    }
    // CSV exports retain the original columns and include all matching rows.
    $export=cal_filter_input('export',16);
    if ($export!=='') {
        $allowed=['conditions'=>'conditions','mychecks'=>'checks','contributors'=>'enrollment'];
        if (!isset($allowed[$export]) || $allowed[$export]!==$section) {http_response_code(403);exit('Report export not authorized');}
        if ($export==='conditions') {
            $data=[];
            foreach ($conditionRows as $b) $data[]=[
                $b['code'],$b['name'],$b['clips'],count($b['contributors']),number_format($b['seconds']/60,2,'.',''),$b['globally_checked'],
                $historyAvailable?$b['my_checked']:'Unavailable',$historyAvailable?$b['my_yes']:'Unavailable',
                $historyAvailable?$b['my_no']:'Unavailable',$historyAvailable?$b['my_unclear']:'Unavailable'];
            cal_report_csv('conditions',['Condition code','Condition name','Clips','Contributors','Minutes','Any reviewer checked','My checked','My yes','My no','My unclear'],$data);
        }
        if ($export==='mychecks') {
            if (!$historyAvailable) {http_response_code(503);exit('Reviewer history unavailable');}
            $data=[];
            foreach ($rows as $r) {
                $outcome=(string)($r['my_check']??'');
                if (!in_array($outcome,['yes','no','unclear'],true)) continue;
                $data[]=[(int)$r['recording_id'],(string)$r['participant_id'],(string)$r['condition_code'],
                    (string)($r['task_type']??''),$outcome,(string)($r['my_checked_at']??'')];
            }
            cal_report_csv('my-latest-checks',['Recording ID','Contributor ID','Condition','Task','My latest check','Checked at UTC (ISO)'],$data);
        }
        $data=[];
        foreach ($enrollmentRows as $e) $data[]=[(string)$e['participant_id'],(string)($e['round']??''),(string)($e['status']??''),
            (int)($e['clips']??0),(int)($e['conditions_started']??0),(int)($e['rerecordings']??0),
            number_format(((float)($e['duration_s']??0))/60,2,'.',''),(int)($e['clips_with_any_check']??0),
            ((int)($e['clips']??0)>=30 && (int)($e['conditions_started']??0)>=10)?'Minimum count/coverage met':'Not yet'];
        cal_report_csv('enrollment-progress',['Contributor ID','Round','Enrollment status','Clips','Conditions started','Re-recordings','Minutes','Clips with any check','10 conditions and 30 clips'],$data);
    }

    $desc=match ($section) {
        'enrollment'=>'Monitor every enrolled trial contributor, including those without recordings.',
        'checks'=>'See the latest independent outcome you submitted for each study recording.',
        default=>'Compare recording coverage and your independent checks across the ten study conditions.',
    };
    $body=page_top(cal_report_title($section),$desc,'RESEARCH · TRIAL REPORTS');
    $body.='<div class="cal-report-view-header"><div class="cal-action-links">';
    if (($u['role']??'')==='admin') $body.='<a class="btn outline" href="calibration-study.php?mode=monitor">Contributor monitoring</a>';
    $body.='<a class="btn outline" href="calibration-study.php">Recording checks</a></div><span class="cal-tag">Study only · independent from production QC</span></div>';
    $body.='<nav class="cal-report-switcher" aria-label="Trial report views">';
    foreach (['conditions'=>'Condition summary','enrollment'=>'Enrollment progress','checks'=>'Latest checks'] as $key=>$label) {
        if ($key==='enrollment' && ($u['role']??'')!=='admin') continue;
        $body.='<a href="'.h(cal_report_url(['section'=>$key])).'"'.($section===$key?' aria-current="page"':'').'>'.h($label).'</a>';
    }
    $body.='</nav>';
    if ($section!=='enrollment') {
        $body.='<div class="cal-report-notice" role="note"><strong>Blind-review safeguard</strong><p>Yes / No / Unclear statistics are limited to your own latest check per recording. Other reviewers’ answers and notes are not exposed. “Any reviewer checked” is a count only, not a final adjudication.</p></div>';
    }
    $body.='<form method="get" action="calibration-study.php" class="cal-report-filters"><input type="hidden" name="mode" value="report"><input type="hidden" name="section" value="'.h($section).'">';
    $pidChoices=['all'=>$section==='enrollment'?'All enrolled contributors':'All accessible contributors'];
    foreach ($availablePids as $key=>$_) $pidChoices[$key]=$key;
    $body.=cal_filter_select('pid',$pid,$pidChoices,'Contributor ID');
    if ($section==='enrollment') {
        $body.=cal_filter_select('progress',$progress,['all'=>'All enrollment progress','recorded'=>'With recordings','not_recorded'=>'Not yet recorded','minimum_met'=>'Recording minimum met'],'Recording progress');
    } else {
        $body.=cal_filter_select('condition',$condition,['all'=>'All 10 conditions']+cal_conditions(),'Condition');
        $answers=['all'=>'All outcomes'];
        if ($historyAvailable) $answers+=['yes'=>'My Yes','no'=>'My No','unclear'=>'My Unclear'];
        if ($historyAvailable && $section==='conditions') $answers['unchecked']='Not checked by me';
        $body.=cal_filter_select('review',$review,$answers,'My latest check');
    }
    $body.='<button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(cal_report_url(['section'=>$section])).'">Reset</a></form>';

    if ($section==='enrollment') {
        $nAll=count($enrollmentRows);$nRecorded=0;$nMinimum=0;$clipTotal=0;
        foreach ($enrollmentRows as $e) {
            $n=max(0,(int)($e['clips']??0));$c=max(0,(int)($e['conditions_started']??0));
            $nRecorded+=(int)($n>0);$nMinimum+=(int)($n>=30 && $c>=10);$clipTotal+=$n;
        }
        $body.='<div class="cal-kpis cal-report-kpis">';
        $body.=cal_kpi('Enrolled contributors',(string)$nAll,null,false,'Matching enrollments');
        $body.=cal_kpi('With recordings',(string)$nRecorded,null,false,'Matching enrollments');
        $body.=cal_kpi('Not yet recorded',(string)($nAll-$nRecorded),null,false,'Matching enrollments');
        $body.=cal_kpi('Study recordings',(string)$clipTotal,null,false,'Matching enrollments');
        $body.='</div>';
        $body.='<section class="cal-report-panel"><div class="cal-report-section-head"><div><h2>Enrollment and recording progress (all enrolled)</h2><p>Source: qc_calibration enrollment register. Contributors with zero recordings remain visible when filters allow. The 10-condition / 30-clip minimum does not itself change enrollment status.</p></div><a class="btn outline" href="'.h(cal_report_url($params).'&export=contributors').'">Export contributor CSV</a></div>';
        $pRequested=max(1,(int)(cal_filter_input('p',7)?:1));$pageSize=25;
        $pages=max(1,(int)ceil($nAll/$pageSize));$page=min($pRequested,$pages);
        $body.='<div class="cal-table-scroll"><table class="cal-table cal-report-table"><thead><tr><th>Contributor</th><th>Round / status</th><th>Clips</th><th>Conditions</th><th>Re-recordings</th><th>Minutes</th><th>Any check</th><th>Recording threshold</th></tr></thead><tbody>';
        foreach (array_slice($enrollmentRows,($page-1)*$pageSize,$pageSize) as $e) {
            $owner=(string)$e['participant_id'];$n=max(0,(int)($e['clips']??0));$c=max(0,(int)($e['conditions_started']??0));$met=$n>=30 && $c>=10;
            $body.='<tr><td><a class="cal-strong-link" href="'.h('calibration-study.php?mode=monitor&pid='.rawurlencode($owner)).'">'.h($owner).'</a></td><td>'.h((string)($e['round']??'')).'<small>'.h((string)($e['status']??'')).'</small></td><td>'.$n.'</td><td>'.$c.' / 10</td><td>'.max(0,(int)($e['rerecordings']??0)).'</td><td>'.number_format(((float)($e['duration_s']??0))/60,2).'</td><td>'.max(0,(int)($e['clips_with_any_check']??0)).'</td><td><span class="cal-status '.($met?'cal-yes':'cal-pending').'">'.($met?'Minimum met':'In progress').'</span></td></tr>';
        }
        if (!$enrollmentRows) $body.='<tr><td colspan="8">No study enrollments match these filters.</td></tr>';
        $body.='</tbody></table></div>'.cal_report_pager($page,$pages,$nAll,$params).'</section>';
    } else {
        $body.='<div class="cal-kpis cal-report-kpis">';
        $body.=cal_kpi('Accessible clips',(string)$allCount,null,false,'Current report filters');
        $body.=cal_kpi('My checks',$historyAvailable?(string)$myCount:'—',null,false,$historyAvailable?'Latest per clip':'History unavailable');
        $body.=cal_kpi('Unchecked by me',$historyAvailable?(string)max(0,$allCount-$myCount):'—',null,false,'Within current filters');
        $body.=cal_kpi('Study audio',number_format($seconds/60,1).' min',null,false,'Current report filters');
        $body.='</div>';
        if ($section==='conditions') {
            $body.='<section class="cal-report-panel"><div class="cal-report-section-head"><div><h2>Condition checking summary</h2><p>Ten study conditions; outcome counts are your own, never other reviewers’ responses.</p></div><a class="btn outline" href="'.h(cal_report_url($params).'&export=conditions').'">Export condition CSV</a></div>';
            $body.='<div class="cal-table-scroll"><table class="cal-table cal-report-table"><thead><tr><th>Condition</th><th>Clips</th><th>Contributors</th><th>Any check</th><th>My Yes</th><th>My No</th><th>My Unclear</th><th>My unchecked</th></tr></thead><tbody>';
            foreach ($conditionRows as $b) {
                $mineRemaining=$historyAvailable?(string)max(0,$b['clips']-$b['my_checked']):'—';
                $body.='<tr><td><a class="cal-strong-link" href="'.h(cal_report_url($params,['condition'=>$b['code']])).'">'.h($b['code'].' — '.$b['name']).'</a></td><td>'.(int)$b['clips'].'</td><td>'.count($b['contributors']).'</td><td>'.(int)$b['globally_checked'].'</td><td>'.($historyAvailable?(int)$b['my_yes']:'—').'</td><td>'.($historyAvailable?(int)$b['my_no']:'—').'</td><td>'.($historyAvailable?(int)$b['my_unclear']:'—').'</td><td>'.$mineRemaining.'</td></tr>';
            }
            $body.='</tbody></table></div></section>';
        } else {
            $body.='<section class="cal-report-panel"><div class="cal-report-section-head"><div><h2>My latest check per recording</h2><p>Read-only history of the latest outcome you submitted for each clip. Previous revisions remain preserved in the append-only database. The latest saved personal note is shown below when note history is available.</p></div>';
            if ($historyAvailable) $body.='<a class="btn outline" href="'.h(cal_report_url($params).'&export=mychecks').'">Export my checks CSV</a>';
            $body.='</div>';
            if (!$historyAvailable) $body.='<p class="cal-muted">Reviewer history is unavailable; results are not assumed to be unchecked.</p>';
            else {
                $mine=[];
                foreach ($rows as $r) if (in_array((string)($r['my_check']??''),['yes','no','unclear'],true)) $mine[]=$r;
                usort($mine,static fn($a,$b)=>strcmp((string)($b['my_checked_at']??''),(string)($a['my_checked_at']??'')) ?: ((int)$b['recording_id']<=>(int)$a['recording_id']));
                $pageSize=25;$total=count($mine);$pages=max(1,(int)ceil($total/$pageSize));
                $pRequested=max(1,(int)(cal_filter_input('p',7)?:1));$page=min($pRequested,$pages);
                $reportPage = array_slice($mine,($page-1)*$pageSize,$pageSize);
                $reportNotes = []; $reportNotesOK = true;
                if ($reportPage && cal_submit_configured()) {
                    try {
                        $reportNotes = cal_my_saved_notes($u,array_map(static fn($r)=>(int)$r['recording_id'],$reportPage));
                    } catch (Throwable $noteError) {
                        error_log('QC personal report notes unavailable: '.get_class($noteError));
                        $reportNotesOK = false;
                    }
                } elseif ($reportPage) $reportNotesOK = false;
                if (!$reportNotesOK) $body.='<p class="cal-muted" role="status">Saved notes are temporarily unavailable. Review results are unaffected.</p>';
                $body.='<div class="cal-table-scroll"><table class="cal-table cal-report-table"><thead><tr><th>Clip</th><th>Contributor</th><th>Condition</th><th>Task</th><th>My result</th><th>My saved note</th><th>Review time (Malawi)</th></tr></thead><tbody>';
                foreach ($reportPage as $r) {
                    $outcome=(string)$r['my_check'];$code=(string)$r['condition_code'];
                    $savedText=$reportNotesOK ? (string)($reportNotes[(int)$r['recording_id']]['note'] ?? '') : '';
                    $savedLabel=$reportNotesOK ? ($savedText!==''?$savedText:'—') : 'Unavailable';
                    $body.='<tr><td>#'.(int)$r['recording_id'].'</td><td>'.h((string)$r['participant_id']).'</td><td>'.h($code.' — '.cal_condition_name($code)).'</td><td>'.h(cal_task_name((string)($r['task_type']??''))).'</td><td><span class="cal-status cal-'.h($outcome).'">'.h(strtoupper($outcome)).'</span></td><td>'.h($savedLabel).'</td><td>'.h((string)(!empty($r['my_checked_at'])?date_ml((string)$r['my_checked_at']):'—')).'</td></tr>';
                }
                if (!$mine) $body.='<tr><td colspan="7">You have no recorded checks matching these filters.</td></tr>';
                $body.='</tbody></table></div>'.cal_report_pager($page,$pages,$total,$params);
            }
            $body.='</section>';
        }
    }
    $body.='<p class="cal-help">Reports use authorized QC Calibration Trial data only. CSV files download to your browser and are not stored on Hostinger. No production recordings or ordinary QC decisions are modified.</p>';
    cal_render_page($body,$u);
}

try {
    $u = require_user();
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    if (!in_array($u['role'], ['admin','supervisor'], true)) { http_response_code(403); exit('Access denied'); }
    $reviewer = 'dashboard-user:'.(int)$u['id'];
    if (isset($_GET['audio'])) cal_stream_audio($u, max(0, (int)$_GET['audio']));
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if (!in_array($method, ['GET','POST'], true)) { http_response_code(405); exit('Method not allowed'); }
    if (($_GET['mode'] ?? '') === 'qc_admin') {
        if ($u['role']!=='admin') { http_response_code(403); exit('Administrator access required'); }
        if ($method==='POST') {
            try { cal90_post_admin($u); }
            catch (Throwable $allocationError) {
                error_log('QC trial admin action rejected: '.get_class($allocationError).' '. $allocationError->getMessage());
                notify('error','QC allocation was not changed. '. $allocationError->getMessage());
                header('Location: calibration-study.php?mode=qc_admin&tab=allocations',true,303);
                exit;
            }
        }
        cal90_render_admin($u);
    }

    // Preserve the selected contributor and condition on successful submission.
    // Only whitelisted query parameters are retained, never arbitrary redirects.
    $backParams = [
        'status' => cal_filter_input('status', 15),
        'pid' => cal_filter_input('pid'),
        'condition' => cal_filter_input('condition', 8),
        'task' => cal_filter_input('task', 80),
        'q' => cal_filter_input('q', 80),
        'sort' => cal_filter_input('sort', 12),
        'p' => max(1, (int)(cal_filter_input('p', 6) ?: 1)),
    ];
    if (cal_filter_input('mode',15)==='report' && $method==='POST') { http_response_code(405); exit('Reports are read only'); }
    if ($method === 'POST') {
        check_csrf();
        $id = filter_var($_POST['recording_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $answer = (string)($_POST['as_intended'] ?? '');
        $note = trim((string)($_POST['note'] ?? ''));
        $op = strtolower(trim((string)($_POST['operation_key'] ?? '')));
        if ($id === false || !in_array($answer, ['yes','no','unclear'], true)
            || strlen($note) > 500
            || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $op)) {
            throw new RuntimeException('Invalid study check. Refresh the page.');
        }
        if (preg_match('/(?:\+?265|0)[0-9\s-]{8,14}/', $note)) throw new RuntimeException('Do not enter phone numbers in study notes');
        cal_clip_access($u, (int)$id);
        $submitted = ['recording_id'=>(int)$id, 'as_intended'=>$answer,
                      'note'=>$note===''?null:$note, 'reviewer'=>$reviewer, 'operation_key'=>$op];
        $pending = $_SESSION['calibration_retry'] ?? null;
        $back = cal_url(false, $backParams);
        if (is_array($pending) && ($pending['reviewer'] ?? null) === $reviewer) {
            if ($pending !== $submitted) {
                notify('error', 'First retry or resolve the unconfirmed check; a new check has not been sent.');
                header('Location: '.$back, true, 303); exit;
            }
            $retry = $pending;
        } else {
            $retry = $submitted;
            $_SESSION['calibration_retry'] = $retry;
        }
        try {
            cal_save_with_recovery($retry, is_array($pending) && ($pending['reviewer'] ?? null) === $reviewer);
            unset($_SESSION['calibration_retry']);
            notify('success', 'Study check saved and confirmed.');
            header('Location: '.$back, true, 303);
        } catch (Throwable $submitError) {
            // Do not clear the session, invent success, or allow a second key yet.
            error_log('Calibration check confirmation still pending: '.get_class($submitError).' '.$submitError->getMessage());
            notify('error', 'Submission not yet confirmed. Use Safely retry check to verify the original operation; no new check has been sent.');
            header('Location: '.$back, true, 303);
        }
        exit;
    }

    $raw = cal_api('/v1/supervision/calibration/clips?'.http_build_query([
        'reviewer'=>$reviewer, 'limit'=>2000, 'offset'=>0, 'status'=>'all', 'task'=>'all',
    ], '', '&', PHP_QUERY_RFC3986));
    $items = $raw['items'] ?? null;
    if (!is_array($items) || count($items)>2000 || !isset($raw['study_total'])) {
        throw new RuntimeException('Unexpected study inventory response');
    }
    $allAccessible = [];
    foreach ($items as $r) {
        if (!is_array($r) || !isset($r['recording_id'],$r['participant_id'],$r['condition_code'])
            || !is_numeric($r['recording_id']) || (int)$r['recording_id']<1
            || !isset(cal_conditions()[(string)$r['condition_code']])
            || !cal90_can_clip($u, $r)) continue;
        $allAccessible[] = $r;
    }
    $historyAvailable = !empty($raw['history_available']);
    $writeReady = !empty($raw['checks_enabled']) && cal_submit_configured();
    $monitor = $u['role']==='admin' && cal_filter_input('mode', 15)==='monitor';
    $conditions = cal_conditions();
    $counts = array_fill_keys(array_keys($conditions),0);
    $participants = []; $tasks = []; $clipMap = [];
    foreach ($allAccessible as $r) {
        $code=(string)$r['condition_code']; $pid=(string)$r['participant_id'];
        $counts[$code]++;
        $participants[$pid]=true;
        $task=(string)($r['task_type'] ?? '');
        if ($task !== '' && preg_match('/^[a-z0-9_-]{1,80}$/D',$task)) $tasks[$task]=cal_task_name($task);
        $enrollment = (int)($r['enrollment_id'] ?? 0);
        $bucket = &$clipMap[$enrollment][$code];
        if (!is_array($bucket ?? null)) $bucket=['clips'=>0,'seconds'=>0.0,'checked'=>0];
        $bucket['clips']++;
        $bucket['seconds'] += max(0,(float)($r['duration_s'] ?? 0));
        if (!empty($r['globally_checked'])) $bucket['checked']++;
        unset($bucket);
    }
    ksort($participants); ksort($tasks);
    $condition = cal_filter_input('condition', 8);
    if ($condition !== 'all' && !isset($conditions[$condition])) $condition = 'all';
    $pid = cal_filter_input('pid',80);
    if ($pid !== 'all' && $pid !== '' && !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$pid)) $pid='all';
    if ($pid === '') $pid='all';
    $task = cal_filter_input('task',80);
    if ($task !== 'all' && !isset($tasks[$task])) $task='all';
    $sort = cal_filter_input('sort',12);
    if (!in_array($sort, ['default','newest','oldest','id'],true)) $sort='default';
    $status = cal_filter_input('status',15);
    if (!in_array($status, ['all','unchecked','checked'],true) || !$historyAvailable) $status='all';
    $search = cal_filter_input('q',80);
    $reviewParams=['status'=>$status,'pid'=>$pid,'condition'=>$condition,'task'=>$task,'q'=>$search,'sort'=>$sort];
    if (cal_filter_input('mode',15)==='report') {
        cal_render_report($u,$allAccessible,$raw,$historyAvailable);
    }

    $body=page_top($monitor?'Calibration study monitoring':'Trial-study recording checks',
        $monitor?'Review study enrollment and recording progress by contributor and condition.'
                :'Listen to study clips by condition and contributor, then submit an independent check.',
        'RESEARCH · AUDIO CALIBRATION');
    $body.='<div class="cal-actions">';
    if ($u['role']==='admin') $body.=$monitor
        ? '<a class="btn primary" href="calibration-study.php?status=all">Open recording checks</a>'
        : '<a class="btn outline" href="calibration-study.php?mode=monitor">Contributor monitoring</a>';
    $body.='<div class="cal-action-links"><a class="btn outline" href="calibration-study.php?mode=report">Trial reports</a><span class="cal-tag">'.($monitor?'Enrollment monitoring · read only':'Condition-guided · independent checks').'</span></div></div>';

    if ($monitor) {
        // The gateway fetches enrollments even for participants who have no clips.
        $response=cal_api('/v1/supervision/calibration/enrollments');
        if (($response['study']??'')!=='qc_calibration' || !is_array($response['enrollments']??null)
            || count($response['enrollments'])>5000) throw new RuntimeException('Unexpected calibration enrollment register');
        $enrolled=[]; $allPids=[]; $rounds=[];
        foreach ($response['enrollments'] as $entry) {
            if (!is_array($entry) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',(string)($entry['participant_id']??''))
                || !in_array($entry['status']??'', ['active','paused','completed','withdrawn'],true)
                || !is_numeric($entry['clips']??null) || (int)$entry['clips']<0) throw new RuntimeException('Invalid enrollment data');
            if (!cal_can_review($u,(string)$entry['participant_id'])) continue;
            $enrolled[]=$entry; $allPids[(string)$entry['participant_id']]=true;
            $round=(string)($entry['round']??'');
            if ($round!=='' && preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$round)) $rounds[$round]=$round;
        }
        ksort($allPids);ksort($rounds);
        $progress=cal_filter_input('progress',15);
        if (!in_array($progress,['all','with','without'],true)) $progress='all';
        $state=cal_filter_input('state',15);
        if (!in_array($state,['all','active','paused','completed','withdrawn'],true)) $state='all';
        $round=cal_filter_input('round',80);
        if ($round!=='all' && !isset($rounds[$round])) $round='all';
        $monSort=cal_filter_input('sort',12);
        if (!in_array($monSort,['id','most','least'],true)) $monSort='id';
        $monParams=['progress'=>$progress,'pid'=>$pid,'condition'=>$condition,'state'=>$state,'round'=>$round,'sort'=>$monSort];
        $totalPeople=count($allPids);$withPids=[];$globalClips=0;
        foreach ($enrolled as $e) {
            $globalClips+=(int)$e['clips'];
            if ((int)$e['clips']>0) $withPids[(string)$e['participant_id']]=true;
        }
        $body.='<div class="cal-kpis">';
        $body.=cal_kpi('Enrolled contributors',(string)$totalPeople,cal_url(true,$monParams,['progress'=>'all','pid'=>'all','condition'=>'all','state'=>'all','round'=>'all','p'=>1],'results'),$progress==='all');
        $body.=cal_kpi('With recordings',(string)count($withPids),cal_url(true,$monParams,['progress'=>'with','pid'=>'all','condition'=>'all','state'=>'all','round'=>'all','p'=>1],'results'),$progress==='with');
        $body.=cal_kpi('Not yet recorded',(string)($totalPeople-count($withPids)),cal_url(true,$monParams,['progress'=>'without','pid'=>'all','condition'=>'all','state'=>'all','round'=>'all','p'=>1],'results'),$progress==='without');
        $body.=cal_kpi('Study recordings',(string)$globalClips,cal_url(false,['status'=>'all'],[],'results'),false,'Open the recordings table');
        $body.='</div>';
        $body.=cal_condition_bar($condition,$counts,true,$monParams);
        $body.='<form class="cal-filters cal-filters-compact" method="get" action="calibration-study.php" id="study-filters"><input type="hidden" name="mode" value="monitor"><input type="hidden" name="condition" value="'.h($condition).'">';
        $pidChoices=['all'=>'All contributors']; foreach ($allPids as $key=>$_) $pidChoices[$key]=$key;
        $body.='<div class="cal-filter-main">';
        $body.=cal_filter_select('pid',$pid,$pidChoices,'Contributor ID');
        $body.=cal_filter_select('progress',$progress,['all'=>'All enrolled','with'=>'With recordings','without'=>'Not yet recorded'],'Recording progress');
        $body.='<div class="cal-filter-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="calibration-study.php?mode=monitor#contributors">Reset</a></div></div>';
        $advancedOn=($state!=='all' || $round!=='all' || $monSort!=='id');
        $body.='<details class="cal-advanced"'.($advancedOn?' open':'').'><summary>Advanced filters'.($advancedOn?' · active':'').'</summary><div class="cal-advanced-fields">';
        $body.=cal_filter_select('state',$state,['all'=>'All statuses','active'=>'Active','paused'=>'Paused','completed'=>'Completed','withdrawn'=>'Withdrawn'],'Enrollment status');
        $body.=cal_filter_select('round',$round,['all'=>'All rounds']+$rounds,'Study round');
        $body.=cal_filter_select('sort',$monSort,['id'=>'Contributor ID','most'=>'Most recordings','least'=>'Fewest recordings'],'Sort by');
        $body.='</div></details></form>';
        $body.=cal_applied_filters(true,$monParams,['pid'=>$pid!=='all'?'Contributor '.$pid:'','condition'=>$condition!=='all'?($condition.' — '.$conditions[$condition]):'','progress'=>$progress==='with'?'With recordings':($progress==='without'?'Not recorded':''),'state'=>$state!=='all'?'Status '.$state:'','round'=>$round!=='all'?'Round '.$round:'','sort'=>$monSort!=='id'?'Sort '.$monSort:'']);
        $filtered=[];
        foreach ($enrolled as $e) {
            $epid=(string)$e['participant_id'];$eid=(int)($e['enrollment_id']??0);
            $conditionStat=$condition==='all'?null:($clipMap[$eid][$condition]??null);
            if ($pid!=='all' && $pid!==$epid) continue;
            if ($progress==='with' && (int)$e['clips']===0) continue;
            if ($progress==='without' && (int)$e['clips']>0) continue;
            if ($state!=='all' && $state!==(string)$e['status']) continue;
            if ($round!=='all' && $round!==(string)$e['round']) continue;
            if ($condition!=='all' && !$conditionStat) continue;
            $filtered[]=$e;
        }
        usort($filtered,static function($a,$b)use($monSort){
            if ($monSort==='most') return ((int)$b['clips']<=>(int)$a['clips']) ?: strcmp((string)$a['participant_id'],(string)$b['participant_id']);
            if ($monSort==='least') return ((int)$a['clips']<=>(int)$b['clips']) ?: strcmp((string)$a['participant_id'],(string)$b['participant_id']);
            return strcmp((string)$a['participant_id'],(string)$b['participant_id']) ?: ((int)$a['enrollment_id']<=>(int)$b['enrollment_id']);
        });
        $pages=max(1,(int)ceil(count($filtered)/25));$p=min($pages,max(1,(int)(cal_filter_input('p',6)?:1)));
        $visible=array_slice($filtered,($p-1)*25,25);
        $body.='<div class="cal-table-header" id="contributors"><strong>Enrolled contributor records</strong><span>'.count($filtered).' matching enrollments · Page '.$p.' of '.$pages.'</span></div>';
        if ($condition!=='all') $body.='<p class="cal-filter-summary">Showing recordings under <strong>'.h($condition.' — '.$conditions[$condition]).'</strong>. Only contributors with matching recordings appear.</p>';
        $body.='<div class="cal-table-scroll"><table class="cal-table cal-monitor-table"><thead><tr><th>Contributor ID</th><th>Round / status</th><th>Conditions recorded</th><th>Recordings</th><th>Total audio</th><th>Any check</th><th>Awaiting check</th><th>Review</th></tr></thead><tbody>';
        foreach ($visible as $e) {
            $eid=(int)$e['enrollment_id'];$epid=(string)$e['participant_id'];$group=$clipMap[$eid]??[];
            if ($condition==='all') {
                $clips=(int)$e['clips']; $seconds=(float)($e['duration_s']??0);
                $checked=(int)($e['clips_with_any_check']??0);
            } else {
                $x=$group[$condition]??[];$clips=(int)($x['clips']??0);
                $seconds=(float)($x['seconds']??0);$checked=(int)($x['checked']??0);
            }
            $checked=min($clips,max(0,$checked));
            $baseClipParams=['status'=>'all','pid'=>$epid,'condition'=>$condition];
            $conditionLinks=[];
            foreach ($conditions as $code=>$name) {
                $count=(int)($group[$code]['clips']??0);
                if ($count<1) continue;
                $conditionLinks[]='<a class="cal-condition-mini" href="'.h(cal_url(false,$baseClipParams,['condition'=>$code],'results')).'" title="'.h($name).'">'.h($code.' · '.$name).' <b>'.$count.'</b></a>';
            }
            $entryConditions='<span class="cal-muted">Not started</span>';
            if ($conditionLinks) {
                $entryConditions=implode('',array_slice($conditionLinks,0,2));
                if (count($conditionLinks)>2) $entryConditions.='<details class="cal-mini-more"><summary>+'.(count($conditionLinks)-2).' more</summary><div class="cal-mini-hidden">'.implode('',array_slice($conditionLinks,2)).'</div></details>';
            }
            $body.='<tr><td><a class="cal-strong-link" href="'.h(cal_url(false,$baseClipParams,[],'results')).'">'.h($epid).'</a><small>Enrolled '.h(!empty($e['enrolled_at'])?date_ml((string)$e['enrolled_at'],false):'—').'</small></td>';
            $body.='<td>'.h((string)($e['round']??'—')).'<small>'.h(ucfirst((string)$e['status'])).'</small></td>';
            $body.='<td><div class="cal-mini-wrap">'.$entryConditions.'</div></td>';
            $body.='<td><strong>'.$clips.'</strong></td><td>'.number_format($seconds/60,2).' min</td><td>'.$checked.'</td><td>'.($clips-$checked).'</td>';
            $body.='<td>'.($clips>0?'<a class="cal-view-link" href="'.h(cal_url(false,$baseClipParams,[],'results')).'">Review audio →</a>':'<span class="cal-muted">No clips yet</span>').'</td></tr>';
        }
        if (!$visible) $body.='<tr><td colspan="8" class="cal-empty">No enrollment records match these filters. <a href="calibration-study.php?mode=monitor#contributors">Clear filters</a>.</td></tr>';
        $body.='</tbody></table></div>';
        $body.='<div class="cal-pages"><span>Showing '.count($visible).' of '.count($filtered).' enrollments</span><div>';
        if ($p>1) $body.='<a class="btn outline" href="'.h(cal_url(true,$monParams,['p'=>$p-1],'results')).'">Previous</a> ';
        if ($p<$pages) $body.='<a class="btn outline" href="'.h(cal_url(true,$monParams,['p'=>$p+1],'results')).'">Next</a>';
        $body.='</div></div><p class="cal-help">Enrollment status is sourced from <code>enrollments</code>. Recording conditions and audio counts come from <code>calibration_review_clips</code>. “Any check” means at least one check exists; it does not imply all three independent reviewers have checked a clip.</p>';
        cal_render_page($body,$u);
    }

    $myTotal=$historyAvailable?count(array_filter($allAccessible,static fn($r)=>!empty($r['my_check']))):null;
    $myUnchecked=$historyAvailable?count($allAccessible)-$myTotal:null;
    $seconds=array_sum(array_map(static fn($r)=>(float)($r['duration_s']??0),$allAccessible));
    $body.='<div class="cal-kpis">';
    $body.=cal_kpi('Accessible study clips',(string)count($allAccessible),cal_url(false,$reviewParams,['status'=>'all','pid'=>'all','condition'=>'all','task'=>'all','q'=>'','p'=>1],'results'),$status==='all');
    $body.=cal_kpi('Your checks',$historyAvailable?(string)$myTotal:'—',$historyAvailable?cal_url(false,$reviewParams,['status'=>'checked','pid'=>'all','condition'=>'all','task'=>'all','q'=>'','p'=>1],'results'):null,$status==='checked',$historyAvailable?'':'History unavailable');
    $body.=cal_kpi('Still to check',$historyAvailable?(string)$myUnchecked:'—',$historyAvailable?cal_url(false,$reviewParams,['status'=>'unchecked','pid'=>'all','condition'=>'all','task'=>'all','q'=>'','p'=>1],'results'):null,$status==='unchecked',$historyAvailable?'':'History unavailable');
    $body.=cal_kpi('Accessible audio',number_format($seconds/60,1).' min',cal_url(false,$reviewParams,['status'=>'all','pid'=>'all','condition'=>'all','task'=>'all','q'=>'','p'=>1],'results'));
    $body.='</div>';
    if (!$writeReady || !$historyAvailable) {
        $readOnlyMessage = !$writeReady
            ? 'Audio and monitoring are available. Check submissions are currently disabled.'
            : 'Reviewer history is temporarily unavailable.';
        if (!$historyAvailable) $readOnlyMessage .= ' Personal check totals are hidden until history can be verified.';
        $body.='<div class="cal-readonly-notice" role="status"><span class="cal-info-icon" aria-hidden="true">i</span><div><strong>Study review status</strong><p>'.h($readOnlyMessage).'</p></div></div>';
    }
    if (isset($_SESSION['calibration_retry']) && ($_SESSION['calibration_retry']['reviewer']??'')!==$reviewer) unset($_SESSION['calibration_retry']);
    if (isset($_SESSION['calibration_retry'])) {
        $retry=$_SESSION['calibration_retry'];
        $body.='<div class="cal-retry" role="status"><strong>Previous check needs confirmation</strong><p>We will safely retry the exact saved operation once. The existing DigitalOcean writer prevents duplicate reviews. If it remains unconfirmed, use the button to retry when the service is available.</p>';
        $body.='<form id="cal-replay-pending" method="post" action="'.h(cal_url(false,$reviewParams)).'">'.csrf_input();
        foreach (['recording_id','as_intended','note','operation_key'] as $key) $body.='<input type="hidden" name="'.h($key).'" value="'.h((string)($retry[$key]??'')).'">';
        $body.='<button class="btn primary" type="submit"'.(!$writeReady?' disabled':'').'>Safely retry previous check</button></form></div>';
        // Browser-initiated POST (not a mutation during GET), once per operation key.
        // sessionStorage prevents a redirect loop if the service remains unavailable.
        if ($writeReady && is_string($retry['operation_key']??null) && preg_match('/^[a-f0-9-]{36}$/D',$retry['operation_key'])) {
            $body.='<script>document.addEventListener("DOMContentLoaded",function(){try{var f=document.getElementById("cal-replay-pending");if(!f)return;var k="masakhane_qc_replayed_"+f.elements["operation_key"].value;if(sessionStorage.getItem(k))return;sessionStorage.setItem(k,"1");f.requestSubmit();}catch(e){}});</script>';
        }
    }

    $body.=cal_condition_bar($condition,$counts,false,$reviewParams);
    $body.='<form class="cal-filters cal-filters-compact" method="get" action="calibration-study.php" id="study-filters"><input type="hidden" name="condition" value="'.h($condition).'">';
    $pidOptions=['all'=>'All contributors']; foreach ($participants as $key=>$_) $pidOptions[$key]=$key;
    $body.='<div class="cal-filter-main">';
    $body.=cal_filter_select('pid',$pid,$pidOptions,'Contributor ID');
    $body.='<label>Recording ID<input type="search" name="q" maxlength="80" value="'.h($search).'" placeholder="e.g. 1152" inputmode="numeric"></label>';
    $statusOptions=['all'=>'All accessible'];
    if ($historyAvailable) $statusOptions+=['unchecked'=>'Not checked by me','checked'=>'Checked by me'];
    if ($historyAvailable) $body.=cal_filter_select('status',$status,$statusOptions,'My review status');
    else $body.='<input type="hidden" name="status" value="all">';
    $body.='<div class="cal-filter-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="calibration-study.php?status=all#recordings">Reset</a></div></div>';
    $advancedOn=($task!=='all'||$sort!=='default');
    $body.='<details class="cal-advanced"'.($advancedOn?' open':'').'><summary>Advanced filters'.($advancedOn?' · active':'').'</summary><div class="cal-advanced-fields">';
    $body.=cal_filter_select('task',$task,['all'=>'All tasks']+$tasks,'Task type');
    $body.=cal_filter_select('sort',$sort,['default'=>'Reviewer order','newest'=>'Newest first','oldest'=>'Oldest first','id'=>'Recording ID'],'Sort by');
    $body.='</div></details></form>';
    $body.=cal_applied_filters(false,$reviewParams,['pid'=>$pid!=='all'?'Contributor '.$pid:'','condition'=>$condition!=='all'?($condition.' — '.$conditions[$condition]):'','task'=>$task!=='all'?'Task '.cal_task_name($task):'','status'=>$status!=='all'?'Review status '.$status:'','q'=>$search!==''?'Clip '.$search:'','sort'=>$sort!=='default'?'Sort '.$sort:'']);

    $filtered=[];
    foreach ($allAccessible as $r) {
        if ($pid!=='all' && $pid!==(string)$r['participant_id']) continue;
        if ($condition!=='all' && $condition!==(string)$r['condition_code']) continue;
        if ($task!=='all' && $task!==(string)($r['task_type']??'')) continue;
        if ($status==='checked' && empty($r['my_check'])) continue;
        if ($status==='unchecked' && !empty($r['my_check'])) continue;
        if ($search!=='' && stripos((string)$r['recording_id'],$search)===false) continue;
        $filtered[]=$r;
    }
    if ($sort!=='default') usort($filtered,static function($a,$b)use($sort){
        if ($sort==='id') return (int)$a['recording_id']<=>(int)$b['recording_id'];
        $left=(string)($a['created_at']??'');$right=(string)($b['created_at']??'');
        return ($sort==='newest'?strcmp($right,$left):strcmp($left,$right)) ?: ((int)$a['recording_id']<=>(int)$b['recording_id']);
    });
    $pageSize = 12;
    $pages=max(1,(int)ceil(count($filtered)/$pageSize));$p=min($pages,max(1,(int)(cal_filter_input('p',6)?:1)));
    $display=array_slice($filtered,($p-1)*$pageSize,$pageSize);
    // V89: Read personal saved notes for ONLY this already authorized page.
    // New check rows never leak anyone else's notes or scores.
    $savedNotes = []; $savedNotesAvailable = true;
    if ($historyAvailable && $writeReady && $display) {
        try {
            $savedNotes = cal_my_saved_notes($u,array_map(static fn($r)=>(int)$r['recording_id'],$display));
            foreach ($display as $r) {
                if (!empty($r['my_check']) && !isset($savedNotes[(int)$r['recording_id']]))
                    throw new RuntimeException('Missing saved personal review');
                if (isset($savedNotes[(int)$r['recording_id']]) &&
                    $savedNotes[(int)$r['recording_id']]['as_intended'] !== ($r['my_check'] ?? null))
                    throw new RuntimeException('Saved personal review mismatch');
            }
        } catch (Throwable $noteError) {
            error_log('QC saved note retrieval unavailable: '.get_class($noteError));
            $savedNotesAvailable = false;
            $savedNotes = [];
        }
    } elseif ($display) $savedNotesAvailable = false;
    // V27: preserve only the current page's already-authorized study clip IDs
    // in the authenticated server-side session. No audio bytes or credentials
    // are stored, and unrelated production records can never enter this map.
    $authorizedPageClips = [];
    foreach ($display as $r) {
        $clipId = (int)($r['recording_id'] ?? 0);
        $clipPid = (string)($r['participant_id'] ?? '');
        if ($clipId > 0 && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $clipPid)) {
            $authorizedPageClips[$clipId] = $clipPid;
        }
    }
    $_SESSION['calibration_audio_v27'] = [
        'user_id' => (int)$u['id'],
        'expires_at' => time() + 900,
        'clips' => $authorizedPageClips,
    ];
    if (!$savedNotesAvailable && $display) $body.='<div class="cal-readonly-notice" role="status"><strong>Saved notes temporarily unavailable</strong><p>Existing checks remain intact. Editing an already completed check is paused until personal notes can be loaded. Unchecked clips may still be reviewed.</p></div>';
    $body.='<div class="cal-table-header" id="recordings"><strong>Recording checks</strong><span>'.count($filtered).' matching clips · Page '.$p.' of '.$pages.'</span></div>';
    if ($condition!=='all' || $pid!=='all') $body.='<p class="cal-filter-summary">'.($condition!=='all'?'<strong>'.h($condition.' — '.$conditions[$condition]).'</strong>':'All conditions').($pid!=='all'?' · Contributor <strong>'.h($pid).'</strong>':'').'</p>';
    $body.='<div class="cal-table-scroll"><table class="cal-table cal-review-table"><thead><tr><th>Recording / date</th><th>Contributor</th><th>Condition / task</th><th>Listen</th><th>My check</th><th>Submit check</th></tr></thead><tbody>';
    foreach ($display as $rowIndex => $r) {
        $id=(int)$r['recording_id'];$code=(string)$r['condition_code'];
        $mine=(string)($r['my_check']??'');$stamp=!empty($r['created_at'])?date_ml((string)$r['created_at']):'—';
        $personalNote=(string)($savedNotes[$id]['note']??'');
        $personalNoteSaved=isset($savedNotes[$id]);
        $personalNoteTime=$personalNoteSaved && $savedNotes[$id]['checked_at']!==''
            ? date_ml($savedNotes[$id]['checked_at']) : '';
        $duration=isset($r['duration_s'])?number_format((float)$r['duration_s'],1).' s':'—';
        $op=cal_uuid_v4();
        $body.='<tr><td data-label="Recording"><strong>Clip #'.$id.'</strong><small>'.h($stamp).' · Attempt '.max(1,(int)($r['attempt']??1)).'</small></td>';
        $body.='<td data-label="Contributor"><a class="cal-strong-link" href="'.h(cal_url(false,$reviewParams,['pid'=>(string)$r['participant_id'],'p'=>1],'results')).'">'.h((string)$r['participant_id']).'</a></td>';
        $body.='<td data-label="Condition / task"><a class="cal-condition-badge" href="'.h(cal_url(false,$reviewParams,['condition'=>$code,'p'=>1],'results')).'"><b>'.h($code).'</b><span>'.h(cal_condition_name($code)).'</span></a><small>'.h(cal_task_name((string)($r['task_type']??''))).'</small></td>';
        $body.='<td data-label="Listen"><audio controls preload="none" data-calibration-review-audio="v30" aria-label="Playback recording '.$id.'" src="calibration-study.php?audio='.$id.'"></audio><small>'.h($duration).' · <span data-calibration-preload-state>Stream on demand</span></small></td>';
        $body.='<td data-label="My check">'.(!$historyAvailable
            ? '<span class="cal-status cal-pending">History unavailable</span>'
            : ($mine!==''?'<span class="cal-status cal-'.h($mine).'">'.h(strtoupper($mine)).'</span>':'<span class="cal-status cal-pending">Not checked</span>')).'</td>';
        $body.='<td data-label="Submit check"><form method="post" action="'.h(cal_url(false,$reviewParams,['p'=>$p])).'" class="cal-check-form">'.csrf_input().'<input type="hidden" name="recording_id" value="'.$id.'"><input type="hidden" name="operation_key" value="'.h($op).'">';
        $body.='<select name="as_intended" required aria-label="Result for clip '.$id.'"><option value="">Choose result</option><option value="yes"'.($mine==='yes'?' selected':'').'>Yes</option><option value="no"'.($mine==='no'?' selected':'').'>No</option><option value="unclear"'.($mine==='unclear'?' selected':'').'>Unclear</option></select>';
        $body.='<input type="text" name="note" maxlength="500" value="'.h($personalNote).'" placeholder="Note (optional)" aria-label="Optional note for clip '.$id.'">';
        if ($personalNoteSaved) $body.='<small class="cal-personal-note-status">'.($personalNote!==''?'Saved note loaded':'No note saved').' · '.h($personalNoteTime).'</small>';
        $disableSave=(!$writeReady || isset($_SESSION['calibration_retry']) || (!$savedNotesAvailable && $mine!==''));
        $body.='<button class="btn primary" type="submit"'.($disableSave?' disabled':'').'>'.($mine!==''?'Save revision':'Save').'</button></form></td></tr>';
    }
    if (!$display) $body.='<tr><td colspan="6" class="cal-empty">No clips match your filters. <a href="calibration-study.php?status=all#recordings">Clear filters</a>.</td></tr>';
    $body.='</tbody></table></div>';
    $body.='<div class="cal-pages"><span>Showing '.count($display).' of '.count($filtered).' filtered clips</span><div>';
    if ($p>1) $body.='<a class="btn outline" href="'.h(cal_url(false,$reviewParams,['p'=>$p-1],'results')).'">Previous</a> ';
    if ($p<$pages) $body.='<a class="btn outline" href="'.h(cal_url(false,$reviewParams,['p'=>$p+1],'results')).'">Next</a>';
    $body.='</div></div><p class="cal-help">This is condition-guided review: contributor IDs and the intended condition are visible, but other reviewers’ answers remain hidden. Your check is independent. Corrections append a new check and do not alter production QC. Do not include names or telephone numbers in notes.</p>';
    cal_render_page($body,$u);
} catch (Throwable $e) {
    error_log('Calibration study request failed: '.preg_replace('/[^[:print:]]/', '',$e->getMessage()));
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="assets/app.css?v=dark-v24-20261120"><title>Study workspace unavailable</title><link rel="stylesheet" href="assets/masakhane-dark-v24.css?v=dark-v24-20261120"></head><body class="auth-page"><div class="auth-card"><h1>Study workspace unavailable</h1><p>The secure study gateway could not complete this request. Existing QC pages are unaffected.</p><a class="btn outline" href="index.php?page=overview">Back to dashboard</a></div></body></html>';
}
