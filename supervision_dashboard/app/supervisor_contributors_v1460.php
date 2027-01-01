<?php
declare(strict_types=1);
/**
 * V1460 complete read-only supervisor contributor summary and near-ID identity.
 * No contact data written to the database or website. This file is included
 * by current, fully replaced app/pages.php and contributor_management_v115.php.
 */
function msk1460_is_supervisor(array $u): bool {
    return (string)($u['role']??'')==='supervisor' && (int)($u['id']??0)>0;
}
function msk1460_authorized(array $u,string $pid): bool {
    if (!preg_match('/^P[0-9]{4,8}$/D',$pid)) return false;
    if (($u['role']??'')==='admin') return true;
    if (!msk1460_is_supervisor($u)) return false;
    if(msk1470_active_batch_id()>0 && !msk1471_is_eligible($u)) return false;
    static $scopes=[];
    $id=(int)$u['id'];
    if (!array_key_exists($id,$scopes)) {
        $scopes[$id]=[];
        $batch=msk1470_active_batch_id();
        $sql=$batch?'SELECT DISTINCT participant_id FROM qc_sample_items_v1470 WHERE batch_id=? AND supervisor_id=?':'SELECT participant_id FROM supervisor_assignments WHERE supervisor_id=?';
        $args=$batch?[$batch,$id]:[$id];
        foreach (query($sql,$args)->fetchAll() as $row) {
            $p=strtoupper(trim((string)($row['participant_id']??'')));
            if (preg_match('/^P[0-9]{4,8}$/D',$p)) $scopes[$id][$p]=true;
        }
    }
    return isset($scopes[$id][$pid]);
}
function msk1460_contact(array $u,string $pid): array {
    $out=['name'=>'Not linked','phone'=>'Not linked','district'=>'Not recorded','first_language'=>'Not recorded'];
    if (!msk1460_authorized($u,$pid)) return $out;
    if (!headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }
    // Same exact-ID conflict-aware private contact source as the admin directory.
    if (function_exists('ch109_contacts')) {
        // Read the private contact registry once per HTTP request, even for large lists.
        static $contactsCache=null;
        if ($contactsCache===null) $contactsCache=ch109_contacts();
        $contacts=$contactsCache;
        $entry=($contacts['map']??[])[$pid]??null;
        if (is_array($entry)) {
            foreach (['name','phone','district'] as $key) {
                $v=trim((string)($entry[$key]??''));
                if ($v!=='') $out[$key]=$v;
            }
        } elseif (function_exists('msk1455_verified_contact') && function_exists('msk1455_primary_csv_has_id') && !msk1455_primary_csv_has_id($pid)) {
            // Never override a conflicting/ambiguous primary registration record.
            $verified=msk1455_verified_contact($pid);
            if (is_array($verified)) {
                foreach (['name','phone'] as $key) {
                    $v=trim((string)($verified[$key]??''));
                    if ($v!=='') $out[$key]=$v;
                }
            }
        }
    }
    if (function_exists('msk138_contributor_attributes')) {
        $attributes=msk138_contributor_attributes($pid);
        foreach (['district','first_language'] as $key) {
            $v=trim((string)($attributes[$key]??''));
            if ($v!=='' && $v!=='Not recorded') $out[$key]=$v;
        }
    }
    return $out;
}
function msk1460_identity_card(array $u,string $pid): string {
    if (!msk1460_authorized($u,$pid)) return '';
    $c=msk1460_contact($u,$pid);
    $link=linkto('contributor',['id'=>$pid]);
    $out='<div class="metric-card msk1460-id-card" role="group" aria-label="Contributor identity">'
        .'<div class="metric-label">Contributor ID</div>'
        .'<div class="metric-value"><a href="'.h($link).'">'.h($pid).'</a></div>';
    foreach (['name'=>'Name','phone'=>'Phone','district'=>'District','first_language'=>'First language'] as $key=>$label) {
        $out.='<div class="msk1460-id-field"><span>'.h($label).'</span><strong>'.h($c[$key]).'</strong></div>';
    }
    return $out.'</div>';
}
function msk1460_profile_header(array $u,string $pid): string {
    if (!msk1460_authorized($u,$pid)) return '';
    $c=msk1460_contact($u,$pid);
    $out='<section class="panel msk1460-profile-top" aria-label="Contributor details"><div class="msk1460-profile-head"><strong>'.h($pid).'</strong><span>Contributor details</span></div><dl>';
    foreach (['name'=>'Name','phone'=>'Phone number','district'=>'District','first_language'=>'First language'] as $key=>$label) {
        $out.='<div><dt>'.h($label).'</dt><dd>'.h($c[$key]).'</dd></div>';
    }
    return $out.'</dl></section>';
}
function msk1460_mobile_label(array $u,string $pid): string {
    if (!msk1460_authorized($u,$pid)) return '';
    $contact=msk1460_contact($u,$pid);
    if ($contact['name']==='Not linked') return '';
    return '<span class="msk1460-mini-label">'.h($contact['name']).'</span>';
}
function msk1460_supervisor_nav(): string {
    return '<nav class="ch109-tabs" aria-label="Contributor navigation">'
      .'<a class="btn outline" href="'.h(linkto('contributors')).'">Contributor hours</a>'
      .'<a class="btn primary" aria-current="page" href="'.h(linkto('contributors',['view'=>'supervisor'])).'">Supervisor Contributor Summary</a>'
      .'</nav>';
}
function msk1460_sort_link(string $key,string $title,string $current,array $params): string {
    $asc=$key.'_asc';$desc=$key.'_desc';$active=$current===$asc?'ascending':($current===$desc?'descending':'');
    $next=$active==='ascending'?$desc:$asc;
    $url=linkto('contributors',array_merge($params,['view'=>'supervisor','sort'=>$next,'p'=>1]));
    return '<th'.($active!==''?' aria-sort="'.$active.'"':'').'><a class="ch111-sortlink" href="'.h($url).'">'.h($title)
        .' <span aria-hidden="true">'.($active==='ascending'?'▲':($active==='descending'?'▼':'↕')).'</span></a></th>';
}
function msk1460_supervisor_directory(array $u): string {
    if (!msk1460_is_supervisor($u) ||
        (msk1470_active_batch_id()>0 && !msk1471_is_eligible($u))) {
        http_response_code(403);
        return page_top('Access restricted','Only approved, allocated supervisors can see assigned contributor details.');
    }
    if (!headers_sent()) {
        header('Cache-Control: private, no-store, max-age=0');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow');
    }
    $batch=msk1470_active_batch_id();
    $assignmentWhere=$batch?' WHERE EXISTS (SELECT 1 FROM qc_sample_items_v1470 si WHERE si.batch_id='.(int)$batch.' AND si.supervisor_id=? AND si.participant_id=c.participant_id)':' WHERE EXISTS (SELECT 1 FROM supervisor_assignments sa WHERE sa.supervisor_id=? AND sa.participant_id=c.participant_id)';
    $assignmentArgs=[(int)$u['id']];
    $rows=query('SELECT c.participant_id,c.status,c.contributor_type,COALESCE(stats.n,0) AS n,'
        .'COALESCE(stats.recorded_ms,0) AS recorded_ms,COALESCE(stats.usable_ms,0) AS usable_ms,stats.newest'
        .ch109_from_sql().$assignmentWhere
        .' ORDER BY c.participant_id ASC',$assignmentArgs)->fetchAll();
    $verified=ch109_verified();$totalAssigned=count($rows);$real=0;$completed=0;
    $safe=[];
    foreach ($rows as $r) {
        $pid=strtoupper(trim((string)($r['participant_id']??'')));
        if (!msk1460_authorized($u,$pid)) continue;
        $r['participant_id']=$pid;
        $r['contact']=msk1460_contact($u,$pid);
        $isReal=strtolower((string)$r['contributor_type'])==='real';
        if ($isReal) {
            $real++;
            if ($verified && (int)$r['usable_ms']>=CH109_TARGET_MS) $completed++;
        }
        $safe[]=$r;
    }
    $search=trim(get_str('search'));
    if (strlen($search)>120) $search=substr($search,0,120);
    $status=get_str('status');if(!in_array($status,['','active','withdrawn'],true))$status='';
    $progress=get_str('progress','all');if(!in_array($progress,['all','completed','incomplete'],true))$progress='all';
    $sort=get_str('sort','id_asc');
    $columns=['id'=>'Contributor ID','name'=>'Name','phone'=>'Phone number','district'=>'District','first_language'=>'First language','voices'=>'Recordings','usable'=>'Usable (h)','remaining'=>'Remaining (h)','progress_pct'=>'Progress'];
    if(!preg_match('/^(id|name|phone|district|first_language|voices|usable|remaining|progress_pct)_(asc|desc)$/D',$sort))$sort='id_asc';
    $filtered=[];
    foreach ($safe as $r) {
        $c=$r['contact'];$realRow=strtolower((string)$r['contributor_type'])==='real';$ms=(int)$r['usable_ms'];
        if ($status!=='' && strtolower((string)$r['status'])!==$status) continue;
        if ($progress==='completed' && (!$realRow || !$verified || $ms<CH109_TARGET_MS))continue;
        if ($progress==='incomplete' && (!$realRow || !$verified || $ms>=CH109_TARGET_MS))continue;
        if ($search!=='' && !str_contains(ch109_fold($r['participant_id'].' '.$c['name'].' '.$c['phone'].' '.$c['district'].' '.$c['first_language']),ch109_fold($search)))continue;
        $filtered[]=$r;
    }
    [$key,$dir]=explode('_',$sort,2);$descending=$dir==='desc';
    usort($filtered,static function($a,$b)use($key,$descending){
        if ($key==='voices')$cmp=(int)$a['n']<=>(int)$b['n'];
        elseif($key==='usable'||$key==='progress_pct')$cmp=(int)$a['usable_ms']<=>(int)$b['usable_ms'];
        elseif($key==='remaining')$cmp=max(0,CH109_TARGET_MS-(int)$a['usable_ms'])<=>max(0,CH109_TARGET_MS-(int)$b['usable_ms']);
        elseif($key==='id')$cmp=strcasecmp($a['participant_id'],$b['participant_id']);
        else $cmp=strcasecmp((string)$a['contact'][$key],(string)$b['contact'][$key]);
        if($descending)$cmp=-$cmp;
        return $cmp?:strcasecmp($a['participant_id'],$b['participant_id']);
    });
    $total=count($filtered);$per=25;$last=max(1,(int)ceil($total/$per));
    $p=min($last,max(1,(int)($_GET['p']??1)));$shown=array_slice($filtered,($p-1)*$per,$per);
    $params=['view'=>'supervisor','search'=>$search,'status'=>$status,'progress'=>$progress];
    $html=page_top('Supervisor Contributor Summary','Assigned contributor contacts and recording progress.','PRODUCTION · SUPERVISION')
        .ch106_styles().ch109_styles().ch111_styles().msk1460_supervisor_nav();
    $html.='<div class="metrics four">'
        .box_metric('Assigned contributors',(string)$totalAssigned,'Based on your active contributor assignments')
        .box_metric('Real contributors',(string)$real,'Assigned production contributors')
        .box_metric('Completed usable hour',$verified?(string)$completed:'—','Exact Gold/Silver final-QC duration')
        .box_metric('Still below target',$verified?(string)max(0,$real-$completed):'—','Final QC pending or below one hour')
        .'</div>';
    $html.='<div class="panel filters"><form method="get" class="filter-grid">'
        .'<input type="hidden" name="page" value="contributors"><input type="hidden" name="view" value="supervisor">'
        .'<label>Search ID, name or phone<input type="search" name="search" value="'.h($search).'" placeholder="Search assigned contributors"></label>'
        .'<label>Status<select name="status">'.select_options([''=>'All statuses','active'=>'Active','withdrawn'=>'Withdrawn'],$status).'</select></label>'
        .'<label>Completion<select name="progress">'.select_options(['all'=>'All progress','completed'=>'Completed','incomplete'=>'Not completed'],$progress).'</select></label>'
        .'<div class="form-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(linkto('contributors',['view'=>'supervisor'])).'">Clear</a></div>'
        .'</form></div>';
    $html.='<p class="ch109-count">'.number_format($total).' matching assigned contributor(s).</p>';
    $html.=panel_start('Assigned contributor directory','Names and contacts are linked only by verified contributor ID.');
    $html.='<div class="table-scroll msk1460-table-scroll"><table class="ch111-table msk1460-directory"><thead><tr>';
    foreach($columns as $k=>$label)$html.=msk1460_sort_link($k,$label,$sort,$params);
    $html.='<th>Status</th><th>View</th></tr></thead><tbody>';
    foreach ($shown as $r) {
        $pid=(string)$r['participant_id'];$c=$r['contact'];$ms=(int)$r['usable_ms'];$isReal=strtolower((string)$r['contributor_type'])==='real';
        $html.='<tr><td><a href="'.h(linkto('contributor',['id'=>$pid])).'"><strong>'.h($pid).'</strong></a></td>';
        foreach(['name','phone','district','first_language'] as $k)$html.='<td>'.h($c[$k]).'</td>';
        $html.='<td>'.(int)$r['n'].'</td><td>'.($isReal&&$verified?h(ch111_usable_text($ms)):'—').'</td>'
          .'<td>'.($isReal?ch111_remaining_text($ms,$verified):'—').'</td>'
          .'<td>'.($isReal?ch111_progress_bar($ms,$verified):'Excluded').'</td>'
          .'<td>'.h(ucfirst((string)$r['status'])).'</td><td><a class="btn outline small" href="'.h(linkto('contributor',['id'=>$pid])).'">Details</a></td></tr>';
    }
    if(!$shown)$html.='<tr><td colspan="11" class="no-data">No assigned contributors match these filters.</td></tr>';
    $html.='</tbody></table></div>'.pagination($p,$total,$per,array_merge(['page'=>'contributors'],$params,['sort'=>$sort])).'</section>';
    return $html;
}
