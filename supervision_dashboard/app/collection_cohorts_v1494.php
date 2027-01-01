<?php
declare(strict_types=1);
/**
 * Masakhane V1494: recording-level main collection cohorts.
 * The UI discovers entries from the registered cohort catalog. No hardcoded
 * cohort count. Historical Pilot speakers may record again in Cohort 1+.
 * Calibration is never represented by this catalog or membership table.
 */
function msk1494_slug(string $value): bool {
    return (bool)preg_match('/^(?:pilot|cohort-[1-9][0-9]{0,5})$/D',$value);
}
function msk1494_catalog(): array {
    static $catalog=null;
    if($catalog!==null)return $catalog;
    try {
        $rows=query("SELECT slug, title, sort_order FROM msk_collection_cohorts_v1494 WHERE active=1 ORDER BY sort_order, slug")->fetchAll();
        $catalog=[];
        foreach($rows as $row){$slug=(string)($row['slug']??'');
            if(msk1494_slug($slug))$catalog[$slug]=['title'=>(string)($row['title']??$slug),'order'=>(int)$row['sort_order']];
        }
        return $catalog;
    }catch(Throwable $e){error_log('V1494 cohort catalog unavailable: '.get_class($e));return $catalog=[];}
}
/** Reject unknown cohort slugs; never infer from a contributor, date, ID, or is_test. */
function msk1494_selected(?array $get=null): array {
    $g=$get??$_GET;
    $known=msk1494_catalog();
    if(!array_key_exists('recording_filter',$g))return array_keys($known);
    if(!is_scalar($g['recording_filter']) || (string)$g['recording_filter']!=='1')return [];
    $submitted=$g['cohort']??null;
    if(is_array($submitted))$requested=$submitted;
    elseif(is_string($submitted))$requested=[$submitted];
    elseif(isset($g['show_real']) || isset($g['show_test'])){
        $requested=[];
        if(($g['show_test']??'')==='1')$requested[]='pilot';
        if(($g['show_real']??'')==='1')$requested[]='cohort-1';
    }else $requested=[];
    if(count($requested)>500)return []; // avoid oversized filter requests
    $selected=[];
    foreach($requested as $slug){if(is_string($slug) && isset($known[$slug]))$selected[$slug]=true;}
    return array_keys($selected);
}
function msk1494_safe_selected(array $requested): array {
    if(count($requested)>500)return [];
    $known=msk1494_catalog();$out=[];
    foreach($requested as $slug)if(is_string($slug)&&isset($known[$slug]))$out[$slug]=true;
    return array_keys($out);
}
/** Parameterless SQL scope safely interpolates only allowlisted cohort slugs. */
function msk1494_scope_sql(string $alias='r',?array $selected=null): string {
    if(!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new InvalidArgumentException('Invalid recording SQL alias');
    $slugs=msk1494_safe_selected($selected??msk1494_selected());
    if(!$slugs)return ' AND 1=0';
    // Format is constrained to [a-z0-9-] AND looked up in the DB catalog.
    $values=implode(',',array_map(static fn($s)=>"'".$s."'",$slugs));
    return " AND EXISTS (SELECT 1 FROM msk_recording_cohorts_v1494 m1494 WHERE m1494.recording_id=$alias.id AND m1494.cohort_slug IN ($values))";
}
function msk1494_labels(?array $selected=null): string {
    $catalog=msk1494_catalog();$slugs=$selected??msk1494_selected();$names=[];
    foreach($slugs as $s)if(isset($catalog[$s]))$names[]=$catalog[$s]['title'];
    return $names?implode(' + ',$names):'No cohort selected';
}
function msk1494_nonpilot_selected(): array {return array_values(array_filter(msk1494_selected(),static fn($s)=>$s!=='pilot'));}
/** Registered but zero-audio cohorts appear immediately in both selectors. */
function msk1494_register_cohort(string $number): string {
    if(!preg_match('/^[1-9][0-9]{0,3}$/D',$number))throw new DomainException('Cohort number must be from 1 to 9999.');
    $n=(int)$number;$slug='cohort-'.$n;$title='Cohort '.$n;
    $existing=query('SELECT slug FROM msk_collection_cohorts_v1494 WHERE slug=?',[$slug])->fetchColumn();
    if($existing)throw new DomainException($title.' is already registered.');
    query('INSERT INTO msk_collection_cohorts_v1494(slug,title,sort_order,active,source) VALUES (?,?,?,1,?)',[$slug,$title,$n,'admin_registered']);
    return $title;
}
function msk1494_filter_style(): string {return '<style id="msk1494-style">
 .msk1494-filter{margin:0 0 16px;padding:15px!important;min-width:0}
 .msk1494-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap;justify-content:space-between}
 .msk1490-details{display:inline-block;position:relative}.msk1490-details summary{display:inline-flex;align-items:center;justify-content:center;border:1px solid var(--line,#bcc7d6);height:20px;width:20px;border-radius:50%;cursor:pointer;list-style:none;font-size:12px}.msk1490-details summary::-webkit-details-marker{display:none}.msk1490-help{position:absolute;top:26px;left:0;z-index:50;width:min(360px,83vw);white-space:normal;background:var(--panel,#fff);padding:14px;border:1px solid var(--line,#b8c6d6);border-radius:10px;box-shadow:0 10px 24px #15223b2d;font-size:12px;font-weight:400;line-height:1.55}

 .msk1494-choices{display:flex;flex-wrap:nowrap;align-items:center;gap:9px;overflow-x:auto;overscroll-behavior-x:contain;max-width:100%;padding:8px 2px 12px;scrollbar-width:thin}
 .msk1494-choices label{white-space:nowrap;flex:0 0 auto;display:inline-flex;gap:8px;align-items:center;border:1px solid var(--line,#d8dced);border-radius:9px;padding:8px 13px;font-size:13px;cursor:pointer;color:inherit;background:var(--panel,#fff)}
 .msk1494-choices input{width:17px;height:17px;accent-color:#6354d9}.msk1494-tip{font-size:12px;opacity:.82;line-height:1.5;margin:7px 0}
 .msk1494-actions{display:flex;align-items:center;gap:9px;flex-wrap:wrap}.msk1494-actions button{min-height:35px}
 .msk1494-create{padding-top:11px;margin-top:10px;border-top:1px solid var(--line,#d8dced)}
 .msk1494-create input{max-width:115px;min-height:35px;border:1px solid var(--line,#d8dced);border-radius:8px;padding:7px 10px;color:inherit;background:var(--panel,#fff)}
 .msk1494-summary{font-size:12px;opacity:.83}.msk1494-contrib{padding:12px 16px}.msk1494-contrib select{max-width:300px;min-width:150px;margin:0 9px}
 .msk1494-contrib label{font-weight:650}.msk1494-list{width:100%;min-width:1100px}.msk1494-list th,.msk1494-list td{padding:10px 12px;vertical-align:middle;border-bottom:1px solid var(--line,#d8dced)}
 @media(max-width:620px){.msk1494-row{align-items:flex-start}.msk1494-filter{padding:12px!important}}
 </style>';}
function msk1494_overview_filter(array $u): string {
    $catalog=msk1494_catalog();$current=msk1494_selected();$counts=[];$unmapped=null;
    [$scope,$args]=scope_sql($u,'r');
    try{
        $rows=query('SELECT m.cohort_slug,COUNT(*) AS n FROM msk_recording_cohorts_v1494 m JOIN recordings r ON r.id=m.recording_id WHERE 1=1'.$scope.' GROUP BY m.cohort_slug',$args)->fetchAll();
        foreach($rows as $r)$counts[(string)$r['cohort_slug']]=(int)$r['n'];
    }catch(Throwable $e){error_log('V1494 counts unavailable: '.get_class($e));}
    try{$unmapped=(int)query('SELECT COUNT(*) FROM recordings r WHERE 1=1'.$scope.' AND NOT EXISTS (SELECT 1 FROM msk_recording_cohorts_v1494 v WHERE v.recording_id=r.id)',$args)->fetchColumn();}
    catch(Throwable $e){error_log('V1494 unclassified count unavailable: '.get_class($e));}
    $html=msk1494_filter_style();
    $html.='<section class="panel msk1494-filter"><div class="msk1494-row"><strong>Show recordings <details class="msk1490-details"><summary aria-label="Recording cohort help">?</summary><div class="msk1490-help">Each checkbox is added automatically from the cohort register. Only recording-level verified main-study enrollment membership is counted. Pilot recordings are separate from production cohorts. QC Calibration remains exclusively in Research Studies. Choosing several cohorts combines the selected recordings without double counting.</div></details></strong><span class="msk1494-summary">'.h(msk1494_labels($current)).'</span></div>';
    $html.='<form action="" method="get"><input type="hidden" name="page" value="overview"><input type="hidden" name="recording_filter" value="1"><div class="msk1494-choices" aria-label="Collection cohorts (scroll horizontally for more)">';
    foreach($catalog as $slug=>$item){$html.='<label><input type="checkbox" name="cohort[]" value="'.h($slug).'"'.(in_array($slug,$current,true)?' checked':'').'><span>'.h($item['title']).' <small>('.number_format($counts[$slug]??0).')</small></span></label>';}
    $html.='</div><div class="msk1494-actions"><button class="btn primary" type="submit">Apply</button><a class="btn outline" href="'.h(linkto('overview')).'">All cohorts</a></div></form>';
    if(!$catalog)$html.='<p class="msk1494-tip">Cohort catalog unavailable. Install the additive V1494 schema and import verified recording enrollment data. Unclassified audio is excluded.</p>';
    elseif(!$current)$html.='<p class="msk1494-tip">No cohorts selected. Choose at least one checkbox to view collection statistics.</p>';
    $html.='<p class="msk1494-tip">Cohort filters automatically follow the registered list. New recording totals require verified cohort metadata from the source; contributors are never classified by account type or duration.</p>';
    if($unmapped!==null && $unmapped>0)$html.='<p class="msk1494-tip">'.number_format($unmapped).' synchronized recording(s) have no verified main-collection cohort mapping. They may include QC Calibration and newly synchronized unclassified audio; all are excluded until provenance is verified.</p>';
    if(($u['role']??'')==='admin'){
        $html.='<div class="msk1494-create"><form method="post" action="'.h(linkto('cohort_register')).'">'.csrf_input().'<label>Register next cohort <input name="cohort_number" type="number" min="1" max="9999" step="1" required placeholder="e.g. 2" aria-label="Cohort number"></label> <button class="btn outline" type="submit">Add cohort</button></form><p class="msk1494-tip">The filter appears immediately. Enrollment-level recording membership is added from a verified sync manifest; registering a cohort does not assign existing audio to it.</p></div>';
    }
    return $html.'</section>';
}
