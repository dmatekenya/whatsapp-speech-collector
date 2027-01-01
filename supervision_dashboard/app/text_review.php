<?php
declare(strict_types=1);
/** Full text-review workspace replacement. Existing main dashboard router controls authentication. */
if (!function_exists('require_user') || !function_exists('check_csrf') || !function_exists('app_layout')) {http_response_code(404);exit;}
require_once __DIR__.'/text_review_validation_v49.php';
$u=require_user();
function tr_cfg(): array {
    $p=dirname(__DIR__).'/private/text_review_config.php';
    if(!is_file($p) || is_link($p)) return [];
    $v=require $p;
    return is_array($v)?$v:[];
}
/** Admin-only creator feature; absent or invalid means OFF. Independent review is unaffected. */
function tr_starter_creation_enabled(): bool {
    return (tr_cfg()['starter_creation_enabled']??false)===true;
}
function tr_starter_creation_status(): string {
    return tr_starter_creation_enabled()?'on':'off';
}
function tr_roles(): array {
    $cfg=tr_cfg();$roles=is_array($cfg['roles']??null)?$cfg['roles']:[];
    $file=dirname(__DIR__).'/private/text_review_roles.php';
    if(is_file($file)&&!is_link($file)){
        try{$r=require $file;if(is_array($r))$roles=$r;}catch(Throwable $e){}
    }
    return $roles;
}
/** V84: An annotator whose task role changed may FINISH exactly one earlier,
 * server-confirmed in-progress PRIMARY assignment. This grant does not permit
 * a new claim or access to that type's unrelated prompts.
 */
function tr_v84_active_rescue(array $user,string $kind): bool {
    $grant=$_SESSION['tr_v84_resume_only']??null;
    if(!is_array($grant) || ($grant['type']??'')!==$kind
       || (int)($grant['actor_id']??0)!==(int)($user['id']??0)
       || (int)($grant['expires_at']??0)<time())return false;
    $active=$_SESSION['tr_active_'.$kind]??null;
    if(!is_array($active) || empty($grant['candidate_id']) || empty($grant['assignment_id']))return false;
    return hash_equals((string)$grant['candidate_id'],(string)($active['candidate_id']??''))
      && hash_equals((string)$grant['assignment_id'],(string)($active['assignment_id']??''))
      && (int)($grant['version']??0)===(int)($active['version']??-1);
}
function tr_v84_has_role(array $user,string $kind):bool {
    if(($user['role']??'')==='admin')return true;
    $roles=tr_roles();$p=tr_role_flags($roles[(string)(int)($user['id']??0)]??null);
    return $kind==='sentence'?$p['sentence']:($kind==='conversation_starter'?$p['starter']:false);
}

/** Distinct, combinable sentence and starter access; legacy user records remain valid. */
function tr_role_flags(mixed $raw): array {
    $permissions=['sentence'=>false,'starter'=>false,'creator'=>false,'supervisor'=>false];
    if(is_array($raw)){
        foreach($permissions as $kind=>$_)$permissions[$kind]=($raw[$kind]??false)===true;
    }elseif(is_string($raw)){
        if($raw==='annotator'){$permissions['sentence']=true;$permissions['creator']=true;}
        if($raw==='reviewer')$permissions['starter']=true;
        if($raw==='supervisor')$permissions['supervisor']=true;
    }
    return $permissions;
}
function tr_role(array $u): ?string {
    if(($u['role']??'')==='admin')return 'coordinator';
    $roles=tr_roles();$perms=tr_role_flags($roles[(string)(int)($u['id']??0)]??null);
    $tab=(string)($_GET['tab']??'overview');
    $kind=(string)($_POST['prompt_type']??$_GET['type']??($perms['sentence']?'sentence':'conversation_starter'));
    if(tr_v84_active_rescue($u,$kind))return $kind==='sentence'?'annotator':'reviewer';
    // Creator-only users can open the Starter overview and their own history,
    // but never claim a reviewer assignment without the separate Starter role.
    if($kind==='conversation_starter' && tr_starter_creation_enabled() && $perms['creator'] && in_array($tab,['overview','create','mine','register'],true))return 'annotator';
    if(in_array($tab,['qa','independent'],true)&&$perms['supervisor'])return 'supervisor';
    if($kind==='sentence'&&$perms['sentence'])return 'annotator';
    if($kind==='conversation_starter'&&$perms['starter'])return 'reviewer';
    if($perms['supervisor'])return 'supervisor';
    return null;
}
/** Server-side action gate; type-specific access cannot be bypassed by editing URL or POST. */
function tr_may_review(array $u,string $kind): bool {
    return tr_v84_has_role($u,$kind) || tr_v84_active_rescue($u,$kind);
}
/** Workspace access is type-specific, never inferred from generic Supervisor login.
 * Independent QC supervisors can inspect both types but cannot make normal
 * primary review decisions without the corresponding annotator role.
 * Multiple explicit roles remain additive, not mutually exclusive.
 */
function tr_may_open_type(array $u,string $kind):bool {
    if(($u['role']??'')==='admin')return true;
    if((string)($_GET['tab']??'overview')==='review' && tr_v84_active_rescue($u,$kind))return true;
    $roles=tr_roles();$p=tr_role_flags($roles[(string)(int)($u['id']??0)]??null);
    if($kind==='sentence')return $p['sentence']||$p['supervisor'];
    if($kind==='conversation_starter')return $p['starter']||$p['supervisor']||(tr_starter_creation_enabled()&&$p['creator']);
    return false;
}
/** Endpoints stay unchanged: a typed workspace uses the existing V57 backend. */
function tr_default_type(array $u):string {
    if(($u['role']??'')==='admin')return 'conversation_starter';
    $r=tr_roles();$p=tr_role_flags($r[(string)(int)($u['id']??0)]??null);
    if($p['sentence'] && !$p['starter'] && !(tr_starter_creation_enabled()&&$p['creator']))return 'sentence';
    return 'conversation_starter';
}
/** Unicode-aware word counter used by the full text review and starter form.
 * Restored from the verified V45.1 baseline: V45.2.1 referenced it without
 * declaring it, causing a fatal PHP Error for reviewers such as Gloria.
 */
function tr_v451_words(string $s):int {
    $v=trim($s);
    if($v==='')return 0;
    $parts=preg_split('/\s+/u',$v,-1,PREG_SPLIT_NO_EMPTY);
    return is_array($parts)?count($parts):0;
}
function tr_v452_rosters(array $roles):array {
    $members=query("SELECT id FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $sentence=[];$starter=[];
    foreach($members as $id){$id=(int)$id;$p=tr_role_flags($roles[(string)$id]??null);
      if($p['sentence'])$sentence[]=$id;
      if($p['starter'])$starter[]=$id;
    }
    return ['sentence_actor_ids'=>$sentence,'conversation_starter_actor_ids'=>$starter,'reset_unstarted'=>true];
}
function tr_v452_sync(array $roles):array {
    return tr_post('/v1/text-review/auto/reconcile',tr_v452_rosters($roles));
}
function tr_uuid(): string {
    $b=random_bytes(16);$b[6]=chr((ord($b[6])&0x0f)|0x40);$b[8]=chr((ord($b[8])&0x3f)|0x80);
    $s=bin2hex($b);
    return substr($s,0,8).'-'.substr($s,8,4).'-'.substr($s,12,4).'-'.substr($s,16,4).'-'.substr($s,20);
}
/** V95: independent PHP browser session ID; never user-editable or URL-supplied. */
function tr_v95_worker(array $user):string {
    $id=(int)($user['id']??0);
    if($id<=0)throw new RuntimeException('Authenticated account required');
    if((int)($_SESSION['tr_v95_actor']??0)!==$id){
        unset($_SESSION['tr_v95_worker']);
        $_SESSION['tr_v95_actor']=$id;
    }
    if(!is_string($_SESSION['tr_v95_worker']??null) ||
       !preg_match('/^[a-f0-9-]{36}$/iD',$_SESSION['tr_v95_worker'])){
        $_SESSION['tr_v95_worker']=tr_uuid();
    }
    return $_SESSION['tr_v95_worker'];
}
function tr_url(array $params=[]): string {return linkto('text_review',$params);}
function tr_redirect(array $params=[]): never {header('Location: '.tr_url($params),true,303);exit;}
function tr_call(string $method,string $path,array $query=[],?array $body=null,?array $configOverride=null,?string $roleOverride=null): array {
    global $u;
    // A cross-type resume must sign as the original type. This override is used
    // only after checking the actor's explicit authorization for that type.
    $c=$configOverride??tr_cfg();$role=$roleOverride??tr_role($u);
    if(!$role || empty($c['enabled']))throw new RuntimeException('Text Prompt Annotation is not enabled for this account');
    $base=rtrim((string)($c['api_base']??''),'/');
    if($base!=='https://bot.zazoai.com')throw new RuntimeException('Verified text-review HTTPS gateway not configured');
    $secret=(string)($c['signing_key']??'');
    if(strlen($secret)<48)throw new RuntimeException('Text-review signing key not configured');
    if(!preg_match('~^/v1/text-review/[A-Za-z0-9_/-]+$~D',$path))throw new RuntimeException('Invalid text-review API path');
    $payload=$body===null?'':json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $actor=(string)((int)$u['id']);$stamp=(string)time();
    $material=implode("\n",[$method,$path,hash('sha256',$payload),$actor,$role,$stamp]);
    $sig=hash_hmac('sha256',$material,$secret);
    $address=$base.$path.($query?'?'.http_build_query($query,'','&',PHP_QUERY_RFC3986):'');
    if(!function_exists('curl_init'))throw new RuntimeException('PHP cURL is unavailable');
    $ch=curl_init($address);
    if($ch===false)throw new RuntimeException('Unable to establish a secure connection');
    $headers=['Accept: application/json','Content-Type: application/json','X-Text-Actor: '.$actor,
      'X-Text-Role: '.$role,'X-Text-Timestamp: '.$stamp,'X-Text-Signature: '.$sig];
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,
      CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>6,
      CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
      CURLOPT_USERAGENT=>'Masakhane-TextPrompt/14.0',CURLOPT_MAXREDIRS=>0]);
    if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$payload);
    $raw=curl_exec($ch);$err=curl_error($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $contentType=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if($raw===false)throw new RuntimeException('Text-review gateway connection failed: '.($err!==''?substr($err,0,120):'connection error'));
    if(strlen($raw)>2_000_000)throw new RuntimeException('Text-review API response is too large');
    // Preserve the real HTTP status. Reverse-proxy errors are often HTML, not JSON.
    // Do not display the response body: it may contain sensitive gateway diagnostics.
    if($code===204 && trim($raw)==='')return ['item'=>null,'empty'=>true];
    if($method==='POST'&&$path==='/v1/text-review/next'&&$code>=200&&$code<300&&trim($raw)==='null')return ['item'=>null,'empty'=>true];
    if(trim($raw)==='')throw new RuntimeException('Text-review API returned an empty HTTP '.$code.' response for '. $path.'. Check the gateway route and upstream service.');
    $data=json_decode($raw,true);
    if(!is_array($data)){
        $hint=($code===401||$code===403)?' Verify signed access and reviewer permissions.':
             (($code===404||$code===405)?' Verify the requested API route and HTTP method.':
             (($code>=500)?' Check the DigitalOcean gateway and text-review service logs.':' Check the API response format.'));
        throw new RuntimeException('Text-review API returned HTTP '.$code.' with a non-object JSON or non-JSON response'.($contentType!==''?' ('.substr($contentType,0,60).')':'').'.'.$hint);
    }
    if($code<200 || $code>=300){
        $detail=$data['detail']??null;
        if($code===422){
            // V48: show only *field names* and error types from a FastAPI/Pydantic 422.
            // Never echo field values, revised text, internal response JSON or auth data.
            $known=['prompt_type','status','domain','subdomain','topic','q','page','order',
              'date_from','date_to','reviewer_id','assignment_id','candidate_id',
              'expected_version','operation_key','decision','text','reviewed_text',
              'corrected_text','reason','note','body','query'];
            $issues=is_array($detail)&&array_is_list($detail)?$detail:
                (is_array($detail)&&isset($detail['errors'])&&is_array($detail['errors'])?$detail['errors']:[]);
            $fields=[];$types=[];
            foreach($issues as $issue){
                if(!is_array($issue)||!is_array($issue['loc']??null))continue;
                foreach($issue['loc'] as $part){
                    if(is_string($part)&&in_array($part,$known,true))$fields[$part]=true;
                }
                $kind=(string)($issue['type']??'');
                if(preg_match('/^[a-z0-9_.-]{1,64}$/D',$kind))$types[$kind]=true;
            }
            $fieldSummary=$fields?implode(', ',array_slice(array_keys($fields),0,8)):'not supplied by backend';
            $typeSummary=$types?implode(', ',array_slice(array_keys($types),0,4)):'unspecified';
            // FastAPI HTTPException(422, 'message') uses a string `detail`,
            // unlike Pydantic's list of errors. Recognize *only* known errors.
            // Never reflect an untrusted raw detail or submitted sentence.
            $knownBackendMessage=tr_v49_known_backend_422($detail);
            error_log('Masakhane text-review 422: '.strtoupper($method).' '.$path.
                '; validation_fields='.$fieldSummary.'; validation_types='.$typeSummary.
                '; no submitted text or response values logged');
            if($method==='POST' && $path==='/v1/text-review/decisions'){
                if($knownBackendMessage!==null){
                    throw new DomainException('HTTP 422: '.$knownBackendMessage.' Your edited text and feedback remain in this form; no decision was confirmed.');
                }
                throw new DomainException('HTTP 422: DigitalOcean rejected the review decision. Validation field(s): '.
                  $fieldSummary.'; error type(s): '.$typeSummary.'. Your edited text and feedback remain in this form. No decision was confirmed. Do not submit a new assignment; verify the field contract if this repeats.');
            }
            if($knownBackendMessage!==null)throw new DomainException('HTTP 422: '.$knownBackendMessage.' No submission was confirmed.');
            throw new DomainException('HTTP 422: DigitalOcean rejected the request. Validation field(s): '.
              $fieldSummary.'; error type(s): '.$typeSummary.'. No successful submission was confirmed.');
        }
        $label=is_string($detail)&&strlen($detail)<180?$detail:'Request rejected';
        throw new RuntimeException('HTTP '.$code.': '.$label);
    }
    return $data;
}
/** Presentation-only transformation of the existing candidate response. No writes or raw JSON. */
function tr_display_value(mixed $value, string $fallback='Not available'): string {
    if($value===null || $value==='')return $fallback;
    if(is_bool($value))return $value?'Yes':'No';
    if(!is_scalar($value))return $fallback;
    return (string)$value;
}
function tr_detail_field(string $label,mixed $value,string $fallback='Not available'): string {
    return '<div class="tr-detail-field"><dt>'.h($label).'</dt><dd>'.h(tr_display_value($value,$fallback)).'</dd></div>';
}
/** Topic labels come from the current authenticated catalog, not guessed text. */
function tr_topic_label(array $settings,string $domain,mixed $topic):string {
    $key=is_scalar($topic)?trim((string)$topic):'';
    if($key==='')return 'Not recorded — reviewer to classify';
    $map=tr_subdomain_map($settings);
    return (string)($map[$domain][$key]??$key);
}
/** Stable creator attribution independent of role changes. */
function tr_generated_by(array $candidate):string {
    $id=(int)($candidate['creator_id']??0);
    return $id>0?tr_reviewer_name($id):'Imported / system';
}
function tr_candidate_details(array $response,array $domains,string $closeUrl,array $settings):string {
    // Both flat candidate payloads and {candidate: {...}} are supported.
    $c=is_array($response['candidate']??null)?$response['candidate']:$response;
    $id=(string)($c['id']??'');
    $text=tr_display_value($c['reviewed_text']??$c['original_text']??$c['text']??null,'No text supplied');
    $original=$c['original_text']??null;
    $status=tr_display_value($c['status']??null);
    $category=(string)($c['domain']??'');
    $label=$domains[$category]??($category!==''?ucwords(str_replace(['_','-'],' ',$category)):'Unclassified');
    $out='<div class="tr-drawer-overlay" aria-hidden="true"><a href="'.h($closeUrl).'" tabindex="-1" aria-label="Close details"></a></div>';
    $out.='<aside class="tr-drawer" id="tr-prompt-drawer" role="dialog" aria-modal="true" aria-labelledby="tr-detail-title" tabindex="-1">';
    $out.='<section class="tr-detail" aria-labelledby="tr-detail-title"><header class="tr-detail-head"><div><p class="tr-detail-eyebrow">PROMPT REVIEW</p><h3 id="tr-detail-title">Candidate details</h3></div><div class="tr-drawer-heading-actions"><span class="tr-status tr-status-'.h((string)($c['status']??'')).'">'.h(ucwords(str_replace('_',' ',$status))).'</span><a class="tr-drawer-close" href="'.h($closeUrl).'" data-tr-drawer-close aria-label="Close candidate details" title="Close details">&#215;</a></div></header>';
    $out.='<div class="tr-detail-text"><span class="tr-detail-label">'.(isset($c['reviewed_text'])?'Reviewed / submitted text':'Prompt text').'</span><p>'.nl2br(h($text)).'</p></div>';
    if(is_scalar($original)&&trim((string)$original)!==''&&trim((string)$original)!==trim($text)){
        $out.='<details class="tr-original-compare"><summary>Show original text</summary><p>'.nl2br(h((string)$original)).'</p></details>';
    }
    $out.='<div class="tr-detail-section"><h4>Classification and review</h4><dl class="tr-detail-grid">';
    $out.=tr_detail_field('Prompt type',ucwords(str_replace('_',' ',tr_display_value($c['prompt_type']??null))));
    $out.=tr_detail_field('Category',$label);
    $out.=tr_detail_field('Topic',tr_topic_label($settings,$category,$c['subdomain']??$c['subcategory']??null));
    $out.=tr_detail_field('Created by',tr_generated_by($c));
    $out.=tr_detail_field('Reviewer',tr_reviewer_name($c['reviewer_id']??null),'Not assigned');
    $out.=tr_detail_field('Reviewed at',!empty($c['reviewed_at'])?date_ml((string)$c['reviewed_at']):'Not reviewed');
    $out.=tr_detail_field('Language',$c['language']??$c['source_language']??null);
    $out.=tr_detail_field('Source category',$c['source_category']??null);
    $out.='</dl></div>';
    $out.='<div class="tr-detail-section"><h4>Record information</h4><dl class="tr-detail-grid">';
    $out.=tr_detail_field('Reference',$id);
    $out.=tr_detail_field('Source reference',$c['source_reference']??null);
    $out.=tr_detail_field('Created at',!empty($c['created_at'])?date_ml((string)$c['created_at']):null);
    $out.=tr_detail_field('Last updated',!empty($c['updated_at'])?date_ml((string)$c['updated_at']):null);
    $out.='</dl></div>';
    $entries=[];
    foreach(['history','review_history','reviews','decisions','events','audit_history'] as $key){
        if(!empty($response[$key])&&is_array($response[$key])){$entries=$response[$key];break;}
        if(!empty($c[$key])&&is_array($c[$key])){$entries=$c[$key];break;}
    }
    if(isset($entries['items'])&&is_array($entries['items']))$entries=$entries['items'];
    $out.='<div class="tr-detail-section"><h4>Review history</h4>';
    if($entries){
        $out.='<div class="tr-detail-history-scroll"><table class="tr-detail-history-table"><thead><tr><th>Decision / action</th><th>Reviewer</th><th>Date</th><th>Notes</th></tr></thead><tbody>';
        foreach(array_slice(array_values($entries),0,100) as $event){
            if(!is_array($event))continue;
            $decision=$event['decision']??$event['action']??$event['status']??$event['event_type']??'Update';
            $actor=$event['reviewer_name']??$event['actor_name']??null;
            if(!$actor)$actor=tr_reviewer_name($event['reviewer_id']??$event['actor_id']??null);
            $when=$event['created_at']??$event['reviewed_at']??$event['timestamp']??null;
            $when=is_string($when)&&$when!==''?date_ml($when):'Not recorded';
            $note=$event['note']??$event['notes']??$event['reason']??$event['feedback']??null;
            $out.='<tr><td>'.h(ucwords(str_replace('_',' ',tr_display_value($decision)))).'</td><td>'.h(tr_display_value($actor,'Not assigned')).'</td><td>'.h($when).'</td><td>'.h(tr_display_value($note,'—')).'</td></tr>';
        }
        $out.='</tbody></table></div>';
    }else{
        $out.='<p class="tr-detail-empty">No review history has been returned for this prompt.</p>';
    }
    return $out.'</div></section></aside>';
}

/** Normalize optional typed filters: empty date/int/enum fields must not go to FastAPI. */
function tr_clean_query(array $filters): array {
    $allow=['prompt_type','source_actor_id','status','domain','q','page','order','date_from','date_to','reviewer_id'];
    $output=[];
    foreach($allow as $field){
        if(!array_key_exists($field,$filters))continue;
        $value=$filters[$field];
        if($value===null||is_bool($value)||is_array($value)||is_object($value))continue;
        if(is_string($value))$value=trim($value);
        if($value==='')continue;
        if(in_array($field,['page','reviewer_id','source_actor_id'],true)){
            if(!ctype_digit((string)$value)||(int)$value<1)throw new DomainException('Select a valid page or reviewer identifier.');
            $value=(int)$value;
        }
        if(in_array($field,['date_from','date_to'],true)){
            $day=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$value);
            if(!$day||$day->format('Y-m-d')!==(string)$value)throw new DomainException('Select a valid date (YYYY-MM-DD).');
        }
        if($field==='order'&&$value==='newest')continue; // default: omit it entirely
        if($field==='q')$value=substr((string)$value,0,80);
        $output[$field]=$value;
    }
    return $output;
}
function tr_get(string $p,array $args=[]):array{return tr_call('GET',$p,tr_clean_query($args));}
/** Lock POST decisions when disabled, without disabling read-only GET filter buttons. */
function tr_lock_write_forms(string $html):string {
    $result=preg_replace_callback('~<form\b(?=[^>]*\bmethod\s*=\s*["\']post["\'])[^>]*>.*?</form>~is',
        static function(array $match):string {
            return (string)preg_replace('/<button\b(?![^>]*\bdisabled\b)/i','<button disabled aria-disabled="true"',$match[0]);
        },$html);
    return is_string($result)?$result:$html;
}

function tr_post(string $p,array $body):array{return tr_call('POST',$p,[],$body);}
function tr_put(string $p,array $body):array{return tr_call('PUT',$p,[],$body);}
function tr_private_save(string $file, string $content):void {
    if(!in_array($file,['text_review_roles.php','text_review_config.php'],true))throw new RuntimeException('Invalid private settings target');
    $dir=dirname(__DIR__).'/private';
    $dest=$dir.'/'.$file;
    if(!is_dir($dir)||is_link($dir)||is_link($dest))throw new RuntimeException('Private storage is unavailable');
    $temp=$dir.'/.text-review-'.bin2hex(random_bytes(12)).'.tmp';
    if(file_put_contents($temp,$content,LOCK_EX)!==strlen($content))throw new RuntimeException('Failed to save private settings');
    @chmod($temp,0600);
    if(!rename($temp,$dest)){@unlink($temp);throw new RuntimeException('Failed to commit private settings');}
}
function tr_save_config(array $cfg):void {tr_private_save('text_review_config.php',"<?php\nreturn ".var_export($cfg,true).";\n");}
/**
 * Text R1: the domain list in the signed config does not necessarily include
 * topic associations. Preserve signed topic data where provided; use the
 * frozen 12/74 catalog only when topic data was entirely omitted. A missing
 * catalog never silently permits a domain-only submission.
 */
