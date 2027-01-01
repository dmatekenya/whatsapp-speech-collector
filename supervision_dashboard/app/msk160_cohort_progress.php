<?php
declare(strict_types=1);
/**
 * Masakhane R160: Tier-3 cohort-by-supervisor reporting. READ ONLY.
 * Uses the frozen V1470 sample, verified V1494 recording-level memberships,
 * and confirmed local review acknowledgements by the actual assigned reviewer.
 * Does not modify sampling, allocations, reviews, sessions, settings or DB schema.
 */
function msk160_progress_fetch(int $batch): array {
    if ($batch <= 0) return [];
    return query("SELECT si.recording_id, si.supervisor_id, m.cohort_slug,
        s.display_name AS supervisor_name,
        CASE WHEN si.supervisor_id IS NOT NULL AND EXISTS (
          SELECT 1 FROM review_drafts d
          WHERE d.recording_id=si.recording_id AND d.reviewer_id=si.supervisor_id
          AND d.production_state='confirmed' AND d.decision IN ('accept','reject')
        ) THEN 1 ELSE 0 END AS confirmed_by_assignee
        FROM qc_sample_items_v1470 si
        LEFT JOIN msk_recording_cohorts_v1494 m ON m.recording_id=si.recording_id
        LEFT JOIN supervisors s ON s.id=si.supervisor_id
        WHERE si.batch_id=? ORDER BY si.recording_id, m.cohort_slug", [$batch])->fetchAll();
}
function msk160_progress_aggregate(array $records, array $catalog, array $roster): array {
    $byRecord=[];
    foreach ($records as $row) {
        $id=(int)($row['recording_id']??0);
        if ($id <= 0) continue;
        $sid=(int)($row['supervisor_id']??0);
        if (!isset($byRecord[$id])) {
            $byRecord[$id]=[
                'recording_id'=>$id,'supervisor_id'=>$sid,
                'supervisor_name'=>(string)($row['supervisor_name']??''),
                'confirmed'=>(int)($row['confirmed_by_assignee']??0)===1,
                'memberships'=>[],
            ];
        }
        $slug=(string)($row['cohort_slug']??'');
        if ($slug!=='') $byRecord[$id]['memberships'][$slug]=true;
        // Do not merge inconsistent duplicate sample assignment records.
        if ($byRecord[$id]['supervisor_id']!==$sid) $byRecord[$id]['assignment_conflict']=true;
    }
    $grouped=[];
    foreach ($catalog as $slug=>$meta) {
        $grouped[$slug]=[
            'name'=>(string)($meta['title']??$slug),'sampled'=>0,'assigned'=>0,
            'reviewed'=>0,'unallocated'=>0,'supervisors'=>[], 'recordings'=>[]
        ];
        foreach ($roster as $account) {
            $sid=(int)($account['id']??0);
            if ($sid>0) $grouped[$slug]['supervisors'][$sid]=[
                'name'=>(string)($account['display_name']??('Supervisor #'.$sid)),
                'assigned'=>0,'reviewed'=>0,'recordings'=>[]
            ];
        }
    }
    $unmapped=0;$ambiguous=0;$unknown=0;$assignmentConflicts=0;
    foreach ($byRecord as $record) {
        $memberships=array_keys($record['memberships']);
        if (!empty($record['assignment_conflict'])) {$assignmentConflicts++;continue;}
        if (count($memberships)===0) {$unmapped++;continue;}
        if (count($memberships)!==1) {$ambiguous++;continue;}
        $slug=$memberships[0];
        if (!isset($grouped[$slug])) {$unknown++;continue;}
        $entry=&$grouped[$slug];
        $entry['sampled']++;
        $sid=$record['supervisor_id'];
        $record['cohort_slug']=$slug;
        $entry['recordings'][]=$record;
        if ($sid>0) {
            $entry['assigned']++;
            if (!isset($entry['supervisors'][$sid])) $entry['supervisors'][$sid]=[
                'name'=>$record['supervisor_name']?:('Supervisor #'.$sid),
                'assigned'=>0,'reviewed'=>0,'recordings'=>[]
            ];
            $entry['supervisors'][$sid]['assigned']++;
            $entry['supervisors'][$sid]['recordings'][]=$record;
            if ($record['confirmed']) {
                $entry['reviewed']++;
                $entry['supervisors'][$sid]['reviewed']++;
            }
        } else $entry['unallocated']++;
        unset($entry);
    }
    $all=['name'=>'All verified cohorts','sampled'=>0,'assigned'=>0,'reviewed'=>0,'unallocated'=>0,
        'supervisors'=>[],'recordings'=>[]];
    foreach ($grouped as &$entry) {
        foreach (['sampled','assigned','reviewed','unallocated'] as $key)$all[$key]+=$entry[$key];
        array_push($all['recordings'],...$entry['recordings']);
        foreach ($entry['supervisors'] as $sid=>$s) {
            if (!isset($all['supervisors'][$sid])) $all['supervisors'][$sid]=[
                'name'=>$s['name'],'assigned'=>0,'reviewed'=>0,'recordings'=>[]
            ];
            $all['supervisors'][$sid]['assigned']+=$s['assigned'];
            $all['supervisors'][$sid]['reviewed']+=$s['reviewed'];
            array_push($all['supervisors'][$sid]['recordings'],...$s['recordings']);
        }
    }
    unset($entry);
    return ['cohorts'=>$grouped,'all'=>$all,'unmapped'=>$unmapped,'ambiguous'=>$ambiguous,
        'unknown'=>$unknown,'assignment_conflicts'=>$assignmentConflicts,'sample_size'=>count($byRecord)];
}
function msk160_progress_rate(int $reviewed,int $assigned): string {
    return $assigned>0?number_format(100*$reviewed/$assigned,1,'.','').'%':'0.0%';
}
function msk160_progress_url(string $cohort='all',int $sid=0,string $state='all',int $page=1): string {
    $args=['progress_cohort'=>$cohort];
    if($sid>0){$args['progress_supervisor']=$sid;$args['progress_state']=$state;}
    if($page>1)$args['progress_page']=$page;
    return linkto('qc_sampling',$args);
}
function msk160_progress_style(): string {
    return <<<'HTML'
<style>
.msk160-wrap{margin:16px 0 20px}.msk160-toolbar{display:flex;flex-wrap:wrap;align-items:end;justify-content:space-between;gap:12px;margin:0 0 18px}.msk160-toolbar label{display:grid;gap:5px;font-size:12px;font-weight:700}.msk160-toolbar select{border:1px solid #cbd5e1;border-radius:8px;min-width:200px;max-width:340px;padding:9px 12px;background:var(--panel,#fff);color:inherit}.msk160-toolbar form{display:flex;align-items:end;gap:8px;flex-wrap:wrap}.msk160-cards{display:grid;grid-template-columns:repeat(5,minmax(110px,1fr));gap:10px;margin-bottom:14px}.msk160-card{border:1px solid var(--line,#e3e8ef);border-radius:11px;background:var(--panel,#fff);padding:12px;min-width:0}.msk160-card>span{display:block;font-size:11px;opacity:.75;font-weight:650;margin-bottom:6px}.msk160-card>b{font-size:24px;font-variant-numeric:tabular-nums}.msk160-table{width:100%;border-collapse:collapse;min-width:760px}.msk160-table th,.msk160-table td{padding:11px 12px;border-bottom:1px solid var(--line,#e5e7eb);font-size:13px;text-align:left}.msk160-table th{font-size:11px;color:var(--muted,#677386);background:var(--surface,#f7f8fa);text-transform:uppercase;letter-spacing:.035em}.msk160-table tbody tr:hover{background:rgba(90,98,130,.055)}.msk160-table a{color:var(--primary,#6050d6);text-decoration:underline;text-underline-offset:2px}.msk160-progress{height:7px;background:#e9eaf3;border-radius:9px;overflow:hidden;min-width:96px}.msk160-progress>span{height:100%;display:block;background:#7660df;border-radius:9px}.msk160-progress>span[data-done="1"]{background:#1ca579}.msk160-percent{font-weight:700;font-variant-numeric:tabular-nums;margin:0 0 4px}.msk160-note{font-size:12px;color:var(--muted,#697386);margin:10px 0 0;line-height:1.5}.msk160-warning{padding:10px 12px;background:#fff7e7;color:#79500b;border:1px solid #ecd59e;border-radius:8px;margin:11px 0;font-size:12px}.msk160-details{margin:16px 0 0}.msk160-details .msk160-toolbar{margin:8px 0}.msk160-summary{margin-bottom:12px}.msk160-table .msk160-total{font-weight:750;background:var(--surface,#f6f6fb)}@media(max-width:870px){.msk160-cards{grid-template-columns:repeat(3,minmax(90px,1fr))}}@media(max-width:520px){.msk160-cards{grid-template-columns:repeat(2,minmax(90px,1fr))}.msk160-toolbar form{width:100%}.msk160-toolbar select{min-width:0;max-width:none;width:100%}.msk160-toolbar label{flex:1}}
</style>
HTML;
}
function msk160_progress_render(int $batch): string {
    // Called only by the authorized Tier-3 administrator view.
    $catalog=msk1494_catalog();
    $roster=msk1471_reviewer_accounts();
    $html=msk160_progress_style();
    $html.='<section class="panel msk160-wrap" id="cohort-review-progress"><div class="panel-head"><div><h2>Supervisor review progress by cohort</h2><p>Verified recording-level cohorts · confirmed Tier 3 decisions by the assigned supervisor</p></div></div>';
    if (!$catalog){
        return $html.'<div class="msk160-warning">No active verified cohort catalog is available. Reporting is withheld rather than guessing cohort assignments.</div></section>';
    }
    try {$data=msk160_progress_aggregate(msk160_progress_fetch($batch),$catalog,$roster);}
    catch (Throwable $e) {
        error_log('R160 cohort progress read failed: '.get_class($e).': '.$e->getMessage());
        return $html.'<div class="msk160-warning">Cohort progress could not be loaded. Review V1494 cohort membership and review confirmation tables. Existing sampling data is unchanged.</div></section>';
    }
    $incoming=$_GET['progress_cohort']??'all';
    $selected=is_string($incoming)&&($incoming==='all'||isset($catalog[$incoming]))?$incoming:'all';
    $current=$selected==='all'?$data['all']:$data['cohorts'][$selected];
    $html.='<div class="msk160-toolbar"><form action="index.php" method="get"><input type="hidden" name="page" value="qc_sampling"><label for="msk160-select">Cohort<select name="progress_cohort" id="msk160-select"><option value="all"'.($selected==='all'?' selected':'').'>All verified cohorts</option>';
    foreach($catalog as $slug=>$meta) $html.='<option value="'.h($slug).'"'.($selected===$slug?' selected':'').'>'.h($meta['title']??$slug).'</option>';
    $html.='</select></label><button class="btn primary" type="submit">View progress</button></form><span class="msk160-note">Sample batch #'.(int)$batch.' · read-only reporting</span></div>';
    $cards=[['Sampled',$current['sampled']],['Assigned',$current['assigned']],['Reviewed',$current['reviewed']],['Remaining',$current['assigned']-$current['reviewed']],['Unallocated',$current['unallocated']]];
    $html.='<div class="msk160-cards">';
    foreach($cards as [$label,$value])$html.='<div class="msk160-card"><span>'.h($label).'</span><b>'.number_format($value).'</b></div>';
    $html.='</div>';
    $notMapped=$data['unmapped']+$data['ambiguous']+$data['unknown']+$data['assignment_conflicts'];
    if($notMapped>0)$html.='<div class="msk160-warning">'.number_format($notMapped).' sampled recording(s) are excluded from cohort totals: '.(int)$data['unmapped'].' without membership, '.(int)$data['ambiguous'].' mapped to multiple cohorts, '.(int)$data['unknown'].' in an inactive or unknown cohort, and '.(int)$data['assignment_conflicts'].' conflicting sample assignments. No cohort identity was inferred.</div>';
    $html.='<div class="table-scroll"><table class="msk160-table"><thead><tr><th>Supervisor</th><th>Assigned</th><th>Reviewed</th><th>Remaining</th><th>Completion</th></tr></thead><tbody>';
    $sup=$current['supervisors'];
    uasort($sup,static fn($a,$b)=>strcasecmp($a['name'],$b['name']));
    foreach($sup as $sid=>$s){
        $n=(int)$s['assigned'];$done=(int)$s['reviewed'];$open=$n-$done;
        $pct=$n>0?100*$done/$n:0;
        $html.='<tr><td><a href="'.h(msk160_progress_url($selected,(int)$sid)).'">'.h($s['name']).'</a></td>'
          .'<td><a href="'.h(msk160_progress_url($selected,(int)$sid,'all')).'">'.number_format($n).'</a></td>'
          .'<td><a href="'.h(msk160_progress_url($selected,(int)$sid,'reviewed')).'">'.number_format($done).'</a></td>'
          .'<td><a href="'.h(msk160_progress_url($selected,(int)$sid,'remaining')).'">'.number_format($open).'</a></td>'
          .'<td><div class="msk160-percent">'.msk160_progress_rate($done,$n).'</div><div class="msk160-progress" aria-label="'.h(msk160_progress_rate($done,$n)).' complete"><span data-done="'.($n>0&&$n===$done?'1':'0').'" style="width:'.number_format($pct,2,'.','').'%"></span></div></td></tr>';
    }
    if (!$sup)$html.='<tr><td colspan="5">No approved supervisors are currently available.</td></tr>';
    $html.='<tr class="msk160-total"><td>Total assigned</td><td>'.number_format($current['assigned']).'</td><td>'.number_format($current['reviewed']).'</td><td>'.number_format($current['assigned']-$current['reviewed']).'</td><td>'.msk160_progress_rate($current['reviewed'],$current['assigned']).'</td></tr>';
    $html.='</tbody></table></div>';
    if($selected==='all') {
        $html.='<h3 style="margin:19px 0 8px">Progress by cohort</h3><div class="table-scroll"><table class="msk160-table"><thead><tr><th>Cohort</th><th>Sampled</th><th>Assigned</th><th>Reviewed</th><th>Remaining</th><th>Completion</th></tr></thead><tbody>';
        foreach($data['cohorts'] as $slug=>$c)$html.='<tr><td><a href="'.h(msk160_progress_url($slug)).'">'.h($c['name']).'</a></td><td>'.(int)$c['sampled'].'</td><td>'.(int)$c['assigned'].'</td><td>'.(int)$c['reviewed'].'</td><td>'.(int)($c['assigned']-$c['reviewed']).'</td><td>'.msk160_progress_rate($c['reviewed'],$c['assigned']).'</td></tr>';
        $html.='</tbody></table></div>';
    }
    $html.='<p class="msk160-note">Reviewed means a confirmed Accept/Reject submitted by the recording’s assigned supervisor. Pending, failed, flagged and admin-independent decisions do not count. A new cohort appears automatically in this filter when registered, but its recordings must have verified membership and a separate sample allocation.</p>';
    $sidRaw=$_GET['progress_supervisor']??null;
    $sid=is_scalar($sidRaw)&&preg_match('/^[1-9][0-9]*$/D',(string)$sidRaw)?(int)$sidRaw:0;
    if($sid>0&&isset($sup[$sid])){
        $state=$_GET['progress_state']??'all';
        if(!is_string($state)||!in_array($state,['all','reviewed','remaining'],true))$state='all';
        $items=$sup[$sid]['recordings'];
        if($state==='reviewed')$items=array_values(array_filter($items,static fn($r)=>$r['confirmed']));
        if($state==='remaining')$items=array_values(array_filter($items,static fn($r)=>!$r['confirmed']));
        usort($items,static fn($a,$b)=>$a['recording_id']<=>$b['recording_id']);
        $pageRaw=$_GET['progress_page']??1;
        $page=is_scalar($pageRaw)&&preg_match('/^[1-9][0-9]*$/D',(string)$pageRaw)?min(100000,(int)$pageRaw):1;
        $pageSize=30;$maxPage=max(1,(int)ceil(count($items)/$pageSize));$page=min($page,$maxPage);
        $detail=array_slice($items,($page-1)*$pageSize,$pageSize);
        $html.='<div class="msk160-details"><h3>Recording details · '.h($sup[$sid]['name']).'</h3><div class="msk160-toolbar"><span class="msk160-note">'.number_format(count($items)).' recording(s) · '.h(ucfirst($state)).'</span><div>';
        foreach(['all'=>'All','reviewed'=>'Reviewed','remaining'=>'Remaining'] as $key=>$label)$html.='<a class="btn small outline" style="margin-right:5px" href="'.h(msk160_progress_url($selected,$sid,$key)).'">'.h($label).'</a>';
        $html.='</div></div><div class="table-scroll"><table class="msk160-table"><thead><tr><th>Recording</th><th>Cohort</th><th>Assigned supervisor</th><th>Review status</th><th>Open</th></tr></thead><tbody>';
        foreach($detail as $r)$html.='<tr><td>#'.(int)$r['recording_id'].'</td><td>'.h($data['cohorts'][$r['cohort_slug']]['name']??$r['cohort_slug']).'</td><td>'.h($sup[$sid]['name']).'</td><td>'.($r['confirmed']?'Confirmed':'Remaining').'</td><td><a href="'.h(linkto('voice',['id'=>$r['recording_id']])).'">View recording</a></td></tr>';
        if(!$detail)$html.='<tr><td colspan="5">No recordings in this selection.</td></tr>';
        $html.='</tbody></table></div><div class="msk160-toolbar" style="margin-top:12px"><span>Page '.$page.' of '.$maxPage.'</span><div>';
        if($page>1)$html.='<a class="btn small outline" href="'.h(msk160_progress_url($selected,$sid,$state,$page-1)).'">Previous</a> ';
        if($page<$maxPage)$html.='<a class="btn small outline" href="'.h(msk160_progress_url($selected,$sid,$state,$page+1)).'">Next</a>';
        $html.='</div></div></div>';
    }
    return $html.'</section>';
}
