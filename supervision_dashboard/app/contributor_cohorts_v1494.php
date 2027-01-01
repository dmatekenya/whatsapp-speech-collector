<?php
declare(strict_types=1);
/**
 * Cohort-specific read-only contributor report. Existing directory remains
 * unchanged until the cohort filter is used. Identity is never inferred.
 */
function msk1494_contributor_filter(string $view=''): string {
    $catalog=msk1494_catalog();
    $selected=get_str('cohort');
    if($selected!=='' && !isset($catalog[$selected]))$selected='';
    $args=['page'=>'contributors'];if(in_array($view,['directory','supervisor'],true))$args['view']=$view;
    $all=linkto('contributors',$args);
    $html=msk1494_filter_style().'<section class="panel msk1494-filter msk1494-contrib"><form method="get" class="msk1494-row"><input type="hidden" name="page" value="contributors"><input type="hidden" name="cohort_filter" value="1">';
    if(isset($args['view']))$html.='<input type="hidden" name="view" value="'.h($args['view']).'">';
    $html.='<label for="msk1494-cohort-select">Filter contributors by cohort</label><select id="msk1494-cohort-select" name="cohort"><option value="">All registered cohorts</option>';
    foreach($catalog as $slug=>$item)$html.='<option value="'.h($slug).'"'.($slug===$selected?' selected':'').'>'.h($item['title']).'</option>';
    $html.='</select><button type="submit" class="btn primary">Apply</button><a class="btn outline" href="'.h($all).'">Clear</a></form><p class="msk1494-tip">A contributor may participate in multiple cohorts. Cohort totals use verified recording enrollment, never the contributor account type. QC Calibration is excluded.</p></section>';
    return $html;
}
function msk1494_contributor_page(array $u,string $view): string {
    $admin=($u['role']??'')==='admin';
    $directory=$view==='directory';
    $supervisor=$view==='supervisor';
    if($directory && !$admin){http_response_code(403);return page_top('Restricted directory','Administrator role required.');}
    if($supervisor && !$admin && ($u['role']??'')!=='supervisor'){http_response_code(403);return page_top('Restricted summary','Supervisor role required.');}
    if($directory && !headers_sent()){
        header('Cache-Control: private, no-store, max-age=0');header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
    }
    $cohort=get_str('cohort');$known=msk1494_catalog();$selected=$cohort===''?array_keys($known):(isset($known[$cohort])?[$cohort]:[]);
    $verified=ch109_verified();
    [$authorization,$args]=ch109_scope($u);
    $scope=msk1494_scope_sql('r',$selected);
    $qc=recording_cache_sql('qc_final','r');
    $sql="SELECT r.participant_id,
       MAX(COALESCE(c.status,'Not in register')) AS status,
       MAX(COALESCE(c.contributor_type,'unregistered')) AS contributor_type,
       COUNT(*) AS n,
       COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 THEN r.duration_ms ELSE 0 END),0) AS recorded_ms,
       COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 AND r.qc_status<>'rejected' THEN r.duration_ms ELSE 0 END),0) AS eligible_recorded_ms,
       COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 AND LOWER(COALESCE($qc,'')) IN ('gold','silver') THEN r.duration_ms ELSE 0 END),0) AS usable_ms,
       COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 AND LOWER(COALESCE($qc,'')) IN ('gold','silver') AND m.cohort_slug<>'pilot' THEN r.duration_ms ELSE 0 END),0) AS production_usable_ms,
       SUM(CASE WHEN r.qc_status='pending' THEN 1 ELSE 0 END) AS pending,
       SUM(CASE WHEN r.qc_status='needs_review' THEN 1 ELSE 0 END) AS flagged,
       MAX(r.received_at) AS newest
       FROM recordings r JOIN msk_recording_cohorts_v1494 m ON m.recording_id=r.id
       LEFT JOIN contributors c ON c.participant_id=r.participant_id
       WHERE 1=1 $scope AND ($authorization)
       GROUP BY r.participant_id";
    // Include the verified recording-level membership in both counts and all row metrics.
    $rows=query($sql,$args)->fetchAll();
    $contacts=($admin && $directory)?ch109_contacts():['map'=>[],'state'=>'restricted','conflicts'=>0];
    $map=$contacts['map']??[];
    $type=get_str('type');$status=get_str('status');$progress=get_str('progress','all');
    $search=function_exists('ch109_fold')?ch109_fold(get_str('search')):strtolower(get_str('search'));
    $sort=get_str('sort','id_asc');
    $validSort=['id_asc','id_desc','voices_desc','voices_asc','recorded_desc','recorded_asc','usable_desc','usable_asc','remaining_desc','remaining_asc','recent_desc','name_asc','name_desc'];
    if(!in_array($sort,$validSort,true))$sort='id_asc';
    $production=(bool)array_filter($selected,static fn($c)=>$c!=='pilot');
    $filtered=[];
    foreach($rows as $r){
        $pid=strtoupper(trim((string)($r['participant_id']??'')));
        if(!preg_match('/^P[0-9]{4,8}$/D',$pid))continue;
        $r['participant_id']=$pid;
        $contact=$map[$pid]??['name'=>'','phone'=>'','district'=>''];
        $r['name']=(string)($contact['name']??'');$r['phone']=(string)($contact['phone']??'');$r['district']=(string)($contact['district']??'');
        if(in_array($type,['real','test'],true) && $r['contributor_type']!==$type)continue;
        if(in_array($status,['active','withdrawn'],true) && strtolower((string)$r['status'])!==$status)continue;
        $haystack=$pid.' '.$r['name'].' '.$r['phone'].' '.$r['district'];
        $fold=function_exists('ch109_fold')?ch109_fold($haystack):strtolower($haystack);
        if($search!=='' && !str_contains($fold,$search))continue;
        $usable=(int)$r['production_usable_ms'];
        if($progress==='completed' && (!$production || !$verified || $usable<CH109_TARGET_MS))continue;
        if($progress==='incomplete' && (!$production || !$verified || $usable>=CH109_TARGET_MS))continue;
        if($progress==='in_progress' && (!$production || !$verified || $usable<=0 || $usable>=CH109_TARGET_MS))continue;
        if($progress==='not_started' && (!$production || !$verified || $usable!==0))continue;
        if($progress==='unknown' && $verified)continue;
        if(get_str('qc_gap')==='1' && (!$production || !$verified || (int)$r['eligible_recorded_ms']<CH109_TARGET_MS || $usable>=CH109_TARGET_MS))continue;
        $filtered[]=$r;
    }
    $sortMap=['voices'=>'n','recorded'=>'recorded_ms','usable'=>'production_usable_ms','remaining'=>'production_usable_ms','recent'=>'newest','name'=>'name','id'=>'participant_id'];
    $parts=explode('_',$sort);$dir=array_pop($parts);$key=implode('_',$parts);$field=$sortMap[$key]??'participant_id';
    usort($filtered,static function($a,$b)use($field,$dir,$key){
        if(in_array($field,['n','recorded_ms','production_usable_ms'],true))$cmp=((int)($a[$field]??0))<=>((int)($b[$field]??0));
        else $cmp=strcasecmp((string)($a[$field]??''),(string)($b[$field]??''));
        if($key==='remaining')$cmp=-$cmp;
        if($dir==='desc')$cmp=-$cmp;
        return $cmp ?: strcasecmp($a['participant_id'],$b['participant_id']);
    });
    $allCount=count($filtered);$perPage=25;$page=max(1,min((int)ceil(max(1,$allCount)/$perPage),(int)($_GET['p']??1)));
    $pageRows=array_slice($filtered,($page-1)*$perPage,$perPage);
    $recordings=array_sum(array_map(static fn($r)=>(int)$r['n'],$filtered));
    $recorded=array_sum(array_map(static fn($r)=>(int)$r['recorded_ms'],$filtered));
    $usable=array_sum(array_map(static fn($r)=>(int)$r['usable_ms'],$filtered));
    $completed=0;$short=0;
    if($production && $verified)foreach($filtered as $r){
        if((int)$r['production_usable_ms']>=CH109_TARGET_MS)$completed++;else $short++;
    }
    $title=$directory?'Admin contributor directory':($supervisor?'Supervisor Contributor Summary':'Production contributors');
    $html=page_top($title,'Verified cohort-filtered contributor recordings · '.msk1494_labels($selected));
    $html.=ch106_styles().ch109_styles().ch111_styles().ch109_nav($admin,$directory);
    $html.=msk1494_contributor_filter($view);
    $html.='<div class="metrics three">'.box_metric('Contributors',number_format($allCount),'Contributor IDs with recordings in selected cohorts')
        .box_metric('Recordings',number_format($recordings),'Exact verified cohort recording records')
        .box_metric('Recorded audio',ch106_format_ms($recorded).' h','Stored, non-duplicate, selected cohort(s)')
        .box_metric('Usable Gold/Silver',ch106_format_ms($usable).' h','Final QC within selected cohort(s)')
        .box_metric('Completed 1-hour target',!$production?'—':($verified?number_format($completed):'—'),'Production cohort(s) only; pilot excluded')
        .box_metric('Still below target',!$production?'—':($verified?number_format($short):'—'),'Production cohort(s) only; exact milliseconds').'</div>';
    if(!$production)$html.='<p class="msk1494-tip">Pilot is a separate trial phase. The one-hour production completion requirement does not apply to Pilot-only selections.</p>';
    if($directory && ($contacts['state']??'')!=='loaded')$html.='<p class="notice warning">Private contact file is not available; no names or telephone numbers have been inferred.</p>';
    $action=['page'=>'contributors','cohort_filter'=>'1','cohort'=>$cohort];if($directory||$supervisor)$action['view']=$view;
    $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="contributors"><input type="hidden" name="cohort_filter" value="1"><input type="hidden" name="cohort" value="'.h($cohort).'">';
    if($directory||$supervisor)$html.='<input type="hidden" name="view" value="'.h($view).'">';
    $html.='<label>Contributor ID'.($directory?', name or phone':'').'<input name="search" value="'.h(get_str('search')).'" placeholder="P0020"></label><label>Account status<select name="status">'.select_options([''=>'All statuses','active'=>'Active','withdrawn'=>'Withdrawn'],$status).'</select></label>';
    $html.='<label>Progress<select name="progress">'.select_options(ch109_filter_options(),$progress).'</select></label><label>Sort<select name="sort">'.select_options(['id_asc'=>'ID ascending','id_desc'=>'ID descending','voices_desc'=>'Most recordings','recorded_desc'=>'Most recorded audio','usable_desc'=>'Most usable audio','remaining_desc'=>'Most time remaining','recent_desc'=>'Most recent','name_asc'=>'Name ascending'],$sort).'</select></label><div class="form-buttons"><button class="btn primary" type="submit">Apply</button></div></form></div>';
    $html.='<section class="panel"><div class="panel-head"><h2>Contributors — '.h(msk1494_labels($selected)).'</h2><p>'.number_format($allCount).' matching contributor IDs. Existing recordings, decisions, allocations, and contact records are unchanged.</p></div>';
    $html.='<div class="table-scroll"><table class="msk1494-list"><thead><tr><th>Contributor ID</th>';
    if($directory)$html.='<th>Name</th><th>Phone number</th><th>District</th>';
    $html.='<th>Status</th><th>Type</th><th>Recordings</th><th>Recorded</th><th>Usable</th><th>Remaining</th><th>Progress</th><th>QC pending</th><th>Last received</th><th>Action</th></tr></thead><tbody>';
    foreach($pageRows as $r){$pid=$r['participant_id'];$prodUsable=(int)$r['production_usable_ms'];$isReal=$production;
        $html.='<tr><td><strong>'.h($pid).'</strong></td>';
        if($directory)$html.='<td>'.h($r['name']!==''?$r['name']:'Not linked').'</td><td>'.h($r['phone']!==''?$r['phone']:'Not linked').'</td><td>'.h($r['district']!==''?$r['district']:'—').'</td>';
        $html.='<td>'.h($r['status']).'</td><td>'.h($r['contributor_type']).'</td><td>'.(int)$r['n'].'</td><td>'.h(ch106_format_ms((int)$r['recorded_ms'])).' h</td><td>'.h(ch106_format_ms((int)$r['usable_ms'])).' h</td>';
        $html.='<td>'.($isReal?ch111_remaining_text($prodUsable,$verified):'—').'</td><td>'.($isReal?ch111_progress_bar($prodUsable,$verified):'Pilot · separate target').'</td>';
        $html.='<td>'.(int)$r['pending'].'</td><td>'.h(date_ml($r['newest'])).'</td><td><a class="btn small outline" href="'.h(linkto('contributor',['id'=>$pid])).'">Recordings</a></td></tr>';
    }
    if(!$pageRows)$html.='<tr><td colspan="15" class="no-data">No verified recordings match this cohort and these contributor filters.</td></tr>';
    $html.='</tbody></table></div>';
    $pager=array_merge($action,['search'=>get_str('search'),'status'=>$status,'progress'=>$progress,'sort'=>$sort]);
    return $html.pagination($page,$allCount,$perPage,$pager).'</section>';
}
