<?php
declare(strict_types=1);
/**
 * Masakhane Step 13H2 — complete Picture Annotation controller replacement.
 * Handles safe active-claim recovery, backend conflicts and decision drafts.
 * Aligned with the verified DigitalOcean DOMAINS and REASONS allowlists.
 * Preserves allocations, authentication, role isolation, image access,
 * independent checking, and the existing Hostinger write gate state.
 * Does not edit audio QC or change DigitalOcean database/services.
 */

function pr_member_role(array $user): ?string {
    if (($user['role'] ?? '') === 'admin') return 'coordinator';
    if (($user['role'] ?? '') !== 'supervisor' || (int)($user['id'] ?? 0) <= 0) return null;
    // Optional membership table may not have been installed. Never grant access on failure.
    try {
        $role = query('SELECT prompt_role FROM prompt_review_members WHERE supervisor_id=? AND enabled=1',
            [(int)$user['id']])->fetchColumn();
        return in_array($role, ['annotator', 'supervisor'], true) ? (string)$role : null;
    } catch (Throwable $error) {
        error_log('Picture Annotation membership unavailable: '.get_class($error));
        return null;
    }
}
/**
 * A picture-only annotator keeps the restricted picture shell. If the same
 * account is ALSO assigned any enabled text-prompt permission, use the shared
 * dashboard shell so both Picture and Text Annotation remain reachable.
 * Never infer authorization from the account's generic supervisor role.
 */
function pr_has_text_access(array $user): bool {
    if (($user['role'] ?? '') !== 'supervisor' || (int)($user['id'] ?? 0) < 1) return false;
    $private = dirname(__DIR__).'/private';
    $configFile = $private.'/text_review_config.php';
    $rolesFile = $private.'/text_review_roles.php';
    if (!is_file($configFile) || is_link($configFile)) return false;
    try {
        $config = require $configFile;
        if (!is_array($config) || ($config['enabled'] ?? false) !== true) return false;
        $roles = is_array($config['roles'] ?? null) ? $config['roles'] : [];
        if (is_file($rolesFile)) {
            if (is_link($rolesFile)) return false;
            $override = require $rolesFile;
            if (!is_array($override)) return false;
            $roles = $override;
        }
        $entry = $roles[(string)(int)$user['id']] ?? null;
        if (is_string($entry)) return in_array($entry, ['annotator','reviewer','supervisor'], true);
        if (!is_array($entry)) return false;
        foreach (['sentence','starter','creator','supervisor'] as $flag) {
            if (($entry[$flag] ?? false) === true) return true;
        }
        return false;
    } catch (Throwable $error) {
        error_log('Picture/text combined access lookup unavailable: '.get_class($error));
        return false;
    }
}
function pr_only(array $user): bool {
    return pr_member_role($user) === 'annotator' && !pr_has_text_access($user);
}
function pr_nav(array $user, string $page): string {
    if (pr_member_role($user) === null) return '';
    return nav_item('prompt_review', 'Picture annotation', 'shield', $page);
}
function pr_config(): array {
    $path = dirname(__DIR__).'/private/prompt_review_config.php';
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Picture Annotation connection has not been configured.');
    $config = require $path;
    if (!is_array($config) || ($config['enabled'] ?? null) !== true)
        throw new RuntimeException('Picture Annotation connection has not been enabled.');
    // The legacy config retains its original read_only key. Actual writable
    // mode requires an INDEPENDENT local root-private approval flag, OFF by default.
    if (!array_key_exists('read_only',$config) || !is_bool($config['read_only']))
        throw new RuntimeException('Picture Annotation private configuration has an invalid read-only setting.');
    $origin = rtrim((string)($config['server_url'] ?? ''), '/');
    // Fixed, verified server; reject accidental relative paths, HTTP and arbitrary destinations.
    if ($origin !== 'https://bot.zazoai.com')
        throw new RuntimeException('Picture Annotation endpoint is not the verified HTTPS host.');
    $token = $config['token'] ?? null;
    if (!is_string($token) || strlen($token) < 48 || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7f]/', $token))
        throw new RuntimeException('Picture Annotation private authentication is incomplete.');
    return ['server_url' => $origin, 'token' => $token];
}
/** Dedicated allocation approval; independently OFF unless explicitly enabled by an operator. */
function pr_allocation_enabled(): bool {
    $path=dirname(__DIR__).'/private/prompt_review_allocation_state.php';
    if(!is_file($path)||is_link($path))return false;
    try{return (static function(string $file):mixed{return require $file;})($path)===true;}
    catch(Throwable $error){error_log('Picture allocation approval unreadable: '.get_class($error));return false;}
}
/** Exact allowlist for all server-side upstream methods and routes. */
function pr_path_allowed(string $method, string $path): bool {
    $id='[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    if($method==='GET'){
        if(preg_match('~^/v1/prompt-review/archive/'.$id.'(?:/media)?$~D',$path))return true;
        if(str_starts_with($path,'/v1/prompt-review/register?')){
            if(strlen($path)>650 || !preg_match('~^/v1/prompt-review/register\?[A-Za-z0-9_=%&.\-]*$~D',$path))return false;
            parse_str(substr($path,strlen('/v1/prompt-review/register?')),$values);
            if(array_diff(array_keys($values),['page','status','category','reviewer_id','date_from','date_to','sort','q']))return false;
            foreach($values as $val){if(!is_string($val)||strlen($val)>120)return false;}
            return true;
        }
        return (bool)preg_match('~^/v1/prompt-review/(?:health|dashboard|payments|allocations|queue(?:\?page=[1-9][0-9]{0,3})?|candidates/'.$id.'(?:/media)?)$~D',$path);
    }
    if($method==='POST'){
        return (bool)preg_match('~^/v1/prompt-review/(?:allocations|claim|decisions|checks/'.$id.')$~D',$path);
    }
    return false;
}
/** No API token or arbitrary destination appears in browser responses. */
function pr_request(array $user, string $method, string $path, ?array $input=null, bool $image=false): mixed {
    $role=pr_member_role($user);
    if($role===null)throw new DomainException('Picture Annotation access has not been assigned.');
    if(!pr_path_allowed($method,$path))throw new LogicException('Picture Annotation endpoint not permitted.');
    if($image !== ($method==='GET' && str_ends_with($path,'/media')))throw new LogicException('Invalid picture response type.');
    if($method==='POST'){
        // Allocations are administrative configuration, not an image decision.
        // Never allow a disabled decision gate to open claim/decision/check endpoints.
        if(str_ends_with($path,'/allocations')){
            if(!pr_allocation_enabled() && !pr_writes_enabled())
                throw new DomainException('Picture batch allocation has not been authorized.');
        }elseif(!pr_writes_enabled())throw new DomainException('Hostinger picture decisions are disabled.');
        if($input===null)throw new LogicException('Missing Picture Annotation request body.');
        if(str_ends_with($path,'/allocations') && $role!=='coordinator')throw new DomainException('Admin access required.');
        if((str_ends_with($path,'/claim')||str_ends_with($path,'/decisions')) && $role!=='annotator')throw new DomainException('Annotator access required.');
        if(str_contains($path,'/checks/') && $role!=='supervisor')throw new DomainException('Independent supervisor access required.');
    }elseif($input!==null){throw new LogicException('Invalid read request.');}
    $config=pr_config();
    if(!extension_loaded('curl'))throw new RuntimeException('Hostinger PHP cURL is unavailable.');
    $headers=[
        'Authorization: Bearer '.$config['token'],
        'X-Prompt-Actor: '.(int)$user['id'],
        'X-Prompt-Role: '.$role,
        'Accept: '.($image?'image/jpeg':'application/json'),
    ];
    $ch=curl_init($config['server_url'].$path);
    if($ch===false)throw new RuntimeException('Picture Annotation HTTPS cannot start.');
    $options=[
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_USERAGENT=>'Masakhane-Picture-Annotation/13F',
    ];
    if($method==='POST'){
        $headers[]='Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER]=$headers;
        $options[CURLOPT_POST]=true;
        $options[CURLOPT_POSTFIELDS]=json_encode($input,JSON_THROW_ON_ERROR);
    }else{$options[CURLOPT_HTTPGET]=true;}
    curl_setopt_array($ch,$options);
    $raw=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $mime=strtolower(trim(explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0]));
    $error=curl_error($ch);
    curl_close($ch);
    if($raw===false){error_log('Picture Annotation connection failure: '.substr($error,0,160));throw new RuntimeException('Picture Annotation service is temporarily unreachable.');}
    if($status===401)throw new RuntimeException('Picture Annotation API authentication rejected.');
    if($status===403)throw new DomainException('DigitalOcean denied this Picture Annotation action. Check membership and allocation.');
    if($status===404)throw new DomainException('Requested picture or review endpoint was not found.');
    if($status===409)throw new DomainException(pr_conflict_message((string)$raw));
    if($status===422)throw new DomainException(pr_validation_message((string)$raw));
    if($status<200||$status>=300)throw new RuntimeException('Picture Annotation backend returned HTTP '.$status.'.');
    if($image){
        if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)||strlen($raw)>6*1024*1024)
            throw new RuntimeException('The original picture is invalid or too large.');
        return ['body'=>$raw,'mime'=>$mime];
    }
    if($status===204||$raw==='')return [];
    if($mime!=='application/json'&&!str_ends_with($mime,'+json'))throw new RuntimeException('Picture Annotation returned an unexpected response format.');
    if(strlen($raw)>2*1024*1024)throw new RuntimeException('Picture Annotation API response exceeds safe size.');
    try{$data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
    catch(JsonException $e){throw new RuntimeException('Picture Annotation returned invalid JSON.',0,$e);}
    if(!is_array($data))throw new RuntimeException('Picture Annotation returned unexpected data.');
    return $data;
}
/** Translate ONLY known backend 409 conditions. Never reveal raw server errors. */
function pr_conflict_message(string $raw): string {
    $default='DigitalOcean reported a review conflict. No new decision was confirmed. Refresh the picture, then use Obtain active claim if needed; do not repeatedly submit the old form.';
    if(strlen($raw)>8192)return $default;
    $data=json_decode($raw,true);
    if(!is_array($data)||!is_string($data['detail']??null))return $default;
    $detail=trim($data['detail']);
    $known=[
        'Claim expired or candidate changed'=>'This picture claim expired or its version changed. No new decision was confirmed. Use Obtain active claim to request an eligible picture, then reopen it before submitting.',
        'No active assignment'=>'Your active picture claim has expired or is no longer assigned to you. No decision was confirmed. Use Obtain active claim to request an eligible picture.',
        'Batch allocation removed'=>'Your picture batch allocation is no longer active. No decision was confirmed. Ask the administrator to check the batch allocation.',
        'Batch not open or source missing'=>'This picture batch is no longer available for decisions. No decision was confirmed. Ask the administrator to check the batch.',
        'Operation key already used with different data'=>'A submission identifier has already been used for different decision details. No new decision was confirmed. Reopen the picture and review its current status.',
        'Conflicting idempotency operation'=>'A decision submission with this identifier has conflicting data. No new decision was confirmed. Reopen the picture before trying again.',
        'Already claimed'=>'This claim is already held. Open the picture again and check its current status.',
    ];
    return $known[$detail]??$default;
}

