<?php
declare(strict_types=1);
/** V64 read-only Prompt Annotation overview; all requests use the current signed gateways.
 * No PostgreSQL connections or credentials are exposed to browsers.
 */
if(!function_exists('app_layout') || !function_exists('require_user') || !function_exists('pr_member_role')){http_response_code(404);exit;}
function pa_text_permissions(array $user):array {
    if(($user['role']??'')==='admin')return ['sentence'=>true,'conversation_starter'=>true];
    $nav=tr_nav_permissions($user);
    return ['sentence'=>!empty($nav['sentence']),'conversation_starter'=>!empty($nav['starter'])];
}
function pa_picture_allowed(array $user):bool {
    return in_array(pr_member_role($user),['coordinator','supervisor','annotator'],true);
}
function pa_text_role(array $user,string $kind):?string {
    if(($user['role']??'')==='admin')return 'coordinator';
    if(($user['role']??'')!=='supervisor')return null;
    $private=dirname(__DIR__).'/private';
    $configFile=$private.'/text_review_config.php';
    if(!is_file($configFile)||is_link($configFile))return null;
    $cfg=require $configFile;
    if(!is_array($cfg)||($cfg['enabled']??false)!==true)return null;
    $roles=is_array($cfg['roles']??null)?$cfg['roles']:[];
    $roleFile=$private.'/text_review_roles.php';
    if(is_file($roleFile)&&!is_link($roleFile)){
        $override=require $roleFile;
        if(!is_array($override))return null;
        $roles=$override;
    }
    $entry=$roles[(string)(int)($user['id']??0)]??null;
    if(is_string($entry)){
        $entry=['sentence'=>$entry==='annotator','starter'=>$entry==='reviewer',
                'creator'=>$entry==='annotator','supervisor'=>$entry==='supervisor'];
    }
    if(!is_array($entry))return null;
    if($kind==='sentence' && ($entry['sentence']??false)===true)return 'annotator';
    if($kind==='conversation_starter' && ($entry['starter']??false)===true)return 'reviewer';
    if(($entry['supervisor']??false)===true)return 'supervisor';
    if($kind==='conversation_starter' && ($cfg['starter_creation_enabled']??false)===true && ($entry['creator']??false)===true)return 'annotator';
    return null;
}
function pa_get_json(string $url,array $headers):array {
    if(!function_exists('curl_init'))throw new RuntimeException('Secure HTTP transport unavailable');
    $ch=curl_init($url);
    if($ch===false)throw new RuntimeException('Cannot initialize HTTP client');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_USERAGENT=>'Masakhane-PromptDomainOverview/V63',CURLOPT_MAXREDIRS=>0]);
    $raw=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if(!is_string($raw)||strlen($raw)>500000||$code<200||$code>=300)
        throw new RuntimeException('Upstream analytics unavailable (HTTP '.$code.')');
    $data=json_decode($raw,true,24);
    if(!is_array($data)||array_is_list($data)||!isset($data['domains'])||!is_array($data['domains']))
        throw new RuntimeException('Upstream analytics response not recognized');
    // Fail closed for malformed responses; never turn absent totals into invented zeros.
    foreach(['annotated','classified','unclassified','revised','unusable'] as $field){
        if(!array_key_exists($field,$data)){
            if(($field==='revised'||$field==='unusable') && !array_key_exists($field,$data))continue;
            throw new RuntimeException('Incomplete analytics response');
        }
        if(!is_int($data[$field])||$data[$field]<0||$data[$field]>1000000000)
            throw new RuntimeException('Invalid analytics count');
    }
    // Only return aggregate counts and domain keys, never raw contributor data.
    $domains=[];
    foreach($data['domains'] as $r){
        if(!is_array($r)||!is_string($r['domain']??null)||strlen($r['domain'])>120)continue;
        $n=(int)($r['count']??0);
        if($n<=0||$n>1000000000)continue;
        $domains[]=['domain'=>$r['domain'],'count'=>$n,'revised'=>max(0,(int)($r['revised']??0))];
    }
    $clean=['scope'=>($data['scope']??'')==='mine'?'mine':'all',
            'annotated'=>max(0,(int)($data['annotated']??0)),
            'classified'=>max(0,(int)($data['classified']??0)),
            'unclassified'=>max(0,(int)($data['unclassified']??0)),
            'revised'=>max(0,(int)($data['revised']??0)),
            'unusable'=>max(0,(int)($data['unusable']??0)),
            'domains'=>$domains];
    if(array_sum(array_column($domains,'count'))!==$clean['classified'])throw new RuntimeException('Domain totals do not reconcile');
    return $clean;
}
function pa_picture_data(array $user):array {
    $cfg=pr_r1_config();$role=pr_member_role($user);
    if($cfg===null||!in_array($role,['coordinator','supervisor','annotator'],true))throw new RuntimeException('Picture access is unavailable');
    $path='/v1/prompt-review/r1/domain-analytics?batch_id=2026-11-labelling-1';
    $actor='h-'.substr(hash_hmac('sha256',(string)(int)$user['id'],$cfg['shared_secret']),0,32);
    $stamp=(string)time();
    $material=implode("\n",['GET',$path,$stamp,$actor,$role,hash('sha256','')]);
    $signature=hash_hmac('sha256',$material,$cfg['shared_secret']);
    return pa_get_json($cfg['server_url'].$path,['Accept: application/json','X-R1-Time: '.$stamp,
      'X-R1-Actor: '.$actor,'X-R1-Role: '.$role,'X-R1-Signature: '.$signature]);
}
function pa_text_data(array $user,string $type):array {
    $role=pa_text_role($user,$type);
    if($role===null)throw new RuntimeException('Text review access is unavailable');
    $file=dirname(__DIR__).'/private/text_review_config.php';
    if(!is_file($file)||is_link($file))throw new RuntimeException('Text gateway unavailable');
    $cfg=require $file;
    if(!is_array($cfg)||($cfg['enabled']??false)!==true||($cfg['api_base']??null)!=='https://bot.zazoai.com'
       ||!is_string($cfg['signing_key']??null)||strlen($cfg['signing_key'])<48)
       throw new RuntimeException('Text gateway unavailable');
    $path='/v1/text-review/domain-analytics';$actor=(string)(int)$user['id'];$stamp=(string)time();
    $material=implode("\n",['GET',$path,hash('sha256',''),$actor,$role,$stamp]);
    $signature=hash_hmac('sha256',$material,$cfg['signing_key']);
    return pa_get_json($cfg['api_base'].$path.'?prompt_type='.rawurlencode($type),
      ['Accept: application/json','X-Text-Actor: '.$actor,'X-Text-Role: '.$role,
       'X-Text-Timestamp: '.$stamp,'X-Text-Signature: '.$signature]);
}
/** V88 read-only item drill-down. No database credentials, role overrides or write endpoints. */
function pa_v88_auditor(array $user,string $type):bool {
    if(($user['role']??'')==='admin')return true;
    if(($user['role']??'')!=='supervisor')return false;
    if($type==='picture')return pr_member_role($user)==='supervisor';
    if(!in_array($type,['sentence','conversation_starter'],true))return false;
    if(pa_text_role($user,$type)===null)return false;
    $file=dirname(__DIR__).'/private/text_review_config.php';
    if(!is_file($file)||is_link($file))return false;
    $cfg=require $file;if(!is_array($cfg))return false;
    $roles=is_array($cfg['roles']??null)?$cfg['roles']:[];
    $override=dirname(__DIR__).'/private/text_review_roles.php';
    if(is_file($override)){
        if(is_link($override))return false;
        $loaded=require $override;if(!is_array($loaded))return false;$roles=$loaded;
    }
    $entry=$roles[(string)(int)($user['id']??0)]??null;
    return $entry==='supervisor'||(is_array($entry)&&($entry['supervisor']??false)===true);
}
function pa_v88_signed_get(string $url,array $headers):array {
    if(!function_exists('curl_init'))throw new RuntimeException('Secure transport is not available');
    $ch=curl_init($url);
    if($ch===false)throw new RuntimeException('Secure transport could not initialize');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_TIMEOUT=>20,
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_MAXREDIRS=>0,
        CURLOPT_USERAGENT=>'Masakhane-ReadOnlyDomainRecords/V88']);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
    $mime=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);curl_close($ch);
    if(!is_string($raw)||strlen($raw)>2000000||$status<200||$status>=300||stripos($mime,'json')===false)
       throw new RuntimeException($status===403?'Detailed records are not authorized for this role by the review service.':'Review details are temporarily unavailable');
    $json=json_decode($raw,true);
    if(!is_array($json)||array_is_list($json)||!is_array($json['items']??null)||!is_numeric($json['total']??null))
        throw new RuntimeException('Unexpected review details response');
    return $json;
}
function pa_v88_reviewer_names():array {
    $names=[];
    try{foreach(query('SELECT id,display_name FROM supervisors WHERE active=1 OR role=\'supervisor\' OR role=\'admin\'')->fetchAll(PDO::FETCH_ASSOC) as $r){
        $names[(string)(int)$r['id']]=(string)$r['display_name'];
    }}catch(Throwable $e){error_log('V88 reviewer display lookup unavailable');}
    return $names;
}
function pa_v88_records(array $user,string $type):never {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);echo '{}';exit;}
    if(!in_array($type,['picture','sentence','conversation_starter'],true)||!pa_v88_auditor($user,$type)){
        http_response_code(403);echo json_encode(['error'=>'Supervisor or administrator authorization required']);exit;
    }
    $page=filter_var($_GET['p']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
    $metric=(string)($_GET['metric']??'annotated');
    $domain=(string)($_GET['domain']??'');$topic=(string)($_GET['topic']??'');
    if($page===false||!in_array($metric,['annotated','classified','revised','unusable'],true)||
       ($type!=='picture'&&$metric==='unusable')||($type==='picture'&&$metric==='revised')||
       strlen($domain)>100||strlen($topic)>100||preg_match('/[\x00-\x1f\x7f]/',$domain.$topic)){
        http_response_code(422);echo json_encode(['error'=>'Invalid records filter']);exit;
    }
    try{
        $names=pa_v88_reviewer_names();
        if($type==='picture'){
            $cfg=pr_r1_config();if(!$cfg)throw new RuntimeException('Picture gateway unavailable');
            $role=pr_member_role($user);
            $params=['batch_id'=>'2026-11-labelling-1','page'=>(int)$page];
            if($metric==='classified')$params['usable']='yes';
            if($metric==='unusable')$params['usable']='no';
            if($domain!=='')$params['domain']=$domain;
            if($topic!=='')$params['topic']=$topic;
            $path='/v1/prompt-review/r1/history?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
            $actor='h-'.substr(hash_hmac('sha256',(string)(int)$user['id'],$cfg['shared_secret']),0,32);
            $stamp=(string)time();$signature=hash_hmac('sha256',implode("\n",['GET',$path,$stamp,$actor,$role,hash('sha256','')]),$cfg['shared_secret']);
            $data=pa_v88_signed_get($cfg['server_url'].$path,['Accept: application/json','X-R1-Time: '.$stamp,'X-R1-Actor: '.$actor,'X-R1-Role: '.$role,'X-R1-Signature: '.$signature]);
            // Only already-completed saved labels. The backend enforces which actors may read history.
            // Map immutable reviewer actor identifiers to their saved account names,
            // even if the account's current annotation role has since changed.
            $lookup=[];
            foreach(query('SELECT id,display_name FROM supervisors')->fetchAll(PDO::FETCH_ASSOC) as $person){
                $id=(int)($person['id']??0);if($id<1)continue;
                $key='h-'.substr(hash_hmac('sha256',(string)$id,$cfg['shared_secret']),0,32);
                $lookup[$key]=(string)($person['display_name']??('Reviewer '.$id));
            }
            $items=[];
            foreach(array_slice($data['items'],0,25) as $r){
                if(!is_array($r))continue;
                $items[]=['id'=>(string)($r['candidate_id']??''),'filename'=>(string)($r['file_name']??''),
                    'domain'=>(string)($r['domain']??''),'topic'=>(string)($r['topic']??''),
                    'topic_other'=>(string)($r['topic_other_text']??''),'status'=>(($r['usable']??'')==='yes'?'Usable':'Not usable'),
                    'reviewer'=>$lookup[(string)($r['actor_id']??'')]??'Reviewer not available',
                    'reviewed_at'=>(string)($r['labelled_at']??''),'revised'=>!empty($r['corrected']),
                    'text'=>'','source'=>(string)($r['source_category']??'')];
            }
            $total=max(0,(int)$data['total']);
            $topics=[]; // Topic options populate from selected page and remain server-filtered.
            foreach($items as $r)if($r['topic']!=='')$topics[$r['topic']]=$r['topic'];
        } else {
            if($metric==='unusable')throw new RuntimeException('Unsupported text metric');
            $file=dirname(__DIR__).'/private/text_review_config.php';
            if(!is_file($file)||is_link($file))throw new RuntimeException('Text gateway unavailable');
            $cfg=require $file;
            if(!is_array($cfg)||($cfg['enabled']??false)!==true||($cfg['api_base']??'')!=='https://bot.zazoai.com'||strlen((string)($cfg['signing_key']??''))<48)
                throw new RuntimeException('Text review is not configured');
            $role=($user['role']??'')==='admin'?'coordinator':'supervisor';
            $path='/v1/text-review/approved-records';
            $params=['prompt_type'=>$type,'metric'=>$metric,'page'=>(int)$page];
            if($domain!=='')$params['domain']=$domain;
            if($topic!=='')$params['topic']=$topic;
            $actor=(string)(int)$user['id'];$stamp=(string)time();
            $signature=hash_hmac('sha256',implode("\n",['GET',$path,hash('sha256',''),$actor,$role,$stamp]),$cfg['signing_key']);
            $data=pa_v88_signed_get($cfg['api_base'].$path.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),
                ['Accept: application/json','X-Text-Actor: '.$actor,'X-Text-Role: '.$role,
                 'X-Text-Timestamp: '.$stamp,'X-Text-Signature: '.$signature]);
            $items=[];
            foreach(array_slice($data['items'],0,24) as $r){
                if(!is_array($r))continue;
                $revId=(string)($r['reviewer_id']??'');
                $items[]=['id'=>(string)($r['id']??''),'filename'=>'','domain'=>(string)($r['domain']??''),
                    'topic'=>(string)($r['subdomain']??''),'topic_other'=>'','status'=>'Approved',
                    'reviewer'=>$names[$revId]??($revId!==''?'Reviewer '.$revId:'Not recorded'),
                    'reviewed_at'=>(string)($r['reviewed_at']??''),'revised'=>!empty($r['revised']),
                    'text'=>(string)($r['reviewed_text']??''),'source'=>(string)($r['source_category']??'')];
            }
            $total=max(0,(int)$data['total']);$topics=is_array($data['topics']??null)?$data['topics']:[];
        }
        echo json_encode(['items'=>$items,'total'=>$total,'page'=>(int)$page,'per_page'=>$type==='picture'?25:24,
            'topics'=>$topics],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    } catch(Throwable $e){
        error_log('V88 record view '.$type.' '.get_class($e));
        http_response_code(503);echo json_encode(['error'=>$type==='picture'&&pr_member_role($user)==='supervisor'
          ?'Picture review history is not available to independent supervisors through the current secure gateway. Use Independent checks for assigned QC work.'
          :'Detailed review records are unavailable. The existing statistics and saved annotations are unchanged.']);
    }
    exit;
}

