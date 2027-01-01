<?php
declare(strict_types=1);
/**
 * Masakhane V1490. Read-only Overview presentation.
 * V1494 discovers cohorts dynamically from a verified recording-level catalog.
 * QC Calibration is a different research study and always excluded.
 */
/** V1493 collection provenance is bound to each original recording enrollment.
 * Only main / pilot and main / cohort-1 are within the collection Overview.
 * qc_calibration / stage1 is never part of this dashboard.
 * No inferred grouping by contributor batch, dates, or is_test when verified.
 */
function msk1493_verified_collection_ready(): bool {
 try {return (int)query('SELECT COUNT(*) FROM msk_recording_cohorts_v1494')->fetchColumn()>0;}
 catch(Throwable $e){error_log('V1494 verified cohort membership unavailable: '.get_class($e));return false;}
}
// Legacy call compatibility, but the actual filter is dynamic and not inferred.
function msk1493_verified_phase_expr(string $alias='r'): string {
 if(!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new InvalidArgumentException('Invalid recording alias');
 return "COALESCE((SELECT CASE WHEN cohort_slug='pilot' THEN 'pilot' ELSE 'real' END FROM msk_recording_cohorts_v1494 m WHERE m.recording_id=$alias.id),'excluded')";
}
function msk1490_expr(string $alias='r'): string {return msk1493_verified_phase_expr($alias);}
/** Supports existing 500-hour and old recording links; all data queries use current cohorts. */
function msk1490_kind_scope(string $alias='r',?array $k=null): string {
 $selected=msk1494_selected();
 if($k!==null){
  $real=(bool)($k['real']??false);$pilot=(bool)($k['test']??false);
  if(!$real)$selected=array_values(array_filter($selected,static fn($slug)=>$slug==='pilot'));
  if(!$pilot)$selected=array_values(array_filter($selected,static fn($slug)=>$slug!=='pilot'));
  if(!$real && !$pilot)$selected=[];
 }
 return msk1494_scope_sql($alias,$selected);
}
function msk1490_link_params(): array {return ['type'=>'cohort','recording_filter'=>'1','cohort'=>msk1494_selected()];}
function msk1490_overview_filter(array $u): string {return msk1494_overview_filter($u);}
function msk1494_overview_kinds(): array {
 $selected=msk1494_selected();
 return ['real'=>(bool)array_filter($selected,static fn($s)=>$s!=='pilot'),'test'=>in_array('pilot',$selected,true)];
}
function msk1490_hours(int $ms): string {return number_format($ms/3600000,3,'.',',').' h';}
/** Full, self-contained V1495 dashboard styling. V1494 dropped the original
 * msk1490 grid/card CSS. Inline CSS is deliberate: no missing asset cache,
 * no external JS/chart library, no change to other pages or shared CSS.
 */
function msk1495_overview_styles(): string {
 return <<<'CSS'
<style id="msk1495-overview-charts">
.msk1495-overview{--msk1495-track:var(--line,#e8e9f3);--msk1495-panel:var(--surface,#ffffff);--msk1495-ink:var(--text,#182a40);--msk1495-muted:var(--muted,#657389);max-width:100%;min-width:0}
.msk1495-overview,.msk1495-overview *{box-sizing:border-box}
.msk1495-overview .msk1490-section{margin:16px 0 18px;min-width:0}
.msk1495-overview .msk1490-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:clamp(10px,1.1vw,18px);width:100%;align-items:stretch}
.msk1495-overview .msk1490-card{min-width:0;padding:clamp(12px,1.4vw,19px);background:var(--msk1495-panel);border:1px solid var(--line,#dce2ed);border-radius:13px;color:var(--msk1495-ink);overflow:hidden}
.msk1495-overview .msk1490-card h3{margin:0 0 12px;font-size:clamp(13px,1vw,16px);line-height:1.4;color:inherit;font-weight:750;overflow-wrap:anywhere}
.msk1495-overview .msk1490-card .msk1490-chart-value{font-size:clamp(17px,1.4vw,23px);font-weight:850}
.msk1495-overview .msk1490-donut-wrap{display:flex;justify-content:center;align-items:center;padding:6px 0 15px}
.msk1495-overview .msk1495-donut{position:relative;display:grid;place-items:center;width:clamp(112px,10vw,150px);height:clamp(112px,10vw,150px);aspect-ratio:1;border-radius:50%;flex:none;background:conic-gradient(var(--msk-accent,#6d58e8) 0 var(--msk-pct,0%),var(--msk1495-track) var(--msk-pct,0%) 100%);isolation:isolate}
.msk1495-overview .msk1495-donut:before{content:"";position:absolute;inset:clamp(13px,1.45vw,19px);border-radius:50%;background:var(--msk1495-panel);z-index:0}
.msk1495-overview .msk1495-donut-content{position:relative;z-index:1;text-align:center;max-width:80%;line-height:1.15}
.msk1495-overview .msk1495-donut-content strong{display:block;font-weight:850;font-size:clamp(16px,1.5vw,24px);color:var(--msk1495-ink);font-variant-numeric:tabular-nums}
.msk1495-overview .msk1495-donut-content small{display:block;font-size:10px;margin-top:3px;color:var(--msk1495-muted);line-height:1.25;overflow-wrap:anywhere}
.msk1495-overview .msk1490-bar{height:7px;width:100%;overflow:hidden;background:var(--msk1495-track);border-radius:30px;margin:0 0 9px}
.msk1495-overview .msk1490-bar>span{height:100%;display:block;border-radius:inherit}
.msk1495-overview .msk1490-kpi{display:flex;align-items:baseline;justify-content:space-between;gap:10px;font-size:12px;line-height:1.45;padding:7px 0;border-bottom:1px solid var(--line,#e3e7ef);min-width:0}
.msk1495-overview .msk1490-kpi:last-child{border-bottom:0}
.msk1495-overview .msk1490-kpi span{color:var(--msk1495-muted);min-width:0;overflow-wrap:anywhere}
.msk1495-overview .msk1490-kpi b{white-space:nowrap;font-variant-numeric:tabular-nums;font-weight:750;color:var(--msk1495-ink)}
.msk1495-overview .msk1490-hint{font-size:12px;line-height:1.55;color:var(--msk1495-muted);margin:9px 0 0}
.msk1495-overview .msk1490-nodata{display:grid;place-items:center;text-align:center;min-height:82px;font-size:12px;color:var(--msk1495-muted);line-height:1.6;padding:12px}
.msk1495-overview .msk1495-demo-legend{display:grid;gap:1px;max-height:232px;overflow:auto;scrollbar-width:thin;padding-right:3px}
.msk1495-overview .msk1495-demo-row{display:grid;grid-template-columns:11px minmax(0,1fr) auto;gap:8px;align-items:center;padding:6px 0;border-bottom:1px solid var(--line,#e5e7eb);font-size:11px;line-height:1.4}
.msk1495-overview .msk1495-demo-row:last-child{border-bottom:0}
.msk1495-overview .msk1495-dot{height:9px;width:9px;border-radius:50%;display:block}
.msk1495-overview .msk1495-demo-row span:nth-child(2){overflow-wrap:anywhere;min-width:0}
.msk1495-overview .msk1495-demo-row b{white-space:nowrap;font-variant-numeric:tabular-nums}
.msk1495-overview .msk1495-goal{display:grid;grid-template-columns:auto minmax(0,1fr);gap:clamp(15px,2vw,30px);align-items:center;padding:14px 0}
.msk1495-overview .msk1495-goal .msk1490-donut-wrap{padding:0}
.msk1495-overview .msk1495-goal-stats{min-width:0;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.msk1495-overview .msk1495-goal-stat{border:1px solid var(--line,#e3e7ef);border-radius:10px;background:var(--msk1495-panel);padding:12px;min-width:0}
.msk1495-overview .msk1495-goal-stat span{display:block;font-size:11px;color:var(--msk1495-muted);line-height:1.4}
.msk1495-overview .msk1495-goal-stat strong{display:block;margin:5px 0;font-size:clamp(15px,1.5vw,22px);font-weight:800;overflow-wrap:anywhere;font-variant-numeric:tabular-nums}
.msk1495-overview .msk1490-review-links{display:flex;gap:9px;flex-wrap:wrap;margin-top:12px}
.msk1495-overview .msk1490-review-links a{display:inline-flex;align-items:center;border:1px solid var(--line,#d8dce8);border-radius:8px;padding:9px 12px;color:inherit;text-decoration:none;font-size:12px}
/* V1496.3: restore the original four-across demographic arrangement on desktop.
   Scope these rules to this one Overview panel; other tables/cards are unchanged. */
.msk1495-overview .msk1490-grid.msk1496-demographics-grid{grid-template-columns:repeat(4,minmax(0,1fr));gap:clamp(10px,1vw,16px);align-items:stretch}
.msk1495-overview .msk1496-demographics-grid .msk1490-card{min-height:250px;padding:clamp(11px,1vw,16px)}
.msk1495-overview .msk1496-demographics-grid .msk1490-card h3{font-size:clamp(13px,.98vw,16px);margin:0 0 8px}
.msk1495-overview .msk1496-demographics-grid .msk1490-donut-wrap{padding:6px 0 10px}
.msk1495-overview .msk1496-demographics-grid .msk1495-donut{width:clamp(100px,8.3vw,135px);height:clamp(100px,8.3vw,135px)}
.msk1495-overview .msk1496-demographics-grid .msk1495-donut:before{inset:clamp(13px,1vw,17px)}
.msk1495-overview .msk1496-demographics-grid .msk1495-donut-content strong{font-size:clamp(14px,1.15vw,20px)}
.msk1495-overview .msk1496-demographics-grid .msk1495-demo-row{padding:5px 0;font-size:11px;gap:6px}
.msk1495-overview .msk1496-demographics-grid .msk1495-demo-legend{max-height:247px}
.msk1495-overview .msk1496-muted{font-size:12px;color:var(--msk1495-muted);line-height:1.55}
.msk1495-overview .msk1496-demographics-grid .msk1496-card-explainer{font-size:11px;color:var(--msk1495-muted);line-height:1.45;margin:2px 0 7px}
.msk1495-overview .msk1496-kicker{font-weight:750;font-size:12px;color:var(--msk1495-muted)}
.msk1495-overview .msk1496-summary-strip{padding:10px 14px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;border:1px solid var(--line,#e4e8f2);border-radius:12px;background:var(--msk1495-panel);margin:12px 0 18px;font-size:12px}
.msk1495-overview .msk1496-covers{margin:6px 0 8px;font-size:11px;color:var(--msk1495-muted)}
.msk1495-overview .msk1496-metadata-note{padding:9px 12px;border:1px solid var(--line,#e4e8f2);border-radius:9px;font-size:12px;line-height:1.5;color:var(--msk1495-muted);margin:7px 0 0}
.msk1495-overview .msk1496-help{font-size:11px;border-bottom:1px dotted currentColor;cursor:help}
.msk1495-overview .msk1496-info-row{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
@media(max-width:1240px){.msk1495-overview .msk1490-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:1100px){.msk1495-overview .msk1490-grid.msk1496-demographics-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:700px){.msk1495-overview .msk1490-grid.msk1496-demographics-grid{grid-template-columns:1fr}}
@media(max-width:700px){.msk1495-overview .msk1490-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}.msk1495-overview .msk1490-card{padding:11px}.msk1495-overview .msk1495-donut{width:106px;height:106px}.msk1495-overview .msk1495-donut:before{inset:14px}.msk1495-overview .msk1495-goal{grid-template-columns:1fr}.msk1495-overview .msk1495-goal-stats{grid-template-columns:repeat(2,minmax(0,1fr))}.msk1495-overview .msk1490-kpi{font-size:11px}.msk1495-overview .msk1490-kpi b{white-space:normal;text-align:right}.msk1495-overview .msk1495-demo-legend{max-height:200px}}
@media(max-width:390px){.msk1495-overview .msk1490-grid{grid-template-columns:1fr}.msk1495-overview .msk1495-goal-stats{grid-template-columns:1fr}}
</style>
CSS;
}
/** One CSS conic-gradient ring; all values computed from filtered server data. */
function msk1495_ring(float $percentage,string $color,string $label,string $caption): string {
 $pct=max(0,min(100,$percentage));
 if(!preg_match('/^#[0-9a-fA-F]{6}$/D',$color))throw new InvalidArgumentException('Unsafe chart colour');
 $percent=number_format($pct,3,'.','').'%';
 $text=number_format($pct,1).'%';
 return '<div class="msk1490-donut-wrap"><div class="msk1495-donut" role="img" aria-label="'.h($label.': '.$text).'" style="--msk-accent:'.h($color).';--msk-pct:'.$percent.'"><div class="msk1495-donut-content"><strong>'.$text.'</strong><small>'.h($caption).'</small></div></div></div>';
}
/** Segmented duration chart, labels retained in a readable legend. */
function msk1495_demographic_chart(array $durations,string $label): string {
 $parts=[];foreach($durations as $key=>$value){if((int)$value>0)$parts[(string)$key]=(int)$value;}
 if(!$parts)return '<div class="msk1490-nodata">No recorded duration for this cohort selection.</div>';
 arsort($parts,SORT_NUMERIC);
 if(count($parts)>7){$head=array_slice($parts,0,6,true);$other=array_sum(array_slice($parts,6,null,true));$head['Other categories']=$other;$parts=$head;}
 $total=array_sum($parts);if($total<=0)return '<div class="msk1490-nodata">No eligible audio in the selected cohorts.</div>';
 $palette=['#6755e8','#40b8a2','#5b9fea','#efae4e','#a98fe2','#df7fa3','#7d91a5'];
 $grad=[];$offset=0.0;$legend='';$i=0;
 foreach($parts as $name=>$ms){$part=100*$ms/$total;$next=$offset+$part;$colour=$palette[$i%count($palette)];
  $start=number_format($offset,5,'.','');$stop=number_format(min(100,$next),5,'.','');
  $grad[]=$colour.' '.$start.'% '.$stop.'%';$offset=$next;
  $legend.='<div class="msk1495-demo-row"><i class="msk1495-dot" style="background:'.$colour.'" aria-hidden="true"></i><span>'.h($name).'</span><b>'.number_format($part,1).'%</b></div>';
  $i++;
 }
 $css=implode(',',$grad);$desc='Recorded duration by '.$label.', '.$i.' displayed categories';
 return '<div class="msk1490-donut-wrap"><div class="msk1495-donut" role="img" aria-label="'.h($desc).'" style="background:conic-gradient('.$css.')"><div class="msk1495-donut-content"><strong>'.msk1490_hours($total).'</strong><small>recorded audio</small></div></div></div><div class="msk1495-demo-legend">'.$legend.'</div>';
}

function msk1490_summary(array $u,?array $k=null): array {
 [$scope,$params]=scope_sql($u,'r'); $scope.=msk1490_kind_scope('r',$k);
 $t2=recording_cache_sql('qc_tier2','r'); $t3=recording_cache_sql('qc_tier3','r');$qf=recording_cache_sql('qc_final','r');
 $sql="SELECT COUNT(*) AS total,
 SUM(CASE WHEN r.qc_status='accepted' THEN 1 ELSE 0 END) AS arrived_accepted,
 SUM(CASE WHEN r.qc_status='rejected' THEN 1 ELSE 0 END) AS arrived_rejected,
 SUM(CASE WHEN r.qc_status='needs_review' THEN 1 ELSE 0 END) AS flagged,
 SUM(CASE WHEN r.qc_status='pending' THEN 1 ELSE 0 END) AS pending,
 SUM(CASE WHEN $t2 IS NOT NULL THEN 1 ELSE 0 END) AS tier2,
 SUM(CASE WHEN $t3 IS NOT NULL THEN 1 ELSE 0 END) AS tier3,
 SUM(CASE WHEN $t3='accept' THEN 1 ELSE 0 END) AS tier3_accept,
 SUM(CASE WHEN $t3='reject' THEN 1 ELSE 0 END) AS tier3_reject,
 SUM(CASE WHEN $qf IS NOT NULL THEN 1 ELSE 0 END) AS graded,
 SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 THEN 1 ELSE 0 END) AS stored,
 COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 THEN r.duration_ms ELSE 0 END),0) AS recorded_ms,
 COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 AND LOWER(COALESCE($qf,'')) IN ('gold','silver') THEN r.duration_ms ELSE 0 END),0) AS usable_ms,
 COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 AND LOWER(COALESCE($qf,'')) IN ('bronze','rejected') THEN r.duration_ms ELSE 0 END),0) AS nonusable_ms
 FROM recordings r WHERE 1=1 $scope";
 return query($sql,$params)->fetch()?:[];
}
function msk1490_chart_data(array $u): array {
 [$scope,$params]=scope_sql($u,'r');$scope.=msk1490_kind_scope('r');
 $qf=recording_cache_sql('qc_final','r');
 $rows=query("SELECT r.prompt_type,$qf AS final_qc,COUNT(*) AS clips,COALESCE(SUM(r.duration_ms),0) AS duration_ms FROM recordings r WHERE 1=1 $scope AND r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 GROUP BY r.prompt_type,$qf",$params)->fetchAll();
 $types=['sentence'=>['name'=>'Reading sentences','color'=>'#6d58e8'],'image'=>['name'=>'Pictures','color'=>'#43baa2'],'free_speech'=>['name'=>'Free speech','color'=>'#5b9ff5'],'conversation_starter'=>['name'=>'Conversation starter','color'=>'#efae4e'],'unclassified'=>['name'=>'Unclassified','color'=>'#64748b']];
 foreach($types as $type=>$t)$types[$type]+=['clips'=>0,'ms'=>0,'usable'=>0,'nonusable'=>0];
 foreach($rows as $r){$type=prompt_group($r['prompt_type']??null);$ms=(int)$r['duration_ms'];$types[$type]['clips']+=(int)$r['clips'];$types[$type]['ms']+=$ms;
  if(in_array(strtolower((string)($r['final_qc']??'')),['gold','silver'],true))$types[$type]['usable']+=$ms;
  else $types[$type]['nonusable']+=$ms;
 }
 return $types;
}
function msk1490_chart_html(array $u,array $overall): string {
 $data=msk1490_chart_data($u);$sum=array_sum(array_column($data,'ms'));
 $title=msk1494_labels();
 $html='<section class="panel msk1490-section"><div class="panel-head"><div><span class="eyebrow">MAIN COLLECTION · '.h($title).'</span><h2>Recording progress by prompt type</h2><p>Recorded and final Gold/Silver durations for the selected collection phase.</p></div></div><div class="msk1490-grid">';
 foreach(['sentence','image','free_speech','conversation_starter'] as $type){$r=$data[$type];$pct=$sum>0?round(100*$r['ms']/$sum,1):0;
  $html.='<div class="msk1490-card"><h3>'.h($r['name']).'</h3>'.msk1495_ring((float)$pct,(string)$r['color'],(string)$r['name'],'of recorded audio').'<div class="msk1490-bar"><span style="background:'.h($r['color']).';width:'.number_format($pct,2,'.','').'%"></span></div><div class="msk1490-kpi"><span>Recordings</span><b>'.number_format((int)$r['clips']).'</b></div><div class="msk1490-kpi"><span>Recorded</span><b>'.msk1490_hours($r['ms']).'</b></div><div class="msk1490-kpi"><span>Usable Gold/Silver</span><b>'.msk1490_hours($r['usable']).'</b></div><div class="msk1490-kpi"><span>Other / pending QC</span><b>'.msk1490_hours($r['nonusable']).'</b></div></div>';
 }
 $html.='</div>';
 $unknown=$data['unclassified'];if($unknown['clips']>0)$html.='<p class="msk1490-hint">'.number_format($unknown['clips']).' recordings ('.msk1490_hours($unknown['ms']).') have no verified prompt type and are included in the selected totals but not the four charts.</p>';
 $html.='</section>';
 return $html;
}
/** V1496 accurate participant metadata, never derived from project-wide aggregates.
 * Hostinger contributors has no gender or age_group columns: use an additive
 * *participant-level* verified demographic registry linked by exact ID.
 * Recorded audio stays filtered by V1494 recording-level cohort mapping.
 */
function msk1496_demographic_registry_ready(): bool {
 try {return ((int)query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='msk_contributor_demographics_v1496'",[])->fetchColumn())===1;}
 catch(Throwable $e){error_log('V1496 demographic registry check: '.get_class($e));return false;}
}
function msk1496_verified_people(array $durations): array {
 if(!$durations || !msk1496_demographic_registry_ready())return [];
 $out=[];
 $ids=array_keys($durations);
 // Chunk IN lists to avoid large arrays as future cohorts expand.
 foreach(array_chunk($ids,250) as $part){
  $sql='SELECT participant_id,gender,age_group FROM msk_contributor_demographics_v1496 WHERE participant_id IN ('.implode(',',array_fill(0,count($part),'?')).')';
  try {
   $rows=query($sql,$part)->fetchAll();
   foreach($rows as $row){$pid=(string)($row['participant_id']??'');if(isset($durations[$pid]))$out[$pid]=['gender'=>trim((string)($row['gender']??'')),'age_group'=>trim((string)($row['age_group']??''))];}
  }catch(Throwable $e){error_log('V1496 restricted demographic lookup: '.get_class($e));return [];}
 }
 return $out;
}
/** V1509: only contributor-ID-linked categories from approved local registries. */
function msk1509_gender_label(string $raw): string {
 $value=strtolower(trim($raw));
 if(in_array($value,['m','male'],true))return 'Male';
 if(in_array($value,['f','female'],true))return 'Female';
 if(in_array($value,['other','nonbinary','non-binary','non binary'],true))return 'Other';
 return '';
}
/** `speaker_demographics` is the existing privately imported source used by speaker_stats.php. */
function msk1509_speaker_gender_ready(): bool {
 try {
  return ((int)query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='speaker_demographics'",[])->fetchColumn())===1;
 }catch(Throwable $e){error_log('V1509 speaker registry lookup: '.get_class($e));return false;}
}
/** Preserve original v1490/v1508 registry and age mapping. Fill missing gender only.
 * Do not infer gender from names, phone, voices or a published aggregate.
 */
function msk1509_enrich_verified_gender(array $durations,array $people): array {
 if(!$durations)return $people;
 $missing=[];
 foreach($durations as $pid=>$ms){
  if(!preg_match('/^P[0-9]{4,8}$/D',(string)$pid) || (int)$ms<=0)continue;
  $raw=(string)($people[$pid]['gender']??'');
  $known=msk1509_gender_label($raw);
  if($known!==''){
   if(!isset($people[$pid]))$people[$pid]=['gender'=>'','age_group'=>''];
   $people[$pid]['gender']=$known;
  }else{
   if(isset($people[$pid]))$people[$pid]['gender']='';
   $missing[]=$pid;
  }
 }
 if(!$missing || !msk1509_speaker_gender_ready())return $people;
 foreach(array_chunk($missing,250) as $part){
  $sql='SELECT participant_id,gender FROM speaker_demographics WHERE participant_id IN ('.implode(',',array_fill(0,count($part),'?')).')';
  try {
   $rows=query($sql,$part)->fetchAll();
   foreach($rows as $row){
    $pid=(string)($row['participant_id']??'');
    if(!array_key_exists($pid,$durations) || !in_array($pid,$part,true))continue;
    $gender=msk1509_gender_label((string)($row['gender']??''));
    if($gender==='')continue;
    if(!isset($people[$pid]))$people[$pid]=['gender'=>'','age_group'=>''];
    if(empty($people[$pid]['gender']))$people[$pid]['gender']=$gender;
   }
  }catch(Throwable $e){error_log('V1509 speaker gender lookup: '.get_class($e));}
 }
 return $people;
}

/** @return array<string,array<string,int>> */
function msk1496_demographic_groups(array $durations, array $people, callable $readDistrict): array {
 $groups=['gender'=>[],'district'=>[],'age_group'=>[],'first_language'=>[]];
 foreach($durations as $pid=>$ms){
  if(!preg_match('/^P[0-9]{4,8}$/D',(string)$pid) || (int)$ms<=0)continue;
  $ms=(int)$ms;
  $metadata=$readDistrict((string)$pid);
  foreach(['district','first_language'] as $field){
   $value=trim((string)($metadata[$field]??''));$value=$value!==''?$value:'Not recorded';
   $groups[$field][$value]=($groups[$field][$value]??0)+$ms;
  }
  foreach(['gender','age_group'] as $field){
   $value=trim((string)($people[$pid][$field]??''));$value=$value!==''?$value:'Not recorded';
   $groups[$field][$value]=($groups[$field][$value]??0)+$ms;
  }
 }
 return $groups;
}
function msk1496_demographic_coverage(array $durations, array $people, string $field): array {
 $all=0;$known=0;
 foreach($durations as $pid=>$ms){
  $ms=max(0,(int)$ms);$all+=$ms;
  if(!in_array(strtolower(trim((string)($people[$pid][$field]??''))),['','unknown','not recorded','prefer not to say'],true))$known+=$ms;
 }
 return ['total_ms'=>$all,'known_ms'=>$known,'percentage'=>$all>0?round(100*$known/$all,1):0.0];
}
/** V1513 UI-only speaker-chart help; no demographic calculation or SQL changes. */
function msk1513_speaker_hint(string $field,string $label,array $coverageGender,array $coverageAge):string {
 $titles=[
  'gender'=>'Shows recorded audio hours by registered gender within the current verified cohort selection.',
  'age_group'=>'Shows recorded audio hours by age group within the current verified cohort selection.',
  'district'=>'Shows recorded audio hours by contributor district within the current verified cohort selection.',
  'first_language'=>'Shows recorded audio hours by contributor first language within the current verified cohort selection.'
 ];
 $note=($titles[$field]??'Speaker characteristics for selected recordings')
  .' Each eligible recording contributes its actual stored duration. Unverified or missing contributor metadata is not guessed and remains Not recorded.';
 if($field==='gender' || $field==='age_group'){
  $coverage=$field==='gender'?$coverageGender:$coverageAge;
  $note.=' Verified metadata coverage: '.number_format((float)($coverage['percentage']??0),1).'% of selected recorded hours.';
 }
 $note.=' Pilot and production cohort filters are respected; QC Calibration is excluded.';
 $id='msk1513-speaker-'.preg_replace('/[^a-z_]/','',$field);
 return '<div class="msk1513-chart-help">'
   .'<button type="button" class="msk1513-chart-help-trigger" aria-label="About '.h($label).' chart" aria-controls="'.h($id).'" aria-expanded="false">?</button>'
   .'<div id="'.h($id).'" class="msk1513-chart-help-popover" role="tooltip">'.h($note).'</div>'
   .'</div>';
}
function msk1513_speaker_help_assets():string {
 return <<<'MSK1513STYLES'
<style id="msk1513-speaker-help-styles">
/* Only these four Overview charts: maintain one consistent top-right help control. */
#msk1496-demographics .msk1496-demographics-grid .msk1490-card{position:relative;overflow:visible;z-index:1}
#msk1496-demographics .msk1496-demographics-grid .msk1490-card:hover,
#msk1496-demographics .msk1496-demographics-grid .msk1490-card:focus-within{z-index:40}
#msk1496-demographics .msk1496-demographics-grid .msk1496-info-row{flex-wrap:nowrap;align-items:start}
#msk1496-demographics .msk1496-demographics-grid .msk1496-info-row h3{margin:0 0 8px}
#msk1496-demographics .msk1513-chart-help{margin:0 0 0 auto;display:inline-flex;align-items:center;justify-content:center;position:relative;flex:none}
#msk1496-demographics .msk1513-chart-help-trigger{appearance:none;width:21px;height:21px;min-width:21px;min-height:21px;border:1px solid var(--line,#cbd5e1);background:var(--panel,#fff);border-radius:50%;padding:0;line-height:19px;color:var(--text,#344055);font:700 12px/1 system-ui,Arial,sans-serif;cursor:help;display:grid;place-items:center;box-shadow:none}
#msk1496-demographics .msk1513-chart-help-trigger:hover{border-color:#6b5fe9;color:#5b4ad7}
#msk1496-demographics .msk1513-chart-help-trigger:focus-visible{outline:2px solid #6557db;outline-offset:2px}
#msk1496-demographics .msk1513-chart-help-popover{position:absolute;top:calc(100% + 8px);right:0;width:min(304px,calc(100vw - 44px));max-height:min(48vh,340px);overflow:auto;z-index:200;background:var(--panel,#fff);color:var(--text,#24324a);box-sizing:border-box;border:1px solid var(--line,#cbd5e1);border-radius:10px;box-shadow:0 12px 26px rgba(15,23,42,.19);padding:12px 14px;font:400 12px/1.55 system-ui,Arial,sans-serif;text-align:left;overflow-wrap:anywhere;visibility:hidden;opacity:0;pointer-events:none;transition:opacity .12s ease}
#msk1496-demographics .msk1513-chart-help.msk1513-open .msk1513-chart-help-popover{visibility:visible;opacity:1;pointer-events:auto}
@media(hover:hover){#msk1496-demographics .msk1513-chart-help:hover:not(.msk1513-suppress-hover) .msk1513-chart-help-popover{visibility:visible;opacity:1;pointer-events:auto}}
#msk1496-demographics .msk1496-demographics-grid p.msk1496-covers[hidden]{display:none!important}
@media(prefers-reduced-motion:reduce){#msk1496-demographics .msk1513-chart-help-popover{transition:none}}
</style>
<script src="/assets/msk1513_speaker_help.js?v=1513.0" defer></script>
MSK1513STYLES;
}

/** V1515 presentation only: compact, consistent ? hint plus goal reconciliation. */
function msk1515_target_styles():string {
 return <<<'V1515_CSS'
<style id="msk1515-target-styles">
.msk1495-overview .msk1515-target-head{display:flex;align-items:center;justify-content:space-between;gap:12px;min-width:0}
.msk1495-overview .msk1515-target-head h2{min-width:0;margin:0;overflow-wrap:anywhere}
.msk1495-overview .msk1515-target-help{position:relative;flex:0 0 21px;z-index:35}
.msk1495-overview .msk1515-target-help>summary{list-style:none;display:grid;place-items:center;width:21px;height:21px;border-radius:50%;border:1px solid var(--line,#cbd5e1);background:var(--panel,#fff);color:var(--text,#344055);padding:0;cursor:help;font:700 12px/1 system-ui,Arial,sans-serif}
.msk1495-overview .msk1515-target-help>summary::-webkit-details-marker{display:none}
.msk1495-overview .msk1515-target-help>summary:focus-visible{outline:2px solid #6557db;outline-offset:2px}
.msk1495-overview .msk1515-target-help-body{display:none;position:absolute;right:0;top:calc(100% + 8px);width:min(320px,calc(100vw - 42px));max-height:45vh;overflow:auto;padding:12px 14px;box-sizing:border-box;border:1px solid var(--line,#cbd5e1);border-radius:10px;background:var(--panel,#fff);color:var(--text,#24324a);box-shadow:0 12px 26px rgba(15,23,42,.18);font:400 12px/1.55 system-ui,Arial,sans-serif;text-align:left;overflow-wrap:anywhere;z-index:100}
.msk1495-overview .msk1515-target-help[open] .msk1515-target-help-body{display:block}
@media(hover:hover){.msk1495-overview .msk1515-target-help:hover .msk1515-target-help-body{display:block}}
.msk1495-overview .msk1515-goal-reconciliation{border-top:1px solid var(--line,#e3e7ef);padding-top:12px;margin-top:2px;display:flex;align-items:center;justify-content:flex-start;flex-wrap:wrap;gap:6px 10px;color:var(--msk1495-muted,#64748b);font-size:11px;line-height:1.55}
.msk1495-overview .msk1515-goal-reconciliation strong{white-space:nowrap;font-weight:800;color:var(--msk1495-ink,#182a40);font-variant-numeric:tabular-nums}
@media(max-width:700px){.msk1495-overview .msk1515-target-panel .msk1495-goal{grid-template-columns:1fr}.msk1495-overview .msk1515-target-panel .msk1495-goal-stats{grid-template-columns:1fr}.msk1495-overview .msk1515-target-help-body{right:-2px}}
</style>
V1515_CSS;
}

/** V1516: read-only reconciliation of three measures from the SAME selected cohort scope.
 * Recomputes the remainder from stored minus Gold/Silver, inclusive of ungraded audio.
 * Never modifies QC or the production-only 500-hour target. */
function msk1516_audio_reconciliation(array $summary):string {
 $recorded=max(0,(int)($summary['recorded_ms']??0));
 $usable=max(0,(int)($summary['usable_ms']??0));
 if($recorded<=0 || $usable>$recorded)return '';
 $remainder=$recorded-$usable;
 $html=<<<'MSK1516_CSS'
<style id="msk1516-audio-scope-styles">
.msk1495-overview .msk1516-audio-equation{display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;margin:7px 0 14px;padding:8px 12px;border:1px solid var(--line,#dce2ed);border-radius:9px;color:var(--msk1495-muted,#64748b);background:var(--msk1495-panel,#fff);font:500 11px/1.5 system-ui,Arial,sans-serif}
.msk1495-overview .msk1516-audio-equation b{color:var(--msk1495-ink,#182a40);font-weight:800;font-variant-numeric:tabular-nums;white-space:nowrap}
.msk1495-overview .msk1516-audio-help{position:relative;display:inline-block;margin-left:auto;isolation:isolate}
.msk1495-overview .msk1516-audio-help>summary{list-style:none;display:grid;place-items:center;width:21px;height:21px;border-radius:50%;background:var(--msk1495-panel,#fff);border:1px solid var(--line,#cbd5e1);color:var(--msk1495-ink,#334155);cursor:help;padding:0;font:700 12px/1 system-ui,Arial,sans-serif}
.msk1495-overview .msk1516-audio-help>summary::-webkit-details-marker{display:none}
.msk1495-overview .msk1516-audio-help>summary:focus-visible{outline:2px solid #6557db;outline-offset:2px}
.msk1495-overview .msk1516-audio-help p{display:none;position:absolute;right:0;top:calc(100% + 5px);z-index:80;width:min(330px,calc(100vw - 44px));max-height:45vh;overflow:auto;box-sizing:border-box;margin:0;padding:12px 14px;border:1px solid var(--line,#cbd5e1);border-radius:9px;background:var(--msk1495-panel,#fff);color:var(--msk1495-ink,#27354c);box-shadow:0 10px 28px rgba(0,0,0,.16);font:400 12px/1.5 system-ui,Arial,sans-serif;text-align:left;overflow-wrap:anywhere}
.msk1495-overview .msk1516-audio-help[open] p{display:block}
@media(hover:hover){.msk1495-overview .msk1516-audio-help:hover p{display:block}}
@media(max-width:700px){.msk1495-overview .msk1516-audio-equation{font-size:11px;gap:6px}.msk1495-overview .msk1516-audio-help p{right:-6px}}
</style>
MSK1516_CSS;
 $html.='<div class="msk1516-audio-equation" role="note" aria-label="Selected recordings audio reconciliation">'
   .'<span><b>'.msk1490_hours($recorded).'</b> recorded</span><span aria-hidden="true">=</span>'
   .'<span><b>'.msk1490_hours($usable).'</b> Gold/Silver</span><span aria-hidden="true">+</span>'
   .'<span><b>'.msk1490_hours($remainder).'</b> not Gold/Silver</span>'
   .'<details class="msk1516-audio-help"><summary aria-label="Explain why recorded, usable and 500-hour target totals differ">?</summary><p>All values above use the recordings selected in Show recordings. Recorded audio includes all stored non-duplicate audio; Gold/Silver includes only qualifying final QC; the balance includes every recording not currently classified Gold/Silver, including pending QC. Speaker characteristics displays recorded audio with three decimal places, so it matches the Recorded audio card when contributor IDs are verified. The 500-hour production target uses Gold/Silver from production cohorts only; Pilot and QC Calibration do not count.</p></details>'
   .'</div>';
 return $html;
}

function msk1490_demographics(array $u): string {
 [$scope,$params]=scope_sql($u,'r');$scope.=msk1490_kind_scope('r');
 $rows=query("SELECT r.participant_id,COUNT(*) AS n,COALESCE(SUM(r.duration_ms),0) AS ms FROM recordings r WHERE 1=1 $scope AND r.file_status='stored' AND r.duplicate_of IS NULL AND r.duration_ms>0 GROUP BY r.participant_id",$params)->fetchAll();
 $durations=[];
 foreach($rows as $r){$pid=trim((string)($r['participant_id']??''));if(preg_match('/^P[0-9]{4,8}$/D',$pid))$durations[$pid]=(int)$r['ms'];}
 $people=msk1509_enrich_verified_gender($durations,msk1496_verified_people($durations));
 $reader=function_exists('msk137_contributor_metadata')?'msk137_contributor_metadata':static fn(string $pid):array=>[];
 $groups=msk1496_demographic_groups($durations,$people,$reader);
 $total=array_sum($durations);
 $coverageGender=msk1496_demographic_coverage($durations,$people,'gender');
 $coverageAge=msk1496_demographic_coverage($durations,$people,'age_group');
 $title=msk1494_labels();
 $html='<section id="msk1496-demographics" class="panel msk1490-section"><div class="panel-head"><div><div class="eyebrow">COHORT-FILTERED · '.h($title).'</div><h2>Speaker characteristics</h2><p class="msk1496-muted">All four breakdowns use the same verified recordings selected above. Percentages describe the share of <strong>recorded hours</strong>, not the percentage of contributors.</p></div></div>';
 $html.='<div class="msk1496-info-row"><span class="msk1496-kicker">'.number_format(count($durations)).' contributing speakers · '.msk1490_hours($total).' recorded</span><span class="msk1496-kicker">QC Calibration excluded</span></div>';
 $html.='<div class="msk1490-grid msk1496-demographics-grid">';
 foreach(['gender'=>'Gender','age_group'=>'Age group','district'=>'District','first_language'=>'First language'] as $field=>$label){
  $html.='<article class="msk1490-card"><div class="msk1496-info-row"><h3>'.h($label).'</h3>'.msk1513_speaker_hint($field,$label,$coverageGender,$coverageAge).'</div>';
  if(in_array($field,['gender','age_group'],true)){
   $coverage=$field==='gender'?$coverageGender:$coverageAge;
   $html.='<p class="msk1496-covers" hidden aria-hidden="true">Verified metadata coverage: <strong>'.number_format($coverage['percentage'],1).'% of selected recorded hours</strong></p>';
   if($coverage['known_ms']===0){
    $html.='<div class="msk1490-nodata">Awaiting verified '.h(strtolower($label)).' data for selected contributors.</div>';
    $html.='<p class="msk1496-card-explainer">The older project-wide demographic chart cannot be used as a cohort breakdown. Link the approved contributor roster by contributor ID to populate this chart.</p>';
   }else{$html.=msk1495_demographic_chart($groups[$field],$label);}
  } elseif($total<=0){$html.='<div class="msk1490-nodata">No stored recordings in this cohort selection.</div>';}
  else {$html.=msk1495_demographic_chart($groups[$field],$label);}
  $html.='</article>';
 }
 $html.='</div>';
 if($total>0 && ($coverageGender['known_ms']<$total || $coverageAge['known_ms']<$total)){
  $html.='<p class="msk1496-metadata-note"><strong>Demographic coverage:</strong> Gender and age-group data may be incomplete. The earlier aggregate chart covers a different source and time period; it must not be presented as the selected cohort statistics. Unlinked hours are explicitly marked <em>Not recorded</em> when a verified breakdown is available.</p>';
 }
 // V1514: never fetch/inject the unfiltered project-wide gender reference.
 // Only contributor-ID-linked gender from the selected recordings is shown.
 return $html.msk1513_speaker_help_assets().'</section>';
}
/** Supervisor workload scoped to the *verified Cohort 1 portion* of the
 * existing sample. Previous Pilot allocations are not silently reassigned.
 */
function msk1493_cohort_workload_html(array $u): string {
 if(($u['role']??'')!=='supervisor')return '';
 $cohorts=msk1494_nonpilot_selected();
 $html='<section class="panel msk1490-section"><div class="panel-head"><h2>My Tier 3 reviews · '.h(msk1494_labels($cohorts)).'</h2></div>';
 if(!$cohorts)return $html.'<p>Only Pilot is selected. The 10% Tier 3 production sample excludes Pilot and QC Calibration.</p></section>';
 try {
  if(!function_exists('msk1470_active_batch_id') || (int)($u['id']??0)<=0)return $html.'<p>There is no active sampling allocation.</p></section>';
  $batch=msk1470_active_batch_id();
  if($batch<1)return $html.'<p>The Tier 3 sample has not been activated.</p></section>';
  $t3=recording_cache_sql('qc_tier3','r');$scope=msk1494_scope_sql('r',$cohorts);
  $rec=query("SELECT COUNT(*) AS assigned,COALESCE(SUM(CASE WHEN $t3 IN ('accept','reject') THEN 1 ELSE 0 END),0) AS reviewed
   FROM qc_sample_items_v1470 si JOIN recordings r ON r.id=si.recording_id
   WHERE si.batch_id=? AND si.supervisor_id=? $scope",[$batch,(int)$u['id']])->fetch()?:[];
  $assigned=max(0,(int)($rec['assigned']??0));$reviewed=min($assigned,max(0,(int)($rec['reviewed']??0)));$remaining=$assigned-$reviewed;
  // V1518.1: All card targets use the existing authorized Tier 3 queue, never unrestricted voices.
  // The workload is Cohort 1 / selected production cohorts only (Pilot is not in this sample).
  $links=['type'=>'cohort','recording_filter'=>'1','cohort'=>$cohorts];
  $html.='<style id="msk1518-clickable-workload">'
    .'.msk1518-review-cards>a{cursor:pointer;text-decoration:none;color:inherit;transition:box-shadow .16s ease,transform .16s ease}'
    .'.msk1518-review-cards>a:hover{box-shadow:0 5px 18px rgba(30,46,85,.12);transform:translateY(-1px)}'
    .'.msk1518-review-cards>a:focus-visible{outline:3px solid #6557dc;outline-offset:3px}'
    .'.msk1518-review-cards>a:active{transform:none}'
    .'@media(prefers-reduced-motion:reduce){.msk1518-review-cards>a{transition:none}}'
    .'</style>';
  $html.='<div class="metrics three msk1518-review-cards">'
       .box_metric('Assigned',number_format($assigned),'All assigned Tier 3 sample recordings','review',array_merge($links,['state'=>'all']))
       .box_metric('Reviewed',number_format($reviewed),'Saved Tier 3 decisions','review',array_merge($links,['state'=>'reviewed']))
       .box_metric('Remaining',number_format($remaining),'Awaiting your review','review',array_merge($links,['state'=>'open']))
       .'</div>';
  $html.='<p class="msk1490-hint">Existing sampling allocations are preserved. Registering a new cohort does not silently change sample size or assign recordings; each cohort needs an approved sampled allocation.</p>';
  $html.='<a class="btn primary" href="'.h(linkto('review',array_merge($links,['state'=>'open']))).'">Continue assigned reviews</a>';
 }catch(Throwable $e){error_log('V1494 cohort workload unavailable: '.get_class($e));$html.='<p>Review workload cannot be calculated from the current sample. Existing decisions are unchanged.</p>';}
 return $html.'</section>';
}

/* V1496.5 — server-rendered Overview help. Only markup after existing report queries. */
function msk14965_hint_control(string $title, array $paragraphs): string {
    if (!$paragraphs) return '';
    $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return '<div class="msk14965-hint" data-msk14964="server-processed">'
      .'<button type="button" class="msk14965-hint-trigger" aria-label="'.$safeTitle.'" title="'.$safeTitle.'">?</button>'
      .'<span class="msk14965-popover" role="tooltip">'.implode('', $paragraphs).'</span></div>';
}
function msk14965_compact_overview_hints(string $html): string {
    // All content here was already generated by the original, authorized Overview.
    // Transform the final HTML (not the PHP source strings), preserving dynamic counts.
    $groups=['phase'=>[], 'cohort'=>[], 'demographics'=>[]];
    $pattern='~<p\\b[^>]*>.*?</p>~is';
    $rendered = preg_replace_callback($pattern, static function(array $hit) use (&$groups): string {
        $plain = preg_replace('~\\s+~u', ' ', trim(strip_tags($hit[0])));
        if (stripos($plain, 'Cohort filters automatically follow the registered list') !== false
            || preg_match('~synchronized recording\\(s\\) have no verified main-collection cohort mapping~i', $plain)) {
            $groups['phase'][]=$hit[0];
            return '<!--MSK14965_PHASE_NOTE-->';
        }
        if (stripos($plain, 'The filter appears immediately.') !== false
            && stripos($plain, 'Enrollment-level recording membership') !== false) {
            $groups['cohort'][]=$hit[0];
            return '<!--MSK14965_COHORT_NOTE-->';
        }
        if (stripos($plain,'Demographic coverage: Gender and age-group data may be incomplete') !== false
            || stripos($plain,'The older project-wide demographic chart cannot be used') !== false) {
            $groups['demographics'][]=$hit[0];
            return '<!--MSK14965_DEMOGRAPHICS_NOTE-->';
        }
        return $hit[0];
    }, $html);
    if (!is_string($rendered)) return $html; // Fail safely, never lose the Overview.
    $html=$rendered;
    if ($groups['phase']) {
        $headerPos=stripos($html,'Show recordings');
        $used=false;
        // Prefer a new CSS-native ? so hover, click/focus and touch all reveal the notes.
        // Keep the existing intro and add the two exact cohort explanations.
        if ($headerPos!==false) {
            $head=substr($html,$headerPos,2400);
            if (preg_match('~<details\\b[^>]*class="msk1490-details"[^>]*>\\s*<summary\\b[^>]*>\\s*\\?\\s*</summary>\\s*<div\\b[^>]*class="msk1490-help"[^>]*>(.*?)</div>\\s*</details>~si', $head, $matches, PREG_OFFSET_CAPTURE)) {
                $intro='<p>'.$matches[1][0].'</p>';
                $control=msk14965_hint_control('Recording cohort information',array_merge([$intro],$groups['phase']));
                $html=substr_replace($html,$control,$headerPos+$matches[0][1],strlen($matches[0][0]));
                $html=str_replace('<!--MSK14965_PHASE_NOTE-->','',$html);
                $used=true;
            }
        }
        if (!$used) {
            $note='<div class="msk14965-more-notes" data-msk14964="server-processed">'.implode('',$groups['phase']).'</div>';
            $marker='class="msk1490-help"';
            $helpPos=$headerPos===false?false:strpos($html,$marker,$headerPos);
            if ($helpPos!==false && ($end=strpos($html,'>',$helpPos))!==false) {
                $html=substr_replace($html,$note,$end+1,0);
                $html=str_replace('<!--MSK14965_PHASE_NOTE-->','',$html);
            } else {
                $control=msk14965_hint_control('Recording cohort information',$groups['phase']);
                $html=preg_replace('~<!--MSK14965_PHASE_NOTE-->~',$control,$html,1);
                $html=str_replace('<!--MSK14965_PHASE_NOTE-->','',$html);
            }
        }
    }
    if ($groups['cohort']) {
        $control=msk14965_hint_control('Cohort registration information',$groups['cohort']);
        // Put help immediately after Add cohort while keeping a fallback at the note location.
        $buttonPattern='~(<button\\b[^>]*>\\s*Add cohort\\s*</button>)~i';
        $count=0;
        $candidate=preg_replace_callback($buttonPattern,static function(array $match) use ($control):string { return $match[1].$control; },$html,1,$count);
        if ($count>0 && is_string($candidate)) {
            $html=str_replace('<!--MSK14965_COHORT_NOTE-->','',$candidate);
        } else {
            $html=str_replace('<!--MSK14965_COHORT_NOTE-->',$control,$html);
        }
    }
    if ($groups['demographics']) {
        // V1513: the chart header help buttons explain coverage and missing values.
        // Do not render a second orphan help icon below the four charts.
        $html=str_replace('<!--MSK14965_DEMOGRAPHICS_NOTE-->','',$html);
    }
    if ($groups['phase'] || $groups['cohort'] || $groups['demographics']) {
        $css=<<<'MSK14965CSS'
<style id="msk14965-overview-help-css">
.msk14965-hint{display:inline-flex;position:relative;vertical-align:middle;margin:0 4px;isolation:isolate;z-index:21}
.msk14965-hint-trigger{border:1px solid var(--line,#bcc6d3);border-radius:50%;background:var(--panel,#fff);color:var(--text,#263853);width:21px;height:21px;line-height:19px;display:inline-flex;justify-content:center;align-items:center;cursor:help;font-size:12px;font-weight:700;padding:0}
.msk14965-hint-trigger:focus-visible{outline:2px solid #6557db;outline-offset:2px}
.msk14965-popover{position:absolute;left:0;top:calc(100% + 7px);width:min(400px,calc(100vw - 48px));max-height:min(50vh,370px);overflow:auto;background:var(--panel,#fff);color:var(--text,#202f46);border:1px solid var(--line,#cad1dc);border-radius:10px;box-shadow:0 12px 26px rgba(0,0,0,.20);padding:13px 15px;box-sizing:border-box;font:400 12px/1.5 system-ui,sans-serif;text-align:left;white-space:normal;visibility:hidden;opacity:0;pointer-events:none;transition:opacity .12s ease;z-index:9999}
.msk14965-hint:hover .msk14965-popover,.msk14965-hint:focus-within .msk14965-popover{visibility:visible;opacity:1;pointer-events:auto}
.msk14965-popover p,.msk14965-more-notes p{font:inherit!important;color:inherit;margin:0 0 10px!important;opacity:1!important}
.msk14965-popover p:last-child,.msk14965-more-notes p:last-child{margin-bottom:0!important}
.msk14965-more-notes{padding-top:10px;margin-top:10px;border-top:1px solid var(--line,#d7ddeb);font:400 12px/1.5 system-ui,sans-serif}
@media(max-width:700px){.msk14965-popover{position:fixed;left:16px;right:16px;top:auto;bottom:16px;width:auto;max-height:55vh}}
</style>
MSK14965CSS;
        $html=$css.$html;
    }
    return $html;
}
/* Full original rendering logic follows; no query, cohort or demographic calculations changed. */
function msk1490_overview_page(array $u): string {
    return msk14965_compact_overview_hints(msk14965_original_overview_page($u));
}

function msk14965_original_overview_page(array $u): string {
 $k=msk1494_overview_kinds();
 [$scope,$args]=scope_sql($u,'r');$scope.=msk1490_kind_scope('r');
 $summary=msk1490_summary($u);
 $html=page_top('Overview','Choose Pilot or any production cohort to see recording, quality and demographic results for that selection.');
 $html.=msk1495_overview_styles().'<script src="assets/masakhane-overview-v1496.js?v=1496" defer></script><div class="msk1495-overview">';
 $html.=msk1490_overview_filter($u);
 $html.='<div class="msk1496-summary-strip"><span><strong>Selected collection:</strong> '.h(msk1494_labels()).'</span><span><strong>Based on verified recording-level cohort membership</strong> · Pilot and subsequent cohorts are separate; QC Calibration excluded.</span></div>';
 if(($u['role']??'')==='supervisor')$html.=msk1493_cohort_workload_html($u);
 $map=['total'=>['Tier 1 · Arrival QC','Automated QC on selected recordings'],'tier2'=>['Tier 2 · ASR scored','Scored from the synchronized QC register'],'tier3'=>['Tier 3 · Reviewed','Confirmed supervisor decisions'],'graded'=>['Final QC · Graded','Current synchronized final QC']];
 $params=msk1490_link_params();
 $html.='<div class="metrics four">';foreach($map as $col=>$info){$extra=$params;if($col==='tier3')$extra+=['state'=>'reviewed'];$html.=box_metric($info[0],number_format((int)($summary[$col]??0)),$info[1],'voices',$extra);} $html.='</div>';
 $recordedMs=max(0,(int)($summary['recorded_ms']??0));
 $usableMs=max(0,(int)($summary['usable_ms']??0));
 $notGoldSilverMs=max(0,$recordedMs-$usableMs);
 $html.='<div class="metrics three">'.box_metric('Recorded audio',msk1490_hours($recordedMs),'All stored non-duplicate audio · selected cohorts').box_metric('Usable Gold/Silver',msk1490_hours($usableMs),'Qualifying Gold/Silver only · selected cohorts').box_metric('Other / pending QC',msk1490_hours($notGoldSilverMs),'Recorded audio not classified as Gold/Silver').'</div>';
 // V1520: remove project-wide target comparisons from supervisor help, retain audio reconciliation.
 $msk1520AudioHelp=msk1516_audio_reconciliation($summary);
 if(($u['role']??'')==='supervisor'){
  $msk1520AudioHelp=str_replace('The 500-hour production target uses Gold/Silver from production cohorts only; Pilot and QC Calibration do not count.','',$msk1520AudioHelp);
  $msk1520AudioHelp=str_replace('Explain why recorded, usable and 500-hour target totals differ','Explain recorded, usable and pending audio totals',$msk1520AudioHelp);
 }
 $html.=$msk1520AudioHelp;
 $html.=msk1490_chart_html($u,$summary);
 /* V1520: project-wide 500-hour goal is admin-only; supervisor scope is sampled Tier 3 workload. */
 if(($u['role']??'')==='admin' && $k['real'] && msk1493_verified_collection_ready()){
  // V1515: the target is a production-only KPI, not an all-selected KPI.
  // Do not count Pilot Gold/Silver toward the production target.
  $onlyReal=msk1490_summary($u,['real'=>true,'test'=>false]);
  $use=max(0,(int)($onlyReal['usable_ms']??0));
  $target=500*3600000;$remaining=max(0,$target-$use);
  $progress=100*min(1,$use/$target);
  $selectedUsable=max(0,(int)($summary['usable_ms']??0));
  $pilotExcluded=$k['test']?max(0,$selectedUsable-$use):0;
  $productionNames=msk1494_labels(msk1494_nonpilot_selected());
  $explanation='All Overview figures follow Show recordings, but they measure different things. Recorded audio and the four speaker charts include the full duration of selected stored recordings, before final QC. Usable Gold/Silver includes only qualifying audio from the selected recordings. This 500-hour target includes only qualifying Gold/Silver from selected production cohorts; it excludes Pilot and QC Calibration. When Pilot and production are selected together, the target amount therefore differs from the combined usable amount.';
  $html.=msk1515_target_styles();
  $html.='<section class="panel msk1490-section msk1515-target-panel"><div class="msk1515-target-head"><h2>500-hour production target · '.h($productionNames).'</h2><details class="msk1515-target-help"><summary aria-label="Why production target differs from selected audio">?</summary><div class="msk1515-target-help-body">'.h($explanation).'</div></details></div><div class="msk1495-goal">'
    .msk1495_ring($progress,'#43baa2','Production target progress','of 500 hours')
    .'<div class="msk1495-goal-stats"><div class="msk1495-goal-stat"><span>Target-eligible Gold/Silver</span><strong>'.msk1490_hours($use).'</strong></div><div class="msk1495-goal-stat"><span>Remaining to 500 h</span><strong>'.msk1490_hours($remaining).'</strong></div><div class="msk1495-goal-stat"><span>Progress</span><strong>'.number_format($progress,2).'%</strong></div></div></div>';
  if($k['test'] && $pilotExcluded>0){
   // This concise reconciliation makes mixed-filter totals intelligible.
   // Each value is derived from the existing selected/production summaries.
   $html.='<div class="msk1515-goal-reconciliation" aria-label="Selected usable audio minus excluded Pilot equals target-eligible production audio">'
    .'<span>Selected Gold/Silver <strong>'.msk1490_hours($selectedUsable).'</strong></span><span aria-hidden="true">−</span>'
    .'<span>Pilot excluded <strong>'.msk1490_hours($pilotExcluded).'</strong></span><span aria-hidden="true">=</span>'
    .'<span>Target-eligible <strong>'.msk1490_hours($use).'</strong></span></div>';
  }
  $html.='</section>';
 }
 $html.=msk1490_demographics($u);
 $items=['pending'=>['QC pending','Awaiting arrival checks'],'flagged'=>['Needs review','Flagged on arrival'],'arrived_rejected'=>['QC rejected','Rejected at Tier 1'],'arrived_accepted'=>['QC accepted','Accepted at Tier 1'],'tier3_accept'=>['Tier 3 accepted','Supervisor decisions'],'tier3_reject'=>['Tier 3 rejected','Supervisor decisions']];
 $html.='<section class="panel msk1490-section"><h2>Quality control · selected recordings</h2><div class="metrics three">';
 foreach($items as $field=>$info)$html.=box_metric($info[0],number_format((int)($summary[$field]??0)),$info[1],'voices',msk1490_link_params());
 $html.='</div></section>';
 [$scope2,$args2]=scope_sql($u,'r');$scope2.=msk1490_kind_scope('r');
 $submissions=(int)query('SELECT COUNT(*) FROM review_drafts d JOIN recordings r ON r.id=d.recording_id WHERE 1=1'.$scope2,$args2)->fetchColumn();
 $followups=(int)query('SELECT COUNT(*) FROM followups f JOIN recordings r ON r.id=f.recording_id WHERE 1=1'.$scope2,$args2)->fetchColumn();
 $html.='<section class="panel msk1490-section"><h2>Review activity · selected recordings</h2><div class="metrics two">'.box_metric('Review submissions',number_format($submissions),'Local review records for selected phase').box_metric('Follow-ups',number_format($followups),'Follow-ups on selected recordings').'</div>';
 $html.='<div class="msk1490-review-links"><a href="'.h(linkto('voices',msk1490_link_params())).'">View selected recordings</a><a href="'.h(linkto('notifications')).'">New recordings</a></div></section>';
 $html.='</div>';
 return $html;
}