/** Keep only this signed-in annotator's unsent form choice (not DB state). */
function pr_store_decision_draft(array $user): void {
    if(session_status()!==PHP_SESSION_ACTIVE || pr_member_role($user)!=='annotator')return;
    $id=strtolower((string)($_POST['candidate_id']??''));
    if(!pr_uuid($id))return;
    $decision=(string)($_POST['decision']??'');
    if(!in_array($decision,['approve','reject','flag'],true))return;
    $_SESSION['pr_decision_draft']=[
        'user_id'=>(int)($user['id']??0),'candidate_id'=>$id,'saved_at'=>time(),
        'decision'=>$decision,'domain'=>substr((string)($_POST['domain']??''),0,120),
        'reason'=>substr((string)($_POST['reason']??''),0,120),
        'note'=>substr((string)($_POST['note']??''),0,1200),
    ];
}
function pr_draft_for_picture(array $user,string $id): array {
    if(session_status()!==PHP_SESSION_ACTIVE)return [];
    $draft=$_SESSION['pr_decision_draft']??null;
    if(!is_array($draft))return [];
    if((int)($draft['saved_at']??0)<time()-3600){unset($_SESSION['pr_decision_draft']);return [];}
    if((int)($draft['user_id']??-1)!==(int)($user['id']??0)
       ||!hash_equals((string)($draft['candidate_id']??''),$id))return [];
    return $draft;
}
function pr_clear_decision_draft(array $user,string $id): void {
    if(session_status()!==PHP_SESSION_ACTIVE)return;
    $draft=$_SESSION['pr_decision_draft']??null;
    if(is_array($draft)&&(int)($draft['user_id']??-1)===(int)($user['id']??0)
      &&(string)($draft['candidate_id']??'')===$id)unset($_SESSION['pr_decision_draft']);
}

/** Exact DigitalOcean Picture Review category values (verified 16 Nov 2026). */
function pr_image_domains(): array {
    return [
        'family_relationships_and_community_life' => 'Family, relationships and community life',
        'food_cooking_and_nutrition' => 'Food, cooking and nutrition',
        'health_hygiene_and_wellbeing' => 'Health, hygiene and wellbeing',
        'agriculture_livestock_and_fishing' => 'Agriculture, livestock and fishing',
        'work_trade_and_personal_finance' => 'Work, trade and personal finance',
        'education_and_learning' => 'Education and learning',
        'transport_and_travel' => 'Transport and travel',
        'sport_recreation_and_entertainment' => 'Sport, recreation and entertainment',
        'nature_weather_and_environment' => 'Nature, weather and environment',
        'technology_and_communication' => 'Technology and communication',
        'culture_traditions_and_celebrations' => 'Culture, traditions and celebrations',
        'public_services_and_civic_life' => 'Public services and civic life',
    ];
}

/** Exact DigitalOcean reject reason values. Do not send arbitrary text as reason. */
function pr_rejection_reasons(): array {
    return [
        'text_in_image' => 'Text in image',
        'public_figure_or_political' => 'Public figure or political content',
        'sensitive_situation' => 'Sensitive situation',
        'poor_clarity' => 'Poor image clarity',
        'unsuitable_content' => 'Unsuitable content',
        'duplicate' => 'Duplicate image',
        'implausible_details' => 'Implausible details',
        'other' => 'Other (explain in notes)',
    ];
}

/** Map upstream 422 errors to safe field-specific feedback (never echo raw API data). */
function pr_validation_message(string $raw): string {
    $generic='DigitalOcean rejected the decision. No decision was saved. Refresh the picture and check the category, reason, and current claim.';
    if(strlen($raw)>8192)return $generic;
    $data=json_decode($raw,true);
    if(!is_array($data))return $generic;
    $detail=$data['detail']??null;
    if(is_string($detail)){
        $known=[
            'Domain required'=>'Choose a valid image category before approving. No decision was saved.',
            'Reject requires reason'=>'Choose a rejection reason from the list. No decision was saved.',
            'Flag requires note'=>'Enter at least five characters in the notes when flagging. No decision was saved.',
            'Other requires note'=>'Explain the Other rejection reason in notes. No decision was saved.',
            'Invalid decision'=>'Choose a valid decision (Approve, Reject or Flag). No decision was saved.',
        ];
        if(isset($known[$detail]))return $known[$detail];
    }
    if(is_array($detail)){
        foreach($detail as $problem){
            if(!is_array($problem))continue;
            $loc=$problem['loc']??[];
            if(!is_array($loc))continue;
            $fields=['domain'=>'image category','reason'=>'rejection reason','note'=>'review notes','expected_version'=>'picture version','candidate_id'=>'picture identifier','operation_key'=>'operation identifier','decision'=>'decision'];
            foreach($loc as $segment){
                if(is_string($segment)&&isset($fields[$segment]))
                    return 'DigitalOcean rejected the '.$fields[$segment].'. Refresh the picture and correct this field before submitting again. No decision was saved.';
            }
        }
    }
    return $generic;
}
/** Single-select values are never trusted without server-side allowlist checks. */
function pr_domain_dropdown(mixed $current): string {
    $domains=pr_image_domains();
    $selected=is_string($current)?trim($current):'';
    if(!array_key_exists($selected,$domains))$selected='';
    $html='<select name="domain" id="pr-image-domain" autocomplete="off">'
        .'<option value=""'.($selected===''?' selected':'').'>Select an image category</option>';
    foreach($domains as $slug=>$label){
        $html.='<option value="'.h($slug).'"'.($selected===$slug?' selected':'').'>'.h($label).'</option>';
    }
    return $html.'</select>';
}
function pr_reason_dropdown(mixed $current=null): string {
    $selected=is_string($current)?trim($current):'';
    if(!array_key_exists($selected,pr_rejection_reasons()))$selected='';
    $html='<select name="reason" id="pr-reject-reason" autocomplete="off"><option value=""'.($selected===''?' selected':'').'>Select a rejection reason</option>';
    foreach(pr_rejection_reasons() as $slug=>$label){
        $html.='<option value="'.h($slug).'"'.($selected===$slug?' selected':'').'>'.h($label).'</option>';
    }
    return $html.'</select>';
}

/** Show only fields relevant to the chosen decision, while validating again in PHP. */
function pr_decision_form_script(): string {
    return <<<'HTML'
<script>
(function () {
  'use strict';
  var form = document.getElementById('pr-decision-form');
  if (!form) return;
  var decision = form.querySelector('[name="decision"]');
  var domain = document.getElementById('pr-image-domain');
  var reason = document.getElementById('pr-reject-reason');
  var note = document.getElementById('pr-decision-note');
  var domainRow = document.getElementById('pr-domain-row');
  var reasonRow = document.getElementById('pr-reason-row');
  function sync() {
    var approve = decision.value === 'approve';
    var reject = decision.value === 'reject';
    var flag = decision.value === 'flag';
    domainRow.style.display = approve ? '' : 'none';
    reasonRow.style.display = reject ? '' : 'none';
    domain.required = approve;
    reason.required = reject;
    note.required = flag || (reject && reason.value === 'other');
    note.minLength = flag ? 5 : 0;
    note.placeholder = flag ? 'Describe why this picture requires supervisor attention (at least 5 characters)' :
        (reject && reason.value === 'other' ? 'Explain the reason for rejection' : 'Optional annotation observations');
  }
  decision.addEventListener('change', sync);
  reason.addEventListener('change', sync);
  sync();
})();
</script>
HTML;
}