function pa_v88_metric(string $type,string $metric,string $title,bool $enabled):string {
    $tag=$enabled?'button':'div';$extra=$enabled?' type="button" data-pa-drill="'.h($metric).'" aria-label="View '.h($title).' records"':'';
    return '<'.$tag.$extra.' class="pa-metric '.($enabled?'pa-metric-open':'').'"><small>'.h($title).'</small><strong data-pa-stat="'.h($metric).'">—</strong>'.($enabled?'<span class="pa-metric-hint">View records</span>':'').'</'.$tag.'>';
}

function pa_overview_page(array $user):never {
    $text=pa_text_permissions($user);
    $picture=pa_picture_allowed($user);
    if(!$picture&&!$text['sentence']&&!$text['conversation_starter']){
        http_response_code(403);exit('Prompt annotation role required');
    }
    if(isset($_GET['records']))pa_v88_records($user,(string)$_GET['records']);
    $kind=(string)($_GET['data']??'');
    if($kind!==''){
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
        if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);echo '{}';exit;}
        $allowed=($kind==='picture'&&$picture)||($kind==='sentence'&&$text['sentence'])
              ||($kind==='conversation_starter'&&$text['conversation_starter']);
        if(!$allowed){http_response_code(403);echo json_encode(['error'=>'Role not permitted']);exit;}
        try{
            $data=$kind==='picture'?pa_picture_data($user):pa_text_data($user,$kind);
            echo json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        }catch(Throwable $e){
            error_log('Prompt overview V64 '.($kind==='picture'?'picture':'text').' analytics failed: '.get_class($e));
            http_response_code(503);echo json_encode(['error'=>'Live totals unavailable. Refresh to retry.']);
        }
        exit;
    }
    $tiles=[];
    $catalog=[
     ['picture','Picture','Completed picture labels and their classified domains','prompt_review'],
     ['sentence','Sentences','Approved sentences, including accepted revisions','text_review'],
     ['conversation_starter','Conversation starters','Approved conversation starters, including accepted revisions','text_review']
    ];
    foreach($catalog as [$key,$title,$caption,$page]){
        if(($key==='picture'&&!$picture)||($key==='sentence'&&!$text['sentence'])||($key==='conversation_starter'&&!$text['conversation_starter']))continue;
        $link= $key==='picture'?linkto('prompt_review'):linkto('text_review',['type'=>$key,'tab'=>'overview']);
        $canDrill=pa_v88_auditor($user,$key);
        $tiles[]='<article class="pa-card" data-pa-kind="'.h($key).'">'
          .'<header class="pa-card-head"><div><h2>'.h($title).'</h2><p>'.h($caption).'</p></div><a class="pa-workspace" href="'.h($link).'">Open workspace</a></header>'
          .'<div class="pa-stats">'
          .pa_v88_metric($key,'annotated',$key==='picture'?'Annotated pictures':'Approved prompts',$canDrill)
          .pa_v88_metric($key,'classified','Classified by domain',$canDrill)
          .pa_v88_metric($key,$key==='picture'?'unusable':'revised',$key==='picture'?'Not usable':'Revised and approved',$canDrill)
          .'</div>'
          .'<div class="pa-visual"><div class="pa-chart" data-pa-chart aria-label="Interactive distribution of domains"><div class="pa-spinner">Loading domain statistics…</div></div></div>'
          .'<div class="pa-selection" data-pa-selection aria-live="polite">Select a domain segment to view its share.</div>'
          .'<div class="pa-table" data-pa-table></div>'
          .'<p class="pa-footnote" data-pa-footnote>Live counts from saved review decisions.</p></article>';
    }
    $body=page_top('Prompt annotation overview',
        'Live progress and domain shares for picture, sentence and conversation-starter annotation',
        'PROMPT ANNOTATION · PROGRESS');
    $body.='<section class="pa-overview" id="pa-overview" data-pa-cache-scope="'.h(hash('sha256',session_id().'|'.(string)(int)($user['id']??0))).'">'
      .'<div class="pa-toolbar"><div><h2>Domain distribution</h2><p>Click a chart segment or domain to see its count and percentage. Allocations and pending work are excluded from approved shares.</p></div>'
      .'<div class="pa-toolbar-actions"><span class="pa-refresh-state" data-pa-refresh-state role="status" aria-live="polite">Loading saved domain statistics…</span><button type="button" class="btn outline" id="pa-refresh">Refresh statistics</button></div></div>'
      .'<div class="pa-grid">'.implode('',$tiles).'</div>'
      .'<section id="pa-review-records" class="pa-record-viewer" hidden aria-label="Approved annotation record details">'
      .'<div class="pa-record-head"><div><span class="eyebrow">ANNOTATION RECORDS</span><h2 id="pa-record-title">Review details</h2><p>Saved, approved decisions only. This view cannot modify annotations.</p></div><button id="pa-record-close" class="btn outline" type="button">Close details</button></div>'
      .'<form class="pa-record-filter" id="pa-record-filter"><label>Domain<select id="pa-record-domain"><option value="">All domains</option></select></label><label>Topic<select id="pa-record-topic"><option value="">All topics</option></select></label><button class="btn outline" type="submit">Apply filters</button></form>'
      .'<p id="pa-record-status" role="status" aria-live="polite"></p><div id="pa-record-list" class="pa-record-list"></div>'
      .'<div class="pa-record-pager"><button type="button" class="btn outline" id="pa-record-prev">Previous</button><span id="pa-record-page"></span><button type="button" class="btn outline" id="pa-record-next">Next</button></div></section>'
      .'<p class="pa-method">Method: picture totals count unique annotated pictures; independent adjudications take precedence. Text charts count only approved prompts, including revised approvals. Percentages use domain-classified cleared items as the denominator. Unusable and unclassified items do not contribute to domain percentages.</p></section>';
    header('Cache-Control: private, no-store');
    app_layout('prompt_annotations','Prompt annotation · Domain overview',$body,$user);
    exit;
}