function tr_domain_labels(array $settings):array {
    $raw=$settings['domains']??[];
    if(!is_array($raw))return [];
    $out=[];
    foreach($raw as $key=>$item){
        if(is_array($item)){
            $slug=(string)($item['key']??$item['slug']??(is_string($key)?$key:''));
            $label=$item['label']??$item['name']??null;
        }else{
            $slug=is_string($key)?$key:'';
            $label=$item;
        }
        if(preg_match('/^[a-z][a-z0-9_]{2,90}$/D',$slug) && is_string($label) && trim($label)!==''){
            $out[$slug]=$label;
        }
    }
    return $out;
}
function tr_topic_pairs(array $raw):array {
    $items=[];
    foreach($raw as $key=>$value){
        if(is_array($value)){
            if(array_is_list($value) && count($value)>=2){
                $key=(string)($value[0]??'');$value=$value[1]??'';
            }else{
                $key=(string)($value['key']??$value['slug']??$value['topic']??(is_string($key)?$key:''));
                $value=$value['label']??$value['name']??$value['title']??'';
            }
        }
        if(!is_string($key)||!preg_match('/^[a-z0-9][a-z0-9_-]{1,79}$/iD',$key)||!is_string($value)||trim($value)==='')continue;
        $items[$key]=trim($value);
    }
    return $items;
}
function tr_catalog_from_map(mixed $raw,array $allowed):array {
    if(!is_array($raw))return [];
    $out=[];
    foreach($raw as $domain=>$entries){
        if(!is_string($domain)||!isset($allowed[$domain])||!is_array($entries))continue;
        $topics=tr_topic_pairs($entries);
        if($topics)$out[$domain]=$topics;
    }
    return $out;
}
function tr_subdomain_map(array $settings):array {
    $domains=tr_domain_labels($settings);
    if(!$domains)return [];
    // Prefer the authenticated/signed text-review API when it supplies any
    // topic associations. Do not blend a partial signed taxonomy with fallback.
    foreach(['domain_subdomains','subdomains','topics_by_domain','approved_topics','topic_catalog'] as $name){
        $result=tr_catalog_from_map($settings[$name]??null,$domains);
        if($result)return $result;
    }
    $nested=[];
    if(is_array($settings['domains']??null))foreach($settings['domains'] as $key=>$item){
        if(!is_array($item))continue;
        $domain=(string)($item['key']??$item['slug']??(is_string($key)?$key:''));
        if(isset($domains[$domain]))$nested[$domain]=$item['topics']??$item['subdomains']??[];
    }
    $result=tr_catalog_from_map($nested,$domains);
    if($result)return $result;
    // A false approval flag MUST NOT be circumvented using the local catalog.
    if(array_key_exists('taxonomy_approved',$settings) && $settings['taxonomy_approved']!==true)return [];
    if(array_key_exists('topics_approved',$settings) && $settings['topics_approved']!==true)return [];
    $path=__DIR__.'/text_review_topics.php';
    if(!is_file($path)||is_link($path))return [];
    $catalog=require $path;
    if(!is_array($catalog) || count($catalog)!==12 || array_sum(array_map('count',$catalog))!==74)return [];
    // Domain identity is taken from the live signed text-review config. The
    // local file only supplies topics for those matching live domain keys.
    return tr_catalog_from_map($catalog,$domains);
}
/**
 * Self-contained dependent taxonomy. Every approved choice is present as semantic
 * HTML so an unavailable browser controller never traps reviewers in a form
 * whose required Topic cannot be selected. The dedicated small controller
 * provides the normal progressive filtering and reset on Main domain change.
 */
// Masakhane V75.2 — single owner in the main Text Review controller.
// V75.3 — complete progressively enhanced, approved-only taxonomy renderer.
/** V75.4: native, CSS-selected topic picker; does not require any topic JS. */
function tr_taxonomy_fields(array $settings,string $domain='',string $subdomain='',bool $required=true):string {
    $domains=tr_domain_labels($settings);
    $catalog=tr_subdomain_map($settings);
    $validDomain=$domain!=='' && isset($catalog[$domain]);
    $out='<div class="tr-taxonomy-row tr-v754-taxonomy" data-tr-taxonomy="v754">';
    $out.='<div class="tr-label tr-domain-group"><span class="ux-help-label"><strong>Main domain</strong><button type="button" class="ux-help-trigger" data-help-title="Main domain" data-help="Select a main domain first. The Topic field will then appear with topics from that domain only." aria-label="Help: main domain">?</button></span>';
    $out.='<select name="domain" id="tr-domain" autocomplete="off"'.($required?' required':'').'>'.tr_options($domains,$domain,'Choose main domain').'</select></div>';
    if(!$catalog){
        return $out.'<div class="tr-taxonomy-unavailable" role="alert"><strong>Approved topics unavailable</strong><small>The text-review configuration did not provide approved domain–topic pairs. Do not submit until an administrator resolves the catalog.</small></div></div>';
    }
    // Native select elements are genuinely per-domain. Android never receives
    // a mixed optgroup: only a single matching select becomes visible.
    // Chromium's :has(option:checked) works without JavaScript (incl. native pickers).
    $rules='[data-tr-taxonomy="v754"] > .tr-v754-topic-group{display:none!important;}';
    foreach($catalog as $key=>$topics){
        $key=(string)$key;
        if(!preg_match('/^[a-z][a-z0-9_]{2,90}$/D',$key))continue;
        $rules.='[data-tr-taxonomy="v754"]:has(> .tr-domain-group select[name="domain"] option[value="'.$key.'"]:checked) > .tr-v754-topic-group[data-domain="'.$key.'"]{display:flex!important;}';
    }
    $out.='<style data-tr-v754-css="1">'.$rules.'</style>';
    foreach($catalog as $key=>$topics){
        $key=(string)$key;
        if(!preg_match('/^[a-z][a-z0-9_]{2,90}$/D',$key))continue;
        $out.='<div class="tr-label tr-domain-group tr-v754-topic-group" data-domain="'.h($key).'">';
        $out.='<span class="ux-help-label"><strong>Topic</strong><button type="button" class="ux-help-trigger" data-help-title="Topic" data-help="Choose an approved topic under the selected main domain." aria-label="Help: topic">?</button></span>';
        $out.='<select name="tr_domain_topic['.h($key).']" data-tr-topic-for="'.h($key).'" autocomplete="off"><option value="">Choose a topic</option>';
        foreach($topics as $topicKey=>$label){
            $topicKey=(string)$topicKey;
            $selected=$validDomain && $domain===$key && $subdomain!=='' && $topicKey===$subdomain;
            $out.='<option value="'.h($topicKey).'"'.($selected?' selected':'').'>'.h((string)$label).'</option>';
        }
        $out.='</select></div>';
    }
    return $out.'</div>';
}
/** Only use the topic posted under the selected domain. Ignore all other fields. */
function tr_v754_posted_topic(string $domain):string {
    if(!preg_match('/^[a-z][a-z0-9_]{2,90}$/D',$domain))return '';
    $values=$_POST['tr_domain_topic']??null;
    if(!is_array($values))return '';
    $value=$values[$domain]??null;
    return is_string($value)?$value:'';
}
/** Confirm taxonomy using the existing approved mapping, on the server. */
function tr_with_subdomain(array $payload,array $settings):array {
    $needsTopic=!isset($payload['decision'])||$payload['decision']==='approve';
    if(!$needsTopic)return $payload;
    $domain=(string)($payload['domain']??'');
    $subdomain=tr_v754_posted_topic($domain);
    $map=tr_subdomain_map($settings);
    if(!$map)throw new DomainException('The approved topic catalog is unavailable. No review was submitted.');
    if($domain===''||$subdomain===''||!isset($map[$domain][$subdomain])){
        throw new DomainException('Choose a valid topic belonging to the selected main domain. No review was submitted.');
    }
    $payload['subdomain']=$subdomain;
    return $payload;
}

/** After a previously authorized historical assignment is saved, never
 * leave the user on a now-revoked review page (which would return HTTP 403).
 */
function tr_v84_leave_rescued_review(array $user,string $previousKind,string $returnKind):never {
    unset($_SESSION['tr_v84_resume_only']);
    $_SESSION['tr_active_'.$previousKind]=null;
    notify('success','Your unfinished '.($previousKind==='sentence'?'Sentence':'Conversation Starter').' review was saved. Continue your currently assigned work.');
    if(in_array($returnKind,['sentence','conversation_starter'],true) && tr_v84_has_role($user,$returnKind))
        tr_redirect(['tab'=>'review','type'=>$returnKind]);
    header('Location: '.linkto('prompt_annotations'),true,303);
    exit;
}

/** V84: only the backend's *specific* cross-type active-review conflict can
 * initiate a recovery. Version conflicts, 401/403/500 and malformed responses
 * retain their ordinary error behavior, with no destructive reassignment.
 */
function tr_v84_unfinished_other_type(Throwable $error):?string {
    $m=[];
    if(!preg_match('/^HTTP 409: You already have an unfinished (sentence|conversation starter) review\. Open that tab and complete it before starting another prompt type\.$/D',
        $error->getMessage(),$m))return null;
    return $m[1]==='sentence'?'sentence':'conversation_starter';
}
/** POST /next is already idempotent for an unfinished assignment of this type.
 * Do not create, delete or reassign work locally. Explicit authorization is
 * checked BEFORE signing for the target type; the API checks it again.
 */
function tr_v84_claim_or_resume(string $kind,bool $historicalOnly=false):array {
    global $u;
    // Historical recovery is reached ONLY after the gateway's precise
    // cross-type 409, never through a user-supplied form parameter.
    if(!in_array($kind,['sentence','conversation_starter'],true) || (!$historicalOnly && !tr_v84_has_role($u,$kind)))
        throw new DomainException('You no longer have permission to finish this review. Ask the administrator to restore the assigned role; the unfinished work has not been removed.');
    $actorRole=($u['role']??'')==='admin'?'coordinator':($kind==='sentence'?'annotator':'reviewer');
    return tr_call('POST','/v1/text-review/next',[],['prompt_type'=>$kind,'worker_session_id'=>tr_v95_worker($u)],null,$actorRole);
}

function tr_next_item(array $result):?array {
    foreach(['item','next_item','assignment','candidate'] as $name){
        if(isset($result[$name])&&is_array($result[$name])){
            $item=$result[$name];
            if(!empty($item['assignment_id'])&&!empty($item['candidate_id']))return $item;
            if(isset($item['candidate'])&&is_array($item['candidate'])&&!empty($item['id'])&&!empty($item['candidate']['id'])){
                $c=$item['candidate'];$c['assignment_id']=$item['id'];$c['candidate_id']=$c['id'];
                return $c;
            }
            throw new DomainException('The API returned a claimed prompt without its assignment reference. Contact the administrator; no further claim was attempted.');
        }
    }
    if(!empty($result['assignment_id'])&&!empty($result['candidate_id']))return $result;
    if(!empty($result['empty'])||(array_key_exists('item',$result)&&$result['item']===null))return null;
    if(in_array((string)($result['status']??''),['empty','none','no_work','no_assignment'],true))return null;
    throw new DomainException('The next-prompt endpoint returned an unexpected response structure. The API contract needs checking before another claim.');
}
function tr_options(array $items,string $selected='',string $empty='Select a category'):string {
    $html='<option value="">'.h($empty).'</option>';
    foreach($items as $key=>$label)$html.='<option value="'.h($key).'"'.($key===$selected?' selected':'').'>'.h($label).'</option>';
    return $html;
}
function tr_field(string $title,string $name,string $value='',string $type='text',bool $required=false):string{
    return '<label class="tr-label">'.h($title).'<input type="'.h($type).'" name="'.h($name).'" value="'.h($value).'" '.($required?'required':'').'></label>';
}
function tr_type(string $value):string{return in_array($value,['sentence','conversation_starter'],true)?$value:'conversation_starter';}
function tr_reviewer_name(mixed $id):string {
    if(!$id)return 'Not assigned';
    static $cache=[];$id=(int)$id;
    if(!isset($cache[$id])){
        try{$name=query('SELECT display_name FROM supervisors WHERE id=?',[$id])->fetchColumn();$cache[$id]=$name?(string)$name:'Reviewer #'.$id;}
        catch(Throwable){$cache[$id]='Reviewer #'.$id;}
    }
    return $cache[$id];
}
/** V45 reviewer-specific counts: never derive allocated quantity from global candidate status. */
function tr_v45_workload(): ?array {
    try {
        $response=tr_get('/v1/text-review/workload');
        return is_array($response)&&isset($response['mine'])&&is_array($response['mine'])?$response:null;
    } catch(Throwable $error) {
        error_log('Text-review workload API unavailable: '.get_class($error));
        return null;
    }
}
function tr_v45_cards(array $workload,string $type,string $role):string {
    $mine=array_values(array_filter($workload['mine']??[],static fn($r)=>is_array($r)&&($r['prompt_type']??'')===$type));
    $mine=$mine[0]??[];
    $allocated=(int)($mine['allocated']??0);
    $completed=(int)($mine['completed']??0);
    $remaining=(int)($mine['remaining']??0);
    if($role==='coordinator'){
        $allocated=0;$completed=0;$remaining=0;
        foreach(($workload['reviewers']??[]) as $row){if(($row['prompt_type']??'')!==$type)continue;
            $allocated+=(int)($row['allocated']??0);$completed+=(int)($row['completed']??0);$remaining+=(int)($row['remaining']??0);
        }
    }
    $inProgress=isset($_SESSION['tr_active_'.$type])&&is_array($_SESSION['tr_active_'.$type])?1:0;
    $labels=$role==='coordinator'?['Total allocated','Completed reviews','Remaining reviews','Unallocated pool']:['Allocated to me','Completed','Remaining','Current item'];
    $values=[$allocated,$completed,$remaining,$role==='coordinator'?(int)($workload['available_unallocated'][$type]??0):$inProgress];
    $html='<section class="tr-v45-workload" aria-label="'.h(ucwords(str_replace('_',' ',$type))).' workload"><h3>'.h($type==='sentence'?'Sentence workload':'Conversation-starter workload').'</h3><div class="tr-v45-cards">';
    foreach($labels as $i=>$label)$html.='<div class="tr-v45-card"><span>'.h($label).'</span><strong>'.number_format($values[$i]).'</strong></div>';
    return $html.'</div><p>These figures come from saved reviewer allocations and decisions, not shared-queue estimates.</p></section>';
}
/** Active reviewers with API-compatible independent-review permissions. */
function tr_v451_eligible_reviewers(string $type):array {
    $roles=tr_roles();$members=query("SELECT id,display_name FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY display_name,id")->fetchAll(PDO::FETCH_ASSOC);
    $eligible=[];
    foreach($members as $member){
        $id=(int)$member['id'];$p=tr_role_flags($roles[(string)$id]??null);
        if(($type==='sentence'&&$p['sentence'])||($type==='conversation_starter'&&$p['starter']))$eligible[$id]=(string)$member['display_name'];
    }
    return $eligible;
}
function tr_v91_supervisors():array {
    $roles=tr_roles();$people=query("SELECT id,display_name FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY display_name,id")->fetchAll(PDO::FETCH_ASSOC);
    $list=[];
    foreach($people as $person){
        $id=(int)$person['id'];$flags=tr_role_flags($roles[(string)$id]??null);
        if($flags['supervisor'])$list[$id]=(string)$person['display_name'];
    }
    return $list;
}
/** V105: list active supervisor accounts across ALL annotation disciplines.
 * Role grants remain explicit and type-specific. Picture and independent roles
 * are not modified when enabling a text primary reviewer. */
function tr_v105_active_supervisors(): array {
    $members=query("SELECT id,display_name FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY display_name,id")->fetchAll(PDO::FETCH_ASSOC);
    $out=[];
    foreach($members as $m){$id=(int)$m['id'];if($id>0)$out[$id]=(string)$m['display_name'];}
    return $out;
}
/** V92.3: The independent workload contract is separate from PRIMARY /workload.
 * Prefer an authenticated actor's row in reviewers (the same source used by
 * the admin allocation roster); accept mine if supplied. Missing fields are
 * UNKNOWN, never silently converted to zero. No other actor's data is shown.
 */
function tr_v923_independent_counts(array $data,int $actorId,string $kind): ?array {
    if($actorId<=0)return null;
    $row=null;
    foreach(($data['reviewers']??[]) as $candidate){
        if(!is_array($candidate))continue;
        $candidateId=(int)($candidate['actor_id']??$candidate['reviewer_actor_id']??0);
        $candidateType=(string)($candidate['prompt_type']??$kind);
        if($candidateId===$actorId&&$candidateType===$kind){$row=$candidate;break;}
    }
    if($row===null){
        $mine=$data['mine']??null;
        if(is_array($mine)){
            if(array_is_list($mine)){
                foreach($mine as $entry){
                    if(is_array($entry)&&($entry['prompt_type']??$kind)===$kind
                      && (!isset($entry['actor_id'])||(int)$entry['actor_id']===$actorId)){$row=$entry;break;}
                }
            }elseif(isset($mine[$kind])&&is_array($mine[$kind])){$row=$mine[$kind];}
            elseif(isset($mine['total'])||isset($mine['allocated'])||isset($mine['remaining'])){
                if(!isset($mine['actor_id'])||(int)$mine['actor_id']===$actorId)$row=$mine;
            }
        }
    }
    if($row===null)return null;
    $totalKey=array_key_exists('total',$row)?'total':(array_key_exists('allocated',$row)?'allocated':null);
    if($totalKey===null||!array_key_exists('completed',$row))return null;
    $allocated=max(0,(int)$row[$totalKey]);
    $completed=max(0,(int)$row['completed']);
    $remaining=array_key_exists('remaining',$row)?max(0,(int)$row['remaining']):max(0,$allocated-$completed);
    // Never imply successful assignment counts from contradictory API fields.
    if($completed>$allocated||$remaining>$allocated||$completed+$remaining>$allocated)return null;
    return ['allocated'=>$allocated,'completed'=>$completed,'remaining'=>$remaining];
}
function tr_v923_independent_cards(?array $summary,string $kind,bool $activeItem=false):string {
    $name=$kind==='sentence'?'Sentence':'Conversation-starter';
    $available=$summary!==null&&!($activeItem&&$summary['remaining']===0);
    $allocated=$available?number_format($summary['allocated']):'—';
    $completed=$available?number_format($summary['completed']):'—';
    $remaining=$available?number_format($summary['remaining']):'—';
    $percentage=$available&&$summary['allocated']>0?(int)round(100*$summary['completed']/$summary['allocated']):null;
    $progress=$percentage===null?'—':$percentage.'%';
    $width=$percentage??0;
    $html='<section class="tr-v92-count-wrap" aria-label="'.h($name).' independent QC workload">'.
      '<h3 class="tr-v92-count-heading">'.h($name).' independent QC workload</h3>'.
      '<div class="tr-v92-metrics" data-v92-metrics>'.
      '<div><small>Independently allocated</small><strong>'.$allocated.'</strong></div>'.
      '<div><small>Completed</small><strong>'.$completed.'</strong></div>'.
      '<div><small>Remaining</small><strong>'.$remaining.'</strong></div>'.
      '<div><small>Progress</small><strong>'.$progress.'</strong></div></div>'.
      '<div class="tr-v92-progress" role="progressbar" aria-label="Independent review completion" aria-valuemin="0" aria-valuemax="100"'.($percentage===null?'':' aria-valuenow="'.$percentage.'"').'><span style="width:'.$width.'%"></span></div>';
    if(!$available){$html.='<p class="tr-v92-help" role="status">Independent QC totals are not available from the signed service for your account. This does not mean you have zero assignments. The active review queue is authoritative.</p>';}
    return $html.'</section>';
}
/** MANUAL_PRIMARY_V103: admin-controlled primary workload allocation. */
function tr_v45_allocation_panel(array $workload,string $type):string {
    $eligible=tr_v451_eligible_reviewers($type);
    $html='<section class="tr-panel"><h2>Primary annotation workload distribution</h2>';
    $html.='<p>Automatic distribution is available, or you can manually set the number of <strong>unstarted primary reviews</strong> for each eligible annotator. Completed and started work, and independent QC, are protected.</p>';
    $html.='<p class="tr-meta"><strong>'.count($eligible).' active '.($type==='sentence'?'Sentence':'Conversation Starter').' annotators</strong> · 10% blind second annotations remain separately managed.</p>';
    $html.='<div class="tr-table-scroll"><table class="tr-data-table"><thead><tr><th>Annotator</th><th>Prompt type</th><th>Total allocated (including overlap)</th><th>Completed</th><th>Remaining</th></tr></thead><tbody>';
    $rows=[];
    foreach(($workload['reviewers']??[]) as $row)if(is_array($row)&&($row['prompt_type']??'')===$type)$rows[(int)($row['actor_id']??0)]=$row;
    foreach($eligible as $id=>$name){$r=$rows[$id]??[];
        $html.='<tr><td>'.h($name).'</td><td>'.h($type==='sentence'?'Sentences':'Conversation starters').'</td><td>'.number_format((int)($r['allocated']??0)).'</td><td>'.number_format((int)($r['completed']??0)).'</td><td>'.number_format((int)($r['remaining']??0)).'</td></tr>';
    }
    if(!$eligible)$html.='<tr><td colspan="5">No annotators authorized for this type. Add roles in Admin setup.</td></tr>';
    $html.='</tbody></table></div>';
    try{$state=tr_get('/v1/text-review/manual/preview',['prompt_type'=>$type]);}
    catch(Throwable $e){return $html.tr_error('Manual allocation API is not available yet. The DigitalOcean V103 service must be installed first.').'</section>';}
    $mode=(string)($state['mode']??'automatic');
    $available=(int)($state['unstarted_available']??0);
    $current=is_array($state['current_unstarted']??null)?$state['current_unstarted']:[];
    $html.='<div class="tr-manual-primary"><h3>Manual primary allocation</h3>';
    $html.='<p><strong>Current mode: '.h(ucfirst($mode)).'</strong> · <strong>'.number_format($available).'</strong> unstarted primary prompts can currently be redistributed. This is not the same as the remaining-reviews figure, which also includes started and blind-second work.</p>';
    $html.='<p class="tr-meta">Enter the exact number of unstarted prompts to assign to each person. If the total is lower than the available pool, the remainder will stay unallocated until you change the targets or return to Automatic.</p>';
    if(!$eligible)return $html.'</div></section>';
    $html.='<form method="post" action="'.h(tr_url(['tab'=>'allocations','type'=>$type])).'" class="tr-form">'.csrf_input().'<input type="hidden" name="action" value="manual_preview"><input type="hidden" name="prompt_type" value="'.h($type).'">';
    $html.='<div class="tr-manual-grid">';
    foreach($eligible as $id=>$name){
        $n=(int)($current[$id]??$current[(string)$id]??0);
        $html.='<label class="tr-label">'.h($name).' <small>Currently unstarted: '.number_format($n).'</small><input required type="number" min="0" max="'.max(0,$available).'" step="1" inputmode="numeric" name="manual_targets['.(int)$id.']" value="'.$n.'"></label>';
    }
    $html.='</div><div class="tr-actions"><button class="btn primary" type="submit">Preview manual distribution</button></div></form>';
    $key='tr_manual_primary_v103_'.$type;
    $draft=$_SESSION[$key]??null;
    if(is_array($draft) && (int)($draft['at']??0)>=time()-900){
        $targets=is_array($draft['targets']??null)?$draft['targets']:[];
        $sum=array_sum($targets);
        $html.='<div class="tr-manual-preview"><h3>Proposed distribution — confirmation required</h3>';
        $html.='<p>'.number_format((int)$sum).' unstarted primary reviews will be distributed. '.number_format(max(0,$available-(int)$sum)).' will remain unallocated if the workload is unchanged. Existing completed and started work is not reassigned.</p>';
        $html.='<div class="tr-table-scroll"><table class="tr-data-table"><thead><tr><th>Annotator</th><th>Current unstarted</th><th>Proposed unstarted</th></tr></thead><tbody>';
        foreach($eligible as $id=>$name){$old=(int)($current[$id]??$current[(string)$id]??0);$new=(int)($targets[$id]??$targets[(string)$id]??0);
            $html.='<tr><td>'.h($name).'</td><td>'.number_format($old).'</td><td><strong>'.number_format($new).'</strong></td></tr>';
        }
        $html.='</tbody></table></div><form method="post" action="'.h(tr_url(['tab'=>'allocations','type'=>$type])).'">'.csrf_input().'<input type="hidden" name="action" value="manual_apply"><input type="hidden" name="prompt_type" value="'.h($type).'">';
        $html.='<label class="tr-check"><input type="checkbox" name="confirm_manual" value="yes" required> I confirm the new unstarted workload distribution.</label><div class="tr-actions"><button class="btn primary" type="submit">Apply manual allocation</button></div></form></div>';
    }
    if($mode==='manual'){
        $html.='<form method="post" action="'.h(tr_url(['tab'=>'allocations','type'=>$type])).'" class="tr-form tr-manual-automatic">'.csrf_input().'<input type="hidden" name="action" value="manual_auto"><input type="hidden" name="prompt_type" value="'.h($type).'">';
        $html.='<label class="tr-check"><input type="checkbox" name="confirm_auto" value="yes" required> Switch this prompt type back to automatic distribution of unstarted primary reviews.</label><div class="tr-actions"><button class="btn outline" type="submit">Restore automatic distribution</button></div></form>';
    }
    return $html.'</div></section>';
}
/** MANUAL_PRIMARY_TRANSFER_V104: administrator transfer of ALL pending tasks. */
function tr_v104_transfer_panel(array $workload,string $type):string {
    $eligible=tr_v451_eligible_reviewers($type);
    $rows=[];
    foreach(($workload['reviewers']??[]) as $r)if(is_array($r) && ($r['prompt_type']??'')===$type && (int)($r['remaining']??0)>0)
        $rows[(int)$r['actor_id']]=$r;
    $source=(int)($_GET['transfer_from']??0);
    $names=$eligible;
    if($rows){
        $ids=array_keys($rows);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        try{
            foreach(query('SELECT id,display_name FROM supervisors WHERE id IN ('.$marks.')',$ids)->fetchAll(PDO::FETCH_ASSOC) as $member)
                $names[(int)$member['id']]=(string)$member['display_name'];
        }catch(Throwable $e){}
    }
    $out='<section class="tr-panel tr-transfer-v104" aria-label="Transfer remaining annotation workload"><h2>Transfer remaining workload</h2>'.
      '<p>Move <strong>all incomplete reviews</strong> from one member to one or more others, including unstarted assignments, unfinished claimed primary reviews and unfinished blind second annotations. Completed reviews are not moved.</p>'.
      '<form method="get" action="index.php" class="tr-form tr-transfer-select">'.
      '<input type="hidden" name="page" value="text_review"><input type="hidden" name="tab" value="allocations">'.
      '<input type="hidden" name="type" value="'.h($type).'">'.
      '<label class="tr-label">Transfer remaining work from<select name="transfer_from" required><option value="">Select member</option>';
    foreach($rows as $id=>$r)$out.='<option value="'.(int)$id.'"'.($id===$source?' selected':'').'>'.h($names[$id]??('Reviewer #'.$id)).' — '.number_format((int)$r['remaining']).' remaining</option>';
    $out.='</select></label><button class="btn outline" type="submit">Load pending workload</button></form>';
    if(!$rows)return $out.'<p>No remaining workload currently reported.</p></section>';
    if($source<=0||!isset($rows[$source]))return $out.'</section>';
    try{$state=tr_get('/v1/text-review/transfer/preview',['prompt_type'=>$type,'source_actor_id'=>$source]);}
    catch(Throwable $e){return $out.tr_error('Cannot safely calculate transferable workload: '.($e instanceof DomainException?$e->getMessage():'Check the DigitalOcean transfer service and active assignments.')).'</section>';}
    $count=(int)($state['total_pending']??0);
    $c=$state['counts']??[];
    $out.='<div class="tr-transfer-breakdown"><strong>'.number_format($count).' pending reviews to transfer</strong>'.
      '<p>Unstarted primary: '.number_format((int)($c['primary_unstarted']??0)).' · Already claimed primary: '.number_format((int)($c['primary_claimed']??0)).' · Unfinished blind second: '.number_format((int)($c['blind_second_unfinished']??0)).'</p></div>';
    if(!$count)return $out.'<p>This member has no pending reviews.</p></section>';
    $roster=array_map('intval',$state['roster']??[]);
    $out.='<form method="post" action="'.h(tr_url(['tab'=>'allocations','type'=>$type])).'" class="tr-form">'.csrf_input().
       '<input type="hidden" name="action" value="transfer_prepare"><input type="hidden" name="prompt_type" value="'.h($type).'">'.
       '<input type="hidden" name="source_actor_id" value="'.$source.'"><h3>Choose recipients</h3>'.
       '<p>Choose from the enabled annotators below. To include a supervisor from Pictures, independent QC, or the other text category, first enable that person in the section beneath this form. Equal shares split evenly; custom shares total 100%.</p>'.
       '<div class="tr-transfer-grid">';
    foreach($roster as $id){if($id===$source || !isset($eligible[$id]))continue;
        $out.='<label class="tr-transfer-person"><span><input type="checkbox" name="transfer_recipients[]" value="'.$id.'"> '.h($eligible[$id]).'</span>'.
           '<span>Custom share (%) <input type="number" min="0" max="100" step="1" inputmode="numeric" name="transfer_percent['.$id.']" placeholder="0–100"></span></label>';
    }
    $out.='</div><div class="tr-actions"><label><input type="radio" name="share_mode" value="equal" checked> Equal shares</label>'.
       '<label><input type="radio" name="share_mode" value="custom"> Custom percentages</label></div>'.
       '<button class="btn primary" type="submit">Preview full transfer</button></form>';
    // V105: grant the selected TEXT-review permission explicitly before transfer.
    // All active supervisors remain visible even if currently assigned only to
    // Picture Annotation, independent checks, or the other text-review type.
    $everyone=tr_v105_active_supervisors();
    $outside=[];
    foreach($everyone as $id=>$display){
        if($id===$source || (in_array($id,$roster,true)&&isset($eligible[$id])))continue;
        $outside[$id]=$display;
    }
    if($outside){
        $out.='<div class="tr-transfer-cross-team" style="margin-top:1rem;padding:1rem;border:1px solid var(--border,#dce2eb);border-radius:12px">'.
          '<h3>Other active supervisors</h3><p>These members may currently work on Pictures, independent checks, or the other text type. Enable the required <strong>'.h($type==='sentence'?'Sentence':'Conversation Starter').'</strong> primary-review permission before transferring work to them. This does not remove their other roles or move any reviews.</p>';
        foreach($outside as $id=>$name){
            $out.='<form method="post" class="tr-transfer-cross-team-row" style="display:flex;align-items:center;justify-content:space-between;gap:.75rem;flex-wrap:wrap;margin:.65rem 0" action="'.h(tr_url(['tab'=>'allocations','type'=>$type,'transfer_from'=>$source])).'">'.csrf_input().
              '<input type="hidden" name="action" value="transfer_enable_recipient">'.
              '<input type="hidden" name="prompt_type" value="'.h($type).'">'.
              '<input type="hidden" name="source_actor_id" value="'.$source.'">'.
              '<input type="hidden" name="recipient_actor_id" value="'.(int)$id.'">'.
              '<input type="hidden" name="roles_revision" value="'.h(hash('sha256',json_encode(tr_roles(),JSON_THROW_ON_ERROR))).'">'.
              '<strong>'.h($name).'</strong><button class="btn outline" type="submit">Enable for '.h($type==='sentence'?'Sentences':'Conversation Starters').'</button></form>';
        }
        $out.='</div>';
    }
    $key='tr_transfer_v104_'.$type;$draft=$_SESSION[$key]??null;
    if(is_array($draft)&&(int)($draft['source']??0)===$source && (int)($draft['at']??0)>=time()-900){
        $out.='<div class="tr-transfer-preview"><h3>Confirm the full transfer — no work moved yet</h3>'.
          '<p><strong>'.number_format((int)$draft['total']).'</strong> incomplete reviews will leave '.h($names[$source]??('Reviewer #'.$source)).'.</p>'.
          '<table class="tr-data-table"><thead><tr><th>Recipient</th><th>Reviews to receive</th><th>Share</th></tr></thead><tbody>';
        foreach((array)$draft['targets'] as $id=>$n)$out.='<tr><td>'.h($eligible[(int)$id]??('Reviewer #'.$id)).'</td><td>'.number_format((int)$n).'</td><td>'.h((string)round(100*(int)$n/max(1,(int)$draft['total']),1)).'%</td></tr>';
        $out.='</tbody></table><p><strong>Important:</strong> Incomplete claimed reviews will be revoked and returned to the queue for the selected recipients. Any unsaved text still open in the former reviewer\'s browser cannot be recovered. Existing saved decisions remain unchanged. Blind second reviews will remain independent of their primary reviewers.</p>'.
          '<form method="post" action="'.h(tr_url(['tab'=>'allocations','type'=>$type])).'">'.csrf_input().
          '<input type="hidden" name="action" value="transfer_apply"><input type="hidden" name="prompt_type" value="'.h($type).'">'.
          '<input type="hidden" name="source_actor_id" value="'.$source.'">'.
          '<label class="tr-check"><input type="checkbox" name="confirm_transfer_all" value="yes" required> Transfer the entire remaining workload shown.</label>'.
          '<label class="tr-check"><input type="checkbox" name="confirm_claimed_takeover" value="yes" required> I understand unfinished claimed sessions may be cancelled and unsaved browser changes lost.</label>'.
          '<div class="tr-actions"><button class="btn primary" type="submit">Confirm full transfer</button></div></form></div>';
    }
    return $out.'</section>';
}