function pr_uuid(string $id): bool {
    return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $id);
}
/** Browser-size preview only. Original full image is untouched and remains private. */
function pr_resized_preview(array $image): ?array {
    if(!function_exists('getimagesizefromstring') || !function_exists('imagecreatefromstring')
       || !function_exists('imagecreatetruecolor') || !function_exists('imagecopyresampled')
       || !function_exists('imagejpeg'))return null;
    $binary=(string)($image['body']??'');
    $info=@getimagesizefromstring($binary);
    if(!is_array($info)||empty($info[0])||empty($info[1]))return null;
    $w=(int)$info[0];$h=(int)$info[1];
    if($w<1||$h<1||$w*$h>12000000)return null;
    $scale=min(1.0,360/max($w,$h));
    if($scale>=1 && strlen($binary)<65536)return null;
    $src=@imagecreatefromstring($binary);
    if(!$src)return null;
    $nw=max(1,(int)round($w*$scale));$nh=max(1,(int)round($h*$scale));
    $dst=imagecreatetruecolor($nw,$nh);
    if(!$dst){imagedestroy($src);return null;}
    $white=imagecolorallocate($dst,255,255,255);
    imagefilledrectangle($dst,0,0,$nw,$nh,$white);
    imagecopyresampled($dst,$src,0,0,0,0,$nw,$nh,$w,$h);
    ob_start();$success=imagejpeg($dst,null,73);$res=ob_get_clean();
    imagedestroy($src);imagedestroy($dst);
    if(!$success||!is_string($res)||strlen($res)<64||strlen($res)>=strlen($binary))return null;
    return ['body'=>$res,'mime'=>'image/jpeg'];
}

