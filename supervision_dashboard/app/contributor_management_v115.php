<?php
declare(strict_types=1);
require_once __DIR__.'/supervisor_contributors_v1460.php';
/**
 * Masakhane V115 complete contributor page routing and administrator reconciliation.
 * Depends on unchanged V111/V109 QC and exact-ID private contact loader.
 * Read-only: deliberately does not create contributor registrations or contact identities.
 */
function ch115_contributors_page(array $u): string {
    $view=get_str('view');
    if($view==='directory' && ($u['role']??'')!=='admin'){
        http_response_code(403);return page_top('Restricted contributor directory','Administrator access required.');
    }
    if($view==='supervisor' && ($u['role']??'')!=='supervisor' && ($u['role']??'')!=='admin'){
        http_response_code(403);return page_top('Restricted contributor summary','Supervisor role required.');
    }
    // On explicit cohort filtering, every row and summary is scoped to the selected
    // verified enrollment rounds. Otherwise preserve the complete legacy page.
    if(isset($_GET['cohort_filter']))return msk1494_contributor_page($u,$view);
    $selector=msk1494_contributor_filter($view);
    if($view==='supervisor')$body=msk1460_supervisor_directory($u);
    elseif($view==='directory')$body=ch115_directory_page($u);
    else $body=ch111_contributors_page($u);
    // Place cohort selection after page title, before existing metric cards.
    $before=strpos($body,'<div class="metrics');
    return $before===false?$selector.$body:substr($body,0,$before).$selector.substr($body,$before);
}
function ch115_columns(): array {
    return [
        'id'=>'Contributor ID', 'source'=>'Record source', 'type'=>'Type',
        'name'=>'Name', 'phone'=>'Phone number', 'district'=>'District',
        'status'=>'Status', 'voices'=>'Recordings', 'recorded'=>'Recorded (h)', 'usable'=>'Usable (h)',
        'remaining'=>'Remaining (h)', 'progress_pct'=>'Progress'
    ];
}
function ch115_sort_key(string $raw): string {
    return preg_match('/^(id|source|type|name|phone|district|status|voices|recorded|usable|remaining|progress_pct)_(asc|desc)$/D', $raw)
        ? $raw : 'id_asc';
}
function ch115_sort_options(): array {
    $options=[];
    foreach(ch115_columns() as $key=>$label) {
        $options[$key.'_asc']=$label.' · ascending';
        $options[$key.'_desc']=$label.' · descending';
    }
    return $options;
}
function ch115_compare(array $a, array $b, string $sort): int {
    $sort=ch115_sort_key($sort);
    $desc=str_ends_with($sort,'_desc');
    $key=substr($sort,0,-strlen($desc?'_desc':'_asc'));
    $cmp=match ($key) {
        'voices'=>((int)$a['n'])<=>((int)$b['n']),
        'recorded'=>((int)$a['recorded_ms'])<=>((int)$b['recorded_ms']),
        'usable','progress_pct'=>((int)$a['usable_ms'])<=>((int)$b['usable_ms']),
        'remaining'=>max(0,CH109_TARGET_MS-(int)$a['usable_ms'])<=>max(0,CH109_TARGET_MS-(int)$b['usable_ms']),
        default=>strcasecmp((string)($a[$key]??''),(string)($b[$key]??''))
    };
    if($desc)$cmp=-$cmp;
    return $cmp ?: strcasecmp((string)$a['participant_id'],(string)$b['participant_id']);
}
/** IDs with recordings but no row in the contributor register; no guessed identity or status. */
function ch115_recording_only(): array {
    $qcFinal=recording_cache_sql('qc_final','r');
    $sql="SELECT r.participant_id, COUNT(*) AS n, MAX(r.received_at) AS newest,
       COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duration_ms>0 THEN r.duration_ms ELSE 0 END),0) AS recorded_ms,
       COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0
          AND LOWER(COALESCE({$qcFinal},'')) IN ('gold','silver') THEN r.duration_ms ELSE 0 END),0) AS usable_ms
       FROM recordings r LEFT JOIN contributors c ON c.participant_id=r.participant_id
       WHERE c.participant_id IS NULL AND r.participant_id IS NOT NULL AND r.participant_id<>''
       GROUP BY r.participant_id ORDER BY r.participant_id LIMIT 5000";
    return query($sql)->fetchAll();
}
function ch115_directory_page(array $u): string {
    if(($u['role']??'')!=='admin') {http_response_code(403);return page_top('Restricted contributor directory');}
    if(!headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }
    $contacts=ch109_contacts();
    $map=$contacts['map'];
    $verified=ch109_verified();
    $registered=query('SELECT c.participant_id,c.status,c.contributor_type,COALESCE(stats.n,0) AS n,
        COALESCE(stats.recorded_ms,0) AS recorded_ms,COALESCE(stats.eligible_recorded_ms,0) AS eligible_recorded_ms,COALESCE(stats.usable_ms,0) AS usable_ms,stats.newest'
        .ch109_from_sql().' ORDER BY c.participant_id ASC')->fetchAll();
    $extra=ch115_recording_only();
    $all=[];$real=0;$realLinked=0;$test=0;
    foreach($registered as $r) {
        $id=strtoupper(trim((string)$r['participant_id']));
        if($id==='')continue;
        $r['participant_id']=$id;
        $r['source']='Registered';
        $r['registered']=true;
        $r['contributor_type']=strtolower((string)($r['contributor_type']??'unknown'));
        $contact=$map[$id]??['name'=>'','phone'=>'','district'=>''];
        $r['name']=$contact['name'];$r['phone']=$contact['phone'];$r['district']=$contact['district'];
        $r['linked']=($r['name']!==''||$r['phone']!=='');
        if($r['contributor_type']==='real') { $real++; if($r['linked'])$realLinked++; }
        if($r['contributor_type']==='test')$test++;
        $all[$id]=$r;
    }
    $recordingOnly=0;
    foreach($extra as $r) {
        $id=strtoupper(trim((string)$r['participant_id']));
        if($id===''||!preg_match('/^[A-Z0-9_-]{1,80}$/D',$id)||isset($all[$id]))continue;
        $contact=$map[$id]??['name'=>'','phone'=>'','district'=>''];
        $all[$id]=[
            'participant_id'=>$id,'source'=>'Recording only', 'registered'=>false,
            'status'=>'Not in register','contributor_type'=>'unregistered',
            'n'=>(int)$r['n'],'recorded_ms'=>(int)$r['recorded_ms'], 'eligible_recorded_ms'=>0,
            'usable_ms'=>(int)$r['usable_ms'],'newest'=>$r['newest'],
            'name'=>$contact['name'],'phone'=>$contact['phone'],'district'=>$contact['district'],
            'linked'=>($contact['name']!==''||$contact['phone']!=='')
        ];
        $recordingOnly++;
    }
    $search=ch109_fold(trim(get_str('search')));
    $scope=get_str('scope','all');
    if(!in_array($scope,['all','real','test','unregistered'],true))$scope='all';
    $link=get_str('contact','all');
    if(!in_array($link,['all','linked','unlinked'],true))$link='all';
    $progress=get_str('progress','all');
    $gapOnly=get_str('qc_gap')==='1';
    if(!array_key_exists($progress,ch109_filter_options()))$progress='all';
    $status=get_str('status');
    if(!in_array($status,['','active','withdrawn'],true))$status='';
    $sort=ch115_sort_key(get_str('sort','id_asc'));
    $filtered=[];
    foreach($all as $r) {
        $type=$r['contributor_type'];
        if($scope!=='all' && $type!==$scope)continue;
        if($link==='linked' && !$r['linked'])continue;
        if($link==='unlinked' && $r['linked'])continue;
        if($status!=='' && strtolower((string)$r['status'])!==$status)continue;
        if($search!=='' && !str_contains(ch109_fold($r['participant_id'].' '.$r['name'].' '.$r['phone'].' '.$r['district']),$search))continue;
        if($gapOnly && (!$verified || $type!=='real' || (int)$r['eligible_recorded_ms']<CH109_TARGET_MS || (int)$r['usable_ms']>=CH109_TARGET_MS))continue;
        if($progress!=='all') {
            // Test and unregistered records are excluded from usable-hour completion.
            if($type!=='real')continue;
            if(!$verified && $progress!=='unknown')continue;
            if($verified && $progress==='unknown')continue;
            $ms=(int)$r['usable_ms'];
            if($progress==='completed' && $ms<CH109_TARGET_MS)continue;
            if($progress==='incomplete' && $ms>=CH109_TARGET_MS)continue;
            if($progress==='in_progress' && ($ms<=0||$ms>=CH109_TARGET_MS))continue;
            if($progress==='not_started' && $ms!==0)continue;
        }
        $filtered[]=$r;
    }
    usort($filtered,static fn($a,$b)=>ch115_compare($a,$b,$sort));
    $total=count($filtered);$per=25;
    $last=max(1,(int)ceil($total/$per));
    $page=min($last,max(1,(int)($_GET['p']??1)));
    $shown=array_slice($filtered,($page-1)*$per,$per);
    $html=page_top('Admin contributor directory','Reconcile registered and recording-only contributor IDs against privately verified contacts.')
        .ch106_styles().ch109_styles().ch111_styles().ch109_nav(true,true);
    $html.='<div class="metrics four">'
       .box_metric('Real contributors',number_format($real),'Registered real contributor IDs')
       .box_metric('Real contacts linked',number_format($realLinked),'Exact participant ID and private contact match')
       .box_metric('Real contacts not linked',number_format($real-$realLinked),'Verified name or phone still missing')
       .box_metric('Test contributors',number_format($test),'Excluded from usable-hour targets')
       .box_metric('Recording-only IDs',number_format($recordingOnly),'Have recordings but no contributor registration in the synced cache')
       .'</div>';
    if($contacts['state']!=='loaded') {
        $html.='<div class="notice warning">Private contact file is '.h($contacts['state']).'. No names or telephone numbers are inferred from recordings.</div>';
    } elseif(($contacts['conflicts']??0)>0) {
        $html.='<div class="notice warning">'.(int)$contacts['conflicts'].' conflicting contact IDs are withheld. Verify original registration records before updating.</div>';
    }
    if($recordingOnly) {
        $html.='<div class="notice warning">'.number_format($recordingOnly).' contributor IDs appear in recordings but not the production contributor register. Check the DigitalOcean registration source and Hostinger sync; the directory does not create missing registrations automatically.</div>';
    }
    $html.='<div class="ch143-note"><strong>Recording time is not final QC completion.</strong> A 1-hour recorded-time message does not guarantee 1 hour of usable Gold/Silver audio. Filter <em>Eligible recorded 1h+; usable under 1h</em> to follow up with the affected contributors.</div>';
    $html.='<p class="ch109-private"><strong>Why an ID may appear without a name:</strong> recording metadata contains the ID only. Contact details require the same ID in an authorized private registration source. Test contributors were hidden by earlier versions of this directory. Unregistered recording-only IDs are visible here for investigation, not counted as verified contributors.</p>';
    $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="contributors"><input type="hidden" name="view" value="directory">'
        .'<label>Contributor ID, name, phone or district<input name="search" value="'.h(get_str('search')).'" placeholder="P0066"></label>'
        .'<label>Contributor type<select name="scope">'.select_options(['all'=>'All IDs','real'=>'Real contributors','test'=>'Test contributors','unregistered'=>'Recording-only IDs'],$scope).'</select></label>'
        .'<label>Contact link<select name="contact">'.select_options(['all'=>'All','linked'=>'Linked','unlinked'=>'Not linked'],$link).'</select></label>'
        .'<label>Completion<select name="progress">'.select_options(ch109_filter_options(),$progress).'</select></label>'
        .'<label>Additional filter<select name="qc_gap">'.select_options([''=>'All contributors','1'=>'Eligible recorded 1h+; usable under 1h'],get_str('qc_gap')).'</select></label>'
        .'<label>Account status<select name="status">'.select_options([''=>'All statuses','active'=>'Active','withdrawn'=>'Withdrawn'],$status).'</select></label>'
        .'<label>Sort by<select name="sort">'.select_options(ch115_sort_options(),$sort).'</select></label>'
        .'<div class="form-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(linkto('contributors',['view'=>'directory'])).'">Clear</a></div></form></div>';
    $html.='<div class="ch109-count">'.number_format($total).' matching IDs. Click a column heading to sort, then click again to reverse.</div>';
    $html.=panel_start('Contributor ID and private contact reconciliation','No identities are generated from recording IDs. Completion applies to registered real contributors only.');
    $filters=['view'=>'directory','search'=>get_str('search'),'scope'=>$scope,'contact'=>$link,'progress'=>$progress,'qc_gap'=>get_str('qc_gap'),'status'=>$status];
    $heads='';foreach(ch115_columns() as $key=>$label)$heads.=ch111_header($key,$label,$sort,$filters);
    $html.='<div class="table-scroll"><table class="ch111-table"><thead><tr>'.$heads.'<th scope="col">Action</th></tr></thead><tbody>';
    foreach($shown as $r) {
        $pid=$r['participant_id'];$isReal=$r['contributor_type']==='real';
        $ms=(int)$r['usable_ms'];
        $statusText=$r['registered']?ucfirst((string)$r['status']):'Not in register';
        $html.='<tr><td><strong>'.h($pid).'</strong></td>'
          .'<td>'.h($r['source']).'</td><td>'.h(ucfirst($r['contributor_type'])).'</td>'
          .'<td>'.($r['name']!==''?h($r['name']):'<span class="ch109-muted">Not linked</span>').'</td>'
          .'<td class="ch109-contact">'.($r['phone']!==''?h($r['phone']):'<span class="ch109-muted">Not linked</span>').'</td>'
          .'<td>'.($r['district']!==''?h($r['district']):'—').'</td>'
          .'<td>'.h($statusText).'</td><td>'.(int)$r['n'].'</td>'
          .'<td>'.h(ch106_format_ms((int)$r['recorded_ms'])).' h'.($isReal&&$verified&&(int)$r['eligible_recorded_ms']>=CH109_TARGET_MS&&$ms<CH109_TARGET_MS?'<span class="ch143-received">Gold/Silver target short</span>':'').'</td>'
          .'<td>'.($isReal&&$verified?h(ch111_usable_text($ms)):'—').'</td>'
          .'<td>'.($isReal?ch111_remaining_text($ms,$verified):'—').'</td>'
          .'<td>'.($isReal?ch111_progress_bar($ms,$verified):'<span class="ch109-muted">Excluded / unverified</span>').'</td>'
          .'<td><a class="btn small outline" href="'.h($r['registered']?linkto('contributor',['id'=>$pid]):linkto('notifications',['search'=>$pid])).'">'.($r['registered']?'Recording details':'Find recordings').'</a></td></tr>';
    }
    if(!$shown) {
        $msg=$search!==''?'ID or contact not found in the synced contributor/recording cache with these filters. Check the original registration and next sync.':'No contributors match these filters.';
        $html.='<tr><td colspan="13" class="no-data">'.h($msg).'</td></tr>';
    }
    return $html.'</tbody></table></div>'.pagination($page,$total,$per,array_merge(['page'=>'contributors'],$filters,['sort'=>$sort])).'</section>';
}
