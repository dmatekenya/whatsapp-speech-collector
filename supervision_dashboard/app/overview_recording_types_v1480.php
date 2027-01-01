<?php
declare(strict_types=1);
/** V1480: view-only recording kind selection; no relabeling or cohort inference. */
function msk1480_kinds(?array $get=null): array {
    $g=$get??$_GET;
    if (!isset($g['recording_filter'])) return ['real'=>true,'test'=>true];
    if (!is_scalar($g['recording_filter']) || (string)$g['recording_filter']!=='1') return ['real'=>false,'test'=>false];
    return [
        'real'=>isset($g['show_real']) && $g['show_real']==='1',
        'test'=>isset($g['show_test']) && $g['show_test']==='1',
    ];
}
function msk1480_has_real(): bool {return msk1480_kinds()['real'];}
function msk1480_has_test(): bool {return msk1480_kinds()['test'];}
function msk1480_kind_name(): string {
    $kind=msk1480_kinds();
    if ($kind['real'] && $kind['test']) return 'REAL + TEST / PILOT';
    if ($kind['real']) return 'REAL RECORDINGS';
    if ($kind['test']) return 'TEST / PILOT RECORDINGS';
    return 'NO RECORDING TYPE SELECTED';
}
function msk1480_scope_sql(string $alias='r'): string {
    if (!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new InvalidArgumentException('Invalid SQL table alias');
    $k=msk1480_kinds();
    if($k['real'] && $k['test'])return ''; // preserve original all-recording overview total (including unknown flags)
    if($k['real'])return ' AND '.$alias.'.is_test=0';
    if($k['test'])return ' AND '.$alias.'.is_test=1';
    return ' AND 1=0';
}
function msk1480_recording_link_params(): array {
    $k=msk1480_kinds();
    if($k['real'] && !$k['test'])return ['type'=>'real'];
    if($k['test'] && !$k['real'])return ['type'=>'test'];
    return [];
}
function msk1480_filter_html(array $u): string {
    $k=msk1480_kinds();
    [$scope,$params]=scope_sql($u);
    $real=0;$test=0;$unknown=0;
    try {
        $result=query('SELECT COALESCE(SUM(CASE WHEN r.is_test=0 THEN 1 ELSE 0 END),0) AS real_count,COALESCE(SUM(CASE WHEN r.is_test=1 THEN 1 ELSE 0 END),0) AS test_count,COALESCE(SUM(CASE WHEN r.is_test IS NULL OR r.is_test NOT IN (0,1) THEN 1 ELSE 0 END),0) AS unknown_count FROM recordings r WHERE 1=1'.$scope,$params)->fetch();
        $real=(int)($result['real_count']??0);
        $test=(int)($result['test_count']??0);
        $unknown=(int)($result['unknown_count']??0);
        $stats=true;
    }catch(Throwable $e){error_log('V1480 recording type count unavailable: '.get_class($e));$stats=false;}
    $html='<style id="msk1480-overview-filter-css">
.msk1480-filter{padding:14px 18px!important;margin:0 0 15px!important}.msk1480-filter-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;justify-content:space-between}.msk1480-checks{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin:10px 0 0}.msk1480-checks label{display:inline-flex;align-items:center;gap:8px;border:1px solid var(--line, #d7dae6);border-radius:10px;padding:9px 13px;cursor:pointer;font-weight:650;line-height:1.3;background:var(--panel,#fff);color:inherit}.msk1480-checks input{margin:0;width:18px;height:18px;accent-color:#6354d9}.msk1480-checks button{min-height:38px}.msk1480-summary{font-size:12px;opacity:.79}.msk1480-note{margin:8px 0 0;font-size:12px;line-height:1.5}.msk1480-goal-note{font-size:12px;line-height:1.5;margin:10px 0 0;opacity:.82}.msk1480-error{color:#ad4e19;font-weight:650}@media(max-width:610px){.msk1480-filter{padding:12px!important}.msk1480-checks{align-items:stretch}.msk1480-checks label{flex:1 1 160px}.msk1480-checks button{width:100%}}
</style>';
    $html.='<section class="panel msk1480-filter" aria-label="Recording type filter"><div class="msk1480-filter-head"><strong>Show recordings <details style="display:inline-block;position:relative;vertical-align:middle;font-size:12px"><summary style="display:inline-flex;align-items:center;justify-content:center;cursor:pointer;border:1px solid #b9c4d3;border-radius:50%;width:18px;height:18px;list-style:none" aria-label="How recording types are classified">?</summary><div style="position:absolute;top:24px;left:0;min-width:245px;max-width:min(78vw,340px);z-index:10;padding:12px;border-radius:9px;border:1px solid #bbc3d0;background:var(--panel,#fff);color:inherit;box-shadow:0 5px 16px #102a3e2b;font-weight:400">Types use the recorded test/pilot flag, not clip duration. Earlier pilot contributors targeted roughly 20 minutes; real production targets 60 minutes. The 500-hour goal is real audio only.</div></details></strong>';
    if($stats){$html.='<span class="msk1480-summary">Real: '.number_format($real).' · Test/Pilot: '.number_format($test).($unknown>0?' · Unclassified: '.number_format($unknown):'').'</span>';}
    $html.='</div><form method="get" action="" class="msk1480-checks"><input type="hidden" name="page" value="overview"><input type="hidden" name="recording_filter" value="1">';
    $html.='<label><input type="checkbox" name="show_real" value="1"'.($k['real']?' checked':'').'> Real recordings</label>';
    $html.='<label><input type="checkbox" name="show_test" value="1"'.($k['test']?' checked':'').'> Test / Pilot recordings</label>';
    $html.='<button type="submit" class="btn primary">Apply</button></form>';
    if(!$k['real']&&!$k['test'])$html.='<p class="msk1480-note msk1480-error">Select at least one recording type to display statistics.</p>';
    elseif($unknown>0)$html.='<p class="msk1480-note">'.number_format($unknown).' unclassified recording(s) appear in the combined total only. They are not guessed to be real or test.</p>';
    $html.='<p class="msk1480-note">The 500-hour production goal and Tier 3 sampled workload count real production audio only.</p>';
    if($k['real']!==$k['test'])$html.='<p class="msk1480-note">Some separate project-wide demographic and cached panels may still show both types until their source reports support this filter.</p>';
    $html.='</section>';
    return $html;
}
