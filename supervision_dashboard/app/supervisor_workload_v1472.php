<?php
declare(strict_types=1);
/**
 * Masakhane V1472: per-supervisor Tier 3 workload for ACTIVE V1470 sample.
 * No business data changes, no new tables, no unsupported global totals.
 */
function msk1472_workload_totals(array $u): array {
    if (($u['role']??'')!=='supervisor' || (int)($u['id']??0)<=0)
        throw new DomainException('Supervisor login required.');
    if (!function_exists('msk1470_active_batch_id') || !function_exists('msk1470_ready') || !msk1470_ready())
        return ['state'=>'inactive'];
    $batch=msk1470_active_batch_id();
    if ($batch<=0)return ['state'=>'inactive'];
    if (function_exists('msk1471_is_eligible') && !msk1471_is_eligible($u))
        return ['state'=>'ineligible'];
    $sid=(int)$u['id'];
    // The same synchronized Tier 3 column used to filter the actual review queue.
    // Avoid counting submitted-but-unconfirmed notes as finalized reviews.
    $tier3=recording_cache_sql('qc_tier3','r');
    $r=query("SELECT COUNT(*) AS assigned,
       COALESCE(SUM(CASE WHEN {$tier3} IN ('accept','reject') THEN 1 ELSE 0 END),0) AS reviewed
       FROM qc_sample_items_v1470 si
       LEFT JOIN recordings r ON r.id=si.recording_id
       WHERE si.batch_id=? AND si.supervisor_id=?",[$batch,$sid])->fetch();
    $assigned=(int)($r['assigned']??0);$reviewed=min($assigned,max(0,(int)($r['reviewed']??0)));
    $remaining=$assigned-$reviewed;
    // An exact count of the owner's accepted/rejected confirmations, distinct per
    // recording and after assignment. Never count flags or unconfirmed writes.
    $stateSql=cache_column('review_drafts','production_state')?" AND rd.production_state='confirmed'":'';
    $mine=(int)query("SELECT COUNT(*) FROM qc_sample_items_v1470 si
       JOIN recordings r ON r.id=si.recording_id
       WHERE si.batch_id=? AND si.supervisor_id=?
       AND {$tier3} IN ('accept','reject')
       AND EXISTS(SELECT 1 FROM review_drafts rd
           WHERE rd.recording_id=si.recording_id AND rd.reviewer_id=?
             AND rd.decision IN ('accept','reject')
             AND rd.created_at >= si.assigned_at{$stateSql})",[$batch,$sid,$sid])->fetchColumn();
    $mine=min($reviewed,max(0,$mine));
    return ['state'=>'ready','assigned'=>$assigned,'reviewed'=>$reviewed,
            'remaining'=>$remaining,'mine'=>$mine,'prior'=>max(0,$reviewed-$mine),
            'percent'=>$assigned>0?min(100,round(100*$reviewed/$assigned,1)):0];
}
function msk1472_workload_html(array $u): string {
    if (($u['role']??'')!=='supervisor')return '';
    if(!headers_sent())header('Cache-Control: private, no-store, max-age=0');
    $html='<style id="msk1472-workload-style">'
      .'.msk1472-workload{margin-bottom:18px;padding:18px 20px}'
      .'.msk1472-workload-header{display:flex;gap:12px;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;margin-bottom:14px}'
      .'.msk1472-workload h2{margin:0 0 4px;font-size:19px}'
      .'.msk1472-workload-subtitle{font-size:12px;opacity:.78;margin:0}'
      .'.msk1472-workload-cards{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}'
      .'.msk1472-workload-card{display:flex;flex-direction:column;gap:5px;padding:15px;border-radius:12px;border:1px solid rgba(120,137,159,.22);text-decoration:none;color:inherit;min-width:0;background:rgba(125,125,145,.04)}'
      .'.msk1472-workload-card b{font-size:30px;line-height:1.2;font-variant-numeric:tabular-nums}'
      .'.msk1472-workload-card span{font-size:12px;font-weight:650}'
      .'.msk1472-workload-card small{font-size:11px;opacity:.75}'
      .'.msk1472-workload-card:hover,.msk1472-workload-card:focus-visible{outline:2px solid #7263db;outline-offset:2px}'
      .'.msk1472-progress{height:9px;overflow:hidden;border-radius:99px;background:#e9e7f3;margin-top:15px}'
      .'.msk1472-progress>span{display:block;height:100%;background:#6659dc;border-radius:99px}'
      .'.msk1472-workload-footer{display:flex;gap:14px;align-items:center;justify-content:space-between;flex-wrap:wrap;font-size:12px;margin-top:10px}'
      .'.msk1472-workload-footer p{margin:0;opacity:.82}'
      .'.msk1472-workload-link{display:inline-flex;align-items:center;min-height:38px;padding:8px 12px;border-radius:8px;background:#6659dc;color:#fff!important;font-weight:700;text-decoration:none}'
      .'@media(max-width:720px){.msk1472-workload{padding:13px}.msk1472-workload-cards{grid-template-columns:repeat(3,minmax(0,1fr));gap:6px}.msk1472-workload-card{padding:10px 8px;gap:5px}.msk1472-workload-card b{font-size:24px}.msk1472-workload-card span{font-size:11px}.msk1472-workload-card small{font-size:10px}}'
      .'</style><section class="panel msk1472-workload" aria-label="My Tier 3 workload">';
    try {$d=msk1472_workload_totals($u);}
    catch(Throwable $e){error_log('V1472 supervisor workload: '.get_class($e));return $html.'<h2>My Tier 3 reviews</h2><p>Workload figures are temporarily unavailable. The review queue is still accessible.</p><a class="msk1472-workload-link" href="'.h(linkto('review')).'">Open review queue</a></section>';}
    $html.='<div class="msk1472-workload-header"><div><h2>My Tier 3 reviews</h2><p class="msk1472-workload-subtitle">My assigned 10% sample · current synchronized decisions</p></div>';
    $html.='<a class="msk1472-workload-link" href="'.h(linkto('review',['state'=>'open'])).'">Review assigned recordings</a></div>';
    if($d['state']==='inactive')return $html.'<p>The 10% audio sample has not been activated.</p></section>';
    if($d['state']==='ineligible')return $html.'<p>Tier 3 reviewer approval is pending. Ask the administrator to enable your account for sampled audio reviews.</p></section>';
    $html.='<div class="msk1472-workload-cards">';
    foreach([
        ['Assigned',(int)$d['assigned'],'Recordings allocated to you',linkto('review')],
        ['Reviewed',(int)$d['reviewed'],'Confirmed Tier 3 decisions',linkto('review',['state'=>'reviewed'])],
        ['Remaining',(int)$d['remaining'],'Awaiting Tier 3 decision',linkto('review',['state'=>'open'])]
    ] as $c){
      $html.='<a class="msk1472-workload-card" href="'.h($c[3]).'" aria-label="'.h($c[0].': '.$c[1].' recordings').'"><span>'.h($c[0]).'</span><b>'.number_format($c[1]).'</b><small>'.h($c[2]).'</small></a>';
    }
    $pct=number_format((float)$d['percent'],1,'.','');
    $html.='</div><div class="msk1472-progress" role="progressbar" aria-label="Tier 3 sample review progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.h($pct).'" title="'.h($pct).'% completed"><span style="width:'.h($pct).'%"></span></div>';
    $html.='<div class="msk1472-workload-footer"><p><strong>'.h($pct).'% complete.</strong> '.number_format((int)$d['mine']).' confirmed by you';
    if($d['prior']>0)$html.=' · '.number_format((int)$d['prior']).' previously confirmed';
    $html.='.</p><details class="msk1470-help"><summary aria-label="How Tier 3 progress is counted" title="How Tier 3 progress is counted">?</summary><div class="msk1470-help-popover">Assigned recordings come from your active 10% sample allocation. Reviewed counts confirmed Tier 3 decisions, including recordings reviewed before allocation. Remaining excludes those decisions. The values update after the recording status synchronizes from DigitalOcean.</div></details></div>';
    if((int)$d['assigned']===0)$html.='<p class="msk1472-workload-subtitle" style="margin-top:8px">No recordings assigned yet. Your administrator can allocate a percentage of the existing sample.</p>';
    return $html.'</section>';
}