function pr_media(array $user): never {
    if (pr_member_role($user) === null) { http_response_code(403); exit('Access denied'); }
    $id = (string)($_GET['id'] ?? '');
    if (!pr_uuid($id)) { http_response_code(404); exit; }
    try {
        try { $data = pr_request($user,'GET','/v1/prompt-review/candidates/'.$id.'/media',null,true); }
        catch (DomainException $error) {
            if($error->getMessage()!=='Requested picture or review endpoint was not found.')throw $error;
            $data = pr_request($user,'GET','/v1/prompt-review/archive/'.$id.'/media',null,true);
        }
    } catch (Throwable $error) {
        error_log('Picture Annotation media access: '.get_class($error));
        http_response_code(404); exit;
    }
    if((string)($_GET['thumb']??'')==='1')$data=pr_resized_preview($data)??$data;
    header('Content-Type: '.$data['mime']);
    header('Content-Length: '.strlen($data['body']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $data['body']; exit;
}
function pr_card(string $title, string $value): string {
    return '<div class="pr-readonly-metric"><span>'.h($title).'</span><strong>'.h($value).'</strong></div>';
}
function pr_numeric(mixed $value): string {
    return is_numeric($value) ? number_format(max(0, (int)$value)) : '—';
}
/** Annotators use a prompt-only shell, not the recording-QC menu. */
function pr_annotator_layout(string $title, string $content, array $user): never {
    header('Cache-Control: private, no-store');
    $name = h((string)($user['display_name'] ?? 'Annotator'));
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       .'<meta name="color-scheme" content="light dark"><title>'.h($title).' · Speech Quality</title>'
       .'<link rel="stylesheet" href="assets/app.css"><link rel="stylesheet" href="assets/prompt-review.css?v=step13f4-20261116-allocations">'
       .'<link rel="stylesheet" href="assets/prompt-review-readonly.css?v=20261116-12i">'
       .'<link rel="stylesheet" href="assets/prompt-review-register.css?v=11"><link rel="stylesheet" href="assets/context-help-v11.css?v=11"><script defer src="assets/context-help-v11.js?v=11"></script>'
       .'</head><body class="pr-annotator-shell"><div class="shell"><aside class="sidebar" id="sidebar">'
       .'<div class="brand"><span class="brand-square">SQ</span><span><strong>Speech Quality</strong><small>PROMPT ANNOTATION</small></span></div>'
       .'<div class="sidebar-scroller"><p class="menu-caption">WORKSPACE</p><nav>'
       .'<a class="menu-link active" aria-current="page" href="index.php?page=prompt_review">Picture annotation</a></nav></div>'
       .'<div class="sidebar-account"><span>'.$name.'</span></div></aside><div class="main">'
       .'<header class="topbar"><span class="breadcrumbs">Speech Collector / <strong>Picture annotation</strong></span>'
       .'<div class="top-spacer"></div><form method="post" action="index.php?page=logout">'.csrf_input()
       .'<button type="submit" class="btn outline">Sign out</button></form></header>'
       .'<main class="content">'.flash_html().$content.'</main>'
       .'<footer class="footer">Masakhane · Prompt annotation · Africa/Blantyre</footer></div></div></body></html>';
    exit;
}
/** Hostinger-only write gate; defaults to disabled independently of DigitalOcean. */
function pr_writes_enabled(): bool {
    $path = dirname(__DIR__).'/private/prompt_review_write_state.php';
    if (!is_file($path) || is_link($path)) return false;
    try { return (static function(string $file): mixed { return require $file; })($path) === true; }
    catch (Throwable $error) { error_log('Picture Annotation gate unavailable'); return false; }
}
function pr_notice(string $title,string $message): string {
    return '<div class="pr-status"><strong>'.h($title).'</strong><span>'.h($message).'</span></div>';
}
/** Force the versioned module stylesheet to load even when app/view.php has an older query string. */
function pr_style_link(): string {
    return '<link rel="stylesheet" href="assets/prompt-review.css?v=step13f4-20261116-allocations"><link rel="stylesheet" href="assets/prompt-review-register.css?v=11">';
}
function pr_field(string $name, string $value = ''): string {
    return '<input type="hidden" name="'.h($name).'" value="'.h($value).'">';
}
function pr_button_form(string $action, string $label, array $fields, string $class='outline'): string {
    $html='<form method="post" action="'.h(linkto('prompt_review')).'" class="pr-inline-form">'.csrf_input().pr_field('pr_operation',$action);
    foreach ($fields as $key=>$value) $html.=pr_field((string)$key,(string)$value);
    return $html.'<button class="btn '.h($class).'" type="submit">'.h($label).'</button></form>';
}
function pr_actor_members(): array {
    return query("SELECT s.id,s.display_name,s.email,m.prompt_role,m.enabled FROM supervisors s LEFT JOIN prompt_review_members m ON m.supervisor_id=s.id WHERE s.role='supervisor' AND s.active=1 ORDER BY s.display_name,s.id")->fetchAll();
}
function pr_team_panel(array $user, array $dashboard): string {
    if (($user['role']??'')!=='admin') return '';
    $members=pr_actor_members();
    $batches=is_array($dashboard['batches']??null)?$dashboard['batches']:[];
    $html='<section class="panel pr-review-section" id="pr-reviewers"><div class="panel-head"><div><h2>Picture reviewer access</h2><p>Grant Picture Annotation roles separately from audio supervision. A supervisor receives no picture access until explicitly assigned.</p></div></div>';
    $html.='<div class="pr-status"><strong>Independent review</strong><span>Annotators make picture decisions; picture supervisors check decisions independently. Admins coordinate batches and accounts.</span></div>';
    $html.='<p class="pr-muted">Roles are separate from audio supervision. To prepare the workflow, assign different active supervisors as Annotator and Independent supervisor; review writes depend on the existing controlled Hostinger gate.</p>';
    $html.='<div class="pr-table-wrap"><table class="pr-table"><thead><tr><th>Supervisor</th><th>Picture role</th><th>Access</th><th>Update</th></tr></thead><tbody>';
    foreach($members as $m){
        $id=(int)$m['id'];
        $current=(int)($m['enabled']??0)===1?(string)$m['prompt_role']:'none';
        $html.='<tr><td><strong>'.h($m['display_name']).'</strong><br><small>'.h($m['email']).'</small></td><td>'.h(ucfirst($current)).'</td><td>'.($current==='none'?'Not granted':'Granted').'</td>';
        $html.='<td><form method="post" action="'.h(linkto('prompt_review')).'" class="pr-member-form">'.csrf_input().pr_field('pr_operation','member_set').pr_field('supervisor_id',(string)$id)
              .'<label class="sr-only" for="prrole-'.$id.'">Picture role</label><select id="prrole-'.$id.'" name="prompt_role">';
        foreach(['none'=>'No picture access','annotator'=>'Annotator','supervisor'=>'Independent supervisor'] as $value=>$label){
            $html.='<option value="'.h($value).'"'.($current===$value?' selected':'').'>'.h($label).'</option>';
        }
        $html.='</select><button class="btn outline" type="submit">Save</button></form></td></tr>';
    }
    if(!$members)$html.='<tr><td colspan="4">No active supervisor accounts.</td></tr>';
    $html.='</tbody></table></div>';
    if(!pr_allocation_enabled() && !pr_writes_enabled())$html.=pr_notice('Batch allocations are not active','An authorized operator must enable allocation-only setup from Hostinger Terminal before administrators can assign batches. Picture decisions remain disabled.');
    if(pr_allocation_enabled() || pr_writes_enabled()){
        $html.='<div class="pr-manage"><h3>Allocate a picture batch</h3><p>Assign batches without enabling picture decisions. This action writes an allocation in DigitalOcean; it does not approve, reject or claim any picture. Backend permissions are checked again by DigitalOcean.</p>';
        $html.='<form method="post" action="'.h(linkto('prompt_review')).'">'.csrf_input().pr_field('pr_operation','allocate').'<label>Picture reviewer<select name="actor_id" required><option value="">Select reviewer</option>';
        foreach($members as $m){ if((int)($m['enabled']??0)!==1)continue;
            $html.='<option value="'.(int)$m['id'].'">'.h($m['display_name'].' — '.$m['prompt_role']).'</option>';
        }
        $html.='</select></label><label>Batch<select name="batch_id" required><option value="">Select batch</option>';
        foreach($batches as $b){if(!is_array($b)||!isset($b['id']))continue;$batch=(int)$b['id'];if($batch<1)continue;
            $html.='<option value="'.$batch.'">'.h((string)($b['batch_key']??'Batch '.$batch)).'</option>';
        }
        $html.='</select></label><button type="submit" class="btn primary">Allocate batch</button></form></div>';
        try {
            $alloc=pr_request($user,'GET','/v1/prompt-review/allocations');
            $rows=is_array($alloc['allocations']??null)?$alloc['allocations']:[];
            $html.='<p class="pr-muted">Existing active allocations: '.count($rows).' (showing up to the first 100).</p>';
        }catch(Throwable $e){$html.=pr_notice('Allocation status unavailable','The backend declined the allocation list; no change was made.');}
    }
    $html.='</section>';
    return $html;
}
/** Admin-only and local MySQL membership assignment; no automatic enrolment. */
function pr_set_member(array $user): void {
    if(($user['role']??'')!=='admin')throw new DomainException('Only admins can grant picture roles.');
    $id=filter_var($_POST['supervisor_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $role=(string)($_POST['prompt_role']??'');
    if($id===false||!in_array($role,['none','annotator','supervisor'],true))throw new InvalidArgumentException('Invalid member or picture role.');
    $person=query('SELECT id,role,active FROM supervisors WHERE id=?',[(int)$id])->fetch();
    if(!$person || $person['role']!=='supervisor' || (int)$person['active']!==1)throw new DomainException('Only active supervisors can receive picture roles.');
    if($role==='none'){
        query('UPDATE prompt_review_members SET enabled=0 WHERE supervisor_id=?',[$id]);
    }else{
        query('INSERT INTO prompt_review_members (supervisor_id,prompt_role,enabled,assigned_by) VALUES (?,?,1,?) ON DUPLICATE KEY UPDATE prompt_role=VALUES(prompt_role),enabled=1,assigned_by=VALUES(assigned_by),updated_at=CURRENT_TIMESTAMP',[(int)$id,$role,(int)$user['id']]);
    }
    audit('picture_member_update','supervisor',(string)$id,'Picture role: '.$role);
    notify('success','Picture Annotation access updated for the selected supervisor.');
}
/** Forward only reviewed, validated POST bodies; never send credentials to the browser. */
function pr_write_action(array $user): void {
    $role=pr_member_role($user);
    $op=(string)($_POST['pr_operation']??'');
    if($op==='allocate'){
        if(!pr_allocation_enabled() && !pr_writes_enabled())throw new DomainException('Picture batch allocations are disabled in Hostinger.');
    }elseif(!pr_writes_enabled())throw new DomainException('Picture Annotation decisions remain disabled in Hostinger.');
    if($op==='allocate'){
        if($role!=='coordinator'||($user['role']??'')!=='admin')throw new DomainException('Only the admin can allocate picture batches.');
        $batch=filter_var($_POST['batch_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $actor=filter_var($_POST['actor_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($batch===false||$actor===false)throw new InvalidArgumentException('Select a valid batch and reviewer.');
        $match=query("SELECT m.prompt_role FROM prompt_review_members m INNER JOIN supervisors s ON s.id=m.supervisor_id WHERE s.id=? AND s.active=1 AND s.role='supervisor' AND m.enabled=1",[$actor])->fetchColumn();
        if(!in_array($match,['annotator','supervisor'],true))throw new DomainException('Selected reviewer has no enabled picture membership.');
        $reply=pr_request($user,'POST','/v1/prompt-review/allocations',['batch_id'=>(int)$batch,'actor_id'=>(int)$actor,'enabled'=>true]);
        if(isset($reply['ok']) && $reply['ok']===false)throw new DomainException('DigitalOcean did not confirm the picture allocation.');
        audit('picture_batch_allocate','supervisor',(string)$actor,'Batch ID '.(int)$batch);
        notify('success','Picture batch allocation accepted. Ask the assigned annotator to refresh the queue; picture decisions remain disabled.');
        return;
    }
    if($op==='claim'){
        if($role!=='annotator')throw new DomainException('Only assigned annotators can claim picture batches.');
        $batch=filter_var($_POST['batch_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($batch===false)throw new InvalidArgumentException('Invalid batch identifier.');
        $reply=pr_request($user,'POST','/v1/prompt-review/claim',['batch_id'=>(int)$batch]);
        $claimed=is_array($reply)?strtolower((string)($reply['candidate_id']??'')):'';
        if(!pr_uuid($claimed))throw new DomainException('DigitalOcean did not return a confirmed claimed picture. No new claim can be verified.');
        if(session_status()===PHP_SESSION_ACTIVE){
            $_SESSION['pr_claim_result']=['user_id'=>(int)$user['id'],'candidate_id'=>$claimed];
        }
        $preferred=strtolower((string)($_POST['preferred_candidate_id']??''));
        if(pr_uuid($preferred)&&$preferred!==$claimed){
            notify('success','DigitalOcean assigned the next eligible picture (which is different from the one you opened). Inspect the picture before submitting any decision.');
        }else{
            notify('success','DigitalOcean returned an active picture claim. Inspect the opened picture and submit the decision promptly; claims expire after 30 minutes.');
        }
        return;
    }
    if($op==='decide'){
        if($role!=='annotator')throw new DomainException('Only assigned annotators can submit picture decisions.');
        $id=strtolower((string)($_POST['candidate_id']??''));
        $operation=strtolower((string)($_POST['operation_key']??''));
        $decision=(string)($_POST['decision']??'');
        $version=filter_var($_POST['expected_version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $domain=trim((string)($_POST['domain']??''));
        $reason=trim((string)($_POST['reason']??''));
        $note=trim((string)($_POST['note']??''));
        if(!pr_uuid($id)||!pr_uuid($operation)||$version===false||!in_array($decision,['approve','reject','flag'],true)||strlen($note)>1200)
            throw new InvalidArgumentException('Invalid picture decision data. Refresh the picture and try again.');
        if($decision==='approve'){
            if(!array_key_exists($domain,pr_image_domains()))
                throw new InvalidArgumentException('Select a valid image category before approving this picture.');
            $reason='';
        }elseif($decision==='reject'){
            if(!array_key_exists($reason,pr_rejection_reasons()))
                throw new InvalidArgumentException('Select a valid rejection reason from the dropdown.');
            if($reason==='other' && $note==='')
                throw new InvalidArgumentException('Explain the Other rejection reason in Additional notes.');
            $domain='';
        }else{ // flag
            if(strlen($note)<5)
                throw new InvalidArgumentException('Flagging a picture requires at least five characters in Additional notes.');
            $domain='';
            $reason='';
        }
        $response=pr_request($user,'POST','/v1/prompt-review/decisions',[
            'candidate_id'=>$id,'expected_version'=>(int)$version,'operation_key'=>$operation,
            'decision'=>$decision,'domain'=>$domain,'reason'=>$reason,'note'=>$note
        ]);
        if(!is_array($response)||($response['confirmed']??false)!==true)
            throw new DomainException('DigitalOcean did not confirm the picture decision. Refresh the picture to check its current status.');
        pr_clear_decision_draft($user,$id);
        audit('picture_decision','picture',$id,'Submitted '.$decision.' to DigitalOcean');
        return;
    }
    if($op==='check'){
        if($role!=='supervisor')throw new DomainException('Only independent Picture Annotation supervisors can verify decisions.');
        $review=strtolower((string)($_POST['review_id']??''));
        $finding=(string)($_POST['finding']??'');
        $note=trim((string)($_POST['note']??''));
        if(!pr_uuid($review)||!in_array($finding,['approve','reject'],true)||strlen($note)>2000)
            throw new InvalidArgumentException('Invalid independent check.');
        pr_request($user,'POST','/v1/prompt-review/checks/'.$review,[
            'finding'=>$finding,'note'=>$note,
        ]);
        audit('picture_independent_check','picture',$review,'Independent finding '.$finding);
        notify('success','DigitalOcean accepted the independent picture check.');
        return;
    }
    throw new InvalidArgumentException('Unsupported Picture Annotation action.');
}


/** Step13I read-only picture register: status, contributor, category, date and order. */
function pr_i_url(array $filters=[]): string {
    $p=['status'=>'all','list_page'=>1,'view'=>in_array((string)($_GET['view']??'details'),['grid','compact','list','details'],true)?(string)($_GET['view']??'details'):'details'];
    foreach($filters as $k=>$v){
        if(in_array($k,['status','q','category','reviewer_id','date_from','date_to','sort','list_page','view'],true) && is_scalar($v))$p[$k]=(string)$v;
    }
    return linkto('prompt_review',$p).'#pr-picture-list';
}
function pr_i_filters(): array {
    $status=trim((string)($_GET['status']??'all'));
    if(!in_array($status,['all','queued','in_review','pending_checks','approved','rejected','flagged'],true))$status='all';
    $category=trim((string)($_GET['category']??''));
    if(!array_key_exists($category,pr_image_domains()))$category='';
    $reviewer=filter_var($_GET['reviewer_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>2147483647]]);
    $reviewer=($reviewer===false)?0:$reviewer;
    $view=trim((string)($_GET['view']??'details'));
    if(!in_array($view,['grid','compact','list','details'],true))$view='details';
    $sort=trim((string)($_GET['sort']??'newest'));
    if(!in_array($sort,['newest','oldest','updated','category','reviewer','status'],true))$sort='newest';
    $q=substr(trim((string)($_GET['q']??'')),0,80);
    $q=preg_replace('/[\x00-\x1f\x7f]/','',$q)??'';
    $dateFrom=(string)($_GET['date_from']??'');
    $dateTo=(string)($_GET['date_to']??'');
    foreach(['dateFrom','dateTo'] as $key){
        $value=$$key;
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)){$$key='';continue;}
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if(!$dt || $dt->format('Y-m-d')!==$value)$$key='';
    }
    if($dateFrom!=='' && $dateTo!=='' && $dateFrom>$dateTo){$dateFrom='';$dateTo='';}
    $page=filter_var($_GET['list_page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
    if($page===false)$page=1;
    return ['status'=>$status,'category'=>$category,'reviewer_id'=>(string)$reviewer,
            'date_from'=>$dateFrom,'date_to'=>$dateTo,'sort'=>$sort,'q'=>$q,'view'=>$view,'page'=>(int)$page];
}
function pr_i_query_path(array $f): string {
    return '/v1/prompt-review/register?'.http_build_query([
        'page'=>(int)$f['page'],'status'=>$f['status'],'category'=>$f['category'],
        'reviewer_id'=>(int)$f['reviewer_id'],'date_from'=>$f['date_from'],
        'date_to'=>$f['date_to'],'sort'=>$f['sort'],'q'=>$f['q']
    ],'','&',PHP_QUERY_RFC3986);
}
function pr_i_reviewers(): array {
    // Names are resolved by signed-in Hostinger users; backend exposes stable IDs only.
    try {
        $rows=query("SELECT id,display_name FROM supervisors WHERE role='supervisor' ORDER BY display_name,id")->fetchAll();
        $names=[];
        foreach($rows as $r){$id=(int)($r['id']??0);if($id>0)$names[$id]=(string)($r['display_name']??('Reviewer #'.$id));}
        return $names;
    }catch(Throwable $e){error_log('Picture reviewer directory unavailable: '.get_class($e));return [];}
}
function pr_i_reviewer(mixed $value, array $names): string {
    $id=(int)$value;
    if($id<1)return 'Not assigned';
    return $names[$id]??('Reviewer #'.$id);
}
function pr_i_date(mixed $value): string {
    if(!is_string($value)||$value==='')return 'Not recorded';
    try { return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('Africa/Blantyre'))->format('d M Y, H:i'); }
    catch(Throwable $e){return 'Not recorded';}
}
function pr_i_card(string $label,mixed $count,string $status,array $filter,bool $active): string {
    $filter['status']=$status;$filter['list_page']=1;
    $value=pr_numeric($count);
    return '<a class="pr-i-status-card'.($active?' pr-i-active':'').'" href="'.h(pr_i_url($filter)).'"'.($active?' aria-current="page"':'').'><span>'.h($label).'</span><strong>'.h($value).'</strong><small>View pictures →</small></a>';
}
function pr_i_filter_form(array $f,array $reviewers): string {
    $html='<form class="pr-i-filters" method="get" action="index.php#pr-picture-list"><input type="hidden" name="page" value="prompt_review">';
    $html.='<input type="hidden" name="view" value="'.h($f['view']).'"><label>Search picture or batch<input name="q" maxlength="80" value="'.h($f['q']).'" placeholder="Picture ID or batch name"></label>';
    $options=['all'=>'All pictures','queued'=>'Queued','in_review'=>'Under review','pending_checks'=>'Pending checks','approved'=>'Approved','rejected'=>'Rejected','flagged'=>'Flagged'];
    $html.='<label>Status<select name="status">';
    foreach($options as $key=>$label)$html.='<option value="'.h($key).'"'.($f['status']===$key?' selected':'').'>'.h($label).'</option>';
    $html.='</select></label><label>Image category<select name="category"><option value="">All categories</option>';
    foreach(pr_image_domains() as $key=>$label)$html.='<option value="'.h($key).'"'.($f['category']===$key?' selected':'').'>'.h($label).'</option>';
    $html.='</select></label><label>Reviewed by<select name="reviewer_id"><option value="0">All reviewers</option>';
    foreach($reviewers as $id=>$name)$html.='<option value="'.(int)$id.'"'.((string)$f['reviewer_id']===(string)$id?' selected':'').'>'.h($name).'</option>';
    $html.='</select></label><label>From date<input type="date" name="date_from" value="'.h($f['date_from']).'"></label>';
    $html.='<label>To date<input type="date" name="date_to" value="'.h($f['date_to']).'"></label>';
    $html.='<label>Sort<select name="sort">';
    foreach(['newest'=>'Newest first','oldest'=>'Oldest first','updated'=>'Recently updated','category'=>'Category A–Z','reviewer'=>'Reviewer ID','status'=>'Status A–Z'] as $key=>$label)
        $html.='<option value="'.h($key).'"'.($f['sort']===$key?' selected':'').'>'.h($label).'</option>';
    $html.='</select></label><div class="pr-i-filter-actions"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(linkto('prompt_review')).'#pr-picture-list">Clear</a></div></form>';
    return $html;
}
function pr_i_list(array $user,array $dashboard,array $f): string {
    $reviewers=pr_i_reviewers();
    $result=null;$error=null;
    try {$result=pr_request($user,'GET',pr_i_query_path($f));}
    catch(Throwable $e){$error=$e;error_log('Picture register unavailable: '.get_class($e));}
    $summary=is_array($result['summary']??null)?$result['summary']:($dashboard['counts']??[]);
    $html='<section class="panel pr-review-section" id="pr-picture-list"><div class="panel-head"><div><h2>Picture register</h2><button type="button" class="ux-help-trigger" data-help-title="Picture register" data-help="Use Status, Category and Date filters to find records. Reviews and decisions are retained in DigitalOcean. Details view loads no images until you choose a picture." aria-label="Help: picture register">?</button></div></div>';
    $html.='<div class="pr-i-cards">';
    foreach([['All','all'],['Queued','queued'],['Under review','in_review'],['Pending checks','pending_checks'],['Approved','approved'],['Rejected','rejected'],['Flagged','flagged']] as $pair){
        $html.=pr_i_card($pair[0],$summary[$pair[1]]??null,$pair[1],$f,$f['status']===$pair[1]);
    }
    $html.='</div>'.pr_i_filter_form($f,$reviewers);
    if($error!==null){
        return $html.pr_notice('Picture register not available yet','The secured DigitalOcean history API is not active or cannot be reached. Existing picture decisions are unchanged. Install and verify the backend extension first.').'</section>';
    }
    $items=is_array($result['items']??null)?$result['items']:[];
    $total=max(0,(int)($result['total']??0));$pages=max(1,(int)ceil($total/18));
    $html.='<div class="pr-i-list-heading"><strong>'.number_format($total).' matching picture'.($total===1?'':'s').'</strong><span>Page '.(int)$f['page'].' of '.$pages.'</span></div>';
    // Four display modes share one read-only register response and the same review permissions.
    $view=$f['view'];
    $modes=['details'=>'Details','list'=>'List','compact'=>'Small icons','grid'=>'Large icons'];
    $glyphs=[
        'details'=>'<path d="M7 5h13M7 12h13M7 19h13M3 5h.01M3 12h.01M3 19h.01"/>',
        'list'=>'<rect x="3" y="4" width="6" height="6" rx="1"/><path d="M12 6h9M12 10h7"/><rect x="3" y="14" width="6" height="6" rx="1"/><path d="M12 16h9M12 20h7"/>',
        'compact'=>'<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
        'grid'=>'<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 12h18M12 3v18"/>',
    ];
    $html.='<nav class="pr-view-options" aria-label="Picture display mode"><span class="pr-view-label">View as</span>';
    foreach($modes as $key=>$label){
        $filter=$f; $filter['view']=$key;
        $icon='<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">'.$glyphs[$key].'</svg>';
        $html.='<a href="'.h(pr_i_url($filter)).'" class="pr-view-choice'.($view===$key?' is-current':'').'"'.($view===$key?' aria-current="page"':'').'>'.$icon.'<span>'.h($label).'</span></a>';
    }
    $html.='<button type="button" class="ux-help-trigger" data-help-title="Picture display modes" data-help="Details is the fastest view and does not download pictures. List loads small on-screen previews. Small icons and Large icons show image tiles. Select View details to inspect the original image." aria-label="Help: picture display modes">?</button></nav>';
    if(in_array($view,['details','list'],true)){
        $html.='<div class="pr-view-table-scroll"><table class="pr-view-table"><thead><tr>';
        if($view==='list')$html.='<th scope="col">Preview</th>';
        $html.='<th scope="col">Reference</th><th scope="col">Category</th><th scope="col">Status</th><th scope="col">Reviewed by</th><th scope="col">Date</th><th scope="col">Batch</th><th scope="col">Action</th></tr></thead><tbody>';
    } else {
        $html.='<div class="pr-picture-grid pr-i-picture-grid'.($view==='compact'?' pr-i-compact':'').'">';
    }
    foreach($items as $row){
        if(!is_array($row))continue;
        $id=(string)($row['id']??'');if(!pr_uuid($id))continue;
        $status=(string)($row['status']??'queued');
        $category=(string)($row['category']??'');
        $categoryLabel=pr_image_domains()[$category]??($category!==''?$category:'Not categorized');
        $reviewer=pr_i_reviewer($row['reviewer_id']??0,$reviewers);
        $date=pr_i_date($row['decided_at']??($row['created_at']??null));
        $batch=(string)($row['batch_key']??'—');
        $href=linkto('prompt_review',['item'=>$id,'status'=>$f['status'],'list_page'=>$f['page'],'view'=>$view]);
        $isStart=$status==='queued' && pr_member_role($user)==='annotator'
               && pr_writes_enabled() && (int)($row['batch_id']??0)>0;
        $action=$isStart
            ? '<form class="pr-i-inline-action" method="post" action="'.h(linkto('prompt_review')).'">'.csrf_input().pr_field('pr_operation','claim').pr_field('batch_id',(string)(int)$row['batch_id']).pr_field('preferred_candidate_id',$id).'<button type="submit" class="btn primary">Review</button></form>'
            : '<a class="pr-i-action-link" href="'.h($href).'">View details</a>';
        if(in_array($view,['details','list'],true)){
            $html.='<tr>';
            if($view==='list')$html.='<td class="pr-view-preview"><img loading="lazy" decoding="async" width="60" height="46" data-pr-src="'.h(linkto('prompt_media',['id'=>$id,'thumb'=>1])).'" alt="Preview for picture '.h(substr($id,0,8)).'" data-pr-preview><span class="pr-view-image-fallback" hidden>Unavailable</span></td>';
            $html.='<td><a href="'.h($href).'">'.h(substr($id,0,8)).'</a></td>'
                .'<td>'.h($categoryLabel).'</td><td><span class="pr-i-pill pr-i-'.h($status).'">'.h(ucwords(str_replace('_',' ',$status))).'</span></td>'
                .'<td>'.h($reviewer).'</td><td>'.h($date).'</td><td class="pr-view-batch">'.h($batch).'</td><td>'.$action.'</td></tr>';
            continue;
        }
        // Grid modes retain the original one-click claim behaviour, and only request visible images.
        if($isStart){
            $html.='<form class="pr-i-start-form" method="post" action="'.h(linkto('prompt_review')).'">'
                .csrf_input().pr_field('pr_operation','claim')
                .pr_field('batch_id',(string)(int)$row['batch_id'])
                .pr_field('preferred_candidate_id',$id)
                .'<button class="pr-picture-card pr-i-picture pr-i-start" type="submit" aria-label="Start reviewing picture '.h(substr($id,0,8)).'">';
        }else{
            $html.='<a class="pr-picture-card pr-i-picture" href="'.h($href).'">';
        }
        $html.='<span class="pr-picture-thumbnail"><img loading="lazy" decoding="async" width="180" height="140" data-pr-preview alt="Picture '.h(substr($id,0,8)).'" data-pr-src="'.h(linkto('prompt_media',['id'=>$id,'thumb'=>1])).'"><span class="pr-view-image-fallback" hidden>Preview unavailable</span></span>'
             .'<span class="pr-i-picture-body"><span class="pr-i-row"><strong>'.h(substr($id,0,8)).'</strong><em class="pr-i-pill pr-i-'.h($status).'">'.h(ucwords(str_replace('_',' ',$status))).'</em></span>'
             .'<small>'.h($categoryLabel).'</small><small>Reviewed by: '.h($reviewer).'</small>'
             .'<small>'.h($date).'</small><small>Batch: '.h($batch).'</small>'
             .($isStart?'<small class="pr-i-click-hint">Open and review</small>':'<small class="pr-i-click-hint">View details</small>')
             .'</span>'.($isStart?'</button></form>':'</a>');
    }
    $html.=in_array($view,['list','details'],true)?'</tbody></table></div>':'</div>';
    if(!$items)$html.='<p class="pr-i-empty">No pictures match these filters. Try a different status, date or reviewer.</p>';
    if($pages>1){$html.='<div class="pr-pager">';
        if($f['page']>1){$p=$f;$p['list_page']=$f['page']-1;$html.='<a class="btn outline" href="'.h(pr_i_url($p)).'">Previous</a>';}
        $html.='<span>Page '.(int)$f['page'].' of '.$pages.'</span>';
        if($f['page']<$pages){$p=$f;$p['list_page']=$f['page']+1;$html.='<a class="btn outline" href="'.h(pr_i_url($p)).'">Next</a>';}
        $html.='</div>';
    }
    return $html.'</section>';
}

/** First screen is a paginated queue; selected image always opens above the list. */
function pr_picture_page(array $user): string {
    $role=pr_member_role($user);
    if($role===null){http_response_code(403);return page_top('Access denied','Picture Annotation access is not assigned.');}
    $enabled=pr_writes_enabled();
    $requested=trim((string)($_GET['item']??''));
    $page=max(1,min(250,(int)($_GET['list_page']??1)));
    $headline='PROMPT ANNOTATION · '.($enabled?'REVIEW WORKSPACE':'READ-ONLY');
    if($requested!==''){
        $html=pr_style_link().page_top('Original picture','Inspect the selected picture and its review status.',$headline);
        $back=pr_i_url(['list_page'=>$page,'status'=>(string)($_GET['status']??'all')]);
        $html.='<p><a class="btn outline" href="'.h($back).'">&larr; Back to pictures</a></p>';
        if(!pr_uuid($requested)){http_response_code(404);return $html.pr_notice('Invalid picture','The supplied identifier is not valid.');}
        try {
            // The historical endpoint is canonical: it includes category,
            // decision actor, timestamp and independent-check data even when
            // the older candidate endpoint still returns a minimal 200 response.
            try {$item=pr_request($user,'GET','/v1/prompt-review/archive/'.$requested);}
            catch(DomainException $e){
                if($e->getMessage()!=='Requested picture or review endpoint was not found.')throw $e;
                $item=pr_request($user,'GET','/v1/prompt-review/candidates/'.$requested);
            }
        } catch(Throwable $e){
            error_log('Picture detail unavailable: '.get_class($e));
            return $html.pr_notice('Picture unavailable','This picture is not accessible to your account, or the secured picture history service is not available. Return to the picture register.');
        }
        $media=h(linkto('prompt_media',['id'=>$requested]));
        $status=(string)($item['status']??'Unknown');
        $version=(int)($item['version']??0);
        $html.='<section class="panel pr-review-section"><div class="panel-head"><div><h2>Picture details</h2><p>Picture '.h(substr($requested,0,8)).' · '.h($status).'</p></div></div>';
        $html.='<div class="pr-detail"><a class="pr-photo" target="_blank" rel="noopener" href="'.$media.'"><img loading="eager" src="'.$media.'" alt="Original picture for internal annotation"><small>Open original image</small></a>';
        $html.='<div class="pr-picture-info"><dl class="pr-meta">'
             .'<dt>Batch</dt><dd>'.h($item['batch_key']??'—').'</dd>'
             .'<dt>Category</dt><dd>'.h($item['source_category']??'—').'</dd>'
             .'<dt>Source reference</dt><dd>'.h($item['source_reference']??'—').'</dd>'
             .'<dt>Version</dt><dd>'.pr_numeric($version).'</dd>'
             .'<dt>Status</dt><dd>'.h($status).'</dd>';
        if(in_array($status,['approved','rejected','flagged'],true)){
            $people=pr_i_reviewers();$domain=(string)($item['category']??'');
            $domainText=pr_image_domains()[$domain]??($domain?:'Not categorized');
            $reason=(string)($item['reason']??'');
            $reasonText=pr_rejection_reasons()[$reason]??($reason?:'Not recorded');
            $html.='<dt>Assigned category</dt><dd>'.h($domainText).'</dd>'
                .'<dt>Reviewed by</dt><dd>'.h(pr_i_reviewer($item['reviewer_id']??0,$people)).'</dd>'
                .'<dt>Decision date</dt><dd>'.h(pr_i_date($item['decided_at']??null)).'</dd>';
            if($status==='rejected')$html.='<dt>Rejection reason</dt><dd>'.h($reasonText).'</dd>';
            if((string)($item['note']??'')!=='')$html.='<dt>Reviewer notes</dt><dd>'.h((string)$item['note']).'</dd>';
            $html.='<dt>Independent check</dt><dd>'.h((string)($item['check_status']??'Not scheduled')).'</dd>';
        }
        $html.='</dl>';
        if(!$enabled){$html.=pr_notice('Read-only mode','Enable the Hostinger reviewer workflow only after membership and independent-check preflight.');}
        elseif($role==='annotator' && $status==='queued'){
            $batchId=(int)($item['batch_id']??0);
            $html.=pr_notice('Picture queued','Select Start reviewing to open the next eligible picture. DigitalOcean will confirm whether this picture is assigned to your account.');
            if($batchId>0)$html.=pr_button_form('claim','Start reviewing',[
                'batch_id'=>(string)$batchId,'preferred_candidate_id'=>$requested,
            ],'primary');
        }
        elseif($role==='annotator' && in_array($status,['in_review','claimed'],true)){
            $batchId=(int)($item['batch_id']??0);
            $draft=pr_draft_for_picture($user,$requested);
            $html.=pr_notice('Active picture review','Submit one decision. After DigitalOcean confirms it, the next eligible picture opens automatically. If a 30-minute claim expires, use Start reviewing to renew it; the backend still enforces ownership and version checks.');
            if($batchId>0){
                $html.=pr_button_form('claim','Start reviewing',[
                   'batch_id'=>(string)$batchId,
                   'preferred_candidate_id'=>$requested,
                ],'outline');
            }
            if($draft)$html.=pr_notice('Previous selection restored','Your unsent decision, category and notes are still selected below. First check that you have an active claim before submitting again.');
            $html.='<div class="pr-manage"><h3>Record picture decision</h3><p>Submit one decision after examining the original picture. DigitalOcean rechecks ownership, claim expiry and version; no decision is submitted automatically.</p>';
            $decision=(string)($draft['decision']??'approve');
            $html.='<form id="pr-decision-form" method="post" action="'.h(linkto('prompt_review')).'" class="pr-decision">'.csrf_input().pr_field('pr_operation','decide')
                  .pr_field('candidate_id',$requested).pr_field('batch_id',(string)(int)($item['batch_id']??0)).pr_field('expected_version',(string)$version)
                  .pr_field('operation_key',pr_new_uuid())
                  .'<label>Decision<select name="decision" required>';
            foreach(['approve'=>'Approve','reject'=>'Reject','flag'=>'Flag for supervisor'] as $value=>$label){
                $html.='<option value="'.h($value).'"'.($decision===$value?' selected':'').'>'.h($label).'</option>';
            }
            $html.='</select></label>'
                  .'<label id="pr-domain-row" for="pr-image-domain">Image category / domain (required for approval)'.pr_domain_dropdown($draft['domain']??($item['domain']??null)).'</label>'
                  .'<label id="pr-reason-row" for="pr-reject-reason">Rejection reason (required for rejection)'.pr_reason_dropdown($draft['reason']??null).'</label>'
                  .'<label for="pr-decision-note">Additional notes<textarea id="pr-decision-note" name="note" rows="3" maxlength="1200" placeholder="Optional annotation observations">'.h((string)($draft['note']??'')).'</textarea></label>'
                  .'<button class="btn primary" type="submit">Submit decision</button></form>'.pr_decision_form_script().'</div>';
        }elseif($role==='annotator'){
            $html.=pr_notice('Read-only history',in_array($status,['approved','rejected','flagged'],true)
                ?'This decision is saved in DigitalOcean. Completed pictures cannot be edited.'
                :'This picture is not currently in review under an active claim. Return to the register.');
        }elseif($role==='supervisor'){
            $html.=pr_notice('Independent supervisor','Use the pending checks section to verify another annotator’s decision. You cannot approve your own work.');
        }else{
            $html.=pr_notice('Coordinator access','Assign picture review roles and batches from the main workspace. Independent supervisors verify annotator decisions.');
        }
        $html.='</div></div></section>';
        return $html;
    }
    $html=pr_style_link().page_top('Picture annotation','Manage internal image annotation separately from speech recording QC.',$headline);
    $html.=$enabled
        ?pr_notice('Review workflow active','After a confirmed decision, the next eligible picture opens automatically when DigitalOcean grants the next claim. Picture assignments, decisions and checks remain authoritative in DigitalOcean.')
        :($role==='coordinator' && pr_allocation_enabled()
            ?pr_notice('Allocation-only setup','Administrators may assign picture batches. Picture decisions, claims and independent checks remain disabled.')
            :pr_notice('Read-only access','Picture decisions, claims and independent checks are disabled. Annotators see only their allocated picture batches.'));
    if($role==='coordinator') {
        $html.='<nav class="pr-module-nav" aria-label="Picture Annotation sections">'
               .'<a href="#pr-reviewers">Reviewer access</a><a href="#pr-picture-list">Picture queue</a>'
               .'<a href="#pr-independent-checks">Independent checks</a></nav>';
    }
    try{$dashboard=pr_request($user,'GET','/v1/prompt-review/dashboard');}
    catch(Throwable $e){error_log('Picture dashboard error: '.get_class($e));return $html.pr_notice('Picture dashboard unavailable',$e->getMessage());}
    $counts=is_array($dashboard['counts']??null)?$dashboard['counts']:[];
    $html.='<section class="panel pr-review-section"><div class="panel-head"><div><h2>Review overview</h2><p>Authenticated DigitalOcean Picture Review service.</p></div></div>';
    $f=pr_i_filters();
    $html.='<div class="pr-kpis pr-i-dashboard-kpis">'
         .pr_i_card('Queued',$counts['queued']??null,'queued',$f,$f['status']==='queued')
         .pr_i_card('Under review',$counts['in_review']??null,'in_review',$f,$f['status']==='in_review')
         .pr_i_card('Pending checks',$counts['pending_checks']??null,'pending_checks',$f,$f['status']==='pending_checks')
         .pr_i_card('Approved',$counts['approved']??null,'approved',$f,$f['status']==='approved').'</div>';
    $batches=is_array($dashboard['batches']??null)?array_slice($dashboard['batches'],0,100):[];
    $html.='<div class="pr-table-wrap"><table class="pr-table"><thead><tr><th>Batch</th><th>Source</th><th>Status</th><th>Pictures</th><th></th></tr></thead><tbody>';
    foreach($batches as $b){if(!is_array($b))continue;
        $bid=(int)($b['id']??0);
        $html.='<tr><td>'.h($b['batch_key']??'—').'</td><td>'.h($b['source_category']??'—').'</td><td>'.h($b['state']??'—').'</td><td>'.pr_numeric($b['pictures']??null).'</td><td>';
        if($enabled&&$role==='annotator'&&$bid>0)$html.=pr_button_form('claim','Start next picture',['batch_id'=>(string)$bid]);
        $html.='</td></tr>';
    }
    if(!$batches)$html.='<tr><td colspan="5">'.($role==='annotator'
        ?'No picture batch is allocated to your account. An administrator must assign one before you can see its pictures.'
        :'No batches available to this account.').'</td></tr>';
    $html.='</tbody></table></div></section>';
    // Surface the administrator's role assignments BEFORE the picture queue.
    $html.=pr_team_panel($user,$dashboard);
    // Signed-in, actor-scoped picture register (queued + completed).
    $html.=pr_i_list($user,$dashboard,$f);
    $checks=is_array($dashboard['checks']??null)?array_slice($dashboard['checks'],0,100):[];
    if($role==='supervisor' || $role==='coordinator'){
        $html.='<section class="panel pr-review-section" id="pr-independent-checks"><div class="panel-head"><div><h2>Independent checks</h2><p>Review decisions require a separate supervisor. Existing QC recordings are unaffected.</p></div></div>';
        if(!$checks){
            $queued=(int)($counts['queued']??0);
            if($queued>0){
                $html.='<p class="pr-muted">No independent checks are scheduled yet. The backend generates sampling checks when a completed batch is sealed by an authorized coordinator. There are '.number_format($queued).' queued pictures remaining; continue annotation first. This page does not seal batches automatically.</p>';
            }else{
                $html.='<p class="pr-muted">No pending independent picture checks. A completed batch must be explicitly sealed by an authorized coordinator before the backend schedules sample checks. No check is created by viewing this page.</p>';
            }
        }
        foreach($checks as $r){if(!is_array($r))continue;
            $review=(string)($r['review_id']??$r['id']??'');$picture=(string)($r['candidate_id']??'');
            $html.='<div class="pr-check"><div><strong>'.h($r['batch_key']??'Picture review').'</strong><small>'.h($r['purpose']??'Independent verification').'</small>';
            if(pr_uuid($picture))$html.='<a href="'.h(linkto('prompt_review',['item'=>$picture])).'">View picture</a>';
            $html.='</div>';
            if($enabled&&$role==='supervisor'&&pr_uuid($review)){
                $html.='<form method="post" action="'.h(linkto('prompt_review')).'">'.csrf_input().pr_field('pr_operation','check').pr_field('review_id',$review)
                      .'<label>Finding<select name="finding"><option value="approve">Verify</option><option value="reject">Disagree</option></select></label>'
                      .'<label>Notes<input name="note" maxlength="2000" placeholder="Independent check notes"></label><button class="btn primary" type="submit">Submit check</button></form>';
            }
            $html.='</div>';
        }
        $html.='</section>';
    }
    return $html;
}
function pr_new_uuid(): string {
    $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&0x0f)|0x40);$bytes[8]=chr((ord($bytes[8])&0x3f)|0x80);
    $hex=bin2hex($bytes);return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

/**
 * Step13J: move to the next backend-authorized picture after a CONFIRMED decision.
 * Never claim from GET or on an unconfirmed decision. Existing assignment rules
 * and backend validation remain authoritative. Does not repeat a decision POST.
 * Returns ['next'=>UUID|null, 'state'=>'ready'|'none'|'unavailable'].
 */
function pr_j_next_picture(array $user,string $completedId,int $preferredBatch): array {
    if(pr_member_role($user)!=='annotator'||!pr_writes_enabled())
        return ['next'=>null,'state'=>'unavailable'];
    $attempted=[];
    $hadError=false;
    // Validate the claimed result with a separate actor-scoped GET. A successful
    // claim response alone must not expose somebody else's picture.
    $verify=static function(string $id, ?int $batchId=null) use ($user,$completedId): bool {
        if(!pr_uuid($id)||$id===$completedId)return false;
        try{
            $detail=pr_request($user,'GET','/v1/prompt-review/archive/'.$id);
            return is_array($detail)
                && strtolower((string)($detail['id']??''))===$id
                && (string)($detail['status']??'')==='in_review'
                && ($batchId===null||(int)($detail['batch_id']??0)===$batchId);
        }catch(Throwable $e){
            error_log('Picture next-claim verification: '.get_class($e));
            return false;
        }
    };
    $tryClaim=static function(int $batchId) use ($user,&$attempted,&$hadError,$verify): ?string {
        if($batchId<1||isset($attempted[$batchId]))return null;
        $attempted[$batchId]=true;
        try{
            $reply=pr_request($user,'POST','/v1/prompt-review/claim',['batch_id'=>$batchId]);
            $id=is_array($reply)?strtolower(trim((string)($reply['candidate_id']??''))):'';
            if($verify($id,$batchId))return $id;
            // A valid claim may have been accepted but its verification failed.
            // Never immediately submit another claim to the same batch.
            $hadError=true;
            error_log('Picture next-claim: response could not be verified');
        }catch(Throwable $e){
            $hadError=true;
            // Do not print API tokens, URLs, raw JSON or contributor information.
            error_log('Picture next-claim unavailable: '.get_class($e));
        }
        return null;
    };
    if($preferredBatch>0){
        $next=$tryClaim($preferredBatch);
        if($next!==null)return ['next'=>$next,'state'=>'ready'];
    }
    // A claim may have been accepted despite a transport/verification failure.
    // Re-read the authenticated actor queue before attempting any other batch.
    $queue=null;
    try{
        $queue=pr_request($user,'GET','/v1/prompt-review/queue?page=1');
    }catch(Throwable $e){
        $hadError=true;
        error_log('Picture next-queue lookup unavailable: '.get_class($e));
    }
    if(is_array($queue)){
        foreach((is_array($queue['my_items']??null)?$queue['my_items']:[]) as $mine){
            if(!is_array($mine)||($mine['status']??'')!=='in_review')continue;
            $id=strtolower((string)($mine['id']??''));
            if($verify($id))return ['next'=>$id,'state'=>'ready'];
        }
        // If the current allocated batch is exhausted, try another authorized
        // allocated batch. Cap attempts to prevent an unbounded POST loop.
        $remaining=0;
        foreach((is_array($queue['assigned_batches']??null)?$queue['assigned_batches']:[]) as $assigned){
            if(!is_array($assigned)||(int)($assigned['queued']??0)<1)continue;
            $remaining++;
            $batch=(int)($assigned['id']??0);
            if($batch<1||isset($attempted[$batch]))continue;
            if(count($attempted)>=3)break;
            $next=$tryClaim($batch);
            if($next!==null)return ['next'=>$next,'state'=>'ready'];
        }
        if($remaining===0)return ['next'=>null,'state'=>'none'];
    }
    return ['next'=>null,'state'=>$hadError?'unavailable':'none'];
}

/** All browser writes require a current signed-in session, CSRF and server-derived role. */
function pr_post(array $user): never {
    check_csrf();
    header('Cache-Control: no-store');
    $operation=(string)($_POST['pr_operation']??'');
    $decisionSucceeded=false;
    if(session_status()===PHP_SESSION_ACTIVE)unset($_SESSION['pr_claim_result']);
    try {
        if($operation==='member_set')pr_set_member($user);
        else pr_write_action($user);
        if($operation==='decide')$decisionSucceeded=true;
    }catch(Throwable $e){
        if($operation==='decide')pr_store_decision_draft($user);
        error_log('Picture Annotation action failed: '.get_class($e));
        // Never send upstream raw errors, database SQL, tokens or internal server paths.
        $message=($e instanceof InvalidArgumentException || $e instanceof DomainException)?$e->getMessage():
            'Picture Annotation action was not confirmed. No success has been recorded; check the server logs.';
        notify('error',$message);
    }
    // Step13J: an accepted picture decision immediately advances the annotator.
    // Never auto-claim on a GET, on failure, or for any other account/role.
    if($operation==='decide' && $decisionSucceeded){
        $finished=strtolower((string)($_POST['candidate_id']??''));
        $batch=filter_var($_POST['batch_id']??null,FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]);
        if($batch===false){
            // Older picture form versions may omit batch_id. Recover the batch
            // using authenticated read-only history, never a client-supplied URL.
            try{
                $record=pr_request($user,'GET','/v1/prompt-review/archive/'.$finished);
                $batch=(int)($record['batch_id']??0);
            }catch(Throwable $e){
                $batch=0;
                error_log('Picture next-batch recovery unavailable: '.get_class($e));
            }
        }
        $next=pr_j_next_picture($user,$finished,(int)$batch);
        if(is_string($next['next']??null)&&pr_uuid($next['next'])){
            notify('success','Decision saved in DigitalOcean. The next picture is open for review.');
            header('Location: '.linkto('prompt_review',['item'=>$next['next']]),true,303);
            exit;
        }
        if(($next['state']??'')==='none'){
            notify('success','Decision saved in DigitalOcean. No additional eligible pictures are available in your allocated batches.');
        }else{
            notify('success','Decision saved in DigitalOcean. The next claim could not be confirmed; your completed decision is safe.');
        }
        header('Location: '.pr_i_url(['status'=>'queued']),true,303);
        exit;
    }
    // Keep an annotator on the original picture only after a failed decision.
    if($operation==='decide'){
        $id=strtolower((string)($_POST['candidate_id']??''));
        if(pr_uuid($id)){
            header('Location: '.linkto('prompt_review',['item'=>$id]),true,303);
            exit;
        }
    }
    // Navigate ONLY to the picture actually claimed by DigitalOcean. The
    // claim endpoint is free to choose a different eligible picture.
    if($operation==='claim' && session_status()===PHP_SESSION_ACTIVE){
        $result=$_SESSION['pr_claim_result']??null;
        unset($_SESSION['pr_claim_result']);
        if(is_array($result)&&(int)($result['user_id']??0)===(int)$user['id']
           &&pr_uuid((string)($result['candidate_id']??''))){
            header('Location: '.linkto('prompt_review',['item'=>(string)$result['candidate_id']]),true,303);
            exit;
        }
    }
    redirect('prompt_review');
}

function pr_payment_export(array $user): never {
    if (($user['role'] ?? '') !== 'admin' || pr_member_role($user) !== 'coordinator') {
        http_response_code(403); exit('Access denied');
    }
    try { $result = pr_request($user, 'GET', '/v1/prompt-review/payments'); }
    catch (Throwable $error) { http_response_code(503); exit('Picture Annotation export is unavailable.'); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="masakhane-picture-verification.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'wb');
    fputcsv($out, ['Batch', 'Annotator account ID', 'Verified reviews', 'Verified amount (MWK)', 'Pending reviews']);
    foreach (($result['rows'] ?? []) as $row) {
        if (!is_array($row)) continue;
        $batch = (string)($row['batch_key'] ?? '');
        if (preg_match('/^[=+\-@\t\r]/', $batch)) $batch = "'".$batch; // spreadsheet formula protection
        fputcsv($out, [$batch, (int)($row['actor_id'] ?? 0), (int)($row['verified_reviews'] ?? 0),
            (int)($row['verified_amount_mwk'] ?? 0), (int)($row['pending_reviews'] ?? 0)]);
    }
    fclose($out); exit;
}