function tr_error(string $text):string{return '<div class="tr-alert tr-error">'.h($text).'</div>';}
function tr_notice(string $text):string{return '<div class="tr-alert tr-ok">'.h($text).'</div>';}

// Respect an explicit sidebar entry or an existing typed bookmark. The old
// combined URL defaults to the first authorized workspace for that identity.
$tab=(string)($_GET['tab']??'overview');
$allowedTabs=['overview','allocations','independent_allocations','independent','create','mine','review','register','qa','releases','setup'];
if(!in_array($tab,$allowedTabs,true))$tab='overview';
if(in_array($tab,['setup','allocations','independent_allocations'],true) && ($u['role']??'')!=='admin')$tab='overview';
$type=tr_type((string)($_GET['type']??tr_default_type($u)));
if(in_array($tab,['create','mine'],true)){
    if(!tr_starter_creation_enabled()){
        http_response_code(403);
        exit('Conversation-starter creation is disabled by the administrator.');
    }
    $type='conversation_starter';
}
$role=tr_role($u);
$conf=tr_cfg();
$active=($role!==null && !empty($conf['enabled']));
// In addition to sidebar filtering, reject manually entered/forged links.
// Setup may work even when the API is disabled, for administrator recovery.
if(!tr_may_open_type($u,$type)){
    http_response_code(403);
    exit('This annotation type is not assigned to your account. Contact an administrator to request access.');
}
$assignedFlags=($u['role']??'')==='admin'?
    ['sentence'=>true,'starter'=>true,'creator'=>true,'supervisor'=>true]:
    tr_role_flags(tr_roles()[(string)(int)($u['id']??0)]??null);
if(($tab==='review' && !tr_may_review($u,$type)) ||
   (in_array($tab,['create','mine'],true)&&!$assignedFlags['creator']) ||
   ($tab==='qa'&&!$assignedFlags['supervisor']) ||
   ($tab==='releases'&&($u['role']??'')!=='admin')){
    http_response_code(403);
    exit('This text-review workspace action is not assigned to your account.');
}
$err='';$success='';$trFailedDecision=null;$settings=['domains'=>[],'features'=>['sentence'=>false,'conversation_starter'=>false,'writes'=>false]];
if(!$active && ($u['role']??'')==='admin' && $tab==='overview')$tab='setup';

if($active){
    try{$settings=tr_get('/v1/text-review/config');}
    catch(Throwable $e){$err=$e->getMessage();}
}

