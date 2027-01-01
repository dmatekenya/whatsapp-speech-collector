<?php
declare(strict_types=1);
/**
 * Masakhane R161: Tier-3 cohort-by-supervisor reporting. READ ONLY.
 * Uses the frozen V1470 sample, verified V1494 recording-level memberships,
 * and confirmed local review acknowledgements by the actual assigned reviewer.
 * Does not modify sampling, allocations, reviews, sessions, settings or DB schema.
 */
function msk161_progress_fetch(int $batch): array {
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
function msk161_progress_aggregate(array $records, array $catalog, array $roster): array {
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
        'unknown'=>$unknown,'assignment_conflicts'=>$assignmentConflicts,'sample_size'=>count($byRecord),'sample_assigned'=>count(array_filter($byRecord,static fn($r)=>$r['supervisor_id']>0))];
}
function msk161_progress_rate(int $reviewed,int $assigned): string {
    return $assigned>0?number_format(100*$reviewed/$assigned,1,'.','').'%':'0.0%';
}
function msk161_progress_url(string $cohort='all',int $sid=0,string $state='all',int $page=1): string {
    $args=['progress_cohort'=>$cohort];
    if($sid>0){$args['progress_supervisor']=$sid;$args['progress_state']=$state;}
    if($page>1)$args['progress_page']=$page;
    return linkto('qc_sampling',$args).($sid>0?'#msk161-recording-details':'#cohort-review-progress');
}
/** Complete R161 presentation: no writes to review, assignment or cohort tables. */
function msk161_progress_style(): string {
return <<<'HTML'
<style id="msk161-style">
.msk161-report{margin:16px 0 22px!important;padding:0!important;border:1px solid var(--line,#e5e7eb)!important;border-radius:12px!important;background:var(--panel,#fff)!important;overflow:visible!important;box-shadow:0 2px 8px rgba(25,35,55,.035)}
.msk161-report *{box-sizing:border-box}
.msk161-head{padding:22px 24px 18px;border-bottom:1px solid var(--line,#edf0f4);display:flex;align-items:flex-start;justify-content:space-between;gap:18px;flex-wrap:wrap}
.msk161-titleblock{min-width:260px;flex:1}
.msk161-eyebrow{display:block;color:#7461c4;font-size:11px;font-weight:750;text-transform:uppercase;letter-spacing:.085em;margin-bottom:7px}
.msk161-head h2{font-size:20px!important;font-weight:750!important;line-height:1.25!important;letter-spacing:-.025em!important;margin:0 0 5px!important;color:var(--text,#1e2a3b)!important}
.msk161-subtitle{font-size:13px!important;color:var(--muted,#6b7280)!important;margin:0!important;line-height:1.55!important}
.msk161-filters{display:flex;align-items:flex-end;gap:9px;flex-wrap:wrap;margin:0!important}
.msk161-filters label{display:flex;flex-direction:column;gap:5px;font-size:11px;font-weight:750;color:var(--muted,#5d6678)}
.msk161-filters select{border-radius:7px!important;border:1px solid #cbd1db!important;height:36px!important;min-width:178px!important;max-width:275px!important;padding:0 34px 0 10px!important;background:var(--panel,#fff)!important;color:var(--text,#192536)!important;font-size:13px!important}
.msk161-filters button{height:36px!important;padding:0 15px!important;font-size:12px!important;font-weight:700!important;border-radius:7px!important;background:#6854c7!important;color:#fff!important;cursor:pointer}
.msk161-body{padding:20px 24px 21px}
.msk161-scope{display:flex;align-items:center;gap:9px;flex-wrap:wrap;margin-bottom:18px;font-size:12px;color:var(--muted,#6b7280)}
.msk161-scope-label{font-weight:750!important;background:#f1eefb;color:#6552bd;border:1px solid #e8e2fa;padding:5px 9px;border-radius:6px}
.msk161-dot{opacity:.35}
.msk161-help{display:inline-flex;position:relative;vertical-align:middle;margin-left:2px}
.msk161-help summary{display:inline-grid;place-items:center;width:18px;height:18px;border-radius:50%;border:1px solid #adb4c5;cursor:pointer;list-style:none;font-size:11px;font-weight:800;color:#6d7584}
.msk161-help summary::-webkit-details-marker{display:none}
.msk161-help summary:focus-visible{outline:2px solid #7564dd;outline-offset:2px}
.msk161-help div{position:absolute;top:calc(100% + 7px);left:-8px;z-index:100;max-width:min(420px,calc(100vw - 48px));min-width:255px;border:1px solid #dfe3eb;background:var(--panel,#fff);color:var(--text,#243145);padding:12px;border-radius:9px;box-shadow:0 12px 30px #0002;font-size:12px;line-height:1.5;font-weight:400}
.msk161-metrics{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:0 0 22px}
.msk161-metric{border:1px solid var(--line,#e7e9f0);border-radius:9px;padding:15px 17px 14px;min-width:0;background:var(--panel,#fff)}
.msk161-metric span{display:block;color:var(--muted,#667085);font-size:12px;font-weight:600;line-height:1.45}
.msk161-metric strong{display:block;color:var(--text,#18283c);font-size:27px;font-weight:760;line-height:1.45;font-variant-numeric:tabular-nums;letter-spacing:-.025em}
.msk161-metric small{display:block;color:var(--muted,#6f7889);font-size:11px;margin-top:2px;line-height:1.35}
.msk161-metric[data-kind="remaining"] strong{color:#b86a17}
.msk161-metric[data-kind="progress"] strong{color:#5f53c6}
.msk161-blockhead{display:flex;align-items:center;justify-content:space-between;gap:9px;flex-wrap:wrap;margin:0 0 10px}
.msk161-blockhead h3{font-size:14px!important;font-weight:750!important;margin:0!important;color:var(--text,#1b2a40)!important}
.msk161-caption{font-size:12px;color:var(--muted,#6b7280)}
.msk161-scroll{width:100%;max-width:100%;overflow-x:auto;border:1px solid var(--line,#e8eaf0);border-radius:9px}
.msk161-table{width:100%!important;min-width:700px!important;border-collapse:collapse!important;table-layout:fixed!important;border:0!important;margin:0!important}
.msk161-table th,.msk161-table td{border:0!important;border-bottom:1px solid var(--line,#eef0f4)!important;vertical-align:middle!important;padding:13px 16px!important;background:transparent!important;font-size:13px!important;text-align:left!important;line-height:1.4!important;white-space:normal!important}
.msk161-table th{background:var(--surface,#f8f9fc)!important;color:var(--muted,#677184)!important;font-size:11px!important;text-transform:none!important;font-weight:750!important;letter-spacing:.015em!important}
.msk161-table tbody tr:last-child td{border-bottom:0!important}
.msk161-table tbody tr:not(.msk161-total):hover{background:rgba(102,88,196,.045)}
.msk161-table a{color:#6250bb!important;font-weight:700!important;text-decoration:none!important;text-underline-offset:3px}
.msk161-table a:hover{text-decoration:underline!important}
.msk161-num{font-variant-numeric:tabular-nums;font-weight:700!important;white-space:nowrap!important}
.msk161-owner{display:inline-flex;gap:10px;align-items:center}
.msk161-avatar{display:inline-grid;place-items:center;flex:none;width:29px;height:29px;border-radius:50%;background:#eae6fb;color:#594ca9;font-size:11px;font-weight:800}
.msk161-barlabel{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:7px;font-variant-numeric:tabular-nums;font-size:12px;font-weight:800;color:var(--text,#273244)}
.msk161-track{height:7px;background:#e9e9f1;border-radius:999px;overflow:hidden;width:100%;min-width:105px}
.msk161-fill{display:block;height:100%;background:#7562d6;border-radius:999px}
.msk161-fill[data-complete="yes"]{background:#22a582}
.msk161-total{background:var(--surface,#f8f9fc)!important;font-weight:750!important}
.msk161-total td{background:var(--surface,#f8f9fc)!important}
.msk161-note{color:var(--muted,#667085);font-size:12px;margin:12px 0 0;line-height:1.55}
.msk161-warning{border:1px solid #eddaa9;background:#fff9ed;color:#805c1d;border-radius:8px;margin:13px 0;padding:11px 12px;font-size:12px;line-height:1.5}
.msk161-secondary{margin-top:22px}
.msk161-secondary h3{font-size:14px!important;margin:0 0 10px!important}
.msk161-details{margin:18px 0 0;border-top:1px solid var(--line,#e6e9f1);padding-top:17px}
.msk161-details nav{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:12px}
.msk161-details nav a{padding:7px 11px;border:1px solid #dadce7;border-radius:7px;text-decoration:none!important;color:var(--text,#30394a)!important;font-size:12px;font-weight:700}
.msk161-details nav a[aria-current="true"]{background:#f0eefb;color:#594bb4!important;border-color:#c7bff1}
.msk161-pagination{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:12px;font-size:12px}
.msk161-pagination a{font-weight:700!important;color:#6753c7!important;text-decoration:none!important}
.msk161-allocation-settings{background:var(--panel,#fff);border:1px solid var(--line,#e4e7ee);border-radius:11px;margin:18px 0;overflow:visible}
.msk161-allocation-settings>summary{padding:17px 20px;cursor:pointer;display:flex;align-items:center;gap:11px;list-style:none;min-height:58px;color:var(--text,#243247);font-size:14px;font-weight:760}
.msk161-allocation-settings>summary::-webkit-details-marker{display:none}
.msk161-allocation-settings>summary:focus-visible{outline:2px solid #715bd4;outline-offset:2px}
.msk161-chevron{display:inline-flex;align-items:center;justify-content:center;color:#697386;transition:transform .17s;font-size:16px;flex:none}
.msk161-allocation-settings[open] .msk161-chevron{transform:rotate(90deg)}
.msk161-summary-meta{margin-left:auto;color:var(--muted,#6d7482);font-size:12px;font-weight:500}
.msk161-allocation-inner{padding:0 18px 18px;border-top:1px solid var(--line,#e9ebf1)}
.msk161-allocation-hint{font-size:12px;padding:12px 3px;color:var(--muted,#5d6778);line-height:1.5}
.msk161-allocation-inner>.panel{margin:0!important;border:0!important;box-shadow:none!important;padding:0!important}
.msk161-allocation-inner>.panel>.panel-head{padding:14px 0!important}
.msk161-allocation-inner table{border-collapse:collapse!important;width:100%!important;min-width:590px}
.msk161-allocation-inner table th,.msk161-allocation-inner table td{padding:12px 14px!important;border-bottom:1px solid var(--line,#e8ebf2)!important;vertical-align:middle!important;white-space:normal!important}
.msk161-allocation-inner table input[type=number]{width:110px!important;max-width:100%!important;padding:8px 9px!important;border-radius:7px!important}
.msk161-allocation-inner table td>strong,.msk161-allocation-inner table td>small,.msk161-allocation-inner table td>b{display:block!important;margin:0 0 3px}
.msk161-allocation-inner table td.msk161-two-values>div{display:flex;flex-direction:column;gap:3px;font-variant-numeric:tabular-nums}
.msk161-allocation-inner table td.msk161-two-values small{display:block;color:var(--muted,#667085);font-size:11px}
.msk161-allocation-inner table.msk161-allocation-only th:nth-child(n+4),.msk161-allocation-inner table.msk161-allocation-only td:nth-child(n+4){display:none!important}
.msk161-allocation-inner .msk161-legacy-duplicate{display:none!important}
.msk161-allocation-inner .msk161-legacy-hidden{display:none!important}
@media(max-width:900px){.msk161-metrics{grid-template-columns:repeat(2,minmax(0,1fr))}.msk161-head{padding:19px}.msk161-body{padding:16px}}
@media(max-width:560px){.msk161-metrics{gap:8px}.msk161-metric{padding:12px}.msk161-metric strong{font-size:23px}.msk161-report .msk161-table{min-width:630px!important}.msk161-head{padding:14px}.msk161-body{padding:13px}.msk161-filters{width:100%}.msk161-filters label{flex:1}.msk161-filters select{min-width:0!important;width:100%!important}.msk161-summary-meta{font-size:11px}.msk161-allocation-settings>summary{padding:14px}}
</style>
HTML;
}
/** Presentation-only enhancement: groups the old allocation panel without changing its form, fields or POST target. */
function msk161_allocation_script(): string {
return <<<'HTML'
<script id="msk161-allocation-script">
(function () {
  'use strict';
  function init() {
    const report = document.getElementById('cohort-review-progress');
    if (!report || document.getElementById('msk161-allocation-settings')) return;
    const panels = document.querySelectorAll('section.panel,div.panel');
    let legacy = null;
    for (const candidate of panels) {
      if (candidate === report || report.contains(candidate)) continue;
      if (!(report.compareDocumentPosition(candidate) & Node.DOCUMENT_POSITION_FOLLOWING)) continue;
      const heading = candidate.querySelector('h2,h3');
      if (heading && /allocate sample by recording percentage/i.test(heading.textContent || '')) {
        legacy = candidate; break;
      }
    }
    if (!legacy) return;
    const box = document.createElement('details');
    box.id = 'msk161-allocation-settings';
    box.className = 'msk161-allocation-settings';
    const summary = document.createElement('summary');
    const chevron = document.createElement('span'); chevron.className='msk161-chevron'; chevron.textContent='\u25b8';
    const title = document.createElement('span'); title.textContent='Allocation settings · Entire active sample';
    const meta = document.createElement('span'); meta.className='msk161-summary-meta'; meta.textContent='Expand to manage percentages';
    summary.append(chevron,title,meta);
    const body = document.createElement('div'); body.className='msk161-allocation-inner';
    const hint = document.createElement('p');hint.className='msk161-allocation-hint';
    hint.textContent='These settings apply to the entire frozen Tier 3 sample, not only the cohort selected above. The confirmed-review progress report is shown above.';
    body.appendChild(hint);
    legacy.parentNode.insertBefore(box,legacy);
    body.appendChild(legacy);
    box.append(summary,body);
    if (location.hash === '#msk161-allocation-settings') box.open=true;
    const tbl = [...legacy.querySelectorAll('table')].find(t => {
      const h=[...t.querySelectorAll('thead th')].map(x=>(x.textContent||'').toLowerCase());
      return h.length>=5 && h.some(x=>x.includes('share of sample')) && h.some(x=>x.includes('reviewed'));
    });
    if(tbl) {
      // Only the allocation inputs and assignment quotas belong in this editor.
      // Reviewer completion lives in the cohort report above, with consistent definitions.
      tbl.classList.add('msk161-allocation-only');
    }
    // Hide the legacy inline summary only when its complete text is recognizable;
    // do not remove links, inputs, or other controls.
    const elements = [...legacy.querySelectorAll('p,div,small,h3,h4')];
    for (const el of elements) {
      if(el.querySelector('a,input,button,table,form')) continue;
      const t=(el.textContent||'').trim();
      if(t.length<240 && /^Supervisor review progress\s*\d+\s*\/\s*\d+\s*assigned recordings reviewed\s*\d+\s*remaining/i.test(t)) {
        el.classList.add('msk161-legacy-duplicate');
      }
    }
  }
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',init,{once:true});
  else init();
})();
</script>
HTML;
}
function msk161_progress_render(int $batch): string {
    $catalog=msk1494_catalog();
    $roster=msk1471_reviewer_accounts();
    $html=msk161_progress_style();
    $html.='<section class="panel msk161-report" id="cohort-review-progress" aria-label="Supervisor review progress by cohort">';
    $html.='<div class="msk161-head"><div class="msk161-titleblock"><span class="msk161-eyebrow">Tier 3 quality control</span><h2>Supervisor review progress</h2><p class="msk161-subtitle">Track assigned and confirmed reviews for each cohort.</p></div>';
    if (!$catalog) {
        return $html.'</div><div class="msk161-body"><div class="msk161-warning">No verified cohorts are available. Reporting is withheld rather than guessing cohort assignments.</div></div></section>'.msk161_allocation_script();
    }
    try { $data=msk161_progress_aggregate(msk161_progress_fetch($batch),$catalog,$roster); }
    catch (Throwable $e) {
        error_log('R161 cohort progress read failed: '.get_class($e).': '.$e->getMessage());
        return $html.'</div><div class="msk161-body"><div class="msk161-warning">Cohort progress could not be loaded. Verify cohort membership and review confirmation tables. Existing sampling data is unchanged.</div></div></section>'.msk161_allocation_script();
    }
    $incoming=$_GET['progress_cohort']??'all';
    $selected=is_string($incoming)&&($incoming==='all'||isset($catalog[$incoming]))?$incoming:'all';
    $current=$selected==='all'?$data['all']:$data['cohorts'][$selected];
    $selectedName=$current['name'];
    $html.='<form method="get" action="index.php#cohort-review-progress" class="msk161-filters"><input type="hidden" name="page" value="qc_sampling"><label for="msk161-cohort">Cohort<select name="progress_cohort" id="msk161-cohort"><option value="all"'.($selected==='all'?' selected':'').'>All verified cohorts</option>';
    foreach ($catalog as $slug=>$meta) $html.='<option value="'.h((string)$slug).'"'.($selected===$slug?' selected':'').'>'.h((string)($meta['title']??$slug)).'</option>';
    $html.='</select></label><button type="submit" class="btn primary">View progress</button></form></div>';
    $n=(int)$current['assigned']; $done=(int)$current['reviewed']; $remain=max(0,$n-$done);
    $pct=$n>0?100*$done/$n:0;
    $html.='<div class="msk161-body"><div class="msk161-scope"><span class="msk161-scope-label">'.h((string)$selectedName).'</span>';
    $html.='<span>'.number_format($current['sampled']).' sampled · '.number_format($data['sample_size']).' in the full sample</span><span class="msk161-dot">·</span><span>Batch #'.(int)$batch.'</span>';
    $html.='<details class="msk161-help"><summary aria-label="How progress is calculated">?</summary><div>Reviewed counts only confirmed Accept/Reject decisions submitted by the supervisor assigned to the recording. Historical QC status, flags, unconfirmed submissions and admin-independent decisions are not counted. Cohort membership must be verified.</div></details></div>';
    $html.='<div class="msk161-metrics">';
    foreach ([['assigned','Assigned',number_format($n),'Assigned to a supervisor'],['reviewed','Reviewed',number_format($done),'Confirmed by assigned supervisor'],['remaining','Remaining',number_format($remain),'Assigned, not yet confirmed'],['progress','Completion',msk161_progress_rate($done,$n),'Of assigned recordings']] as $item) {
        $html.='<div class="msk161-metric" data-kind="'.$item[0].'"><span>'.h($item[1]).'</span><strong>'.h($item[2]).'</strong><small>'.h($item[3]).'</small></div>';
    }
    $html.='</div>';
    $html.='<div class="msk161-blockhead"><h3>Progress by supervisor</h3><span class="msk161-caption">Select a number to see its recordings</span></div>';
    $html.='<div class="msk161-scroll"><table class="msk161-table" aria-label="Supervisor review completion"><colgroup><col style="width:30%"><col style="width:14%"><col style="width:14%"><col style="width:14%"><col style="width:28%"></colgroup><thead><tr><th scope="col">Supervisor</th><th scope="col">Assigned</th><th scope="col">Reviewed</th><th scope="col">Remaining</th><th scope="col">Completion</th></tr></thead><tbody>';
    $sup=$current['supervisors'];
    uasort($sup,static fn($a,$b)=>strcasecmp($a['name'],$b['name']));
    foreach($sup as $sid=>$s){
        $sn=(int)$s['assigned'];$sd=(int)$s['reviewed'];$sr=max(0,$sn-$sd);$sp=$sn>0?100*$sd/$sn:0;
        $name=(string)$s['name'];$initial=function_exists('mb_substr')?mb_substr($name,0,1,'UTF-8'):substr($name,0,1);
        $html.='<tr><td><span class="msk161-owner"><span class="msk161-avatar" aria-hidden="true">'.h(strtoupper($initial)).'</span><a href="'.h(msk161_progress_url($selected,(int)$sid)).'">'.h($name).'</a></span></td>';
        $html.='<td class="msk161-num"><a href="'.h(msk161_progress_url($selected,(int)$sid,'all')).'">'.number_format($sn).'</a></td>';
        $html.='<td class="msk161-num"><a href="'.h(msk161_progress_url($selected,(int)$sid,'reviewed')).'">'.number_format($sd).'</a></td>';
        $html.='<td class="msk161-num"><a href="'.h(msk161_progress_url($selected,(int)$sid,'remaining')).'">'.number_format($sr).'</a></td>';
        $html.='<td><div class="msk161-barlabel"><span>'.msk161_progress_rate($sd,$sn).'</span><span>'.number_format($sd).' / '.number_format($sn).'</span></div><div class="msk161-track" role="progressbar" aria-label="'.h($name).' completion" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.number_format($sp,1,'.','').'"><span class="msk161-fill" data-complete="'.($sn>0&&$sn===$sd?'yes':'no').'" style="width:'.number_format($sp,2,'.','').'%"></span></div></td></tr>';
    }
    if(!$sup)$html.='<tr><td colspan="5">No supervisors are currently assigned.</td></tr>';
    $html.='<tr class="msk161-total"><td>Total for '.h((string)$selectedName).'</td><td class="msk161-num">'.number_format($n).'</td><td class="msk161-num">'.number_format($done).'</td><td class="msk161-num">'.number_format($remain).'</td><td class="msk161-num">'.msk161_progress_rate($done,$n).'</td></tr></tbody></table></div>';
    if((int)$current['unallocated']>0)$html.='<div class="msk161-warning">'.number_format($current['unallocated']).' sampled recording(s) in this scope have no supervisor allocation. They are not included in assigned or remaining totals.</div>';
    $excluded=$data['unmapped']+$data['ambiguous']+$data['unknown']+$data['assignment_conflicts'];
    if($excluded>0)$html.='<div class="msk161-warning">'.number_format($excluded).' recording(s) in the full sample are excluded from verified cohort reporting: '.(int)$data['unmapped'].' without membership, '.(int)$data['ambiguous'].' with multiple memberships, '.(int)$data['unknown'].' in an unrecognized cohort, '.(int)$data['assignment_conflicts'].' with conflicting assignments. They remain in the overall frozen sample.</div>';
    if($selected==='all'){
        $html.='<div class="msk161-secondary"><h3>Breakdown by cohort</h3><div class="msk161-scroll"><table class="msk161-table" aria-label="Progress for all verified cohorts"><colgroup><col style="width:30%"><col style="width:14%"><col style="width:14%"><col style="width:14%"><col style="width:14%"><col style="width:14%"></colgroup><thead><tr><th scope="col">Cohort</th><th scope="col">Sampled</th><th scope="col">Assigned</th><th scope="col">Reviewed</th><th scope="col">Remaining</th><th scope="col">Completion</th></tr></thead><tbody>';
        foreach($data['cohorts'] as $slug=>$c)$html.='<tr><td><a href="'.h(msk161_progress_url((string)$slug)).'">'.h((string)$c['name']).'</a></td><td class="msk161-num">'.(int)$c['sampled'].'</td><td class="msk161-num">'.(int)$c['assigned'].'</td><td class="msk161-num">'.(int)$c['reviewed'].'</td><td class="msk161-num">'.max(0,(int)$c['assigned']-(int)$c['reviewed']).'</td><td class="msk161-num">'.msk161_progress_rate((int)$c['reviewed'],(int)$c['assigned']).'</td></tr>';
        $html.='</tbody></table></div></div>';
    }
    $html.='<p class="msk161-note">Figures reflect the selected verified cohort only. The allocation settings below apply to the entire active sample and are kept separate to avoid mixing totals.</p>';
    $sidRaw=$_GET['progress_supervisor']??null;
    $sid=is_scalar($sidRaw)&&preg_match('/^[1-9][0-9]*$/D',(string)$sidRaw)?(int)$sidRaw:0;
    if($sid>0&&isset($sup[$sid])){
        $state=$_GET['progress_state']??'all';if(!is_string($state)||!in_array($state,['all','reviewed','remaining'],true))$state='all';
        $items=$sup[$sid]['recordings'];
        if($state==='reviewed')$items=array_values(array_filter($items,static fn($r)=>$r['confirmed']));
        if($state==='remaining')$items=array_values(array_filter($items,static fn($r)=>!$r['confirmed']));
        usort($items,static fn($a,$b)=>$a['recording_id']<=>$b['recording_id']);
        $pageRaw=$_GET['progress_page']??1;
        $page=is_scalar($pageRaw)&&preg_match('/^[1-9][0-9]*$/D',(string)$pageRaw)?min(100000,(int)$pageRaw):1;
        $pageSize=30;$pages=max(1,(int)ceil(count($items)/$pageSize));$page=min($page,$pages);
        $rows=array_slice($items,($page-1)*$pageSize,$pageSize);
        $html.='<div class="msk161-details" id="msk161-recording-details"><div class="msk161-blockhead"><h3>Recordings · '.h((string)$sup[$sid]['name']).'</h3><span class="msk161-caption">'.number_format(count($items)).' in '.h(ucfirst($state)).'</span></div><nav aria-label="Filter recording details">';
        foreach(['all'=>'All','reviewed'=>'Reviewed','remaining'=>'Remaining'] as $k=>$v)$html.='<a href="'.h(msk161_progress_url($selected,$sid,$k)).'" aria-current="'.($state===$k?'true':'false').'">'.h($v).'</a>';
        $html.='</nav><div class="msk161-scroll"><table class="msk161-table" aria-label="Recording review status"><thead><tr><th>Recording</th><th>Cohort</th><th>Supervisor</th><th>Review status</th><th>Details</th></tr></thead><tbody>';
        foreach($rows as $r)$html.='<tr><td class="msk161-num">#'.(int)$r['recording_id'].'</td><td>'.h((string)($data['cohorts'][$r['cohort_slug']]['name']??$r['cohort_slug'])).'</td><td>'.h((string)$sup[$sid]['name']).'</td><td>'.($r['confirmed']?'Confirmed':'Remaining').'</td><td><a href="'.h(linkto('voice',['id'=>(int)$r['recording_id']])).'">View recording</a></td></tr>';
        if(!$rows)$html.='<tr><td colspan="5">No recordings match this filter.</td></tr>';
        $html.='</tbody></table></div><div class="msk161-pagination"><span>Page '.$page.' of '.$pages.'</span><div>';
        if($page>1)$html.='<a href="'.h(msk161_progress_url($selected,$sid,$state,$page-1)).'">Previous</a> ';
        if($page<$pages)$html.=' <a href="'.h(msk161_progress_url($selected,$sid,$state,$page+1)).'">Next</a>';
        $html.='</div></div></div>';
    }
    return $html.'</div></section>'.msk161_allocation_script();
}
