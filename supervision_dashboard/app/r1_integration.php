<?php
declare(strict_types=1);
/** Masakhane existing dashboard -> V43 signed R1 bridge.
 * No client-provided actor, role, origin, URL or signing secret is trusted.
 * Legacy picture content, review decisions and other dashboard pages are untouched.
 */
require_once __DIR__.'/r1_view.php';
require_once __DIR__.'/r1_identity_directory.php'; // MASAKHANE_R1_HISTORICAL_IDENTITIES_V1
function pr_r1_config(): ?array {
    $p=dirname(__DIR__).'/private/picture_r1_config.php';
    if (!is_file($p) || is_link($p)) return null;
    try { $c=require $p; } catch(Throwable $e) { error_log('R1 config inaccessible: '.get_class($e)); return null; }
    if (!is_array($c) || ($c['enabled']??null)!==true
        || ($c['server_url']??null)!=='https://bot.zazoai.com'
        || !is_string($c['shared_secret']??null)
        || strlen($c['shared_secret'])<48 || strlen($c['shared_secret'])>4096
        || preg_match('/[\x00-\x20\x7f]/', $c['shared_secret'])) return null;
    return $c;
}
function pr_r1_host_writes_enabled(): bool {
    $p=dirname(__DIR__).'/private/picture_r1_write_state.php';
    if(!is_file($p)||is_link($p))return false;
    try{return (static function($file){return require $file;})($p)===true;}
    catch(Throwable $e){error_log('R1 local write switch unavailable');return false;}
}
function pr_r1_path(string $api): string {
    $root='/v1/prompt-review/r1/';
    $batch='2026-11-labelling-1';
    $id=(string)($_GET['id']??'');
    if ($api==='media'||$api==='qc_detail') {
        if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]{7,79}$/D',$id))
            throw new InvalidArgumentException('Invalid candidate identifier');
        return $root.($api==='media'?'media/':'qc/').$id;
    }
    if($api==='export_file'){
        if(!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D',$id))
            throw new InvalidArgumentException('Invalid export identifier');
        return $root.'exports/'.$id.'/file';
    }
    if ($api==='config'||$api==='ready') return $root.$api;
    if ($api==='allocation_sync') return $root.'allocations/sync';
    if ($api==='history'||$api==='history_export'||$api==='slots') {
        $params=['batch_id'=>$batch];
        $fields=$api==='slots' ? ['page_number'=>'page','overlap'=>'overlap','status'=>'status']
            : ['page_number'=>'page','usable'=>'usable','domain'=>'domain','topic'=>'topic','reviewer'=>'reviewer','from_date'=>'from_date','to_date'=>'to_date','mode'=>'mode'];
        foreach($fields as $source=>$target){
            if(!array_key_exists($source,$_GET))continue;
            $v=(string)$_GET[$source];
            if(strlen($v)>120 || preg_match('/[\x00-\x1f\x7f]/',$v))throw new InvalidArgumentException('Invalid filter');
            if($source==='page_number' && (!ctype_digit($v) || (int)$v<1 || (int)$v>10000))throw new InvalidArgumentException('Invalid page');
            $params[$target]=$v;
        }
        $endpoint=['history'=>'history','history_export'=>'history/export','slots'=>'slots'][$api];
        return $root.$endpoint.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
    }
    if ($api==='summary') return $root.'summary?batch_id='.$batch;
    if ($api==='registry'){
        $page=filter_var($_GET['page_number']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
        if($page===false)throw new InvalidArgumentException('Invalid registry page');
        return $root.'registry?batch_id='.$batch.'&page='.$page.'&limit=25';
    }
    if($api==='qc')return $root.'qc?batch_id='.$batch;
    $post=['claim'=>'claims','label'=>'labels','adjudication'=>'adjudications','spotcheck'=>'spotchecks','export'=>'exports'];
    if(isset($post[$api]))return $root.$post[$api];
    // Browser registration deliberately prohibited: sealed V42 batch already exists.
    throw new InvalidArgumentException('Unsupported R1 API action');
}
function pr_r1_json_error(int $status,string $message): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode(['detail'=>$message],JSON_THROW_ON_ERROR);exit;
}
function pr_r1_api(array $user): never {
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $role=pr_member_role($user);
    if(!in_array($role,['coordinator','annotator','supervisor'],true))pr_r1_json_error(403,'Picture reviewer access is not assigned.');
    $api=(string)($_GET['r1_api']??'');
    $read=['ready','config','summary','registry','qc','qc_detail','media','export_file','history','history_export','slots'];
    $write=['claim','label','adjudication','spotcheck','export','allocation_sync'];
    if(!in_array($api,array_merge($read,$write),true))pr_r1_json_error(404,'Unsupported R1 endpoint.');
    $method=in_array($api,$write,true)?'POST':'GET';
    if(($_SERVER['REQUEST_METHOD']??'GET')!==$method)pr_r1_json_error(405,'Unsupported request method.');
    $all=['ready','config','summary'];
    $annotator=['claim','label'];
    $supervisor=['registry','qc','qc_detail','adjudication','spotcheck'];
    $coordinator=['export','export_file','history_export','slots','allocation_sync'];
    $allowed=in_array($api,$all,true)
        || ($api==='media')
        || ($api==='history' && in_array($role,['coordinator','annotator'],true))
        || ($role==='annotator'&&in_array($api,$annotator,true))
        || (in_array($role,['supervisor','coordinator'],true)&&in_array($api,$supervisor,true))
        || ($role==='coordinator'&&in_array($api,$coordinator,true));
    if(!$allowed)pr_r1_json_error(403,'This picture action is not permitted for your role.');
    if($method==='POST'){
        $token=(string)($_SERVER['HTTP_X_CSRF_TOKEN']??'');
        if(!isset($_SESSION['csrf']) || $token==='' || !hash_equals((string)$_SESSION['csrf'],$token))
            pr_r1_json_error(403,'Security token expired. Refresh and retry.');
        if(!pr_r1_host_writes_enabled())pr_r1_json_error(403,'Reviewer writes remain disabled on Hostinger.');
    }
    $config=pr_r1_config();
    if($config===null)pr_r1_json_error(503,'Picture R1 connection has not been configured.');
    if(!extension_loaded('curl'))pr_r1_json_error(503,'PHP cURL is unavailable.');
    try {
        $path=pr_r1_path($api);
        $body='';
        if($method==='POST'){
            if($api==='allocation_sync'){
                // Never trust an annotator roster provided by the browser.
                // Hostinger's server-side, currently enabled picture roles are authoritative.
                $annotators=[];
                foreach(pr_actor_members() as $person){
                    if((int)($person['enabled']??0)!==1 || (string)($person['prompt_role']??'')!=='annotator')continue;
                    $id=(int)($person['id']??0);
                    if($id<1)continue;
                    $annotators[]='h-'.substr(hash_hmac('sha256',(string)$id,$config['shared_secret']),0,32);
                }
                $body=json_encode(['batch_id'=>'2026-11-labelling-1','annotators'=>array_values(array_unique($annotators))],JSON_THROW_ON_ERROR);
            }else{
                $body=file_get_contents('php://input',false,null,0,16385);
                if(!is_string($body)||strlen($body)<2||strlen($body)>16384)pr_r1_json_error(413,'Invalid or oversized request.');
                $decoded=json_decode($body,true,24);
                if(!is_array($decoded)||array_is_list($decoded))pr_r1_json_error(422,'A JSON object is required.');
            }
        }
        // Request identity is scoped to this authenticated Hostinger account.
        $actor='h-'.substr(hash_hmac('sha256',(string)(int)$user['id'],$config['shared_secret']),0,32);
        $ts=(string)time();
        $signed=implode("\n",[$method,$path,$ts,$actor,$role,hash('sha256',$body)]);
        $signature=hash_hmac('sha256',$signed,$config['shared_secret']);
        $image=$api==='media';$csv=in_array($api,['export_file','history_export'],true);
        $headers=[
            'X-R1-Time: '.$ts,
            'X-R1-Actor: '.$actor,
            'X-R1-Role: '.$role,
            'X-R1-Signature: '.$signature,
            'Accept: '.($image?'image/jpeg':($csv?'text/csv':'application/json')),
        ];
        if($method==='POST')$headers[]='Content-Type: application/json';
        $ch=curl_init($config['server_url'].$path);
        if($ch===false)throw new RuntimeException('cURL initialization failed');
        $opts=[
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_HTTPHEADER=>$headers,
            CURLOPT_CONNECTTIMEOUT=>7,
            CURLOPT_TIMEOUT=>($csv?60:35),
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERAGENT=>'Masakhane-Dashboard-R1-Integrated/1',
        ];
        if($method==='POST'){$opts[CURLOPT_POST]=true;$opts[CURLOPT_POSTFIELDS]=$body;}
        curl_setopt_array($ch,$opts);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $raw=curl_exec($ch);
        $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        $mime=strtolower(trim(explode(';',(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE))[0]));
        curl_close($ch);
        if($raw===false)throw new RuntimeException('Remote API network failure');
        if(strlen($raw)>7*1024*1024)throw new RuntimeException('Oversized upstream response');
        if($status>=400){
            error_log('R1 upstream status '.$status.' for '.$api);
            $code=in_array($status,[400,401,403,404,409,422,429],true)?$status:502;
            $messages=[401=>'Picture API signing was rejected.',403=>'The Picture R1 backend has not enabled this action.',404=>'No eligible picture or endpoint was found.',409=>'The picture assignment changed or is no longer available.',422=>'The picture label failed backend validation.',429=>'Too many requests.'];
            pr_r1_json_error($code,$messages[$status]??'Picture service temporarily unavailable.');
        }
        if($status!==200)throw new RuntimeException('Unexpected R1 status');
        if($image){
            // Verify actual image bytes, not only an upstream MIME claim.
            // Support approved JPEG, PNG and WebP while retaining authenticated
            // per-candidate gateway access and private no-store responses.
            $bytes=strlen($raw);
            $type=(substr($raw,0,3)==="\xff\xd8\xff")?'image/jpeg':
                  ((substr($raw,0,8)==="\x89PNG\r\n\x1a\n")?'image/png':
                  ((substr($raw,0,4)==='RIFF'&&substr($raw,8,4)==='WEBP')?'image/webp':null));
            if($type===null||$bytes<12||$bytes>6*1024*1024||($mime!==$type&&$mime!=='application/octet-stream'))
                throw new RuntimeException('Invalid private image response');
            header('Content-Type: '.$type);header('Cache-Control: private, no-store');echo $raw;exit;
        }
        if($csv){
            if($mime!=='text/csv'||strlen($raw)>6*1024*1024)throw new RuntimeException('Invalid CSV export');
            header('Content-Type: text/csv; charset=utf-8');
            $download=($api==='history_export')
                ? (((string)($_GET['mode']??'records'))==='statistics'?'masakhane-r1-statistics.csv':'masakhane-r1-annotations.csv')
                : 'masakhane-picture-r1-labels.csv';
            header('Content-Disposition: attachment; filename="'.$download.'"');echo $raw;exit;
        }
        if($mime!=='application/json'||strlen($raw)>2*1024*1024||!is_array(json_decode($raw,true)))
            throw new RuntimeException('Invalid R1 JSON response');
        header('Content-Type: application/json; charset=utf-8');echo $raw;exit;
    } catch(Throwable $exc){
        error_log('Integrated R1 gateway: '.get_class($exc));
        pr_r1_json_error(502,'Picture R1 service is temporarily unavailable.');
    }
}
function pr_r1_page(array $user): string {
    $role=pr_member_role($user);
    if($role===null){http_response_code(403);return page_top('Access denied','Picture Annotation access is not assigned.');}
    $configured=pr_r1_config()!==null;
    $h=static fn($str)=>htmlspecialchars((string)$str,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $head='<link rel="stylesheet" href="assets/r1-integrated.css?v=46-4-dependent-topics-20261119">';
    if(!$configured){
        $head.=page_top('Picture annotation','Production R1 is registered and routed, but this Hostinger session bridge still requires the private signing configuration.','PROMPT ANNOTATION · RELEASE 1');
        $head.='<section class="panel"><h2>R1 connection not configured</h2><p>The existing dashboard and reviewer permissions are intact. Connect <code>private/picture_r1_config.php</code> securely before enabling the live view. Reviewer writes remain disabled.</p></section>';
    } else {
        $reviewers=pr_r1_identity_directory($role);
        $head.=pr_r1_markup($role,csrf(),pr_r1_host_writes_enabled(),$reviewers);
    }
    if(($user['role']??'')==='admin'){
        try{$head.='<details class="r1-team"><summary>Manage picture reviewer roles</summary>'.pr_r1_role_panel($user).'</details>';}
        catch(Throwable $exc){error_log('R1 membership panel failed: '.get_class($exc));$head.='<p>Reviewer membership panel is unavailable. Existing memberships have not changed.</p>';}
    }
    return $head;
}

/** Retain Hostinger's existing role table without calling the obsolete bearer API. */
function pr_r1_role_panel(array $user): string {
    if(($user['role']??null)!=='admin')return '';
    $list=pr_actor_members();
    $html='<section class="panel pr-review-section"><div class="panel-head"><div><h2>Picture reviewer access</h2><p>Reviewers use their current Masakhane accounts. Changes to picture roles do not affect speech QC.</p></div></div>';
    $html.='<div class="pr-table-wrap"><table class="pr-table"><thead><tr><th>Reviewer</th><th>Current picture role</th><th>Assign</th></tr></thead><tbody>';
    foreach($list as $person){
        $id=(int)$person['id'];
        $role=(int)($person['enabled']??0)===1?(string)$person['prompt_role']:'none';
        $html.='<tr><td><strong>'.h((string)$person['display_name']).'</strong></td><td>'.h($role).'</td>';
        $html.='<td><form method="post" action="'.h(linkto('prompt_review')).'" class="pr-member-form">'
            .csrf_input().'<input type="hidden" name="pr_operation" value="member_set">'
            .'<input type="hidden" name="supervisor_id" value="'.$id.'">'
            .'<select name="prompt_role" aria-label="Picture role for '.h((string)$person['display_name']).'">';
        foreach(['none'=>'No picture access','annotator'=>'Annotator','supervisor'=>'Independent supervisor'] as $value=>$name)
            $html.='<option value="'.$value.'"'.($value===$role?' selected':'').'>'.h($name).'</option>';
        $html.='</select> <button class="btn outline" type="submit">Save role</button></form></td></tr>';
    }
    if(!$list)$html.='<tr><td colspan="3">No active supervisor accounts available.</td></tr>';
    return $html.'</tbody></table></div></section>';
}