// Keep the old API endpoints, but prevent performing the other module's
// actions by editing only the visible tab or a form target.
if($_SERVER['REQUEST_METHOD']==='POST' && ($u['role']??'')!=='admin'){
    $requestedAction=(string)($_POST['action']??'');
    $postedKind=(string)($_POST['prompt_type']??'');
    if(in_array($requestedAction,['draft_create','draft_update','draft_submit'],true) && $type!=='conversation_starter'){
        http_response_code(403);exit('Conversation-starter creation is not part of this workspace.');
    }
    if(in_array($requestedAction,['next','decision'],true)){
        if(!in_array($postedKind,['sentence','conversation_starter'],true) || $postedKind!==$type || !tr_may_review($u,$type)){
            http_response_code(403);exit('This review type is not assigned to your account.');
        }
    }
}
// V91: no unprivileged form may invoke coordinator assignment endpoints.
if($_SERVER['REQUEST_METHOD']==='POST'){
    $v91Action=(string)($_POST['action']??'');
    if(in_array($v91Action,['independent_preview','independent_activate'],true)
        && ($u['role']??'')!=='admin'){
        http_response_code(403);exit('Coordinator permission required.');
    }
    if($v91Action==='independent_decision'){
        $roleFlags=tr_role_flags(tr_roles()[(string)(int)($u['id']??0)]??null);
        if($tab!=='independent' || ($_POST['prompt_type']??'')!==$type
            || !(($u['role']??'')==='admin'||$roleFlags['supervisor'])){
            http_response_code(403);exit('Independent supervisor permission required.');
        }
    }
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    check_csrf();
    $action=(string)($_POST['action']??'');
    if($action==='parallel_heartbeat'){
        header('Content-Type: application/json; charset=utf-8');
        try{
            $kind=tr_type((string)($_POST['prompt_type']??''));
            if(!tr_may_review($u,$kind))throw new DomainException('Not authorized');
            $current=$_SESSION['tr_active_'.$kind]??null;
            if(!is_array($current)||!hash_equals((string)($current['assignment_id']??''),(string)($_POST['assignment_id']??'')))
                throw new DomainException('Session assignment changed');
            $result=tr_post('/v1/text-review/parallel/heartbeat',[
                'worker_session_id'=>tr_v95_worker($u),
                'assignment_id'=>(string)$current['assignment_id']]);
            echo json_encode(['active'=>!empty($result['active'])]);
        }catch(Throwable $e){http_response_code(409);echo json_encode(['active'=>false,'message'=>'Reservation needs reloading']);}
        exit;
    }
    // This blocks forged forms as well as hidden links, for admins and creators.
    if(in_array($action,['draft_create','draft_update','draft_submit'],true)&&!tr_starter_creation_enabled()){
        http_response_code(403);
        exit('Conversation-starter creation is disabled by the administrator. No draft was modified.');
    }
    try{
        if(in_array($action,['transfer_enable_recipient','transfer_prepare','transfer_apply','manual_preview','manual_apply','manual_auto','roles_bulk_save','role_save','roles_sync','setup_save','setup_test','picture_access_save','starter_creation_toggle','parallel_account_save'],true)){
            if(($u['role']??'')!=='admin')throw new DomainException('Admin access required');
if($action==='transfer_enable_recipient'){
    if($tab!=='allocations'||$role!=='coordinator'||($u['role']??'')!=='admin')
        throw new DomainException('Only an administrator can authorize an additional reviewer.');
    $kind=tr_type((string)($_POST['prompt_type']??''));
    if($kind!==$type)throw new DomainException('Prompt type changed; reload the page.');
    $source=filter_var($_POST['source_actor_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $recipient=filter_var($_POST['recipient_actor_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($source===false||$recipient===false||$source===$recipient)throw new DomainException('Select a different active supervisor.');
    $all=tr_v105_active_supervisors();
    if(!isset($all[(int)$recipient]))throw new DomainException('The selected account is no longer an active supervisor.');
    // Prevent a stale administrator tab overwriting another role update.
    $before=tr_roles();
    $oldRevision=hash('sha256',json_encode($before,JSON_THROW_ON_ERROR));
    if(!hash_equals($oldRevision,(string)($_POST['roles_revision']??'')))
        throw new DomainException('Supervisor roles changed. Reload before enabling another reviewer.');
    $next=$before;$flags=tr_role_flags($next[(string)$recipient]??null);
    $permission=$kind==='sentence'?'sentence':'starter';
    $flags[$permission]=true;
    $next[(string)$recipient]=$flags;
    $changed=($before!==$next);
    if($changed)tr_private_save('text_review_roles.php',"<?php\nreturn ".var_export($next,true).";\n");
    try {
        // This endpoint updates only one recipient in the corresponding
        // DigitalOcean reviewer roster; it does not run auto/reconcile.
        $response=tr_post('/v1/text-review/transfer/roster/enable',[
            'prompt_type'=>$kind,'recipient_actor_id'=>(int)$recipient]);
        if(empty($response['confirmed']))throw new RuntimeException('DigitalOcean did not confirm recipient eligibility.');
    }catch(Throwable $e){
        // Restore the previous Hostinger role only if our grant is still current.
        // Do not overwrite a concurrent role change made by another administrator.
        if($changed){
            try{$current=tr_roles();
                if(hash_equals(hash('sha256',json_encode($current,JSON_THROW_ON_ERROR)),hash('sha256',json_encode($next,JSON_THROW_ON_ERROR))))
                    tr_private_save('text_review_roles.php',"<?php\nreturn ".var_export($before,true).";\n");
            }catch(Throwable $ignored){error_log('Masakhane V105: reviewer role rollback needs administrator inspection');}
        }
        throw $e;
    }
    notify('success',$all[(int)$recipient].' enabled for '.($kind==='sentence'?'Sentences':'Conversation Starters').' primary reviews. No existing assignments moved. Select this recipient and preview the transfer.');
    tr_redirect(['tab'=>'allocations','type'=>$kind,'transfer_from'=>(int)$source]);
}elseif(in_array($action,['transfer_prepare','transfer_apply'],true)){

    if($tab!=='allocations'||$role!=='coordinator'||($u['role']??'')!=='admin')throw new DomainException('Only the administrator may transfer outstanding reviews.');
    $kind=tr_type((string)($_POST['prompt_type']??''));
    if($kind!==$type)throw new DomainException('Review type changed. Reload this page.');
    $source=(int)($_POST['source_actor_id']??0);
    if($source<=0)throw new DomainException('Select the person whose remaining work must be transferred.');
    $eligible=tr_v451_eligible_reviewers($kind);
    $server=tr_get('/v1/text-review/transfer/preview',['prompt_type'=>$kind,'source_actor_id'=>$source]);
    if(empty($server['revision'])||empty($server['total_pending']))throw new DomainException('This person has no transferable pending reviews.');
    $roster=array_map('intval',$server['roster']??[]);
    $recipients=array_values(array_filter(array_map('intval',(array)($_POST['transfer_recipients']??[])),fn($id)=>$id>0));
    $key='tr_transfer_v104_'.$kind;
    if($action==='transfer_prepare'){
        if(!$recipients || count($recipients)!==count(array_unique($recipients)))throw new DomainException('Select at least one recipient without duplicates.');
        if(in_array($source,$recipients,true))throw new DomainException('A member cannot transfer unfinished work to themselves.');
        $shares=[];$equal=(string)($_POST['share_mode']??'equal')==='equal';
        if(!in_array((string)($_POST['share_mode']??''),['equal','custom'],true))throw new DomainException('Choose equal or custom percentage allocation.');
        foreach($recipients as $id){
            if(!in_array($id,$roster,true)||!isset($eligible[$id]))throw new DomainException('Recipient permissions changed. Reload and preview.');
            $raw=(string)(($_POST['transfer_percent']??[])[$id]??'');
            if(!$equal && !preg_match('/^(0|[1-9][0-9]?)$|^100$/D',$raw))throw new DomainException('Enter a percentage between 0 and 100 for every recipient.');
            $shares[$id]=$equal?0:(int)$raw;
        }
        if(!$equal && array_sum($shares)!==100)throw new DomainException('Custom percentages must add up to exactly 100%.');
        $result=tr_post('/v1/text-review/transfer/validate',[
            'prompt_type'=>$kind,'source_actor_id'=>$source,'revision'=>(string)$server['revision'],
            'shares'=>$shares,'equal'=>$equal]);
        if(empty($result['valid'])||array_sum($result['targets']??[])!==(int)$server['total_pending'])throw new RuntimeException('DigitalOcean did not verify that all remaining reviews can transfer.');
        $_SESSION[$key]=['at'=>time(),'source'=>$source,'revision'=>(string)$server['revision'],
            'shares'=>$shares,'equal'=>$equal,'targets'=>$result['targets'],'counts'=>$result['counts'],
            'total'=>(int)$result['total_pending'],'operation_key'=>tr_uuid()];
        notify('success','Transfer preview prepared. No reviews have moved. Confirm the full breakdown below.');
        tr_redirect(['tab'=>'allocations','type'=>$kind,'transfer_from'=>$source]);
    }
    $draft=$_SESSION[$key]??null;
    if(!is_array($draft)||(int)$draft['source']!==$source||(int)$draft['at']<time()-900)
        throw new DomainException('Transfer preview is missing or expired. Preview again.');
    if(!hash_equals((string)$draft['revision'],(string)$server['revision']))
        throw new DomainException('The remaining workload changed after preview. No reviews were moved. Reload and preview again.');
    if(($_POST['confirm_transfer_all']??'')!=='yes'||($_POST['confirm_claimed_takeover']??'')!=='yes')
        throw new DomainException('Confirm the entire transfer and cancellation of unfinished claimed sessions.');
    $result=tr_post('/v1/text-review/transfer/apply',[
        'prompt_type'=>$kind,'source_actor_id'=>$source,'revision'=>$draft['revision'],
        'shares'=>$draft['shares'],'equal'=>$draft['equal'],'operation_key'=>$draft['operation_key'],
        'confirm_transfer_all'=>true,'confirm_claimed_takeover'=>true]);
    if(empty($result['confirmed'])||(int)($result['total_transferred']??-1)!==(int)$draft['total'])
        throw new RuntimeException('The backend did not confirm the complete transfer. Inspect the audit before retrying.');
    unset($_SESSION[$key]);
    notify('success',number_format((int)$result['total_transferred']).' remaining reviews transferred. Saved decisions were retained. The workload is now in manual mode.');
    tr_redirect(['tab'=>'allocations','type'=>$kind]);
}elseif(in_array($action,['manual_preview','manual_apply','manual_auto'],true)){
    if($tab!=='allocations'||$role!=='coordinator'||($u['role']??'')!=='admin')throw new DomainException('Only the administrator can change primary workloads.');
    $kind=tr_type((string)($_POST['prompt_type']??''));
    if($kind!==$type)throw new DomainException('Prompt type changed. Reload the current workload page.');
    $eligible=tr_v451_eligible_reviewers($kind);
    $state=tr_get('/v1/text-review/manual/preview',['prompt_type'=>$kind]);
    if(empty($state['revision'])||!is_array($state['roster']??null))throw new RuntimeException('DigitalOcean manual allocation preflight is unavailable.');
    $serverIds=array_map('intval',$state['roster']);sort($serverIds);
    $allowedIds=array_map('intval',array_keys($eligible));sort($allowedIds);
    if($serverIds!==$allowedIds)throw new DomainException('Reviewer access changed. Refresh Admin setup before allocation.');
    $sessionKey='tr_manual_primary_v103_'.$kind;
    if($action==='manual_preview'){
        $submitted=$_POST['manual_targets']??null;
        if(!is_array($submitted)||count($submitted)!==count($allowedIds))throw new DomainException('Enter an allocation for each eligible annotator.');
        $targets=[];
        foreach($allowedIds as $id){
            if(!array_key_exists((string)$id,$submitted) || !preg_match('/^(0|[1-9][0-9]{0,5})$/D',(string)$submitted[(string)$id]))throw new DomainException('Allocation must be a non-negative whole number for every annotator.');
            $targets[$id]=(int)$submitted[(string)$id];
        }
        if(array_sum($targets)>(int)($state['unstarted_available']??0))throw new DomainException('The requested allocation exceeds the available unstarted primary prompts.');
        $validated=tr_post('/v1/text-review/manual/validate',['prompt_type'=>$kind,'revision'=>(string)$state['revision'],'targets'=>$targets]);
        if(empty($validated['valid']))throw new RuntimeException('The backend could not validate the exact allocation; no changes saved.');
        $_SESSION[$sessionKey]=['targets'=>$targets,'revision'=>(string)$state['revision'],'at'=>time()];
        notify('success','Manual workload preview saved. Review the figures below and confirm. No assignments changed.');
        tr_redirect(['tab'=>'allocations','type'=>$kind]);
    }elseif($action==='manual_apply'){
        $draft=$_SESSION[$sessionKey]??null;
        if(!is_array($draft)||(int)($draft['at']??0)<time()-900 || ($_POST['confirm_manual']??'')!=='yes')throw new DomainException('Preview the workload and confirm before applying it.');
        if(!hash_equals((string)($draft['revision']??''),(string)$state['revision']))throw new DomainException('Workload changed since preview. Reload and preview again; no assignments changed.');
        $saved=tr_post('/v1/text-review/manual/apply',['prompt_type'=>$kind,'revision'=>(string)$draft['revision'],'targets'=>$draft['targets'],'operation_key'=>tr_uuid()]);
        if(empty($saved['confirmed']))throw new RuntimeException('DigitalOcean did not confirm the manual allocation.');
        unset($_SESSION[$sessionKey]);
        notify('success','Manual allocation saved: '.number_format((int)($saved['allocated_unstarted']??0)).' unstarted primary reviews assigned. Started work and independent QC preserved.');
        tr_redirect(['tab'=>'allocations','type'=>$kind]);
    }else{
        if(($_POST['confirm_auto']??'')!=='yes')throw new DomainException('Confirm before restoring automatic allocation.');
        $saved=tr_post('/v1/text-review/manual/automatic',['prompt_type'=>$kind,'revision'=>(string)$state['revision']]);
        if(empty($saved['confirmed']))throw new RuntimeException('DigitalOcean did not confirm automatic distribution.');
        unset($_SESSION[$sessionKey]);
        notify('success','Automatic allocation restored for this prompt type; completed and started work preserved.');
        tr_redirect(['tab'=>'allocations','type'=>$kind]);
    }
}elseif($action==='parallel_account_save'){
    $actorId=(int)($_POST['parallel_actor_id']??0);
    $state=(string)($_POST['parallel_enabled']??'');
    if($actorId<=0||!in_array($state,['on','off'],true))throw new DomainException('Choose an active account and parallel mode.');
    $member=query("SELECT id FROM supervisors WHERE id=? AND role='supervisor' AND active=1",[$actorId])->fetch();
    if(!$member)throw new DomainException('Active annotation account not found.');
    $roles=tr_roles();$rights=tr_role_flags($roles[(string)$actorId]??null);
    if(!$rights['sentence']&&!$rights['starter'])throw new DomainException('Account has no assigned text annotation role.');
    $result=tr_post('/v1/text-review/parallel/admin/enable',['actor_id'=>$actorId,'enabled'=>$state==='on']);
    if(empty($result['confirmed']))throw new RuntimeException('DigitalOcean did not confirm the parallel account setting.');
    notify('success','Multi-device annotation '.($state==='on'?'enabled':'disabled').' for the selected account. Existing decisions remain unchanged.');
    tr_redirect(['tab'=>'setup','type'=>$type]);
}elseif($action==='starter_creation_toggle'){
    $requested=(string)($_POST['starter_creation_state']??'');
    if(!in_array($requested,['on','off'],true))throw new DomainException('Choose On or Off for starter creation.');
    $current=tr_starter_creation_status();
    $expected=(string)($_POST['previous_starter_creation_state']??'');
    if(!hash_equals($current,$expected))throw new DomainException('Starter creation changed in another session. Reload Admin setup.');
    if($requested!==$current){
        $next=tr_cfg();
        $next['starter_creation_enabled']=($requested==='on');
        tr_save_config($next);
    }
    notify('success',$requested==='on'
        ?'Conversation-starter creation enabled. Create a starter and My starters are available to assigned creators.'
        :'Conversation-starter creation disabled. Existing starters, assignments and review decisions are preserved.');
    tr_redirect(['tab'=>'setup','type'=>'conversation_starter']);
}elseif($action==='picture_access_save'){
    // Same administration page; separate transactional boundary from DigitalOcean
    // sentence/starter auto-reconciliation. No text permissions are modified.
    $actor=filter_var($_POST['supervisor_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $previous=(string)($_POST['previous_picture_role']??'');
    $requested=(string)($_POST['prompt_role']??'');
    if($actor===false || !in_array($previous,['none','annotator','supervisor'],true)
       || !in_array($requested,['none','annotator','supervisor'],true))
        throw new DomainException('Invalid picture role selection.');
    $current=null;
    foreach(pr_actor_members() as $member){
        if((int)$member['id']!==(int)$actor)continue;
        $current=(int)($member['enabled']??0)===1?(string)$member['prompt_role']:'none';
        break;
    }
    if($current===null)throw new DomainException('Active supervisor no longer exists. Reload before saving.');
    if(!hash_equals($previous,$current))throw new DomainException('Picture role changed in another session. Reload before saving.');
    if($current===$requested){notify('success','Picture access is already set to this role.');}
    else pr_set_member($u); // Existing audited, admin-only Hostinger membership writer.
    tr_redirect(['tab'=>'setup']);
}elseif($action==='roles_bulk_save'){
    $memberIds=array_map('intval',query("SELECT id FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $sentIds=$_POST['member_ids']??null;
    if(!is_array($sentIds))throw new DomainException('Incomplete team form. Reload the page and try again.');
    $sentIds=array_map('intval',$sentIds);sort($sentIds);
    if(count($sentIds)!==count(array_unique($sentIds)) || $sentIds!==$memberIds)
        throw new DomainException('Team membership changed. Reload before saving permissions.');
    $roles=tr_roles();
    $expectedRevision=hash('sha256',json_encode($roles,JSON_THROW_ON_ERROR));
    if(!hash_equals($expectedRevision,(string)($_POST['roles_revision']??'')))
        throw new DomainException('Team permissions changed in another session. Reload to avoid overwriting them.');
    $submitted=$_POST['role_flags']??[];
    if(!is_array($submitted))throw new DomainException('Invalid permissions form.');
    foreach($memberIds as $actor){
        $raw=$submitted[(string)$actor]??[];
        if(!is_array($raw))throw new DomainException('Invalid permissions for reviewer.');
        $changed=[];
        foreach(['sentence','starter','creator','supervisor'] as $key){
            $value=$raw[$key]??null;
            if($value!==null && (string)$value!=='1')throw new DomainException('Invalid reviewer permission value.');
            $changed[$key]=$value!==null;
        }
        if(in_array(true,$changed,true))$roles[(string)$actor]=$changed;
        else unset($roles[(string)$actor]);
    }
    // Synchronize the entire roster once, then persist local roles only if confirmed.
    $verified=tr_v452_sync($roles);
    if(empty($verified['verified']))throw new RuntimeException('DigitalOcean did not confirm automatic workload reconciliation. No roles were saved.');
    tr_private_save('text_review_roles.php',"<?php\nreturn ".var_export($roles,true).";\n");
    $result=$verified['result']??[];
    notify('success','Reviewer roles saved. Pending primary assignments rebalanced; independent overlap planned. In-progress and completed reviews preserved.');
}elseif($action==='role_save'){
                $actor=(int)($_POST['member_id']??0);
                if($actor<1)throw new DomainException('Invalid reviewer');
                $person=query("SELECT id FROM supervisors WHERE id=? AND active=1 AND role='supervisor'",[$actor])->fetch();
                if(!$person)throw new DomainException('Active supervisor account not found');
                $roles=tr_roles();$changed=[];
                foreach(['sentence','starter','creator','supervisor'] as $name)$changed[$name]=isset($_POST['access_'.$name]);
                if(!in_array(true,$changed,true))unset($roles[(string)$actor]);
                else $roles[(string)$actor]=$changed;
                // Remote reconcile is transactional. If it fails, do not save different local roles.
                $verified=tr_v452_sync($roles);
                if(empty($verified['verified']))throw new RuntimeException('DigitalOcean did not confirm automatic workload allocation');
                tr_private_save('text_review_roles.php',"<?php\nreturn ".var_export($roles,true).";\n");
                $result=$verified['result']??[];
                notify('success','Text roles saved. '.(int)($result['new_primary']??0).' pending primary assignments balanced automatically; 10% second-review plans verified. Started/completed work preserved.');
            }elseif($action==='roles_sync'){
                $res=tr_v452_sync(tr_roles());
                if(empty($res['verified']))throw new RuntimeException('Automatic role synchronization not confirmed');
                notify('success','Active sentence and conversation-starter roles synchronized and pending assignments rebalanced.');
            }elseif($action==='setup_save'){
                $prev=tr_cfg();$key=trim((string)($_POST['signing_key']??''));
                if($key==='')$key=(string)($prev['signing_key']??'');
                if($key!=='' && (strlen($key)<48 || strlen($key)>512))throw new DomainException('Signing key length is invalid');
                $enabled=isset($_POST['enable_connection']);
                $new=$prev; $new['enabled']=$enabled; $new['api_base']='https://bot.zazoai.com'; $new['signing_key']=$key; $new['roles']=is_array($prev['roles']??null)?$prev['roles']:[]; $new['starter_creation_enabled']=($prev['starter_creation_enabled']??false)===true;
                if($enabled){
                    if(strlen($key)<48)throw new DomainException('Signing key is required');
                    tr_call('GET','/v1/text-review/config',[],null,$new);
                    tr_call('GET','/v1/text-review/summary',[],null,$new);
                }
                tr_save_config($new);
                notify('success',$enabled?'Signed API and database connection verified.':'Text-review connection disabled.');
            }else{
                $candidate=tr_cfg();$candidate['enabled']=true;
                tr_call('GET','/v1/text-review/config',[],null,$candidate);
                tr_call('GET','/v1/text-review/summary',[],null,$candidate);
                notify('success','Signed API identity and text-review database queries succeeded.');
            }
            tr_redirect(['tab'=>'setup']);
        }
        if(!$active)throw new DomainException('Text prompt access is not enabled');
        if(empty($settings['features']['writes']))throw new DomainException('Text-review submissions are disabled on DigitalOcean');
        if($action==='v98_qc_roster'){
            if($tab!=='independent_allocations'||$role!=='coordinator')
                throw new DomainException('Only an administrator may select the independent supervisors.');
            $selected=$_POST['qc_supervisors']??[];
            if(!is_array($selected))throw new DomainException('Supervisor selection is invalid.');
            $ids=[];
            foreach($selected as $v){
                $a=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if($a===false)throw new DomainException('Supervisor ID is invalid.');
                $ids[]=(int)$a;
            }
            $ids=array_values(array_unique($ids));sort($ids,SORT_NUMERIC);
            $eligible=tr_v91_supervisors();
            if(!$ids||count($ids)>30||array_diff($ids,array_keys($eligible)))
                throw new DomainException('Select at least one eligible independent supervisor.');
            tr_post('/v1/text-review/qc-fair/admin/roster',[
                'prompt_type'=>$type,'supervisor_actor_ids'=>$ids,
                'operation_key'=>tr_uuid(),
            ]);
            notify('success','Supervisor roster saved. Available checks are now balanced automatically.');
            tr_redirect(['tab'=>'independent_allocations','type'=>$type]);
        }
        if(in_array($action,['independent_preview','independent_activate','agreement_assign',
            'agreement_resolve','sample','supervisor_verify','supervisor_assigned_check'],true))
            throw new DomainException('Legacy manual QC allocation is retired. The 10% blind-overlap planner and Independent checks queue are authoritative.');
        $cid=(string)($_POST['candidate_id']??'');
        if($action==='v97_resolve'){
            if($tab!=='qa'||!$assignedFlags['supervisor'])throw new DomainException('Independent supervisor permission required');
            $id=(string)($_POST['decision_id']??'');
            $chosen=(string)($_POST['selected_label']??'');
            $note=trim((string)($_POST['note']??''));
            if(!preg_match('/^[a-f0-9-]{36}$/iD',$id))throw new DomainException('Invalid saved second annotation reference');
            if(!in_array($chosen,['primary','independent','reject_both'],true))
                throw new DomainException('Choose the primary annotation, blind second annotation, or Reject both — Not usable.');
            if(strlen($note)<8||strlen($note)>1200)
                throw new DomainException('Explain the final decision in 8 to 1200 characters.');
            $reasonChoice='';
            if($chosen==='reject_both'){
                $reasons=[
                    'not_chichewa'=>'Not in Chichewa / wrong language',
                    'unclear'=>'Unclear or meaningless text',
                    'incomplete'=>'Incomplete or grammatically unusable',
                    'off_topic'=>'Not suitable for the recording task',
                    'sensitive'=>'Sensitive or inappropriate content',
                    'duplicate'=>'Duplicate prompt',
                    'other'=>'Other',
                ];
                $reasonChoice=trim((string)($_POST['rejection_reason']??''));
                if(!isset($reasons[$reasonChoice]))
                    throw new DomainException('Choose why BOTH annotations are not usable.');
            }
            tr_post('/v1/text-review/qc-fair/resolve/'.rawurlencode($id),[
                'selected_label'=>$chosen,'note'=>$note,'rejection_reason'=>$reasonChoice,
            ]);
            notify('success',$chosen==='reject_both'
                ?'Both annotations rejected as Not usable. Opening the next disagreement.'
                :'Final adjudication saved. Opening the next outstanding check.');
            tr_redirect(['tab'=>'qa','type'=>$type,'qc_kind'=>'disagreement']);
        }
        if($action==='v97_flag'){
            if($tab!=='qa'||!$assignedFlags['supervisor'])throw new DomainException('Independent supervisor permission required');
            $id=(string)($_POST['candidate_id']??'');
            $decision=(string)($_POST['flag_action']??'');
            $note=trim((string)($_POST['note']??''));
            if(!preg_match('/^[a-f0-9-]{36}$/iD',$id))throw new DomainException('Invalid flagged prompt reference');
            if(!in_array($decision,['clear','reject','return'],true))throw new DomainException('Choose Clear, Reject or Return');
            if(strlen($note)<8||strlen($note)>1200)throw new DomainException('Enter a reason between 8 and 1200 characters');
            tr_post('/v1/text-review/qc-fair/flag/'.rawurlencode($id),['action'=>$decision,'note'=>$note]);
            notify('success','Flag adjudication saved. Opening the next flagged item.');
            tr_redirect(['tab'=>'qa','type'=>$type,'qc_kind'=>'flag']);
        }
        if($action==='draft_create'){
            if(!in_array($role,['annotator','coordinator'],true))throw new RuntimeException('Creator permissions required');
            $r=tr_post('/v1/text-review/starters/drafts',tr_with_subdomain([
              'operation_key'=>(string)($_POST['operation_key']??tr_uuid()),
              'batch_key'=>(string)($_POST['batch_key']??''),
              'source_category'=>(string)($_POST['source_category']??''),
              'source_reference'=>(string)($_POST['source_reference']??''),
              'text'=>(string)($_POST['text']??''),'domain'=>(string)($_POST['domain']??'')],$settings));
            notify('success','Draft saved. You may continue editing or submit for review.');
            tr_redirect(['tab'=>'create','type'=>'conversation_starter','candidate'=>$r['candidate_id']]);
        }
        if($action==='draft_update'){
            $r=tr_put('/v1/text-review/starters/drafts/'.rawurlencode($cid),tr_with_subdomain([
              'expected_version'=>(int)($_POST['version']??0),
              'text'=>(string)($_POST['text']??''),'domain'=>(string)($_POST['domain']??'')],$settings));
            notify('success','Draft updated successfully.');
            tr_redirect(['tab'=>'create','type'=>'conversation_starter','candidate'=>$cid]);
        }
        if($action==='draft_submit'){
            $sent=tr_post('/v1/text-review/starters/'.rawurlencode($cid).'/submit',['expected_version'=>(int)($_POST['version']??0)]);
            if(($sent['review_assignment']??'')==='allocated')
                notify('success','Conversation starter submitted and allocated to an eligible independent reviewer.');
            else
                notify('warning','Conversation starter submitted but is awaiting an eligible independent reviewer. Verify Conversation Starter roles and automatic assignment.');
            tr_redirect(['tab'=>'register','type'=>'conversation_starter']);
        }
        if($action==='next'){
            $pick=tr_type((string)($_POST['prompt_type']??$type));
            if(!tr_v84_has_role($u,$pick))throw new DomainException('You may finish an existing review, but this prompt type is no longer assigned for new work.');
            $openedType=$pick;
            $crossTypeResume=false;
            try{
                // The backend returns the EXISTING unfinished assignment on a
                // matching-type request, including on a new device/session.
                $response=tr_v84_claim_or_resume($pick);
            }catch(RuntimeException $claimError){
                $unfinished=tr_v84_unfinished_other_type($claimError);
                if($unfinished===null || $unfinished===$pick)throw $claimError;
                // The same actor is already reviewing the other type. Open
                // that original assignment, rather than bypassing the global
                // one-primary-assignment safety constraint or losing work.
                $openedType=$unfinished;
                $crossTypeResume=true;
                // The 409 proves a prior primary assignment exists for this
                // SAME authenticated actor. /next returns that work first.
                // Removed roles may finish it, but cannot claim new work.
                $historicalOnly=!tr_v84_has_role($u,$openedType);
                $response=tr_v84_claim_or_resume($openedType,$historicalOnly);
            }
            $claimed=tr_next_item($response);
            if($claimed!==null){
                // Never show a candidate in the wrong editor. Reject a changed
                // gateway response without modifying any local active state.
                if(($claimed['prompt_type']??'')!==$openedType)
                    throw new DomainException('The review service returned a different prompt type. No assignment has been replaced; contact the administrator.');
                if($crossTypeResume && !tr_v84_has_role($u,$openedType)){
                    // A revoked role gets a narrowly scoped finish-only grant.
                    // Never grant one for a new assignment or an agreement.
                    if(($claimed['purpose']??'')!=='primary' || ($claimed['status']??'')!=='in_review')
                        throw new DomainException('The unfinished assignment could not be safely verified. Contact the coordinator. No work was replaced.');
                    $_SESSION['tr_v84_resume_only']=[
                        'actor_id'=>(int)$u['id'],'type'=>$openedType,
                        'candidate_id'=>(string)$claimed['candidate_id'],
                        'assignment_id'=>(string)$claimed['assignment_id'],
                        'version'=>(int)$claimed['version'],
                        'return_type'=>$pick,'expires_at'=>time()+86400
                    ];
                }
            }
            $_SESSION['tr_active_'.$openedType]=$claimed;
            // V95.7: a PHP session may display an assignment only after /next
            // has bound it to this particular browser's V95 worker session.
            // The marker is presentation-only: the backend owns all real leases.
            if(is_array($claimed) && !empty($settings['features']['parallel'])
                && in_array(($claimed['purpose']??'primary'),['primary','agreement'],true)){
                $_SESSION['tr_v957_claimed_'.$openedType]=(string)$claimed['assignment_id'];
            }else{
                unset($_SESSION['tr_v957_claimed_'.$openedType]);
            }
            if($claimed===null){
                $emptyExplanation='No review is currently claimable on this device. Allocated primary and blind-second labels are independently available when an immutable source version is present.';
                try{
                    $queue=tr_get('/v1/text-review/queue-health',['prompt_type'=>$openedType]);
                    if((int)($queue['blind_missing_snapshot']??0)>0){
                        $emptyExplanation='Some allocated blind second labels need immutable source snapshot repair. Ask the administrator to inspect the active source; no labels were deleted.';
                    }elseif((int)($queue['primary_status_blocked']??0)>0 || empty($queue['rostered'])){
                        $emptyExplanation='Some assigned work needs administrator queue reconciliation. No annotations were removed.';
                    }
                }catch(Throwable $queueError){/* Preserve the existing protected claim outcome. */}
                notify('info',$crossTypeResume?'The earlier review was completed elsewhere. Reopen your assigned review to continue.':$emptyExplanation);
            }elseif($crossTypeResume){
                notify('success','Resumed your unfinished '.($openedType==='sentence'?'Sentence':'Conversation Starter').' review. Complete it before starting another prompt type.');
            }else{
                notify('success','Opened your assigned '.($openedType==='sentence'?'Sentence':'Conversation Starter').' review. Unfinished work is automatically resumed.');
            }
            tr_redirect(['tab'=>'review','type'=>$openedType]);
        }
        if($action==='decision'){
            $pick=tr_type((string)($_POST['prompt_type']??$type));
            if(!tr_may_review($u,$pick))throw new DomainException('You are not assigned to this prompt type.');
            $current=$_SESSION['tr_active_'.$pick]??null;
            if(!is_array($current)||($current['candidate_id']??'')!==$cid)throw new DomainException('The active assignment changed. Reload the review queue before submitting.');
            // V59: human-facing usability choices are mapped to existing audited
            // approve/reject decision values. The backend's established QA,
            // payments, reconciliation and release contracts remain unchanged.
            $usability=(string)($_POST['usability']??'');
            if(!in_array($usability,['usable','usable_with_edit','not_usable'],true))
                throw new DomainException('Choose Usable, Usable with edit, or Not usable before submitting.');
            $baseline=trim((string)($current['reviewed_text']??$current['original_text']??''));
            $postedText=trim((string)($_POST['text']??''));
            $normalizeSpaces=static fn(string $v):string=>preg_replace('/\s+/u',' ',trim($v))??trim($v);
            $selected=$usability==='not_usable'?'reject':'approve';
            $submittedText=$usability==='usable_with_edit'?$postedText:$baseline;
            if($usability==='usable_with_edit'){
                if($submittedText===''||strlen($submittedText)>10000)throw new DomainException('Enter a revised text shorter than 10,000 characters.');
                if($normalizeSpaces($submittedText)===$normalizeSpaces($baseline))
                    throw new DomainException('Choose Usable for unchanged text, or make a meaningful edit before submitting Usable with edit.');
            }elseif($postedText!==''&&$normalizeSpaces($postedText)!==$normalizeSpaces($baseline)){
                // Ignore hidden-editor stale content if not explicitly selected;
                // never accidentally record an edited approval as unedited.
                throw new DomainException('The text has been modified. Choose Usable with edit to submit your revision.');
            }
            $reason='';
            $reasons=[
              'not_chichewa'=>'Not in Chichewa / wrong language',
              'unclear'=>'Unclear or meaningless text',
              'incomplete'=>'Incomplete or grammatically unusable',
              'off_topic'=>'Not suitable for the recording task',
              'sensitive'=>'Sensitive or inappropriate content',
              'duplicate'=>'Duplicate prompt',
              'other'=>'Other'
            ];
            if($usability==='not_usable'){
                $choice=(string)($_POST['reason_choice']??'');
                if(!isset($reasons[$choice]))throw new DomainException('Select a reason why the text is not usable.');
                $reason=$reasons[$choice];
                if($choice==='other'){
                    $why=trim((string)($_POST['reason_other']??''));
                    if($why==='')throw new DomainException('Explain the Other reason for Not usable.');
                    $reason='Other: '.$why;
                }
            }
            $note=$usability==='usable_with_edit'?'Usable with edit: reviewer corrected the supplied text.':'';
            if(strlen($reason)>300)throw new DomainException('The reason must not exceed 300 characters.');
            $postedVersion=filter_var($_POST['version']??null,FILTER_VALIDATE_INT);
            $currentVersion=filter_var($current['version']??null,FILTER_VALIDATE_INT);
            if($postedVersion===false||$currentVersion===false||$postedVersion<1||$postedVersion!==$currentVersion)
                throw new DomainException('The assignment version has changed or is unavailable. Reload the active assignment before submitting.');
            if(!hash_equals((string)($current['assignment_id']??''),(string)($_POST['assignment_id']??'')))
                throw new DomainException('The assignment reference has changed. Reload before submitting.');
            if(!preg_match('/^[a-f0-9]{8}-[a-f0-9-]{27,48}$/iD',(string)($_POST['operation_key']??'')))
                throw new DomainException('The submission reference is invalid. Reload the active assignment and try again.');
            // Capture the finish-only grant BEFORE the decision response updates
            // session assignment data; the response may correctly contain null.
            $wasV84Rescue=tr_v84_active_rescue($u,$pick);
            $v84ReturnType=$wasV84Rescue?(string)($_SESSION['tr_v84_resume_only']['return_type']??''):'';
            // Preflight approved text using the upstream importer limits before
            // contacting DigitalOcean. Other decisions keep the existing rules.
            tr_v49_validate_review_text($pick,$selected,$submittedText);
            // Do not auto-retry rejected API calls: a replay could duplicate a committed decision.
            $r=tr_post('/v1/text-review/decisions',tr_with_subdomain([
              'assignment_id'=>(string)($_POST['assignment_id']??''),
              'candidate_id'=>$cid,
              'expected_version'=>(int)($_POST['version']??0),
              'operation_key'=>(string)($_POST['operation_key']??''),
              'worker_session_id'=>tr_v95_worker($u),
              'decision'=>$selected,
              'text'=>$submittedText,
              'domain'=>$selected==='approve'?(string)($_POST['domain']??''):'',
              'reason'=>$reason,
              'note'=>$note],$settings));
            try{
                $_SESSION['tr_active_'.$pick]=tr_next_item(['item'=>$r['next_item']??null]);
                $v957Next=$_SESSION['tr_active_'.$pick];
                if(is_array($v957Next) && !empty($settings['features']['parallel'])
                    && in_array(($v957Next['purpose']??'primary'),['primary','agreement'],true)){
                    $_SESSION['tr_v957_claimed_'.$pick]=(string)$v957Next['assignment_id'];
                }else{
                    unset($_SESSION['tr_v957_claimed_'.$pick]);
                }
            }catch(DomainException $parseError){
                $_SESSION['tr_active_'.$pick]=null;
                unset($_SESSION['tr_v957_claimed_'.$pick]);
                if($wasV84Rescue)tr_v84_leave_rescued_review($u,$pick,$v84ReturnType);
                notify('warning','Review was saved, but the next prompt format needs checking.');
                tr_redirect(['tab'=>'review','type'=>$pick]);
            }
            if($wasV84Rescue)tr_v84_leave_rescued_review($u,$pick,$v84ReturnType);
            notify('success',($selected==='reject'?'Not usable recorded.':($usability==='usable_with_edit'?'Edited text saved as usable.':'Usable prompt recorded.')).' '.(empty($r['next_item'])?'There are no more assigned prompts.':'The next prompt is ready.'));
            tr_redirect(['tab'=>'review','type'=>$pick]);
        }
        if($action==='independent_preview'){
            if($tab!=='independent_allocations')throw new DomainException('Open Independent QC allocations to plan work.');
            $eligible=tr_v91_supervisors();
            $ids=array_values(array_unique(array_map('intval',(array)($_POST['reviewer_actor_ids']??[]))));
            if(!$ids||count($ids)>100||array_diff($ids,array_keys($eligible)))throw new DomainException('Select one or more active authorized independent supervisors.');
            $count=(int)($_POST['count']??0);
            if($count<1||$count>5000)throw new DomainException('Choose between 1 and 5000 assignments per batch.');
            $request=['operation_key'=>tr_uuid(),'prompt_type'=>$type,'reviewer_actor_ids'=>$ids,'count'=>$count];
            $preview=tr_post('/v1/text-review/independent/preview',$request);
            $_SESSION['tr_v91_preview_'.$type]=['request'=>$request,
                'preview_digest'=>(string)($preview['preview_digest']??''),'result'=>$preview,
                'at'=>time(),'admin_id'=>(int)$u['id']];
            notify('success','Allocation preview prepared. Review the distribution and confirm before activation.');
            tr_redirect(['tab'=>'independent_allocations','type'=>$type]);
        }
        if($action==='independent_activate'){
            if($tab!=='independent_allocations')throw new DomainException('Open the allocation preview first.');
            $preview=$_SESSION['tr_v91_preview_'.$type]??null;
            if(!is_array($preview) || (int)($preview['admin_id']??0)!==(int)$u['id']
              || (int)($preview['at']??0)<time()-1200)throw new DomainException('Allocation preview expired. Preview the latest workload again.');
            $request=$preview['request'];$request['preview_digest']=$preview['preview_digest'];
            if(!preg_match('/^[0-9a-f]{64}$/D',(string)$request['preview_digest']))throw new DomainException('Invalid allocation preview.');
            $eligible=tr_v91_supervisors();
            if(array_diff($request['reviewer_actor_ids'],array_keys($eligible)))throw new DomainException('Selected supervisors changed permissions. Preview again.');
            $done=tr_post('/v1/text-review/independent/activate',$request);
            unset($_SESSION['tr_v91_preview_'.$type]);
            notify('success',number_format((int)($done['allocated']??0)).' independent '.($type==='sentence'?'Sentence':'Conversation Starter').' checks assigned. Existing reviews were preserved.');
            tr_redirect(['tab'=>'independent_allocations','type'=>$type]);
        }
        if($action==='supervisor_assigned_check') {
            if($tab!=='qa' && $tab!=='independent')
                throw new DomainException('Open Independent checks to submit this verification.');
            $permission=tr_role_flags(tr_roles()[(string)(int)($u['id']??0)]??null);
            if(($u['role']??'')==='admin' || !$permission['supervisor'])
                throw new DomainException('A signed independent supervisor account is required.');
            $aid=trim((string)($_POST['assignment_id']??''));
            if(!preg_match('/^[0-9a-f-]{36}$/iD',$aid))
                throw new DomainException('The assigned check reference is invalid.');
            $finding=trim((string)($_POST['finding']??''));
            if(!in_array($finding,['pass','return','reject','flag'],true))
                throw new DomainException('Select a verification decision.');
            $note=trim((string)($_POST['note']??''));
            if(strlen($note)>2000 || ($finding!=='pass'&&strlen($note)<5))
                throw new DomainException('Provide a reason of at least five characters for concerns.');
            // Fetch actor-scoped assignment from the signed backend; the POST
            // independently authorizes actor, version and primary reviewer.
            $queue=tr_get('/v1/text-review/supervisor/assigned',['prompt_type'=>$type]);
            if(!is_array($queue['item']??null) ||
                !hash_equals((string)($queue['item']['assignment_id']??''),$aid))
                throw new DomainException('The assignment has changed. Refresh before submitting; nothing was saved.');
            tr_post('/v1/text-review/supervisor/assigned/'.rawurlencode($aid),
                    ['finding'=>$finding,'note'=>$note]);
            notify('success','Independent verification saved. Next assigned prompt opened.');
            tr_redirect(['tab'=>'qa','type'=>$type]);
        }
        if($action==='independent_decision'){
            throw new DomainException('This blind second-annotation form has been retired from the supervisor QC interface. No decision was saved. Open Independent checks to verify existing labels.');
        }
        if($action==='agreement_assign'){
            tr_post('/v1/text-review/agreements/assign',[
              'candidate_id'=>(string)($_POST['candidate_id']??''),
              'reviewer_actor_id'=>(int)($_POST['reviewer_actor_id']??0)]);
            notify('success','Independent agreement review assigned.');tr_redirect(['tab'=>'qa']);
        }
        if($action==='agreement_resolve'){
            if($role!=='coordinator' || $tab!=='qa')throw new DomainException('Administrator disagreement resolution access required.');
            $decisionId=(string)($_POST['decision_id']??'');
            if(!preg_match('/^[0-9a-f-]{36}$/iD',$decisionId))throw new DomainException('Invalid independent decision reference.');
            $finalChoice=(string)($_POST['final_decision']??'');
            $finalDomain=(string)($_POST['final_domain']??'');
            $finalNote=trim((string)($_POST['note']??''));
            if(!in_array($finalChoice,['approve','reject'],true))throw new DomainException('Choose a valid final decision.');
            if($finalChoice==='approve'&&!array_key_exists($finalDomain,tr_domain_labels($settings)))throw new DomainException('Choose an approved final main domain.');
            if($finalNote===''||strlen($finalNote)>4800)throw new DomainException('A concise resolution explanation is required.');
            tr_post('/v1/text-review/agreements/'.rawurlencode($decisionId).'/resolve',[
              'final_decision'=>$finalChoice,
              'final_domain'=>$finalChoice==='approve'?$finalDomain:'',
              'note'=>$finalNote]);
            notify('success','Disagreement resolution recorded. The next unresolved item is ready.');
            $qaReturnPage=max(1,min(10000,(int)($_POST['qa_page']??1)));
            $qaReturnItem=max(0,min(49,(int)($_POST['qa_item']??0)));
            tr_redirect(['tab'=>'qa','type'=>$type,'qa_page'=>$qaReturnPage,'qa_item'=>$qaReturnItem]);
        }
        if($action==='sample'){
            tr_post('/v1/text-review/qa/sample',['batch_id'=>(string)($_POST['batch_id']??''),
              'sampling_key'=>(string)($_POST['sampling_key']??''),'seed'=>(string)($_POST['seed']??'')]);
            notify('success','QA sample created.');tr_redirect(['tab'=>'qa']);
        }
        if($action==='check'){
            if(!in_array($tab,['independent','qa'],true))throw new DomainException('Open the Independent Checks page to submit a quality check.');
            $permissions=tr_role_flags(tr_roles()[(string)(int)($u['id']??0)]??null);
            if(($u['role']??'')!=='admin'&&!$permissions['supervisor'])throw new DomainException('Independent supervisor access required.');
            $checkId=trim((string)($_POST['check_id']??''));
            if(!preg_match('/^[a-zA-Z0-9-]{8,80}$/D',$checkId))throw new DomainException('Invalid quality-check reference.');
            $finding=(string)($_POST['finding']??'');
            if(!in_array($finding,['pass','return','reject','flag'],true))throw new DomainException('Choose Verify, Return, Reject or Flag.');
            $note=trim((string)($_POST['note']??''));
            if(strlen($note)>2000||($finding!=='pass'&&strlen($note)<5))throw new DomainException('Add a reason of at least five characters for any concern.');
            // Read signed, actor-scoped QC queue before POST; never submit a
            // review from the old blind annotation assignment endpoint.
            $checkQueue=tr_get('/v1/text-review/checks');
            $matched=null;
            foreach(($checkQueue['items']??[]) as $entry){
                if(!is_array($entry)||($entry['prompt_type']??'')!==$type)continue;
                if((string)($entry['id']??'')===$checkId){$matched=$entry;break;}
            }
            if(!is_array($matched)||!tr_v93_check_pending($matched)||!tr_v93_check_visible($matched,(int)$u['id']))
                throw new DomainException('The quality check is no longer pending in your authenticated queue. No decision was saved.');
            tr_post('/v1/text-review/checks/'.rawurlencode($checkId),['finding'=>$finding,'note'=>$note]);
            notify('success','Quality check saved. The next pending check is ready.');
            $kind=in_array((string)($_POST['qc_kind']??''),['disagreements','samples'],true)?(string)$_POST['qc_kind']:'samples';
            tr_redirect(['tab'=>$tab,'type'=>$type,'qc_kind'=>$kind]);
        }
        if($action==='signoff'){
            tr_post('/v1/text-review/signoff',['batch_id'=>(string)($_POST['batch_id']??''),
                 'actor_id'=>(int)($_POST['actor_id']??0)]);
            notify('success','Verified work signed off; payable units recorded once.');tr_redirect(['tab'=>'releases']);
        }
        if($action==='provenance'){
            tr_post('/v1/text-review/batches/provenance',['batch_id'=>(string)($_POST['batch_id']??''),
                 'state'=>(string)($_POST['state']??''),'note'=>(string)($_POST['note']??'')]);
            notify('success','Source provenance updated.');tr_redirect(['tab'=>'releases']);
        }
        if($action==='release'){
            tr_post('/v1/text-review/releases/prepare',['batch_id'=>(string)($_POST['batch_id']??''),
                 'release_key'=>(string)($_POST['release_key']??'')]);
            notify('success','Immutable release prepared. The controlled CLI exporter and importer are separate.');
            tr_redirect(['tab'=>'releases']);
        }
        throw new RuntimeException('Unknown action');
    }catch(Throwable $e){
        $err=$e->getMessage();
        // V48: preserve the exact in-flight revision on a rejected POST, without
        // storing it in a database, audit log or persistent session. Only apply
        // it to the same claimed prompt and assignment on the response page.
        if($action==='decision'){
            $failedType=tr_type((string)($_POST['prompt_type']??$type));
            $live=$_SESSION['tr_active_'.$failedType]??null;
            if(is_array($live)
               &&hash_equals((string)($live['candidate_id']??''),(string)($_POST['candidate_id']??''))
               &&hash_equals((string)($live['assignment_id']??''),(string)($_POST['assignment_id']??''))){
                $trFailedDecision=[
                  'type'=>$failedType,'candidate_id'=>(string)($live['candidate_id']??''),
                  'assignment_id'=>(string)($live['assignment_id']??''),
                  'operation_key'=>(string)($_POST['operation_key']??''),
                  'text'=>(string)($_POST['text']??''),
                  'domain'=>(string)($_POST['domain']??''),
                  'subdomain'=>tr_v754_posted_topic((string)($_POST['domain']??'')),
                  'decision'=>(string)($_POST['decision']??'approve'),
                  'usability'=>(string)($_POST['usability']??''),
                  'reason_choice'=>(string)($_POST['reason_choice']??''),
                  'reason_other'=>(string)($_POST['reason_other']??''),
                  'reason'=>(string)($_POST['reason']??''),
                  'note'=>(string)($_POST['note']??'')
                ];
            }
        }
    }
}

/** V93: a review is pending only if the signed backend has no stored finding. */
function tr_v93_check_pending(array $c):bool {
    if(isset($c['finding']) && is_scalar($c['finding']) && trim((string)$c['finding'])!=='')return false;
    $status=strtolower(trim((string)($c['check_status']??$c['status']??'')));
    return !in_array($status,['completed','checked','resolved','closed','done','passed','rejected'],true);
}
/** Do not show another actor's explicitly assigned check, or one's own label. */
function tr_v93_check_visible(array $c,int $actor):bool {
    foreach(['assigned_supervisor_id','supervisor_actor_id','checker_actor_id','qc_reviewer_id'] as $k){
        if(isset($c[$k])&&(int)$c[$k]>0&&(int)$c[$k]!==$actor)return false;
    }
    if(isset($c['actor_id'])&&(int)$c['actor_id']===$actor)return false;
    return true;
}
function tr_v93_label(array $settings,mixed $decision,mixed $domain,mixed $topic):string {
    $d=trim((string)$domain);$labels=tr_domain_labels($settings);
    $pretty=$d!==''?($labels[$d]??$d):'Not classified';
    return '<strong>'.h(ucwords(str_replace('_',' ',(string)$decision))).'</strong><p>'.h($pretty).'</p><small>Topic: '.h(tr_topic_label($settings,$d,$topic)).'</small>';
}
/** Actor-scoped, existing backend QC checks + comparison data where authorized.
 * No secondary annotation, no fabricated disagreement, no new write endpoint. */
function tr_v93_supervisor_workspace(array $user,string $type,array $settings,string $tab):string {
    $typeName=$type==='sentence'?'Sentence':'Conversation starter';
    $out='<section class="tr-panel tr-v93-workspace" data-v92-stage="checks">'.
         '<div class="tr-v92-section-title"><div><p class="tr-v92-eyebrow">INDEPENDENT SUPERVISOR • QUALITY CONTROL</p>'.
         '<h2>'.h($typeName).' independent checks</h2>'.
         '<p>Verify labels already submitted by annotators. Review disagreements, randomly sampled decisions and flags, one at a time.</p></div>'.
         '<span class="tr-v92-chip">Checking existing labels</span></div>';
    $out.='<p class="tr-v93-note">This is not an annotation form. Blind second-label assignments are a separate annotator task and are not counted as completed quality checks.</p>';
    try{
        $response=tr_get('/v1/text-review/checks');
        if(!is_array($response['items']??null))throw new DomainException('The backend returned no readable QC items list.');
    }catch(Throwable $e){
        return $out.tr_error('The saved QC-check queue is unavailable: '.$e->getMessage()).'</section>';
    }
    $items=[];
    foreach($response['items'] as $row){
        if(!is_array($row)||($row['prompt_type']??'')!==$type||!tr_v93_check_visible($row,(int)$user['id']))continue;
        $id=(string)($row['id']??'');
        if(!preg_match('/^[a-zA-Z0-9-]{8,80}$/D',$id))continue;
        $row['_pending']=tr_v93_check_pending($row);
        $items[$id]=$row;
    }
    // Agreement comparisons are used ONLY to enrich checks already assigned
    // by the signed backend. Never expose unrelated agreements to supervisors.
    $pairs=[];$agreementError=false;
    if($items){
        try{
            $pairsReply=tr_get('/v1/text-review/agreements',['prompt_type'=>$type,'page'=>1]);
            foreach(($pairsReply['items']??[]) as $entry){
                if(!is_array($entry))continue;
                $cid=(string)($entry['candidate_id']??'');
                if($cid!=='')$pairs[$cid]=$entry;
            }
        }catch(Throwable $e){
            $agreementError=true;
            error_log('V93: Agreement comparison unavailable to independent reviewer: '.get_class($e));
        }
    }
    $pending=['disagreements'=>[],'samples'=>[]];$completed=0;
    foreach($items as $id=>$row){
        if(!$row['_pending']){$completed++;continue;}
        $cid=(string)($row['candidate_id']??'');$pair=$pairs[$cid]??null;
        $purpose=strtolower((string)($row['purpose']??$row['sampling_reason']??$row['reason_type']??''));
        $diff=is_array($pair)&&($pair['agreement_decision']??null)!==null &&
          ((string)($pair['primary_decision']??'')!==(string)($pair['agreement_decision']??'')||
           (string)($pair['primary_domain']??'')!==(string)($pair['agreement_domain']??''));
        $kind=$diff||str_contains($purpose,'disagree')||str_contains($purpose,'overlap')?'disagreements':'samples';
        $row['_pair']=$pair;
        $pending[$kind][$id]=$row;
    }
    $disagreementCount=count($pending['disagreements']);$sampleCount=count($pending['samples']);
    $kind=(string)($_GET['qc_kind']??'');
    if(!in_array($kind,['disagreements','samples'],true))$kind=$disagreementCount?'disagreements':'samples';
    $entries=array_values($pending[$kind]);
    $index=max(0,min(count($entries)-1,(int)($_GET['qc_item']??0)));
    $out.='<div class="tr-v92-metrics tr-v93-metrics">'.
      '<div><small>Pending disagreements</small><strong>'.number_format($disagreementCount).'</strong></div>'.
      '<div><small>Random samples / flags</small><strong>'.number_format($sampleCount).'</strong></div>'.
      '<div><small>Checks completed</small><strong>'.number_format($completed).'</strong></div>'.
      '<div><small>Outstanding checks</small><strong>'.number_format($disagreementCount+$sampleCount).'</strong></div></div>';
    $linkBase=['tab'=>$tab,'type'=>$type];
    $out.='<nav class="tr-v93-qc-nav" aria-label="Review queue categories">'.
      '<a class="'.($kind==='disagreements'?'selected':'').'" href="'.h(tr_url($linkBase+['qc_kind'=>'disagreements'])).'">Disagreements ('.$disagreementCount.')</a>'.
      '<a class="'.($kind==='samples'?'selected':'').'" href="'.h(tr_url($linkBase+['qc_kind'=>'samples'])).'">Random checks &amp; flags ('.$sampleCount.')</a></nav>';
    if($agreementError)$out.='<p class="tr-v93-note">Two-annotator comparison details were not authorized by the backend for this supervisor. Only QC checks assigned by the backend appear here; additional disagreement checks may need administrator scheduling.</p>';
    if(!$entries){
        $out.='<div class="tr-empty"><strong>No pending '.($kind==='disagreements'?'disagreement checks':'sample or flagged checks').'</strong><p>These counts come from the saved QC-check endpoint, not from blind second-annotation allocations. New QC checks appear when they are scheduled by the backend.</p></div>';
        return $out.'</section>';
    }
    $c=$entries[$index];
    $cid=(string)($c['candidate_id']??'');$pair=$c['_pair'];
    $text=trim((string)($c['reviewed_text']??$c['original_text']??$c['submitted_text']??''));
    if($text===''){
        if(preg_match('/^[a-fA-F0-9-]{36}$/D',$cid))try{
            $detail=tr_get('/v1/text-review/candidates/'.rawurlencode($cid));
            $candidate=is_array($detail['candidate']??null)?$detail['candidate']:$detail;
            $text=trim((string)($candidate['reviewed_text']??$candidate['original_text']??$candidate['submitted_text']??''));
        }catch(Throwable $e){error_log('V93 check candidate text lookup failed: '.get_class($e));}
    }
    $out.='<div class="tr-v92-queue-bar"><strong>Record '.($index+1).' of '.count($entries).'</strong><span>'.h($kind==='disagreements'?'Disagreement verification':'Random check / flag').'</span></div>';
    $out.='<article class="tr-v92-task tr-v93-task"><div class="tr-v92-task-heading"><div>'.
      '<p class="tr-v92-eyebrow">SAVED ANNOTATION • '.h(strtoupper($typeName)).'</p>'.
      '<h3 id="tr-v92-current-title">'.h($typeName).' · '.h(substr($cid,0,12)).'</h3></div>'.
      '<span class="tr-v92-chip">'.h((string)($c['purpose']??'QC review')).'</span></div>';
    if($text==='')$out.=tr_error('The original annotated text is unavailable. The check is read-only until the backend restores it.');
    else $out.='<div class="tr-v92-original"><small>Annotated text</small><p>'.nl2br(h($text)).'</p></div>';
    $out.='<div class="tr-v91-compare tr-v93-compare">'.
      '<div><small>Annotator 1 • '.h(tr_reviewer_name($c['actor_id']??$pair['primary_actor']??null)).'</small>'.
      tr_v93_label($settings,$c['decision']??$pair['primary_decision']??'',$c['domain']??$pair['primary_domain']??'',$c['subdomain']??$c['topic']??null).'</div>';
    if(is_array($pair)){
        $out.='<div><small>Annotator 2 • '.h(tr_reviewer_name($pair['agreement_actor']??null)).'</small>'.
         tr_v93_label($settings,$pair['agreement_decision']??'',$pair['agreement_domain']??'',$pair['agreement_subdomain']??null).'</div>';
    }else{
        $out.='<div><small>Second annotator comparison</small><p>Not supplied for this assigned check. Review the saved annotator decision using the prompt and classification above.</p></div>';
    }
    $out.='</div>';
    if($text!==''){
        $out.='<form method="post" class="tr-v93-form" data-v92-save-next="checks" action="'.h(tr_url($linkBase+['qc_kind'=>$kind])).'">'.csrf_input().
          '<input type="hidden" name="action" value="check">'.
          '<input type="hidden" name="prompt_type" value="'.h($type).'">'.
          '<input type="hidden" name="check_id" value="'.h((string)$c['id']).'">'.
          '<input type="hidden" name="qc_kind" value="'.h($kind).'">'.
          '<fieldset class="tr-v93-choices"><legend>Independent verification finding</legend>'.
          '<label><input type="radio" name="finding" value="pass" required><span><b>Verify</b><small>The annotator classification is acceptable.</small></span></label>'.
          '<label><input type="radio" name="finding" value="return" required><span><b>Disagree / Return</b><small>The saved label needs correction.</small></span></label>'.
          '<label><input type="radio" name="finding" value="reject" required><span><b>Reject</b><small>The submitted prompt should not be accepted.</small></span></label>'.
          '<label><input type="radio" name="finding" value="flag" required><span><b>Flag</b><small>Requires further administrator attention.</small></span></label></fieldset>'.
          '<label class="tr-label">Supervisor notes <small>(required for concerns)</small><textarea name="note" rows="3" maxlength="2000" placeholder="Explain the incorrect domain/topic, suggested correction or reason for the finding"></textarea></label>'.
          '<div class="tr-v92-form-actions"><span role="status" data-v92-error hidden></span><button type="submit" class="btn primary">Save check &amp; next →</button></div></form>';
    }
    $nav=$linkBase+['qc_kind'=>$kind];
    $out.='<div class="tr-v93-step-nav">';
    if($index>0)$out.='<a class="btn outline" href="'.h(tr_url($nav+['qc_item'=>$index-1])).'">← Previous</a>';
    if($index+1<count($entries))$out.='<a class="btn outline" href="'.h(tr_url($nav+['qc_item'=>$index+1])).'">Skip to next →</a>';
    $out.='</div></article></section>';
    return $out;
}

/** V96: actor-scoped supervisor check of ALREADY saved labels; one at a time. */
function tr_v96_supervisor_workspace(array $user,string $type,array $settings):string {
    $title=$type==='sentence'?'Sentence':'Conversation starter';
    $out='<section class="tr-panel tr-v93-workspace"><div class="tr-v92-section-title"><div>'.
        '<p class="tr-v92-eyebrow">INDEPENDENT SUPERVISOR • ASSIGNED QUALITY CONTROL</p>'.
        '<h2>'.h($title).' independent checks</h2>'.
        '<p>Verify existing annotator labels, then save and open the next assigned item.</p>'.
        '</div><span class="tr-v92-chip">Review existing labels</span></div>';
    try {
        $q=tr_get('/v1/text-review/supervisor/assigned',['prompt_type'=>$type]);
        if(!is_array($q))throw new DomainException('The backend returned an invalid supervisor queue.');
    } catch(Throwable $e) {
        return $out.tr_error('Unable to load your assigned independent checks: '.$e->getMessage()).'</section>';
    }
    $allocated=max(0,(int)($q['allocated']??0));
    $completed=max(0,(int)($q['completed']??0));
    $remaining=max(0,(int)($q['remaining']??0));
    $pct=$allocated?round(100*$completed/$allocated,1):0;
    $out.='<div class="tr-v92-metrics tr-v93-metrics">'.
      '<div><small>Allocated to you</small><strong>'.number_format($allocated).'</strong></div>'.
      '<div><small>Completed</small><strong>'.number_format($completed).'</strong></div>'.
      '<div><small>Remaining</small><strong>'.number_format($remaining).'</strong></div>'.
      '<div><small>Progress</small><strong>'.number_format($pct,1).'%</strong></div></div>';
    $item=$q['item']??null;
    if(!is_array($item)) {
        $out.='<div class="tr-empty"><strong>'.($remaining?'Some assigned checks cannot currently be opened':'No assigned independent checks remaining').'</strong>'.
            '<p>'.($remaining?'An assignment may have changed or needs administrator attention. Your saved work is preserved.':'New checks will appear after administrator allocation.').'</p></div>';
        return $out.'</section>';
    }
    $id=(string)($item['assignment_id']??'');
    if(!preg_match('/^[0-9a-f-]{36}$/iD',$id))return $out.tr_error('Invalid signed assignment ID. No review form shown.').'</section>';
    $original=trim((string)($item['original_text']??''));
    $reviewed=trim((string)($item['reviewed_text']??''));
    if($original==='' || $reviewed==='')return $out.tr_error('The original and reviewed text must both be available. No check can be saved.').'</section>';
    $out.='<article class="tr-v92-task tr-v93-task"><div class="tr-v92-task-heading"><div>'.
       '<p class="tr-v92-eyebrow">SAVED ANNOTATION • '.h(strtoupper($title)).'</p>'.
       '<h3>'.h($title).' · '.h(substr((string)($item['candidate_id']??''),0,12)).'</h3>'.
       '</div><span class="tr-v92-chip">Assigned to your account</span></div>'.
       '<div class="tr-v92-original"><small>Original submitted text</small><p>'.nl2br(h($original)).'</p></div>'.
       '<div class="tr-v92-original"><small>Text saved by primary annotator</small><p>'.nl2br(h($reviewed)).'</p></div>'.
       '<div class="tr-v91-compare tr-v93-compare"><div>'.
       '<small>Primary annotator • '.h(tr_reviewer_name($item['primary_actor_id']??null)).'</small>'.
       tr_v93_label($settings,$item['decision']??'',$item['domain']??'',$item['subdomain']??'').
       '</div><div><small>Your task</small><p>Check the saved text, usability decision, main domain and topic. Do not reannotate the prompt.</p></div></div>'.
       '<form class="tr-v93-form" method="post" action="'.h(tr_url(['tab'=>'qa','type'=>$type])).'">'.csrf_input().
       '<input type="hidden" name="action" value="supervisor_assigned_check">'.
       '<input type="hidden" name="assignment_id" value="'.h($id).'">'.
       '<fieldset class="tr-v93-choices"><legend>Your independent verification</legend>'.
       '<label><input type="radio" name="finding" value="pass" required><span><b>Verify</b><small>Saved text and classification are acceptable.</small></span></label>'.
       '<label><input type="radio" name="finding" value="return" required><span><b>Return</b><small>Label or text needs correction.</small></span></label>'.
       '<label><input type="radio" name="finding" value="reject" required><span><b>Reject</b><small>Prompt is unsuitable.</small></span></label>'.
       '<label><input type="radio" name="finding" value="flag" required><span><b>Flag</b><small>Request administrator attention.</small></span></label>'.
       '</fieldset><label class="tr-label">Notes (required for concerns)'.
       '<textarea name="note" rows="3" maxlength="2000" placeholder="Explain the problem and suggested correction"></textarea></label>'.
       '<div class="tr-v92-form-actions"><button type="submit" class="btn primary">Save check &amp; next →</button></div></form></article>';
    return $out.'</section>';
}

$workspaceTitle=$type==='sentence'?'Sentences':'Conversation starters';
$workspaceSubtitle=$type==='sentence'?'Sentence review, workload and decisions':(tr_starter_creation_enabled()?'Conversation-starter creation, independent review and tracking':'Independent review and tracking of existing conversation starters');
$body=page_top($workspaceTitle,$workspaceSubtitle,'PROMPT ANNOTATION');
$body.='<style>
.tr-v91-allocation,.tr-v91-independent,.tr-v91-disagreement{overflow-wrap:anywhere}
.tr-transfer-v104{margin-top:18px}
.tr-transfer-select{display:flex;align-items:end;flex-wrap:wrap;gap:12px}
.tr-transfer-select .tr-label{flex:1;min-width:230px}
.tr-transfer-breakdown{margin:14px 0;padding:16px;border:1px solid #cbd4e4;border-radius:10px;background:#f8faff}
.tr-transfer-breakdown p{margin-bottom:0}
.tr-transfer-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin:14px 0}
.tr-transfer-person{display:flex;flex-direction:column;gap:10px;border:1px solid #dce2ed;border-radius:9px;padding:12px;background:#f8faff}
.tr-transfer-person span{display:block}
.tr-transfer-person input[type=number]{box-sizing:border-box;width:100%;border:1px solid #cbd4e4;border-radius:7px;padding:8px}
.tr-transfer-preview{padding:16px;border:1px solid #9aa7cb;border-radius:10px;margin-top:16px}
body.dark .tr-transfer-person,body.dark .tr-transfer-breakdown{background:#1b2840;color:#f1f3fc;border-color:#445371}
.tr-manual-primary{margin-top:20px;border-top:1px solid #dce2ed;padding-top:18px}
.tr-manual-primary h3{font-size:17px;margin:0 0 8px}
.tr-manual-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(205px,1fr));gap:12px;margin:16px 0}
.tr-manual-grid .tr-label{display:flex;flex-direction:column;gap:7px;border:1px solid #e0e5f1;padding:12px;border-radius:10px;background:#f8faff}
.tr-manual-grid input{width:100%;min-width:0;box-sizing:border-box;border:1px solid #c9d3e2;border-radius:8px;padding:10px;font-size:16px}
.tr-manual-preview{margin-top:20px;border:1px solid #cbd4e4;border-radius:12px;padding:16px}
.tr-manual-automatic{margin-top:15px;border-top:1px solid #dce2ed;padding-top:16px}
body.dark .tr-manual-grid .tr-label{background:#1b2840;border-color:#445371;color:#e9edff}
.tr-v91-roster{display:grid;grid-template-columns:repeat(auto-fit,minmax(215px,1fr));gap:10px;margin:10px 0 18px}
.tr-v91-roster label{display:flex;flex-direction:column;gap:5px;background:#f7f8fd;border:1px solid #dbe1f0;border-radius:11px;padding:12px;cursor:pointer;color:#18243e}
.tr-v91-roster label input{align-self:flex-start;accent-color:#6246eb;width:17px;height:17px}
.tr-v91-roster small{color:#596c85;font-size:12px}
.tr-v91-text{margin:12px 0 18px;padding:18px;border:1px solid #cdd6e5;background:#f8faff;border-left:4px solid #6651eb;border-radius:12px}
.tr-v91-text p{font-size:15px;line-height:1.65;white-space:pre-wrap;word-break:break-word;margin:8px 0 0;color:#152239}
.tr-v91-text small,.tr-v91-compare small{color:#627089;text-transform:uppercase;letter-spacing:.04em;font-size:11px}
.tr-v91-compare{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin:12px 0}
.tr-v91-compare>div{border:1px solid #dce2ed;border-radius:11px;padding:14px;background:#fff;min-width:0}
.tr-v91-compare p{font-size:14px;line-height:1.6;white-space:pre-wrap;word-break:break-word}
.tr-v91-preview{padding:18px;border:1px solid #cdd6e5;border-radius:12px;margin-top:16px;overflow-x:auto}
.tr-v91-independent textarea{min-height:96px}
@media(max-width:700px){.tr-v91-compare{grid-template-columns:1fr}.tr-v91-roster{grid-template-columns:1fr}.tr-v91-text{padding:12px}}
@media(prefers-color-scheme:dark){body.dark .tr-v91-roster label,body.dark .tr-v91-text{background:#1b2840;color:#eaf0ff;border-color:#405277}body.dark .tr-v91-compare>div{background:#1b2840;border-color:#405277}body.dark .tr-v91-text p{color:#eaf0ff}}
</style>';
if(tr_v84_active_rescue($u,$type))
    $body.='<div class="tr-alert tr-ok"><strong>Resumed unfinished review.</strong> This is your previously assigned item. Finish and save it to return to your currently assigned annotation tasks; no new work will be allocated under your earlier role.</div>';
$body.='<div class="tr-container">';
if(!$active)$body.=tr_error('Text-review access is not active for this account. Ask an administrator to check your reviewer access.');
if($err)$body.=tr_error($err);
$body.='<div class="tr-tabs">';
$tabs=['overview'=>'Overview','allocations'=>'Primary annotation workloads','independent_allocations'=>'10% overlap & QC status','independent'=>'My independent QC queue','create'=>'Create a starter','mine'=>'My starters','review'=>'Review text','register'=>'Prompt register','qa'=>'Independent checks','releases'=>'Releases & payments'];
if(($u['role']??'')==='admin')$tabs['setup']='Admin setup';
$textPerms=($u['role']??'')==='admin'?['sentence'=>true,'starter'=>true,'creator'=>true,'supervisor'=>true]
    :tr_role_flags(tr_roles()[(string)(int)($u['id']??0)]??null);
foreach($tabs as $key=>$label){
  if(in_array($key,['allocations','independent_allocations'],true) && $role!=='coordinator')continue;
  if($key==='independent')continue; // QC uses the single Independent checks tab
  // Creator controls exist only inside the Starter workspace.
  if(in_array($key,['create','mine'],true) && (!tr_starter_creation_enabled()||$type!=='conversation_starter'||!$textPerms['creator']))continue;
  if($key==='review' && !tr_may_review($u,$type))continue;
  if($key==='qa' && !$textPerms['supervisor'])continue;
  if($key==='releases' && $role!=='coordinator')continue;
  $body.='<a class="tr-tab '.($tab===$key?'on':'').'" href="'.h(tr_url(['tab'=>$key,'type'=>$type])).'">'.h($label).'</a>';
}
$body.='</div>';
if($tab==='setup' && ($u['role']??'')==='admin'){
    $keyConfigured=strlen((string)($conf['signing_key']??''))>=48;
    $body.='<section class="tr-panel"><h2>Multi-device annotation</h2><p>Allow separate browser sessions to take different assigned sentences or conversation starters. This affects primary annotation, not independent QC. Enable only after the DigitalOcean V95 service and Hostinger files are installed and tested.</p>';
    $body.='<form method="post" action="'.h(tr_url(['tab'=>'setup','type'=>$type])).'" class="tr-form">'.csrf_input().'<input type="hidden" name="action" value="parallel_account_save">';
    $body.='<label class="tr-label">Account<select name="parallel_actor_id" required><option value="">Choose an active annotator</option>';
    foreach(query("SELECT id,display_name FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY display_name,id")->fetchAll() as $person){
        $grants=tr_role_flags(tr_roles()[(string)(int)$person['id']]??null);
        if(!$grants['sentence']&&!$grants['starter'])continue;
        $body.='<option value="'.h((string)$person['id']).'">'.h((string)$person['display_name']).' (ID '.(int)$person['id'].')</option>';
    }
    $body.='</select></label><label class="tr-label">Parallel login setting<select name="parallel_enabled" required><option value="on">Enable for selected account</option><option value="off">Disable (only after active tasks complete)</option></select></label>';
    $body.='<div class="tr-actions"><button class="btn primary" type="submit">Save parallel annotation setting</button></div></form>';
    $body.='<p class="tr-meta">Separate devices reserve different records. People sharing one account are still attributed to that account; for personal accountability, provide each operator a named account.</p></section>';
    $body.='<section class="tr-panel" aria-labelledby="tr-starter-creation-title"><div class="tr-panel-head"><div><h2 id="tr-starter-creation-title">Conversation-starter creation</h2><p>Administrators can enable or pause new creator drafts independently of existing review and annotation activities.</p></div></div>';
    $creationStatus=tr_starter_creation_status();
    $body.='<p class="tr-meta"><strong>Current status: '.($creationStatus==='on'?'ON':'OFF').'</strong>. When OFF, Create a starter and My starters are hidden, and draft create/edit/submit actions are blocked. Submitted starters remain available for independent review.</p>';
    $body.='<form method="post" action="'.h(tr_url(['tab'=>'setup','type'=>'conversation_starter'])).'" class="tr-form">'.csrf_input().'<input type="hidden" name="action" value="starter_creation_toggle"><input type="hidden" name="previous_starter_creation_state" value="'.h($creationStatus).'">';
    $body.='<label class="tr-label" for="tr-starter-creation-state">Allow creation of conversation starters<select name="starter_creation_state" id="tr-starter-creation-state" required><option value="off"'.($creationStatus==='off'?' selected':'').'>Off — creation paused</option><option value="on"'.($creationStatus==='on'?' selected':'').'>On — assigned creators can create starters</option></select></label>';
    $body.='<div class="tr-actions"><button type="submit" class="btn primary">Save starter creation setting</button></div></form></section>';
    $body.='<section class="tr-panel"><div class="tr-panel-head"><div><h2>Connection and permissions</h2><p>Configure the isolated text-review service without affecting audio QC or Picture Annotation.</p></div></div>';
    $body.='<div class="tr-inline-status"><div><small>Connection</small><strong>'.($active?'Connected':'Off').'</strong></div><div><small>Signing key</small><strong>'.($keyConfigured?'Configured':'Missing').'</strong></div><div><small>Review submissions</small><strong>'.(!empty($settings['features']['writes'])?'Enabled':'Disabled').'</strong></div></div>';
    $body.='<form method="post" action="'.h(tr_url(['tab'=>'setup'])).'" class="tr-form" autocomplete="off">'.csrf_input().'<input type="hidden" name="action" value="setup_save">';
    $body.='<label class="tr-label">DigitalOcean HTTPS endpoint<input readonly value="https://bot.zazoai.com"></label>';
    $body.='<label class="tr-label">Shared signing key<input type="password" name="signing_key" minlength="48" maxlength="512" autocomplete="new-password" placeholder="'.($keyConfigured?'Leave blank to keep the current key':'Enter the private signing key').'"></label>';
    $body.='<label class="tr-check"><input type="checkbox" name="enable_connection" value="1" '.($active?'checked':'').'>Enable signed API connection after successful verification</label>';
    $body.='<div class="tr-actions"><button class="btn primary" type="submit">Save and verify connection</button></div></form>';
    $body.='<form method="post" action="'.h(tr_url(['tab'=>'setup'])).'" class="tr-inline">'.csrf_input().'<input type="hidden" name="action" value="setup_test"><button type="submit" class="btn outline">Test signed connection</button></form>';
    $body.='<p class="tr-meta">Review submission permissions are controlled separately on DigitalOcean. Never send the signing key through chat or screenshots.</p></section>';
$body.='<section class="tr-panel tr-role-section"><div class="tr-role-heading"><div><span class="tr-role-eyebrow">TEAM PERMISSIONS</span><h2>Annotator assignments</h2><p>One supervisor account can hold Sentence, Conversation Starter, and Picture Annotation access together. Each responsibility is authorized independently.</p></div></div>';
try{
    $members=query("SELECT id,display_name,email FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY display_name,id")->fetchAll();
    $roles=tr_roles();
    $roleLabels=['sentence'=>['Sentences Annotator','Review allocated sentences'],
                 'starter'=>['Conversation Starter Annotator','Review submitted conversation starters'],
                 'creator'=>['Conversation Starter Creator','Create and submit new prompts'],
                 'supervisor'=>['Independent Supervisor','Review disagreements and quality checks']];
    $counts=['sentence'=>0,'starter'=>0,'creator'=>0,'supervisor'=>0];
    foreach($members as $member){
        $current=tr_role_flags($roles[(string)(int)$member['id']]??null);
        foreach($counts as $key=>$_){if($current[$key])$counts[$key]++;}
    }
    $body.='<div class="tr-role-summary" aria-label="Selected reviewer-role totals">';
    foreach(['sentence'=>'Sentence annotators','starter'=>'Starter annotators','creator'=>'Starter creators','supervisor'=>'QC supervisors'] as $kind=>$name){
        $body.='<div class="tr-role-summary-item"><strong data-role-count="'.h($kind).'">'.(int)$counts[$kind].'</strong><span>'.h($name).'</span></div>';
    }
    $body.='</div>';
    $body.='<div class="tr-role-note"><strong>Automatic distribution</strong><span>Save role changes once for the entire team. Only unstarted assignments are eligible for redistribution; decisions and active reviews are retained. Separate reviewers handle the blind 10% overlap wherever eligible.</span></div>';
    $body.='<form method="post" class="tr-role-manage" action="'.h(tr_url(['tab'=>'setup'])).'">'.csrf_input().'<input type="hidden" name="action" value="roles_bulk_save"><input type="hidden" name="roles_revision" value="'.h(hash('sha256',json_encode($roles,JSON_THROW_ON_ERROR))).'">';
    if(!$members)$body.='<p class="tr-role-empty">No active supervisor accounts are available for assignment.</p>';
    $body.='<div class="tr-role-grid">';
    foreach($members as $member){
        $actor=(int)$member['id'];$current=tr_role_flags($roles[(string)$actor]??null);
        $name=trim((string)($member['display_name']??''));if($name==='')$name='Reviewer #'.$actor;
        $email=trim((string)($member['email']??''));
        $total=count(array_filter($current));
        $body.='<article class="tr-role-person"><input type="hidden" name="member_ids[]" value="'.$actor.'">';
        $body.='<div class="tr-role-person-head"><span class="tr-role-avatar" aria-hidden="true">'.h(strtoupper(substr($name,0,1))).'</span><div class="tr-role-person-info"><h3>'.h($name).'</h3><span>'.h($email).'</span></div><span class="tr-role-person-count" data-role-badge>'.($total===0?'No roles':$total.' '.($total===1?'role':'roles')).'</span></div>';
        $body.='<div class="tr-role-options" aria-label="Permissions for '.h($name).'">';
        foreach($roleLabels as $key=>$meta){
            $inputId='tr-role-'.$actor.'-'.$key;
            $body.='<label class="tr-role-option" for="'.h($inputId).'"><input type="checkbox" id="'.h($inputId).'" name="role_flags['.$actor.']['.h($key).']" data-role-kind="'.h($key).'" value="1"'.($current[$key]?' checked':'').'><span class="tr-role-option-text"><strong>'.h($meta[0]).'</strong><small>'.h($meta[1]).'</small></span></label>';
        }
        $body.='</div></article>';
    }
    $body.='</div>';
    $body.='<div class="tr-role-footer"><p><span class="tr-role-unsaved" hidden role="status">Unsaved role changes</span><strong>Save Sentence and Conversation Starter roles together.</strong> Picture access is saved independently below, so picture allocations and DigitalOcean text reconciliation cannot overwrite each other.</p><button type="submit" class="btn primary tr-role-save"'.(!$members?' disabled':'').'>Save roles &amp; rebalance assignments</button></div></form>';
    // Picture Annotation permissions use their existing Hostinger membership
    // writer. They do NOT replace or clear text permissions for this user.
    $body.='<div class="tr-picture-permission-head"><h3>Picture Annotation permissions</h3><p>Picture roles are independent of Sentence and Conversation Starter permissions. Assign Picture Annotator to an account already holding text permissions without removing either one. Picture independent checkers must be different from the annotator who labelled the picture.</p></div>';
    try{
        $pictureMembers=pr_actor_members();
        $body.='<div class="tr-picture-permission-grid">';
        foreach($pictureMembers as $member){
            $actor=(int)$member['id'];
            $current=(int)($member['enabled']??0)===1?(string)($member['prompt_role']??'none'):'none';
            if(!in_array($current,['none','annotator','supervisor'],true))$current='none';
            $name=trim((string)($member['display_name']??''));
            if($name==='')$name='Reviewer #'.$actor;
            $textFlags=tr_role_flags($roles[(string)$actor]??null);
            $textSummary=[];
            if($textFlags['sentence'])$textSummary[]='Sentence';
            if($textFlags['starter'])$textSummary[]='Conversation Starter';
            if($textFlags['creator'])$textSummary[]='Starter Creator';
            if($textFlags['supervisor'])$textSummary[]='Text QC';
            $body.='<form method="post" class="tr-picture-person" action="'.h(tr_url(['tab'=>'setup'])).'">'.csrf_input()
                .'<input type="hidden" name="action" value="picture_access_save">'
                .'<input type="hidden" name="supervisor_id" value="'.$actor.'">'
                .'<input type="hidden" name="previous_picture_role" value="'.h($current).'">'
                .'<div class="tr-picture-person-info"><strong>'.h($name).'</strong><small>Text: '.h($textSummary?implode(' · ',$textSummary):'No text role').'</small></div>'
                .'<label>Picture access<select name="prompt_role" aria-label="Picture access for '.h($name).'">';
            foreach(['none'=>'No picture access','annotator'=>'Picture Annotator','supervisor'=>'Independent Picture Checker'] as $value=>$label){
                $body.='<option value="'.h($value).'"'.($current===$value?' selected':'').'>'.h($label).'</option>';
            }
            $body.='</select></label><button class="btn outline" type="submit">Save picture role</button></form>';
        }
        $body.='</div>';
    }catch(Throwable $error){
        error_log('Picture access management panel unavailable: '.get_class($error));
        $body.=tr_error('Picture role settings cannot be verified right now. Sentence and Conversation Starter permissions remain available.');
    }
    $body.='<p class="tr-meta">Changing a role does not delete earlier annotation decisions. Picture batch allocation remains a separate administrator task. Text reviewer assignments continue to be reconciled only when Sentence or Conversation Starter roles are saved.</p>';
    }catch(Throwable $e){$body.=tr_error('Unable to load reviewer accounts');}
    $body.='</section></div>';goto render;
}
if(!$active){$body.='</div>';goto render;}
$domains=is_array($settings['domains']??null)?$settings['domains']:[];
$flags=$settings['features']??[];
// Authorization was established before actions or backend requests above.
// A Starter creator need not also be a reviewer to see Overview / My starters.
// There is no shared sentence/starter switch: each sidebar link opens its
// own role-scoped workspace. Keep only the rules relevant to this workspace.
$body.='<p class="tr-workspace-rules tr-muteblock">'.h($type==='sentence'?'Sentence length: target 8–25, allowed 3–55 words; digits blocked':'Conversation starters: 3–55 words; digits allowed').'</p>';
$v45Workload=in_array($tab,['qa','independent'],true)?null:tr_v45_workload();
if($v45Workload!==null){
    $body.=tr_v45_cards($v45Workload,$type,$role);
    $mine=array_values(array_filter($v45Workload['mine']??[],static fn($r)=>is_array($r)&&($r['prompt_type']??'')===$type));
    if($role==='coordinator'){
        $pool=(int)($v45Workload['available_unallocated'][$type]??0);
        if($pool>0)$body.='<p class="tr-v451-helper">'.number_format($pool).' unallocated '.h($type==='sentence'?'sentences':'conversation starters').' remain. <a href="'.h(tr_url(['tab'=>'allocations','type'=>$type])).'">Open workload & allocations</a> to check automatic distribution.</p>';
    }elseif(!$mine||((int)($mine[0]['allocated']??0)===0)){
        $body.='<p class="tr-v451-helper">No '.h($type==='sentence'?'sentences':'conversation starters').' have been allocated to this account yet. Reviewer access and workload allocation are separate. Ask the administrator to verify the automatic role synchronization.</p>';
    }
}
elseif(!in_array($tab,['qa','independent'],true)) $body.='<div class="tr-alert">Primary annotation workload figures are temporarily unavailable. Existing review records remain unchanged.</div>';
if($tab==='allocations' && $role==='coordinator'){
    if($v45Workload!==null){try{$body.=tr_v45_allocation_panel($v45Workload,$type);$body.=tr_v104_transfer_panel($v45Workload,$type);}catch(Throwable $e){$body.=tr_error('Could not display reviewer allocation data.');}}
    else $body.=tr_error('The DigitalOcean V45 workload API must be active before allocating reviewers.');
}
if(empty($flags['writes']))$body.='<div class="tr-alert"><strong>Review submissions are currently disabled.</strong> You can browse available text prompts, but approving, rejecting and claiming work will remain unavailable until the isolated backend is authorized for review submissions.</div>'; 
if($tab==='overview'){
    try{
        $summary=tr_get('/v1/text-review/summary');
        $totals=[];
        foreach(($summary['counts']??[]) as $r)$totals[$r['prompt_type']][$r['status']]=(int)$r['count'];
        $countAll=0;foreach($totals as $statuses)foreach($statuses as $cnt)$countAll+=$cnt;
        if($countAll===0)$body.='<div class="tr-empty"><strong>No text prompts visible yet</strong><p>No sentence or conversation-starter candidates were returned for this account. Role assignment does not import or allocate text; administrators should verify candidate ingestion and reviewer allocations.</p></div>';
        if($type==='conversation_starter' && tr_may_review($u,$type))
            $body.='<p class="tr-v451-helper"><strong>Starter approvals:</strong> Submitted conversation starters are automatically allocated to eligible reviewers other than their creators. <a href="'.h(tr_url(['tab'=>'review','type'=>'conversation_starter'])).'">Open my assigned starter review queue</a>.</p>';
        foreach([$type=>($type==='sentence'?'Sentences':'Conversation starters')] as $key=>$name){
            $body.='<section class="tr-panel"><h2>'.h($name).'</h2><div class="tr-metrics">';
            foreach(['draft'=>'Draft','queued'=>'Queued','submitted'=>'Submitted','in_review'=>'Under review','approved'=>'Approved','rejected'=>'Rejected','flagged'=>'Flagged','returned'=>'Returned'] as $state=>$label){
                $body.='<a href="'.h(tr_url(['tab'=>'register','type'=>$key,'status'=>$state])).'" class="tr-metric"><small>'.h($label).'</small><strong>'.(int)($totals[$key][$state]??0).'</strong></a>';
            }$body.='</div></section>';
        }
    }catch(Throwable $e){$body.=tr_error($e->getMessage());}
}
if($tab==='create'){
    $selected=(string)($_GET['candidate']??'');$draft=null;
    if($selected){try{$r=tr_get('/v1/text-review/candidates/'.rawurlencode($selected));$draft=$r['candidate']??null;}catch(Throwable $e){$body.=tr_error($e->getMessage());}}
    $editing=is_array($draft)&&in_array($draft['status']??'', ['draft','returned'],true);
    $body.='<section class="tr-panel"><h2>'.($editing?'Edit your draft':'Create conversation starter').'</h2><p>Write a clear, inclusive, open-ended Chichewa prompt. Each draft has an independent review. Main domain and Topic are saved together.</p><p><a class="btn outline" href="'.h(tr_url(['tab'=>'mine','type'=>'conversation_starter'])).'">View all my starters</a></p>';
    $body.='<form method="post" action="'.h(tr_url(['tab'=>'create','candidate'=>$selected])).'" class="tr-form">'.csrf_input().
       '<input type="hidden" name="action" value="'.($editing?'draft_update':'draft_create').'">'.
       '<input type="hidden" name="operation_key" value="'.h($failed!==null&&$failed['operation_key']!==''?$failed['operation_key']:tr_uuid()).'">'.
       '<input type="hidden" name="candidate_id" value="'.h($editing?$selected:'').'">'.
       '<input type="hidden" name="version" value="'.h($editing?(string)$draft['version']:'1').'">';
    if(!$editing)$body.=tr_field('Batch key','batch_key','starters_'.gmdate('Ym'),'text',true).
       tr_field('Source category','source_category','human_generated','text',true).
       tr_field('Optional source reference','source_reference');
    $body.=tr_taxonomy_fields($settings,(string)($draft['domain']??''),(string)($draft['subdomain']??''));
    $body.='<label class="tr-label">Chichewa conversation starter<textarea name="text" id="tr-editor" data-sqm-no-count data-sqm-counter-owner="text-review" rows="6" data-max-words="55" required>'.h($draft['reviewed_text']??'').'</textarea><small id="tr-count" class="tr-v59-word-counter" role="status" aria-live="polite">'.tr_v451_words((string)($draft['reviewed_text']??'')).' / 55 words</small><small id="tr-v59-word-error" class="tr-v59-word-error" aria-live="polite"></small></label>';
    $body.='<div class="tr-actions"><button class="btn primary" type="submit">'.($editing?'Save changes':'Save draft').'</button></div></form>';
    if($editing)$body.='<form method="post" action="'.h(tr_url(['tab'=>'create','candidate'=>$selected])).'">'.csrf_input().
       '<input type="hidden" name="action" value="draft_submit"><input type="hidden" name="candidate_id" value="'.h($selected).'">'.
       '<input type="hidden" name="version" value="'.h((string)$draft['version']).'">'.
       '<button class="btn outline" type="submit">Submit draft for independent review</button></form>';
    $body.='</section>';
}
if($tab==='mine'){
    $isCreator=($u['role']??'')==='admin'||tr_role_flags(tr_roles()[(string)(int)($u['id']??0)]??null)['creator'];
    if(!$isCreator){$body.=tr_error('Conversation starter creator access required.');}
    else{
        $p=max(1,min(10000,(int)($_GET['p']??1)));
        $status=(string)($_GET['status']??'');
        $statuses=['draft'=>'Draft','returned'=>'Returned for edits','submitted'=>'Submitted','in_review'=>'Under review','approved'=>'Approved','rejected'=>'Rejected','flagged'=>'Flagged'];
        if($status!==''&&!isset($statuses[$status]))$status='';
        $body.='<section class="tr-panel"><h2>My conversation starters</h2><p>Your generated starters remain listed after submission. Independent review is performed by a different assigned reviewer. Submitted text cannot be edited unless returned for revision.</p>';
        $body.='<form class="tr-filters" method="get" action="index.php"><input type="hidden" name="page" value="text_review"><input type="hidden" name="tab" value="mine"><input type="hidden" name="type" value="conversation_starter">';
        $body.='<label class="tr-label">Status<select name="status">'.tr_options($statuses,$status,'All statuses').'</select></label><button class="btn primary" type="submit">Filter my starters</button><a class="btn outline" href="'.h(tr_url(['tab'=>'mine','type'=>'conversation_starter'])).'">Show all</a></form>';
        try{
            $filters=['prompt_type'=>'conversation_starter','created_by_me'=>'true','page'=>$p,'order'=>'newest'];
            if($status!=='')$filters['status']=$status;
            $r=tr_get('/v1/text-review/candidates',$filters);
            $body.='<p class="tr-meta">'.(int)($r['total']??0).' starters created by your account · Page '.$p.'</p>';
            $body.='<div class="tr-table-scroll"><table class="tr-data-table"><thead><tr><th>Conversation starter</th><th>Main domain</th><th>Topic</th><th>Status</th><th>Assigned reviewer</th><th>Last updated</th><th>Action</th></tr></thead><tbody>';
            foreach(($r['items']??[]) as $c){
                $cid=(string)($c['id']??'');$itemState=(string)($c['status']??'');
                $canEdit=in_array($itemState,['draft','returned'],true);
                $action=$canEdit?tr_url(['tab'=>'create','type'=>'conversation_starter','candidate'=>$cid]):tr_url(['tab'=>'mine','type'=>'conversation_starter','status'=>$status,'p'=>$p,'detail'=>$cid]);
                $body.='<tr><td class="tr-text-cell"><span class="tr-line-text">'.h((string)($c['reviewed_text']??'')).'</span></td>'.
                    '<td>'.h($domains[$c['domain']??'']??'Unclassified').'</td>'.
                    '<td>'.h(tr_topic_label($settings,(string)($c['domain']??''),$c['subdomain']??null)).'</td>'.
                    '<td>'.h(ucwords(str_replace('_',' ',$itemState))).'</td>'.
                    '<td>'.h(tr_reviewer_name($c['assigned_reviewer_id']??null)).'</td>'.
                    '<td>'.h(!empty($c['updated_at'])?date_ml((string)$c['updated_at']):'—').'</td>'.
                    '<td><a class="tr-row-action" href="'.h($action).'">'.($canEdit?'Edit / submit':'View details').'</a></td></tr>';
            }
            $body.='</tbody></table></div>';
            if((int)($r['total']??0)===0)$body.='<div class="tr-empty">No starters match this status. Choose All statuses or create a starter.</div>';
            if(isset($_GET['detail'])){
                $id=(string)($_GET['detail']??'');
                if(!preg_match('/^[a-f0-9-]{20,64}$/iD',$id))throw new DomainException('Invalid candidate reference');
                $detail=tr_get('/v1/text-review/candidates/'.rawurlencode($id));
                $c=$detail['candidate']??[];
                if((int)($c['creator_id']??0)!==(int)($u['id']??0))throw new DomainException('This starter is not yours');
                $body.=tr_candidate_details($detail,$domains,tr_url(['tab'=>'mine','type'=>'conversation_starter','status'=>$status,'p'=>$p]),$settings);
            }
            if((int)($r['total']??0)>24){
                $body.='<div class="tr-actions">';
                if($p>1)$body.='<a class="btn outline" href="'.h(tr_url(['tab'=>'mine','type'=>'conversation_starter','status'=>$status,'p'=>$p-1])).'">Previous</a>';
                if($p*24<(int)$r['total'])$body.='<a class="btn outline" href="'.h(tr_url(['tab'=>'mine','type'=>'conversation_starter','status'=>$status,'p'=>$p+1])).'">Next</a>';
                $body.='</div>';
            }
        }catch(Throwable $e){$body.=tr_error($e->getMessage());}
        $body.='</section>';
    }
}
if($tab==='review'){
    $assigned=$_SESSION['tr_active_'.$type]??null;
    $v957ParallelPrimary=is_array($assigned) && !empty($settings['features']['parallel'])
        && in_array(($assigned['purpose']??'primary'),['primary','agreement'],true);
    $v957HasDeviceClaim=$v957ParallelPrimary && !empty($assigned['assignment_id'])
        && hash_equals((string)$assigned['assignment_id'],(string)($_SESSION['tr_v957_claimed_'.$type]??''));
    $body.='<section class="tr-panel"><h2>'.($type==='sentence'?'Sentence review':'Independent conversation-starter review').'</h2>';
    if($v957ParallelPrimary && !$v957HasDeviceClaim){
        // Existing pre-V95.7 PHP session assignments must not be presented as
        // device-owned. The existing signed /next endpoint safely attaches the
        // legacy assignment or allocates another eligible record atomically.
        // Explicit action is essential: silently claiming work on GET would
        // discard unsaved text in an already-open editor.
        $body.='<aside class="tr-alert" role="status"><strong>Connect this browser to its review.</strong> The question in the earlier browser session has not yet been verified as reserved for this device. If you have unsaved edits in another tab, copy them before continuing.</aside>';
        $body.='<form method="post" action="'.h(tr_url(['tab'=>'review','type'=>$type])).'" class="tr-form">'.csrf_input().
            '<input type="hidden" name="action" value="next"><input type="hidden" name="prompt_type" value="'.h($type).'">'.
            '<button class="btn primary" type="submit">Resume review on this device</button></form>';
    }elseif(empty($assigned)){
        $body.='<p>Available review work is controlled by the isolated text-review database. Assigning a reviewer role does not create prompts or assign a batch.</p>';
        // V101: Plan remaining and actively available assignments differ.
        // A page of 24 recently reviewed candidates is NOT a queue count.
        try{
            $queue=tr_get('/v1/text-review/queue-health',['prompt_type'=>$type]);
            $ready=(int)($queue['eligible_now']??0);
            $missing=(int)($queue['blind_missing_snapshot']??0);
            $primaryReady=(int)($queue['primary_ready']??0);
            $blindReady=(int)($queue['blind_ready']??0);
            $blocked=(int)($queue['primary_status_blocked']??0);
            $reserved=(int)($queue['blind_reserved_on_device']??0);
            $active=(int)($queue['primary_in_progress']??0);
            $body.='<div class="tr-inline-status" aria-label="Live reviewer queue">'.
              '<div><small>Ready now</small><strong>'.number_format($ready).'</strong></div>'.
              '<div><small>Primary ready</small><strong>'.number_format($primaryReady).'</strong></div>'.
              '<div><small>Blind second ready</small><strong>'.number_format($blindReady).'</strong></div>'.
              '<div><small>Missing source snapshots</small><strong>'.number_format($missing).'</strong></div>'.
              '<div><small>Opened on a device</small><strong>'.number_format($active+$reserved).'</strong></div></div>';
            if($ready===0 && $missing>0){
                $body.='<aside class="tr-alert" role="status"><strong>'.number_format($missing).' blind-second allocations need source snapshot verification.</strong> The secondary review does not wait for the primary label. Contact the coordinator to inspect immutable versions; no existing decisions were changed.</aside>';
            }elseif($ready===0 && $active+$reserved>0){
                $body.='<aside class="tr-alert" role="status">Your unfinished review is open on another browser session or waiting for an existing device reservation to be released. Logout or reconnect that device before claiming the same record.</aside>';
            }elseif($ready>0){
                $body.='<aside class="tr-alert" role="status"><strong>'.number_format($ready).' assigned review(s) may be opened now.</strong> Primary and blind-second slots are independently claimable. Use Start / resume review below.</aside>';
            }
            if($blocked>0||empty($queue['rostered'])){
                $body.='<aside class="tr-alert" role="status">Some planned work needs administrator reconciliation. Check the reviewer roster and assignment status; no saved decisions were changed.</aside>';
            }
        }catch(Throwable $queueError){
            $body.='<div class="tr-alert">Live queue detail is unavailable. Start / resume review still uses the protected backend. The latest register page cannot determine whether work remains.</div>';
        }
        // GET only: expose the backend-scoped text register while write decisions are disabled.
        try{
            $preview=tr_get('/v1/text-review/candidates',['prompt_type'=>$type,'page'=>1,'order'=>'newest']);
            $pending=array_values(array_filter($preview['items']??[],static fn($x)=>is_array($x)&&in_array(($x['status']??''),['queued','submitted','in_review','returned'],true)));
            $available=(int)($preview['total']??0);
            $body.='<div class="tr-inline-status"><div><small>Visible prompts</small><strong>'.$available.'</strong></div><div><small>Reviewer access</small><strong>'.h(ucfirst($role??'Unknown')).'</strong></div><div><small>Submitting decisions</small><strong>'.(!empty($flags['writes'])?'Enabled':'Disabled').'</strong></div></div>';
            if($available===0){
                $body.='<div class="tr-empty"><strong>No text prompts available for this reviewer</strong><p>No candidates are currently visible for this account and prompt type. This can mean that none have been imported or none are assigned. Check the prompt register and source ingestion; do not enable write access merely to populate the queue.</p></div>';
            }elseif($pending){
                $body.='<h3>My assigned review candidates</h3><p class="tr-meta">Allocated prompts appear here before they are claimed. Select Start / resume review to begin.</p><div class="tr-table-scroll"><table class="tr-data-table"><thead><tr><th scope="col">Text</th><th scope="col">Category</th><th scope="col">Status</th><th scope="col">Reference</th></tr></thead><tbody>';
                foreach(array_slice($pending,0,12) as $p){
                    $body.='<tr><td class="tr-text-cell">'.h((string)($p['reviewed_text']??'')).'</td><td>'.h($domains[$p['domain']??'']??'Unclassified').'</td><td><span class="tr-status">'.h((string)($p['status']??'')).'</span></td><td><code>'.h(substr((string)($p['id']??''),0,8)).'</code></td></tr>';
                }
                $body.='</tbody></table></div>';
            }else{
                $body.='<div class="tr-empty"><strong>No pending prompts in this register preview</strong><p>The newest register records are completed. Consult the live queue status and Start / resume review below to open your assigned work.</p></div>';
            }
        }catch(Throwable $e){$body.=tr_error('Could not load the reviewer queue: '.$e->getMessage());}
        $body.='<div class="tr-help-row"><a href="'.h(tr_url(['tab'=>'register','type'=>$type])).'">Browse prompt register</a><a href="'.h(tr_url(['tab'=>'overview','type'=>$type])).'">See prompt totals</a></div>';
        if(!empty($flags['writes'])){
            $body.='<form method="post" action="'.h(tr_url(['tab'=>'review','type'=>$type])).'">'.csrf_input().
            '<input type="hidden" name="action" value="next"><input type="hidden" name="prompt_type" value="'.h($type).'">'.
            '<button type="submit" class="btn primary">Start / resume review</button></form>';
        }
    }else{
        if($v957ParallelPrimary){
            // Do not assert that the lease is active until the real backend
            // heartbeat confirms it. This small status replaces both noisy
            // banners; an actionable warning appears only on actual failure.
            $body.='<p class="tr-meta" id="tr-v957-lease-status" role="status" aria-live="polite">Checking this device reservation…</p>';
            $body.='<form id="tr-v95-heartbeat" method="post" action="'.h(tr_url(['tab'=>'review','type'=>$type])).'" hidden>'.csrf_input().'<input type="hidden" name="action" value="parallel_heartbeat"><input type="hidden" name="prompt_type" value="'.h($type).'"><input type="hidden" name="assignment_id" value="'.h((string)($assigned['assignment_id']??'')).'"></form>';
            $body.='<form id="tr-v957-resume" method="post" action="'.h(tr_url(['tab'=>'review','type'=>$type])).'" hidden>'.csrf_input().'<input type="hidden" name="action" value="next"><input type="hidden" name="prompt_type" value="'.h($type).'"><button type="submit" class="btn outline">Resume review on this device</button></form>';
            $body.='<script src="'.'assets/text-review-v95-worker.js?v=959'.'" defer></script>';
        }
        $id=(string)($assigned['candidate_id']??'');
        $body.='<p class="tr-meta">Prompt '.h(substr($id,0,8)).' · Version '.h((string)($assigned['version']??'')).' · Source: '.h($assigned['source_category']??'').'</p>';
        $failed=is_array($trFailedDecision)&&$trFailedDecision['type']===$type
          &&hash_equals($id,(string)$trFailedDecision['candidate_id'])
          &&hash_equals((string)($assigned['assignment_id']??''),(string)$trFailedDecision['assignment_id'])
          ?$trFailedDecision:null;
        $body.='<form method="post" action="'.h(tr_url(['tab'=>'review','type'=>$type])).'" class="tr-form" data-tr-decision-form="1" data-tr-usability-form="1">'.csrf_input().
        '<input type="hidden" name="action" value="decision">'.
        '<input type="hidden" name="candidate_id" value="'.h($id).'">'.
        '<input type="hidden" name="assignment_id" value="'.h((string)($assigned['assignment_id']??'')).'">'.
        '<input type="hidden" name="version" value="'.h((string)($assigned['version']??'')).'">'.
        '<input type="hidden" name="operation_key" value="'.h($failed!==null && preg_match('/^[a-f0-9-]{36}$/iD',(string)$failed['operation_key'])?(string)$failed['operation_key']:tr_uuid()).'">'.
        '<input type="hidden" name="prompt_type" value="'.h($type).'">';
        $baseline=(string)($assigned['reviewed_text']??$assigned['original_text']??'');
        $original=(string)($assigned['original_text']??$baseline);
        $body.='<div class="tr-original tr-original-prompt"><strong>Original submitted '.($type==='sentence'?'sentence':'conversation starter').' — preserved</strong><p>'.nl2br(h($original)).'</p></div>';
        $revision=$failed!==null?$failed['text']:$baseline;
        $selectedUsability=(string)($failed['usability']??'');
        if(!in_array($selectedUsability,['usable','usable_with_edit','not_usable'],true))$selectedUsability='';
        $body.='<div class="tr-v59-step-heading"><span>1</span><strong>Is this '.($type==='sentence'?'sentence':'conversation starter').' usable?</strong></div>';
        $body.='<fieldset class="tr-v59-usability" aria-label="Is this prompt usable?">';
        foreach([
          'usable'=>['Usable','Text is correct; classify it'],
          'usable_with_edit'=>['Usable with edit','Correct the text, then classify'],
          'not_usable'=>['Not usable','Select the reason and continue']
        ] as $value=>$details){
          $body.='<label class="tr-v59-choice"><input type="radio" name="usability" value="'.h($value).'"'.($selectedUsability===$value?' checked':'').' required><span><strong>'.h($details[0]).'</strong><small>'.h($details[1]).'</small></span></label>';
        }
        $body.='</fieldset>';
        $body.='<input type="hidden" name="decision" value="'.($selectedUsability==='not_usable'?'reject':'approve').'">';
        $body.='<section class="tr-v59-edit" data-tr-step="edit"><div class="tr-v59-step-heading"><span>2</span><strong>Edit the text</strong></div>';
        $body.='<label class="tr-label tr-editor-group"><span>Revised '.($type==='sentence'?'sentence':'conversation starter').'</span>'.
          '<textarea id="tr-editor" data-sqm-no-count data-sqm-counter-owner="text-review" data-original="'.h($baseline).'" data-max-words="'.'55'.'" data-min-words="3" rows="6" name="text" aria-describedby="tr-count tr-v59-word-error">'.h($revision).'</textarea>'.
          '<small id="tr-count" class="tr-v59-word-counter" role="status" aria-live="polite">'.tr_v451_words((string)$revision).' / '.'55'.' words</small>'.
          '<small id="tr-v59-word-error" class="tr-v59-word-error" aria-live="polite"></small></label>'.
          ($type==='sentence'?'<p class="tr-meta">Sentences: target 8–25 words, allowed 3–55 words; digits and brackets are not permitted.</p>':'<p class="tr-meta">Conversation starters: 3–55 words.</p>').
          '<div id="tr-v49-validation-message" class="tr-alert tr-error" role="alert" hidden style="display:none"></div></section>';
        $body.='<section class="tr-v59-taxonomy" data-tr-step="taxonomy"><div class="tr-v59-step-heading"><span>'.($type==='sentence'?'2':'2').'</span><strong>Select main domain, then topic</strong></div>';
        $body.=tr_taxonomy_fields($settings,$failed['domain']??'',$failed['subdomain']??(string)($assigned['subdomain']??''),false);
        $body.='</section>';
        $reasons=[
          'not_chichewa'=>'Not in Chichewa / wrong language',
          'unclear'=>'Unclear or meaningless text',
          'incomplete'=>'Incomplete or grammatically unusable',
          'off_topic'=>'Not suitable for the recording task',
          'sensitive'=>'Sensitive or inappropriate content',
          'duplicate'=>'Duplicate prompt',
          'other'=>'Other (explain)'
        ];
        $body.='<section class="tr-v59-reject" data-tr-step="reason"><div class="tr-v59-step-heading"><span>2</span><strong>Why is this text not usable?</strong></div>';
        $body.='<label class="tr-label">Reason for not usable<select name="reason_choice" id="tr-v59-reason-choice">'.
             tr_options($reasons,(string)($failed['reason_choice']??''),'Select a reason').'</select></label>';
        $body.='<label class="tr-label tr-v59-other-reason">Explain the reason<textarea name="reason_other" rows="2" maxlength="260" placeholder="Describe why the prompt is not usable">'.h((string)($failed['reason_other']??'')).'</textarea></label></section>';
        $body.='<p class="tr-v59-form-message" role="alert" aria-live="assertive" hidden></p>';
        $body.='<button type="submit" class="btn primary">Save review &amp; open next prompt</button></form>';
    }$body.='</section>';
}
if($tab==='register'){
    $status=(string)($_GET['status']??'');$q=substr((string)($_GET['q']??''),0,80);
    $category=(string)($_GET['category']??'');$dateFrom=(string)($_GET['date_from']??'');$dateTo=(string)($_GET['date_to']??'');$reviewerId=(int)($_GET['reviewer_id']??0);$page=max(1,min(10000,(int)($_GET['p']??1)));
    $order=(string)($_GET['order']??'newest');$order=$order==='oldest'?'oldest':'newest';
    $body.='<section class="tr-panel"><h2>Unified prompt register</h2>'.(tr_starter_creation_enabled()&&$type==='conversation_starter'&&$assignedFlags['creator']?'<p>Use <a href="'.h(tr_url(['tab'=>'mine','type'=>'conversation_starter'])).'">My starters</a> to view prompts you generated, including drafts and submitted starters.</p>':'').'<form method="get" action="index.php" class="tr-filters">';
    $body.='<input type="hidden" name="page" value="text_review"><input type="hidden" name="tab" value="register"><input type="hidden" name="type" value="'.h($type).'">';
    $body.=tr_field('Search prompt','q',$q);
    $body.='<label class="tr-label">Status<select name="status">'.tr_options(array_combine(['draft','queued','submitted','in_review','returned','approved','rejected','flagged'],['Draft','Queued','Submitted','Under review','Returned','Approved','Rejected','Flagged']),$status,'All statuses').'</select></label>';
    $body.='<label class="tr-label">Category<select name="category">'.tr_options($domains,$category,'All categories').'</select></label>';
    $body.='<label class="tr-label">Sort<select name="order"><option value="newest">Newest first</option><option value="oldest"'.($order==='oldest'?' selected':'').'>Oldest first</option></select></label>';
    $body.=tr_field('From date','date_from',$dateFrom,'date').tr_field('To date','date_to',$dateTo,'date');
    if(in_array($role,['supervisor','coordinator'],true))$body.=tr_field('Reviewer ID','reviewer_id',$reviewerId>0?(string)$reviewerId:'','number');
    $body.='<button type="submit" class="btn primary">Apply filters</button>';
    $body.='<a class="btn outline" href="'.h(tr_url(['tab'=>'register','type'=>$type])).'">Clear filters</a></form>';
    try{
        $filters=['prompt_type'=>$type,'page'=>$page];
        if($status!=='')$filters['status']=$status;
        if($category!=='')$filters['domain']=$category;
        if($q!=='')$filters['q']=$q;
        if($order==='oldest')$filters['order']=$order;
        if($dateFrom!=='')$filters['date_from']=$dateFrom;
        if($dateTo!=='')$filters['date_to']=$dateTo;
        if($reviewerId>0)$filters['reviewer_id']=$reviewerId;
        $r=tr_get('/v1/text-review/candidates',$filters);
        $body.='<p class="tr-meta">'.(int)($r['total']??0).' matching prompts · Page '.(int)$page.'</p><div class="tr-table-scroll"><table class="tr-data-table"><thead><tr><th scope="col">Text</th><th scope="col">Category</th><th scope="col">Topic</th><th scope="col">Status</th><th scope="col">Created by</th><th scope="col">Assigned to</th><th scope="col">Reviewed by</th><th scope="col">Reviewed at</th><th scope="col">Reference</th><th scope="col">Action</th></tr></thead><tbody>';
        foreach(($r['items']??[]) as $rec){
            $details=tr_url(['tab'=>'register','type'=>$type,'status'=>$status,'category'=>$category,'q'=>$q,'order'=>$order,'date_from'=>$dateFrom,'date_to'=>$dateTo,'reviewer_id'=>$reviewerId,'p'=>$page,'detail'=>$rec['id']]);
            $body.='<tr><td class="tr-text-cell"><span class="tr-line-text">'.h((string)($rec['reviewed_text']??'')).'</span></td>'.
              '<td>'.h($domains[$rec['domain']??'']??'Unclassified').'</td>'.
              '<td>'.h(tr_topic_label($settings,(string)($rec['domain']??''),$rec['subdomain']??$rec['subcategory']??null)).'</td>'.
              '<td><span class="tr-status tr-status-'.h((string)($rec['status']??'')).'">'.h(ucwords(str_replace('_',' ',(string)($rec['status']??'Unknown')))).'</span></td>'.
              '<td>'.h(tr_generated_by($rec)).'</td>'.
              '<td>'.h(tr_reviewer_name($rec['assigned_reviewer_id']??null)).'</td>'.
              '<td>'.h(tr_reviewer_name($rec['reviewer_id']??null)).'</td>'.
              '<td>'.h(!empty($rec['reviewed_at'])?date_ml((string)$rec['reviewed_at']):'Not reviewed').'</td>'.
              '<td><code>'.h(substr((string)($rec['id']??''),0,8)).'</code></td>'.
              '<td><a class="tr-row-action" href="'.h($details).'" aria-label="View candidate details">View details</a></td></tr>';
        }
        $body.='</tbody></table></div>';
        if((int)($r['total']??0)===0)$body.='<div class="tr-empty"><strong>No matching prompts for the selected filters</strong><p>'.($status==='in_review'?'There are no records currently returned with the Under review status for this prompt type and reviewer scope. Submitted records may still be awaiting assignment.':'No records were returned for this filter combination.').' Clearing the filters will show all statuses available to your account.</p><a class="btn outline" href="'.h(tr_url(['tab'=>'register','type'=>$type])).'">Show all statuses</a></div>';
        if(isset($_GET['detail'])){
            $detailId=(string)$_GET['detail'];
            if(!preg_match('/^[a-f0-9-]{20,64}$/iD',$detailId))throw new DomainException('Invalid candidate reference.');
            $closeUrl=tr_url(['tab'=>'register','type'=>$type,'status'=>$status,'category'=>$category,'q'=>$q,'order'=>$order,'date_from'=>$dateFrom,'date_to'=>$dateTo,'reviewer_id'=>$reviewerId,'p'=>$page]);
            try {
                $d=tr_get('/v1/text-review/candidates/'.rawurlencode($detailId));
                $body.=tr_candidate_details($d,$domains,$closeUrl,$settings);
            } catch(Throwable $detailError) {
                $body.='<div class="tr-alert tr-error" role="alert">Could not load candidate details. '.h($detailError->getMessage()).'</div>';
            }
        }
        if((int)($r['total']??0)>24){$body.='<div class="tr-actions">';
            if($page>1)$body.='<a class="btn outline" href="'.h(tr_url(['tab'=>'register','type'=>$type,'status'=>$status,'category'=>$category,'q'=>$q,'order'=>$order,'date_from'=>$dateFrom,'date_to'=>$dateTo,'reviewer_id'=>$reviewerId,'p'=>$page-1])).'">Previous</a>';
            if($page*24<$r['total'])$body.='<a class="btn outline" href="'.h(tr_url(['tab'=>'register','type'=>$type,'status'=>$status,'category'=>$category,'q'=>$q,'order'=>$order,'date_from'=>$dateFrom,'date_to'=>$dateTo,'reviewer_id'=>$reviewerId,'p'=>$page+1])).'">Next</a>';
            $body.='</div>';
        }
    }catch(Throwable $e){$body.=tr_error($e->getMessage());}
    $body.='</section>';
}

/** V97: one-at-a-time decisions on two ALREADY SAVED blind labels, not new annotations. */
function tr_v98_qc_workspace(string $type,array $settings,string $kind):string {
    $out='<section class="tr-panel tr-v97-qc"><div class="tr-v92-section-title"><div>' .
        '<p class="tr-v92-eyebrow">INDEPENDENT SUPERVISOR • 10% BLIND QC</p>' .
        '<h2>'.h($type==='sentence'?'Sentence':'Conversation Starter').' independent checks</h2>' .
        '<p>Two different annotators label the selected 10% independently. Review their saved disagreements and flags, one at a time.</p></div></div>';
    try{$r=tr_get('/v1/text-review/qc-fair/next',['prompt_type'=>$type,'kind'=>$kind]);}
    catch(Throwable $e){return $out.tr_error('Independent QC is unavailable: '.$e->getMessage()).'</section>';}
    $goal=(int)($r['target_10pct']??0);$planned=(int)($r['planned_blind_pairs']??0);
    $completed=(int)($r['both_labels_saved']??0);
    $disagree=(int)($r['unresolved_disagreements']??0);$flags=(int)($r['pending_flags']??0);
    $out.='<div class="tr-v92-metrics">'.
        '<div><small>10% blind-overlap target</small><strong>'.number_format($goal).'</strong></div>'.
        '<div><small>Planned blind pairs</small><strong>'.number_format($planned).'</strong></div>'.
        '<div><small>Both labels saved</small><strong>'.number_format($completed).'</strong></div>'.
        '<div><small>Unresolved disagreements</small><strong>'.number_format($disagree).'</strong></div></div>';
    $out.='<p class="tr-v93-note">The 10% blind second labels are saved by two different annotators. Independent supervisors handle assigned disagreements and flags. Overlap targets below are oversight shares, not additional annotations.</p>';
    $mine=$r['assigned_to_me']??null;
    if(is_array($mine)){
        $overlapTarget=(int)($mine['overlap_target']??0);
        $overlapAssigned=(int)($mine['overlap_assigned']??0);
        $overlapDone=(int)($mine['overlap_completed']??0);
        $disAssigned=(int)($mine['disagreement_assigned']??0);
        $disDone=(int)($mine['disagreement_completed']??0);
        $flagAssigned=(int)($mine['flag_assigned']??0);
        $flagDone=(int)($mine['flag_completed']??0);
        $out.='<div class="tr-v92-metrics">'.
         '<div><small>My overlap oversight target</small><strong>'.number_format($overlapTarget).'</strong></div>'.
         '<div><small>Overlap assigned / paired</small><strong>'.number_format($overlapAssigned).' / '.number_format($overlapDone).'</strong></div>'.
         '<div><small>My disagreement checks remaining</small><strong>'.number_format(max(0,$disAssigned-$disDone)).'</strong></div>'.
         '<div><small>My flagged checks remaining</small><strong>'.number_format(max(0,$flagAssigned-$flagDone)).'</strong></div></div>';
    } else {
        $out.='<div class="tr-alert tr-error">No independent QC allocation is assigned to this account. Ask the administrator to select your account under 10% overlap &amp; QC status.</div>';
    }

    $out.='<nav class="tr-v93-qc-nav" aria-label="QC case type">'.
        '<a class="'.($kind==='disagreement'?'selected':'').'" href="'.h(tr_url(['tab'=>'qa','type'=>$type,'qc_kind'=>'disagreement'])).'">My disagreements ('.number_format(is_array($mine)?max(0,(int)$mine['disagreement_assigned']-(int)$mine['disagreement_completed']):0).')</a>'.
        '<a class="'.($kind==='flag'?'selected':'').'" href="'.h(tr_url(['tab'=>'qa','type'=>$type,'qc_kind'=>'flag'])).'">My flagged items ('.number_format(is_array($mine)?max(0,(int)$mine['flag_assigned']-(int)$mine['flag_completed']):0).')</a></nav>';
    $item=$r['item']??null;
    if(!is_array($item))return $out.'<div class="tr-empty"><strong>No assigned pending '.h($kind).' case for this supervisor</strong><p>New cases are automatically balanced among the selected independent supervisors as annotations arrive. No fresh annotation is created.</p></div></section>';
    $id=(string)($item['candidate_id']??'');$text=trim((string)($item['original_text']??''));
    if(!preg_match('/^[0-9a-f-]{36}$/iD',$id)||$text==='')return $out.tr_error('Original prompt or candidate reference missing. No decision can be submitted.').'</section>';
    $out.='<div class="tr-v92-task"><div class="tr-v92-task-heading"><div><p class="tr-v92-eyebrow">CURRENT '.h(strtoupper($kind)).'</p>'.
        '<h4>Prompt '.h(substr($id,0,12)).'</h4></div><span class="tr-v92-chip">Existing annotations</span></div>'.
        '<section class="tr-v92-original"><small>Original submitted text</small><p>'.nl2br(h($text)).'</p></section>';
    $domains=tr_domain_labels($settings);
    if($kind==='disagreement'){
        $secondId=(string)($item['secondary_decision_id']??'');
        if(!preg_match('/^[0-9a-f-]{36}$/iD',$secondId))return $out.tr_error('The saved independent decision is missing.').'</section>';
        $out.='<div class="tr-v92-compare">';
        foreach(['primary'=>'PRIMARY ANNOTATION','secondary'=>'BLIND SECOND ANNOTATION'] as $key=>$label){
            $d=(string)($item[$key.'_domain']??'');$topic=(string)($item[$key.'_topic']??'');
            $out.='<section><small>'.h($label).'</small><h5>'.h(tr_reviewer_name($item[$key.'_actor']??null)).'</h5>'.
                '<p><b>Decision:</b> '.h(ucfirst((string)($item[$key.'_decision']??''))).'</p>'.
                '<p><b>Main domain:</b> '.h($domains[$d]??($d!==''?$d:'Not applicable')).'</p>'.
                '<p><b>Topic:</b> '.h(tr_topic_label($settings,$d,$topic)).'</p>'.
                '<small>Reviewed text</small><p class="tr-v92-variant">'.nl2br(h((string)($item[$key.'_text']??''))).'</p></section>';
        }
        // V97.1 — clear, reviewer-specific adjudication choices. The saved
        // `primary` / `independent` values remain unchanged for the V97 API.
        $primaryReviewer=tr_reviewer_name($item['primary_actor']??null);
        $secondaryReviewer=tr_reviewer_name($item['secondary_actor']??null);
        if($primaryReviewer==='Not assigned')$primaryReviewer='Primary annotator';
        if($secondaryReviewer==='Not assigned')$secondaryReviewer='Blind second annotator';
        $primaryChoice='Accept '.$primaryReviewer."'s annotation (Primary)";
        $secondaryChoice='Accept '.$secondaryReviewer."'s annotation (Blind second)";
        $out.='</div><form method="post" class="tr-v92-form" action="'.h(tr_url(['tab'=>'qa','type'=>$type,'qc_kind'=>'disagreement'])).'">'.csrf_input().
            '<input type="hidden" name="action" value="v97_resolve">'.
            '<input type="hidden" name="decision_id" value="'.h($secondId).'">'.
            '<label class="tr-label">Choose the final outcome<select name="selected_label" required aria-label="Choose the final outcome">'.
              '<option value="">Select the final decision</option>'.
              '<option value="primary">'.h($primaryChoice).'</option>'.
              '<option value="independent">'.h($secondaryChoice).'</option>'.
              '<option value="reject_both">Reject both annotations — Not usable</option></select></label>'.
            '<p class="tr-meta">Accept Primary or Blind second to use that saved classification. If neither is suitable, select <b>Reject both annotations — Not usable</b>. Neither annotator’s original submission is overwritten.</p>'.
            '<div class="tr-qc-both-reasons" data-qc-reject-both>'.
              '<label class="tr-label">Why is this prompt not usable? <small>(required when rejecting both)</small><select name="rejection_reason" aria-label="Not usable rejection reason">'.
              tr_options([
                'not_chichewa'=>'Not in Chichewa / wrong language',
                'unclear'=>'Unclear or meaningless text',
                'incomplete'=>'Incomplete or grammatically unusable',
                'off_topic'=>'Not suitable for the recording task',
                'sensitive'=>'Sensitive or inappropriate content',
                'duplicate'=>'Duplicate prompt',
                'other'=>'Other (explain in supervisor note)',
              ],'','Select a rejection reason').'</select></label>'.
              '<p class="tr-meta">This marks the entire sentence/conversation starter as rejected and removes it from approved outputs.</p>'.
            '</div>'.
            '<label class="tr-label">Supervisor explanation<textarea name="note" rows="3" required minlength="8" maxlength="1200" placeholder="Explain why you chose this final outcome; for Other, describe the issue clearly"></textarea></label>'.
            '<button class="btn primary" type="submit">Save final decision &amp; next →</button></form>';
    }else{
        $d=(string)($item['primary_domain']??'');$topic=(string)($item['primary_topic']??'');
        $out.='<div class="tr-v92-compare"><section><small>ANNOTATOR FLAG</small>'.
          '<p><b>Review decision:</b> '.h((string)($item['primary_decision']??'')).'</p>'.
          '<p><b>Domain:</b> '.h($domains[$d]??$d).'</p>'.
          '<p><b>Topic:</b> '.h(tr_topic_label($settings,$d,$topic)).'</p>'.
          '<p>'.nl2br(h((string)($item['primary_text']??''))).'</p>'.
          '<p><b>Flag note:</b> '.nl2br(h((string)($item['primary_note']??''))).'</p></section></div>'.
          '<form method="post" class="tr-v92-form" action="'.h(tr_url(['tab'=>'qa','type'=>$type,'qc_kind'=>'flag'])).'">'.csrf_input().
          '<input type="hidden" name="action" value="v97_flag"><input type="hidden" name="candidate_id" value="'.h($id).'">'.
          '<label class="tr-label">Disposition<select name="flag_action" required><option value="clear">Clear</option><option value="reject">Reject</option><option value="return">Return for correction</option></select></label>'.
          '<label class="tr-label">Reason<textarea name="note" rows="3" required minlength="8" maxlength="1200"></textarea></label>'.
          '<button class="btn primary" type="submit">Save flag decision &amp; next →</button></form>';
    }
    return $out.'</div></section>';
}
if($tab==='qa'){
    $kind=(string)($_GET['qc_kind']??'disagreement');
    if(!in_array($kind,['disagreement','flag'],true))$kind='disagreement';
    $body.=tr_v98_qc_workspace($type,$settings,$kind);
}
// V98 — automatic, equal supervisor QC workload configuration.
if($tab==='independent_allocations' && $role==='coordinator'){
    $body.='<section class="tr-panel tr-v98-admin"><div class="tr-v92-section-title"><div>'.
      '<p class="tr-v92-eyebrow">INDEPENDENT QC • FAIR DISTRIBUTION</p>'.
      '<h2>Automatic supervisor allocation — '.h($type==='sentence'?'Sentences':'Conversation Starters').'</h2>'.
      '<p>Select the independent supervisors who should share overlap oversight, disagreements and flags. New eligible work is allocated automatically to the least-loaded eligible person.</p></div></div>';
    $body.='<p class="tr-v93-note"><b>Important:</b> The 10% blind second annotation is still performed by a different annotator; the supervisor’s overlap share monitors those designated pairs. Only actual disagreements and flags require adjudication. The two counts are tracked separately and no extra 10% annotation is created.</p>';
    try{
      $info=tr_get('/v1/text-review/qc-fair/admin',['prompt_type'=>$type]);
      $goal=(int)($info['target_10pct']??0);
      $body.='<div class="tr-v92-metrics">'.
        '<div><small>10% target</small><strong>'.number_format($goal).'</strong></div>'.
        '<div><small>Planned blind pairs</small><strong>'.number_format((int)($info['planned_blind_pairs']??0)).'</strong></div>'.
        '<div><small>Both labels saved</small><strong>'.number_format((int)($info['both_labels_saved']??0)).'</strong></div>'.
        '<div><small>Unresolved disagreements</small><strong>'.number_format((int)($info['unresolved_disagreements']??0)).'</strong></div></div>';
      $selected=[];$byActor=[];
      foreach(($info['supervisors']??[]) as $supervisor){
        if(!is_array($supervisor))continue;
        $id=(int)($supervisor['actor_id']??0);
        if($id>0){$selected[$id]=true;$byActor[$id]=$supervisor;}
      }
      $eligible=tr_v91_supervisors();
      $body.='<h3>Choose independent supervisors</h3><form method="post" action="'.h(tr_url(['tab'=>'independent_allocations','type'=>$type])).'" class="tr-v92-form">'.csrf_input().
        '<input type="hidden" name="action" value="v98_qc_roster">'.
        '<div class="tr-v98-supervisors" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin:15px 0;">';
      foreach($eligible as $id=>$name){
        $body.='<label style="display:block;border:1px solid #dfe3ee;border-radius:10px;padding:14px;cursor:pointer;">'.
          '<input type="checkbox" name="qc_supervisors[]" value="'.(int)$id.'" '.(isset($selected[(int)$id])?'checked ':'').'> '.
          '<b>'.h($name).'</b></label>';
      }
      $body.='</div><p class="tr-meta">If the target is 900 and you select 3 supervisors, the expected overlap oversight share is 300 each. Disagreements and flags are balanced independently, as they arise. Cases authored or annotated by a supervisor are not allocated to that same person.</p>'.
        '<button type="submit" class="btn primary"'.(!$eligible?' disabled':'').'>Save supervisors and automatically balance workload</button></form>';
      if(!$eligible)$body.=tr_error('No eligible supervisor accounts. Configure Independent Supervisor permissions first.');
      $body.='<h3>Saved allocations and progress</h3><div style="overflow-x:auto"><table class="tr-v91-table" style="width:100%"><thead><tr>'.
        '<th>Supervisor</th><th>Overlap target</th><th>Allocated pairs</th><th>Both labels saved</th><th>Remaining to target</th>'.
        '<th>Disagreements assigned</th><th>Resolved</th><th>Remaining</th><th>Flags assigned</th><th>Completed</th><th>Remaining</th>'.
        '</tr></thead><tbody>';
      foreach(($info['supervisors']??[]) as $worker){
        if(!is_array($worker))continue;
        $id=(int)($worker['actor_id']??0);
        $overTarget=(int)($worker['overlap_target']??0);
        $overAllocated=(int)($worker['overlap_assigned']??0);
        $overDone=(int)($worker['overlap_completed']??0);
        $disAllocated=(int)($worker['disagreement_assigned']??0);
        $disDone=(int)($worker['disagreement_completed']??0);
        $flagAllocated=(int)($worker['flag_assigned']??0);
        $flagDone=(int)($worker['flag_completed']??0);
        $cells=[h($eligible[$id]??tr_reviewer_name($id)),number_format($overTarget),number_format($overAllocated),number_format($overDone),
            number_format(max(0,$overTarget-$overDone)),number_format($disAllocated),number_format($disDone),number_format(max(0,$disAllocated-$disDone)),
            number_format($flagAllocated),number_format($flagDone),number_format(max(0,$flagAllocated-$flagDone))];
        $body.='<tr>';foreach($cells as $v)$body.='<td>'.$v.'</td>';$body.='</tr>';
      }
      if(empty($info['supervisors']))$body.='<tr><td colspan="11">No supervisors selected yet. Select supervisors above and save.</td></tr>';
      $body.='</tbody></table></div>';
      $body.='<p class="tr-meta">The system refreshes allocations automatically while new annotations are saved. Existing completed checks and annotation history are retained. Differences of one may occur when a total is not divisible equally or when conflicts of interest prevent a particular assignment.</p>';
    }catch(Throwable $e){$body.=tr_error('Supervisor QC allocation status unavailable: '.$e->getMessage());}
    $body.='</section>';
}
// V93 — independent QC verifies saved annotator labels, NOT a fresh annotation.
if($tab==='independent'){
    $permissions=tr_role_flags(tr_roles()[(string)(int)($u['id']??0)]??null);
    if(($u['role']??'')!=='admin'&&!$permissions['supervisor'])$body.=tr_error('Independent supervisor access required.');
    elseif($role==='coordinator')$body.='<section class="tr-panel"><h2>Independent quality checks</h2><p>Administrators resolve two-annotator disagreements under Independent checks.</p><a class="btn primary" href="'.h(tr_url(['tab'=>'qa','type'=>$type])).'">Open disagreement resolution</a></section>';
    else $body.=tr_v98_qc_workspace($type,$settings,'disagreement');
}
if($tab==='releases'){
    $body.='<section class="tr-panel"><h2>Coordinator release and compensation</h2><p>Approvals do not publish directly. First clear provenance, complete QA sampling, resolve findings and sign off reviewer quantities.</p>';
    try{
        $batches=tr_get('/v1/text-review/batches');
        $body.='<h3>Registered batches</h3><div class="tr-list">';
        foreach($batches['items']??[] as $b)$body.='<article class="tr-item"><strong>'.h($b['batch_key']).'</strong> · '.h($b['prompt_type']).' · '.h($b['provenance']).'<p>'.h($b['id']).'</p></article>';
        $body.='</div>';
        $payments=tr_get('/v1/text-review/payments');$body.='<h3>Verified work (no payouts executed)</h3><div class="tr-list">';
        foreach($payments['items']??[] as $pay)$body.='<article class="tr-item">Actor '.h($pay['payee_actor_id']).' — '.h($pay['work_type']).' · '.(int)$pay['units'].' units · MK '.number_format((int)$pay['amount_mwk']).' · '.h($pay['state']).'</article>';
        $body.='</div>';
        $releases=tr_get('/v1/text-review/releases');$body.='<h3>Prepared releases</h3><div class="tr-list">';
        foreach($releases['items']??[] as $rel)$body.='<article class="tr-item"><strong>'.h($rel['release_key']).'</strong> · '.h($rel['status']).' · '.h($rel['export_path']).'</article>';
        $body.='</div>';
    }catch(Throwable $e){$body.=tr_error($e->getMessage());}
    $body.='<div class="tr-dual"><form method="post" action="'.h(tr_url(['tab'=>'releases'])).'" class="tr-form">'.csrf_input().'<h3>Clear batch provenance</h3><input type="hidden" name="action" value="provenance">'.tr_field('Batch UUID','batch_id','','text',true).
       '<label class="tr-label">Status<select name="state"><option value="cleared">Cleared</option><option value="blocked">Blocked</option></select></label>'.tr_field('Provenance verification note','note','','text',true).'<button class="btn outline">Save provenance</button></form>';
    $body.='<form method="post" action="'.h(tr_url(['tab'=>'releases'])).'" class="tr-form">'.csrf_input().'<h3>Supervisor signoff</h3><input type="hidden" name="action" value="signoff">'.tr_field('Batch UUID','batch_id','','text',true).
       tr_field('Reviewer actor ID','actor_id','','number',true).'<button class="btn outline">Verify work quantities</button></form></div>';
    $body.='<form method="post" action="'.h(tr_url(['tab'=>'releases'])).'" class="tr-form">'.csrf_input().'<h3>Prepare immutable approved release</h3><input type="hidden" name="action" value="release">'.tr_field('Batch UUID','batch_id','','text',true).
       tr_field('Release key','release_key','','text',true).'<button class="btn primary">Prepare approved release</button></form>';
    $body.='</section>';
}
$body.='</div>';
render:
// Render the complete module inside the existing dashboard. Always embed its full stylesheet
// into the returned HTML head so a missing/stale external link cannot break layout.
if($tab!=='setup' && empty($settings['features']['writes'])){
    // Backend also refuses these actions; this provides visible front-end feedback.
    $body=tr_lock_write_forms($body);
}
function tr_v59_styles():string {
    return <<<'CSS'
.tr-container form[data-tr-usability-form] .tr-v59-edit,
.tr-container form[data-tr-usability-form] .tr-v59-taxonomy,
.tr-container form[data-tr-usability-form] .tr-v59-reject {display:none!important}
.tr-container form[data-tr-usability-form]:has(input[name="usability"][value="usable_with_edit"]:checked) .tr-v59-edit,
.tr-container form[data-tr-usability-form]:has(input[name="usability"][value="usable_with_edit"]:checked) .tr-v59-taxonomy,
.tr-container form[data-tr-usability-form]:has(input[name="usability"][value="usable"]:checked) .tr-v59-taxonomy,
.tr-container form[data-tr-usability-form]:has(input[name="usability"][value="not_usable"]:checked) .tr-v59-reject {display:block!important}
.tr-container form[data-tr-usability-form] .tr-v59-other-reason {display:none!important}
.tr-container form[data-tr-usability-form]:has(select[name="reason_choice"] option[value="other"]:checked) .tr-v59-other-reason {display:flex!important}
.tr-container .tr-v59-usability{border:0;padding:0;margin:0;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.tr-container .tr-v59-choice{display:flex;align-items:center;gap:12px;padding:15px 14px;border:1px solid var(--tr-border,#dfe5ef);background:var(--tr-surface,#fff);color:var(--tr-text,#152643);border-radius:12px;cursor:pointer;min-width:0}
.tr-container .tr-v59-choice:has(input:checked){border-color:var(--tr-accent,#6045df);background:var(--tr-bg,#f3f2ff);box-shadow:inset 0 0 0 1px var(--tr-accent,#6045df)}
.tr-container .tr-v59-choice:has(input:focus-visible){outline:3px solid #a899ff;outline-offset:2px}
.tr-container .tr-v59-choice input{width:18px;height:18px;flex:0 0 18px;accent-color:#6045df}
.tr-container .tr-v59-choice span{display:flex;flex-direction:column;gap:4px}
.tr-container .tr-v59-choice strong{font-size:14px;font-weight:780;color:var(--tr-text,#152643)}
.tr-container .tr-v59-choice small{font-size:11px;color:var(--tr-muted,#68748a);line-height:1.5}
.tr-container .tr-v59-step-heading{display:flex;align-items:center;gap:10px;margin:16px 0 10px;font-size:14px;color:var(--tr-text,#152643)}
.tr-container .tr-v59-step-heading>span{width:26px;height:26px;flex:0 0 26px;display:grid;place-items:center;background:var(--tr-bg,#f2f1fc);color:var(--tr-accent,#6045df);font-size:12px;font-weight:800;border-radius:50%}
.tr-container .tr-v59-word-counter{display:inline-flex;align-items:center;width:max-content;font-variant-numeric:tabular-nums;font-weight:720!important;font-size:12px!important;color:var(--tr-muted,#657591)}
.tr-container .tr-v59-word-counter[data-state="error"]{color:#b42332!important}
.tr-container .tr-v59-word-counter[data-at-limit="true"]:not([data-state="error"]){color:#9f6200!important}
.tr-container .tr-v59-word-error{display:block;color:#b42332!important;font-size:12px;min-height:0}
.tr-container .tr-v59-reject,.tr-container .tr-v59-edit,.tr-container .tr-v59-taxonomy{padding:8px 0}
.tr-container .tr-v59-form-message{background:#fff1f0;border:1px solid #ffb2b0;color:#921b1b;border-radius:8px;padding:12px 14px;font-size:13px}
.tr-container .tr-v59-form-message[hidden]{display:none!important}
/* V95.7: global .tr-alert display:block must never override [hidden]. */
.tr-container #tr-v957-lease-warning[hidden],
.tr-container #tr-v957-resume[hidden],
.tr-container #tr-v95-heartbeat[hidden]{display:none!important}
[data-theme="dark"] .tr-container .tr-v59-choice{background:#1b2a3e;border-color:#3d506c}
[data-theme="dark"] .tr-container .tr-v59-choice:has(input:checked){background:#302b54;border-color:#a99df6}
[data-theme="dark"] .tr-container .tr-v59-choice strong,[data-theme="dark"] .tr-container .tr-v59-step-heading{color:#edf2fc}
@media(max-width:800px){.tr-container .tr-v59-usability{grid-template-columns:1fr}}
CSS;
}
$stylesheet=__DIR__.'/../text-review/assets/text.css';
$css=is_file($stylesheet)&&!is_link($stylesheet)?(string)file_get_contents($stylesheet):'';
ob_start();
app_layout('text_review',$workspaceTitle.' · Prompt annotation',$body,$u);
$html=(string)ob_get_clean();
$trRejectionVisibilityCss='<style id="tr-v56-rejection-visibility">
form[data-tr-decision-form] [data-tr-rejection-reason]{display:none !important;}
form[data-tr-decision-form]:has(select[name="decision"] option[value="reject"]:checked) [data-tr-rejection-reason]{display:block !important;visibility:visible !important;}
/* V100: the Not usable reason belongs only to the Reject both outcome. */
.tr-v97-qc form.tr-v92-form [data-qc-reject-both]{display:none!important;}
.tr-v97-qc form.tr-v92-form:has(select[name="selected_label"] option[value="reject_both"]:checked) [data-qc-reject-both]{display:block!important;margin:12px 0;padding:12px 16px;border:1px solid var(--tr-border,#dfe5ef);border-radius:12px;}
</style>';
$injection=$trRejectionVisibilityCss.'<style id="tr-v59-usability-styles">'.tr_v59_styles().'</style><style id="tr-module-styles">'.str_replace('</style','<\/style',$css).'</style><script defer src="assets/prompt-detail-drawer-v8.js?v=8"></script>';
$injection.='<link rel="stylesheet" href="assets/text-review-v92.css?v=94-20261124">';
// Load from an external same-origin file: avoids restrictive inline-script policies.
// Version query prevents stale V45.2 filtering scripts being reused from cache.
if(str_contains($html,'</body>')) $html=str_replace('</body>','<script defer src="text-review/assets/text.js?v=94-20261124"></script><script defer src="text-review/assets/review-validator-v49.js?v=94-20261124"></script><script defer src="assets/text-review-v92.js?v=94-20261124"></script></body>',$html);
if(str_contains($html,'</head>')) $html=str_replace('</head>',$injection.'</head>',$html);
else $html=$injection.$html;
echo $html;
