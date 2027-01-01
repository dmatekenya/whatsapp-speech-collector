<?php
declare(strict_types=1);

/* V1507 shared contextual help: authenticated HTML pages only.
 * A separate same-origin asset controls presentation; all original metric
 * calculations, permissions, and QC code remain unchanged. Never buffer
 * media, API, POST, export or private file responses. */
$msk1507HelpPages = [
 'overview','production','recordings','voices','review','queue','review_submissions',
 'reconciliation','notifications','contributors','contributor','voice','followups',
 'reports','supervisors','assignments','audit','feedback','integration','settings',
 'profile','qc_sampling','audio_library','admin_assessment',
 'prompt_review','text_review','prompt_annotations','prompt_media','annotation_deadlines',
 'staff119_change_password','staff119_reset'
];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && in_array((string)($_GET['page'] ?? 'overview'), $msk1507HelpPages, true)) {
 ob_start(static function (string $html): string {
  foreach (headers_list() as $header) {
   if (stripos($header, 'Content-Type:') === 0
       && stripos($header, 'text/html') === false) return $html;
  }
  if (stripos($html, '<html') === false || stripos($html, '</body') === false
      || stripos($html, '</head') === false || stripos($html, 'MSK1507_HELP_UI') !== false) return $html;
  $css='<link rel="stylesheet" href="assets/msk1507_guidance_help.css?v=1507">';
  $js='<script src="assets/msk1507_guidance_help.js?v=1507" defer></script>';
  $head=preg_replace('~</head\s*>~i', '<!-- MSK1507_HELP_UI -->'.$css.'$0', $html, 1);
  if (!is_string($head)) return $html;
  $result=preg_replace('~</body\s*>~i', $js.'$0', $head, 1);
  return is_string($result) ? $result : $html;
 });
}
require_once __DIR__.'/supervisor_contributors_v1460.php';
require_once __DIR__.'/recording_prompt_taxonomy.php';
require_once __DIR__.'/contributor_hours_v108.php';
require_once __DIR__.'/contributor_management_v109.php';
require_once __DIR__.'/contributor_management_v111.php';
require_once __DIR__.'/contributor_management_v115.php';
require_once __DIR__.'/overview_recording_types_v1480.php';
require_once __DIR__.'/collection_cohorts_v1494.php'; // V1494 dynamic verified registry
require_once __DIR__.'/contributor_cohorts_v1494.php'; // V1494 contributor cohort reporting
require_once __DIR__.'/overview_phase_v1490.php'; // V1493 COLLECTION-ONLY OVERVIEW
require_once __DIR__.'/supervisor_workload_v1472.php';
require_once __DIR__.'/contributor_contact_v1455.php';
function get_str(string $name,string $default=''): string {return mbcut(trim((string)($_GET[$name]??$default)),120);}
function date_filter_sql(string $from,string $to,string $alias='r'): array {
 $w='';$args=[];
 if($from!=='') {[$s]=ml_day_bounds($from);$w.=' AND '.$alias.'.received_at >= ?';$args[]=$s;}
 if($to!=='') {[, $end]=ml_day_bounds($to);$w.=' AND '.$alias.'.received_at < ?';$args[]=$end;}
 return [$w,$args];
}
function records_conditions(array $u,string $alias='r'): array {
 $terms=[];$params=[];
 [$scope,$scopeArgs]=scope_sql($u,$alias);$terms[]=$scope;$params=array_merge($params,$scopeArgs);
 $search=get_str('search');if($search!==''){
   if(ctype_digit($search)){$terms[]=" AND ($alias.id=? OR $alias.participant_id LIKE ?)";$params[]=(int)$search;$params[]='%'.$search.'%';}
   else{$terms[]=" AND $alias.participant_id LIKE ?";$params[]='%'.$search.'%';}
 }
 $qc=get_str('qc');if(in_array($qc,['accepted','pending','needs_review','rejected'],true)){$terms[]=" AND $alias.qc_status=?";$params[]=$qc;}
 $prompt=get_str('prompt');
 if(in_array($prompt,['sentence','image','free_speech','conversation_starter'],true)){
   $terms[]=" AND LOWER(COALESCE($alias.prompt_type,'')) = ?";
   $params[]=$prompt;
 }elseif($prompt==='unclassified'){
   $terms[]=" AND ($alias.prompt_type IS NULL OR LOWER($alias.prompt_type) NOT IN ('sentence','image','free_speech','conversation_starter'))";
 }
 $day=get_str('day');$from=get_str('from',$day);$to=get_str('to',$day);
 [$dateSql,$dateArgs]=date_filter_sql($from,$to,$alias);$terms[]=$dateSql;$params=array_merge($params,$dateArgs);
 $state=get_str('state');
 $human=get_str('human');
 if(in_array($human,['accept','reject'],true)){$terms[]=' AND '.recording_cache_sql('qc_tier3',$alias).'=?';$params[]=$human;}
 elseif($human==='pending')$terms[]=' AND '.recording_cache_sql('qc_tier3',$alias).' IS NULL';
 $tier2=get_str('tier2');if(in_array($tier2,['1','2','3','4'],true)){$terms[]=' AND '.recording_cache_sql('qc_tier2',$alias).'=?';$params[]=(int)$tier2;}elseif($tier2==='pending')$terms[]=' AND '.recording_cache_sql('qc_tier2',$alias).' IS NULL';
 $final=get_str('final');if(in_array($final,['gold','silver','bronze','rejected'],true)){$terms[]=' AND '.recording_cache_sql('qc_final',$alias).'=?';$params[]=$final;}elseif($final==='pending')$terms[]=' AND '.recording_cache_sql('qc_final',$alias).' IS NULL';
 if($state==='open')$terms[]=' AND '.recording_cache_sql('qc_tier3',$alias).' IS NULL';
 elseif($state==='reviewed')$terms[]=' AND '.recording_cache_sql('qc_tier3',$alias).' IS NOT NULL';
 if(get_str('type')==='cohort'){$terms[]=msk1494_scope_sql($alias,msk1494_selected($_GET));}
 if(in_array(get_str('type'),['real','test','collection'],true)){
  $kind=get_str('type');$terms[]=msk1494_scope_sql($alias,$kind==='real'?['cohort-1']:($kind==='test'?['pilot']:array_keys(msk1494_catalog())));
 }
 return [implode('',$terms),$params];
}
function msk1453_review_width_style(): string {
 // V145.3: scope all width changes to the production review pages.
 return <<<'HTML'
<style id="msk1453-width">
/* Use the available space on desktop without widening any other dashboard page. */
main.content:has(.msk1453-wide-review),main.content:has(.msk1453-wide-queue),
.content:has(.msk1453-wide-review),.content:has(.msk1453-wide-queue){
 width:100%!important;max-width:none!important;min-width:0!important;box-sizing:border-box!important;
 padding-inline:clamp(12px,2vw,36px)!important;
}
.msk1453-wide-review,.msk1453-wide-queue{width:100%!important;max-width:none!important;min-width:0!important;margin-inline:0!important}
.msk1455-contact-card{min-width:0!important;padding:13px!important}
.msk1455-contact-lines{display:flex;flex-direction:column;gap:7px;margin-top:9px;min-width:0}
.msk1455-contact-lines>div{display:flex;gap:7px;align-items:baseline;flex-wrap:wrap;min-width:0;font-size:13px;line-height:1.45}
.msk1455-contact-lines span{opacity:.72;flex:0 0 90px}
.msk1455-contact-lines strong{font-size:14px;min-width:0;overflow-wrap:anywhere;word-break:normal}
.msk1455-contact-source,.msk1455-private-note{font-size:11px;opacity:.8;margin:9px 0 0}
.msk1455-contact-directory{font-size:12px;display:inline-block;margin-top:8px}
.msk1455-contact-row{margin-top:9px!important;display:grid!important;grid-template-columns:minmax(0,1fr)!important;width:100%!important}
@media(max-width:720px){.msk1455-contact-card{padding:10px!important}.msk1455-contact-lines span{flex-basis:85px}}

.msk1453-wide-queue .panel,.msk1453-wide-review .panel{max-width:none!important;min-width:0}
.msk1453-wide-queue .filter-grid{grid-template-columns:repeat(auto-fit,minmax(190px,1fr))!important;gap:10px!important}
.msk1453-wide-queue .table-scroll{display:block;max-width:100%;overflow-x:auto;overscroll-behavior-x:contain;-webkit-overflow-scrolling:touch}
.msk1453-wide-queue .table-scroll table{width:100%;min-width:1370px;table-layout:auto}
.msk1453-wide-queue .table-scroll th,.msk1453-wide-queue .table-scroll td{white-space:normal!important;word-break:normal!important;overflow-wrap:anywhere;vertical-align:middle}
.msk1453-wide-queue .table-scroll th:nth-child(6),.msk1453-wide-queue .table-scroll td:nth-child(6),
.msk1453-wide-queue .table-scroll th:nth-child(7),.msk1453-wide-queue .table-scroll td:nth-child(7){min-width:165px}
.msk1453-wide-queue .table-scroll th:last-child,.msk1453-wide-queue .table-scroll td:last-child{min-width:132px;white-space:nowrap!important}
@media(min-width:1101px){
 .msk1453-wide-review .msk142-review-layout{display:grid!important;grid-template-columns:minmax(0,1.75fr) minmax(330px,0.95fr)!important;
 grid-template-areas:"player context" "form context" "history history";gap:14px 18px;align-items:start}
 .msk1453-wide-review .msk142-player-block{grid-area:player;min-width:0}
 .msk1453-wide-review .msk142-review-form{grid-area:form;min-width:0}
 .msk1453-wide-review .msk142-context-cards{grid-area:context;min-width:0}
 .msk1453-wide-review .msk142-review-history{grid-area:history;min-width:0}
 .msk1453-wide-review .msk142-context-cards .metrics{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:9px!important;margin-bottom:9px!important}
 .msk1453-wide-review .msk142-context-cards .metric-card{min-width:0!important;padding:13px!important}
 .msk1453-wide-review .msk142-context-cards .metric-value{font-size:clamp(16px,1.4vw,21px)!important;line-height:1.3!important;overflow-wrap:anywhere;word-break:normal}
 .msk1453-wide-review .msk142-context-cards .metric-desc{font-size:11px!important;line-height:1.3!important}
 .msk1453-wide-review .msk142-player-block .panel,.msk1453-wide-review .msk142-review-form .panel{margin:0!important}
 .msk1453-wide-review .msk142-player-block audio{width:100%!important;max-width:100%!important}
}
@media (min-width:721px) and (max-width:1100px){
 .msk1453-wide-review .msk142-review-layout{display:flex!important;flex-direction:column!important;gap:10px!important}
 .msk1453-wide-review .msk142-player-block{order:0;width:100%}
 .msk1453-wide-review .msk142-review-form{order:1;width:100%}
 .msk1453-wide-review .msk142-context-cards{order:2;width:100%}
 .msk1453-wide-review .msk142-review-history{order:3;width:100%}
}
@media(max-width:720px){
 main.content:has(.msk1453-wide-review),main.content:has(.msk1453-wide-queue){padding-inline:10px!important}
 .msk1453-wide-queue .filter-grid{grid-template-columns:1fr!important}
}
</style>
HTML;
}

function record_listing(array $u,string $mode='voices'): string {
 $isReview=in_array($mode,['review','queue'],true);$isNotifications=$mode==='notifications';$state=get_str('state');
 [$where,$params]=records_conditions($u);
 if($isReview && msk1470_active_batch_id()>0)$where.=msk1470_sample_sql('r');
 $rptDomain=get_str('domain');$rptTopic=get_str('topic');$rptStatus=get_str('classification');
 $where.=rpt_filter_sql($rptDomain,$rptTopic,$rptStatus);
 // MSK_V145_QUEUE_ELIGIBILITY: Tier-1 rejected (including too_short/too_long) is not Tier-3 work.
 if($isReview)$where.=" AND r.qc_status<>'rejected' AND r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0 AND NOT EXISTS (SELECT 1 FROM review_drafts rd WHERE rd.recording_id=r.id AND rd.decision='flag')";
 if($isNotifications && $state==='unseen'){$where.=' AND r.id > COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)';$params[]=(int)$u['id'];}
 if($isNotifications && $state==='seen'){$where.=' AND r.id <= COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)';$params[]=(int)$u['id'];}
 $per=25;$page=max(1,min(10000,(int)($_GET['p']??1)));$offset=($page-1)*$per;
 $total=count_value('SELECT COUNT(*) FROM recordings r WHERE 1=1'.$where,$params);
 if($isReview && get_str('state')==='' && get_str('human')===''){$where.=' AND '.recording_cache_sql('qc_tier3').' IS NULL';$total=count_value('SELECT COUNT(*) FROM recordings r WHERE 1=1'.$where,$params);}
 $sort=$isReview?"CASE r.qc_status WHEN 'needs_review' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END, r.received_at DESC":"r.received_at DESC";
 $draftStateSql=cache_column('review_drafts','production_state')?'rd.production_state':"'draft'";
 $sql="SELECT r.*, (SELECT CONCAT(UPPER(LEFT(rd.decision,1)),SUBSTRING(rd.decision,2),' · ',{$draftStateSql}) FROM review_drafts rd WHERE rd.recording_id=r.id ORDER BY rd.id DESC LIMIT 1) AS draft_state FROM recordings r WHERE 1=1 $where ORDER BY $sort LIMIT $per OFFSET $offset";
 $rows=query($sql,$params)->fetchAll();
 // R157: reverify exact current supervisor assignment before rendering links.
 $rows=msk157_visible_rows($u,$rows,'id');
 $head=match($mode){'review'=>'Production review workspace','queue'=>'Review queue','notifications'=>'New recordings & notifications','recordings'=>'Recording history',default=>'Production voices'};
 $desc=$isReview?'Tier 1 rejected audio (including too-short and too-long clips) is excluded from supervisor review.':($isNotifications?'Incoming production metadata synchronized from the authorized collector.':'Search recording metadata, filter by Malawi dates and open a recording to listen and review.');
 if(($u['role']??'')==='supervisor' && msk1470_active_batch_id()>0)
    $desc.=' Only recordings specifically assigned to your active 10% sample can be opened.';
 $html=page_top($head,$desc);
 if($isReview)$html.=msk1453_review_width_style().'<div class="msk1453-wide-queue">';
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="'.h($mode).'">';
 if(in_array(get_str('type'),['real','test','collection','cohort'],true))$html.='<input type="hidden" name="type" value="'.h(get_str('type')).'">';
 if(get_str('type')==='cohort'){
  $html.='<input type="hidden" name="recording_filter" value="1">';
  foreach(msk1494_selected() as $slug)$html.='<input type="hidden" name="cohort[]" value="'.h($slug).'">';
 }
 $html.='<label>Contributor or recording ID<input type="search" name="search" value="'.h(get_str('search')).'" placeholder="P0020 or 183"></label>';
 $html.='<label>From date (Malawi)<input type="date" name="from" value="'.h(get_str('from',get_str('day'))).'"></label>';
 $html.='<label>To date<input type="date" name="to" value="'.h(get_str('to',get_str('day'))).'"></label>';
 $qcOptions=[''=>'All QC statuses','needs_review'=>'Needs human review','pending'=>'Pending','accepted'=>'Accepted'];
 if(!$isReview)$qcOptions['rejected']='Rejected (archive)';
 $html.='<label>Arrival QC<select name="qc">'.select_options($qcOptions,get_str('qc')).'</select></label>';
 $html.='<label>Prompt type<select name="prompt">'.select_options([''=>'All prompt types','sentence'=>'Reading sentences','image'=>'Pictures','free_speech'=>'Free speech','conversation_starter'=>'Conversation starter','unclassified'=>'Unclassified / unassigned'],get_str('prompt')).'</select></label>';
 $html.=rpt_filter_fields($rptDomain,$rptTopic);
 // Classification review state is retained in the private mapping, but not exposed as a label in this page.
 $html.='<label>Tier 3 supervisor decision<select name="human">'.select_options([''=>'All decisions','pending'=>'Not reviewed','accept'=>'Accepted','reject'=>'Rejected'],get_str('human')).'</select></label>';
 $html.='<label>Tier 2 ASR<select name="tier2">'.select_options([''=>'All ASR scores','pending'=>'Not scored','1'=>'1 / 4','2'=>'2 / 4','3'=>'3 / 4','4'=>'4 / 4'],get_str('tier2')).'</select></label>';
 $html.='<label>Final QC<select name="final">'.select_options([''=>'All final QC','pending'=>'Not yet graded','gold'=>'Gold','silver'=>'Silver','bronze'=>'Bronze','rejected'=>'Rejected'],get_str('final')).'</select></label>';
 $html.='<label>Review / notification state<select name="state">'.select_options($isNotifications?[''=>'All notifications','unseen'=>'Unseen','seen'=>'Seen']:[''=>'All recordings','all'=>'All assigned sample','open'=>'Not reviewed','reviewed'=>'Reviewed'],get_str('state')).'</select></label>';
 $html.='<div class="form-buttons"><button class="btn primary" type="submit">Load recordings</button><a class="btn outline" href="'.h(linkto($mode)).'">Clear</a></div></form></div>';
 if($mode==='recordings') $html.=record_calendar($u);
 if($isNotifications){$seen=count_value('SELECT COUNT(*) FROM recordings r WHERE r.id>COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)'.scope_sql($u)[0],array_merge([(int)$u['id']],scope_sql($u)[1]));$html.='<div class="metrics two">'.box_metric('Unseen recordings',(string)$seen,'Per-user notification cursor','notifications',['state'=>'unseen']).box_metric('Accessible production voices',(string)count_value('SELECT COUNT(*) FROM recordings r WHERE 1=1'.scope_sql($u)[0],scope_sql($u)[1]),'Assigned contributor recordings','voices').'</div>';
 $html.='<form method="post" action="'.h(linkto('mark_seen')).'" class="inline-form">'.csrf_input().'<button class="btn outline" type="submit">Mark all available recordings as seen</button></form>';
 }
 $html.=rpt_styles().rpt_summary_html();
 if(!rpt_map())$html.='<div class="notice warning">No approved or provisional taxonomy mapping is available. Recording labels have not been inferred.</div>';
 $html.=panel_start('Recordings','Matched: '.number_format($total).' · 25 per page · Times displayed in Malawi local time');
 $html.='<div class="table-scroll"><table><thead><tr><th>Recording</th><th>Contributor</th><th>Received (Malawi)</th><th>Duration</th><th>Prompt type</th><th>Main domain</th><th>Topic</th><th>Tier 1 · Arrival</th><th>Tier 2 · ASR</th><th>Tier 3 · Human</th><th>Final QC</th><th>Action</th></tr></thead><tbody>';
 foreach($rows as $r){$rptLabel=rpt_label_for_recording((int)$r['id'], $r['prompt_type']??null);$html.='<tr><td><b>#'.h($r['id']).'</b></td><td><a href="'.h(linkto('contributor',['id'=>$r['participant_id']])).'">'.h($r['participant_id']).'</a></td><td>'.h(date_ml($r['received_at'])).'</td><td>'.h(duration($r['duration_ms']===null?null:(int)$r['duration_ms'])).'</td><td>'.h(prompt_label($r['prompt_type']??null)).'</td><td>'.rpt_display_cell($rptLabel,'domain').'</td><td>'.rpt_display_cell($rptLabel,'topic').'</td><td><span class="pill '.h($r['qc_status']).'">'.h(status_label($r['qc_status'])).'</span></td><td>'.h(($r['qc_tier2']??null)===null?'Not scored':(string)$r['qc_tier2'].' / 4').'</td><td>'.h(match($r['qc_tier3']??null){'accept'=>'Accepted','reject'=>'Rejected',default=>'Not reviewed'}).'</td><td>'.h(($r['qc_final']??null)===null?'Not graded':ucfirst((string)$r['qc_final'])).'</td><td><a class="btn small outline" href="'.h(linkto('voice',['id'=>$r['id']])).'">Listen & review →</a></td></tr>';}
 if(!$rows)$html.='<tr><td colspan="12" class="no-data">No synchronized recordings match these filters. Verify synchronization or change the date/QC filters.</td></tr>';
 $paginationFilter=array_filter(['page'=>$mode,'search'=>get_str('search'),'from'=>get_str('from',get_str('day')),'to'=>get_str('to',get_str('day')),'qc'=>get_str('qc'),'prompt'=>get_str('prompt'),'domain'=>$rptDomain,'topic'=>$rptTopic,'classification'=>$rptStatus,'state'=>$state,'human'=>get_str('human'),'tier2'=>get_str('tier2'),'final'=>get_str('final'),'type'=>get_str('type')]);
 if(get_str('type')==='cohort')$paginationFilter+=['recording_filter'=>'1','cohort'=>msk1494_selected()];
 $html.='</tbody></table></div>'.pagination($page,$total,$per,$paginationFilter).'</section>';
 $html.=rpt_filter_script();
 if($isReview)$html.='</div>';
 return $html;
}
function select_options(array $options,string $selected): string { $html='';foreach($options as $value=>$label)$html.='<option value="'.h((string)$value).'"'.((string)$value===$selected?' selected':'').'>'.h($label).'</option>';return $html; }
function record_calendar(array $u): string {
 $month=get_str('month',substr(ml_today(),0,7));if(!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/',$month))$month=substr(ml_today(),0,7);
 $first=new DateTimeImmutable($month.'-01',new DateTimeZone(APP_TIMEZONE));$days=(int)$first->format('t');
 [$a,$b]=date_filter_sql($month.'-01',$first->modify('+1 month')->modify('-1 day')->format('Y-m-d'));
 [$scope,$args]=scope_sql($u);
 $sql="SELECT DATE(DATE_ADD(r.received_at,INTERVAL 2 HOUR)) AS local_day,COUNT(*) AS n FROM recordings r WHERE 1=1 $scope $a GROUP BY local_day ORDER BY local_day";
 $counts=[];foreach(query($sql,array_merge($args,$b))->fetchAll() as $r)$counts[$r['local_day']]=(int)$r['n'];
 $html=panel_start('Recording dates · '.$first->format('F Y'),'Click a date to display that day’s production recordings. Zero means no entries in the synchronized catalog.');
 $html.='<div class="calendar-bar"><a class="btn outline small" href="'.h(linkto('recordings',['month'=>$first->modify('-1 month')->format('Y-m')])).'">← Previous</a><b>'.h($first->format('F Y')).'</b><a class="btn outline small" href="'.h(linkto('recordings',['month'=>$first->modify('+1 month')->format('Y-m')])).'">Next →</a></div><div class="daygrid">';
 for($d=1;$d<=$days;$d++){$date=$month.'-'.str_pad((string)$d,2,'0',STR_PAD_LEFT);$count=$counts[$date]??0;$selected=get_str('day')===$date?' chosen':'';$html.='<a class="daycell'.$selected.'" href="'.h(linkto('recordings',['month'=>$month,'day'=>$date])).'"><span>'.$d.'</span><strong>'.$count.'</strong></a>';}
 return $html.'</div></section>';
}

function prompt_group(?string $type): string {
 $key=strtolower(trim((string)$type));
 return in_array($key,['sentence','image','free_speech','conversation_starter'],true)?$key:'unclassified';
}
function prompt_label(?string $type): string {
 return match(prompt_group($type)){
  'sentence'=>'Reading sentences','image'=>'Pictures','free_speech'=>'Free speech',
  'conversation_starter'=>'Conversation starter',default=>'Unclassified / unassigned'
 };
}
/** Only stored, measured, real, non-duplicate recording duration counts in type charts. */
function prompt_chart_data(array $u): array {
 [$scope,$args]=scope_sql($u);
 $scope.=msk1480_scope_sql('r');
 $out=[];
 foreach(['sentence','image','free_speech','conversation_starter','unclassified'] as $key){
   $out[$key]=['recordings'=>0,'recorded_ms'=>0,'accepted_ms'=>0,'pending_ms'=>0,'review_ms'=>0,'rejected_ms'=>0];
 }
 $finalCol=recording_cache_sql('qc_final');
 $rows=query("SELECT r.prompt_type,{$finalCol} AS qc_final,COALESCE(SUM(r.duration_ms),0) AS ms,COUNT(*) AS n
    FROM recordings r WHERE r.file_status='stored' AND r.is_test IN (0,1) AND r.duplicate_of IS NULL
    AND r.duration_ms IS NOT NULL AND r.duration_ms>0 $scope
    GROUP BY r.prompt_type,{$finalCol}",$args)->fetchAll();
 foreach($rows as $row){
  $key=prompt_group($row['prompt_type']??null);
  $ms=(int)$row['ms']; $n=(int)$row['n'];
  $out[$key]['recorded_ms']+=$ms;
  $out[$key]['recordings']+=$n;
  $status=match((string)$row['qc_final']){
   'gold'=>'accepted_ms','silver'=>'accepted_ms','rejected'=>'rejected_ms',default=>'pending_ms'
  };
  if($status!==null)$out[$key][$status]+=$ms;
 }
 return $out;
}
function prompt_hours(int $ms): string {return number_format($ms/3600000,3,'.',',');}
function prompt_ring(int $numerator,int $denominator,string $color='#16b69a'): string {
 $percent=$denominator>0?min(100,max(0,100*$numerator/$denominator)):0.0;
 $stop=number_format($percent,4,'.','');
 return 'background:conic-gradient('.$color.' 0% '.$stop.'%, #e8e9f8 '.$stop.'% 100%)';
}
/**
 * Four colored donuts show RECORDED AUDIO share across classified prompt types.
 * The companion breakdown shows QC-ACCEPTED duration by category, not recorded mix.
 * The separate 500-hour target remains ACCEPTED ONLY.
 */
function prompt_type_pies(array $u): string {
 $data=prompt_chart_data($u);
 $types=[
  'sentence'=>['Reading sentences','#6d58e8'],
  'image'=>['Pictures','#43baa2'],
  'free_speech'=>['Free speech','#5b9ff5'],
  'conversation_starter'=>['Conversation starter','#efae4e']
 ];
 $known=0;$knownAccepted=0;
 foreach($types as $key=>$item){$known+=$data[$key]['recorded_ms'];$knownAccepted+=$data[$key]['accepted_ms'];}
 $missing=$data['unclassified'];$meta=setting('prompt_metadata_available','0')==='1';
 $html='<section class="panel prompt-panel"><div class="panel-head"><div><div class="eyebrow">SOURCE CLASSIFICATION · '.h(msk1480_kind_name()).'</div><h2>Recording progress by prompt type</h2><p>Each colored ring represents recorded duration for one prompt type. The usable-hours summary counts only gold/silver final QC; arrival and human QC are separate.</p></div></div>';
 if(!$meta){
  $html.='<div class="notice warning">Prompt types are not currently available from the production gateway. The chart does not guess classifications.</div>';
 }elseif($missing['recordings']>0){
  $html.='<div class="notice warning">'.number_format($missing['recordings']).' stored recording(s) have no matching assignment type and are excluded from the four-category comparison until verified.</div>';
 }
 $html.='<div class="prompt-category-grid">';
 foreach($types as $type=>$item){
  [$name,$color]=$item;$r=$data[$type];
  $recorded=$r['recorded_ms'];$accepted=$r['accepted_ms'];$unaccepted=max(0,$recorded-$accepted);
  $portion=$known>0?100*$recorded/$known:0.0;
  $html.='<a class="prompt-category-card" href="'.h(linkto('voices',array_merge(['prompt'=>$type],msk1480_recording_link_params()))).'" aria-label="Open '.h($name).' recordings">';
  $html.='<div class="prompt-category-heading"><span class="prompt-type-heading">'.h($name).'</span><span aria-hidden="true">↗</span></div>';
  $html.='<div class="prompt-ring" style="'.h(prompt_ring($recorded,$known,$color)).'" role="img" aria-label="'.h($name).': '.number_format($portion,1).' percent of classified recorded duration">';
  $html.='<div class="prompt-ring-inner"><b>'.number_format($portion,1).'%</b><small>of total recorded</small></div></div>';
  $html.='<div class="prompt-kpi"><span>Recorded</span><b>'.prompt_hours($recorded).' h</b></div>';
  $html.='<div class="prompt-kpi"><span>Usable (gold/silver)</span><b>'.(setting('qc_final_available','0')==='1'?prompt_hours($accepted).' h':'—').'</b></div>';
  $html.='<div class="prompt-kpi"><span>Bronze/rejected/unverified</span><b>'.(setting('qc_final_available','0')==='1'?prompt_hours($unaccepted).' h':'—').'</b></div>';
  $html.='<div class="prompt-small">'.number_format($r['recordings']).' eligible recorded clips · View recordings</div></a>';
 }
 $html.='</div>';
 if(msk1480_has_real()){
 $verified=setting('qc_final_available','0')==='1';
 $acceptedMs=$verified?(int)setting('usable_ms','0'):0;
 $targetMs=(int)(APP_TARGET_HOURS*3600000);
 $remainingMs=$verified?max(0,$targetMs-$acceptedMs):0;
 $targetPercent=$verified?min(100,100*$acceptedMs/$targetMs):0;
 $html.='<div class="prompt-aggregate"><div class="prompt-aggregate-main"><div class="prompt-aggregate-title"><span class="eyebrow">ALL FOUR TYPES · PROJECT TOTAL</span><h3>500-hour usable-audio target (real recordings only)</h3><p>Only final gold/silver audio counts toward the 500-hour usable target. The four prompt cards show the selected recording types; the target above counts real recordings only.</p></div>';
 $html.='<div class="prompt-aggregate-row"><div class="prompt-ring prompt-ring-large" style="'.h($verified?prompt_ring($acceptedMs,$targetMs):'background:#e8e9f8;').'" role="img" aria-label="'.h($verified?'Usable goal completion '.number_format($targetPercent,2).' percent':'Final quality labels have not yet been verified').'"><div class="prompt-ring-inner"><b>'.($verified?number_format($targetPercent,2).'%':'—').'</b><small>of 500 hours</small></div></div>';
 $html.='<div class="prompt-aggregate-stats"><div><small>Usable gold/silver (all types)</small><strong>'.($verified?prompt_hours($acceptedMs).' h':'—').'</strong></div><div><small>Remaining to 500-hour goal</small><strong>'.($verified?prompt_hours($remainingMs).' h':'—').'</strong></div><div><small>Selected recorded before QC (including unclassified)</small><strong>'.prompt_hours($known+$missing['recorded_ms']).' h</strong></div></div></div></div>';
 }else{ $html.='<div class="prompt-aggregate"><div class="prompt-aggregate-main"><p class="msk1480-goal-note">The 500-hour production target applies only to real recordings; it is not calculated for pilot/test audio.</p></div>'; }
 $html.='<div class="prompt-breakdown"><strong>Usable gold/silver duration by prompt type</strong><p class="prompt-small">Share of independently usable eligible duration. Unreviewed and rejected recordings are not included.</p>';
 foreach($types as $key=>$item){
  [$name,$color]=$item;
  $typeAccepted=$data[$key]['accepted_ms'];
  $portion=$knownAccepted>0?100*$typeAccepted/$knownAccepted:0;
  $html.='<a class="prompt-breakdown-row" href="'.h(linkto('voices',array_merge(['prompt'=>$key,'state'=>'reviewed'],msk1480_recording_link_params()))).'"><span>'.h($name).' · '.prompt_hours($typeAccepted).' h</span><b>'.number_format($portion,1).'%</b><div class="prompt-mini-bar"><div style="background:'.h($color).';width:'.number_format($portion,3,'.','').'%"></div></div></a>';
 }
 $html.='<div class="prompt-accepted-total"><span>Usable classified audio</span><strong>'.prompt_hours($knownAccepted).' h</strong></div>';
 $html.='</div></div>';
 if($missing['recordings']>0){$html.='<p class="prompt-unclassified"><a href="'.h(linkto('voices',array_merge(['prompt'=>'unclassified'],msk1480_recording_link_params()))).'">'.number_format($missing['recordings']).' unclassified / unassigned clips ('.prompt_hours($missing['recorded_ms']).' h) — investigate source links</a></p>';}
 return $html.'</section>';
}

function hours_info(): array {
 $verified=setting('qc_final_available','0')==='1';
 $usable=$verified?(int)setting('usable_ms','0'):null;
 $hours=$usable===null?null:$usable/3600000;
 $pct=$hours===null?0:min(100,max(0,$hours/APP_TARGET_HOURS*100));
 return ['verified'=>$verified,'accepted'=>$usable,'hours'=>$hours,'pct'=>$pct,'stored'=>setting('stored'),'last'=>sync_timestamp()];
}
function progress_panel(): string {
 $a=hours_info();$pct=$a['verified']?number_format((float)$a['pct'],2):'—';
 $usable=$a['verified']?number_format((float)$a['hours'],3):'—';
 $collected=setting('collected_ms');$collectedText=$collected!==null?number_format((int)$collected/60000,2).' min':'—';
 $bronze=setting('bronze_ms');$rejected=setting('rejected_final_ms');
 $html='<section class="panel progress-panel"><div class="eyebrow">DUNSTAN QUALITY CONTRACT · DISTINCT METRICS</div><div class="panel-head"><div><h2>Collected versus usable speech</h2><p>Collected follows the current answered contributor prompts (real, stored, non-duplicate, not rejected on arrival). Usable follows final gold or silver labels. Bronze and rejected are not usable.</p></div></div>';
 $html.='<div class="metrics four">'.box_metric('Collected minutes',$collectedText,'Tier 1, not rejected on arrival').box_metric('Usable minutes',$a['verified']?number_format((int)setting('usable_ms','0')/60000,2).' min':'—','Final QC: gold and silver').box_metric('Bronze minutes',$a['verified']?number_format((int)$bronze/60000,2).' min':'—','Final QC: bronze').box_metric('Rejected minutes',$a['verified']?number_format((int)$rejected/60000,2).' min':'—','Final QC: rejected').'</div>';
 $html.='<div class="ring-layout"><div class="progress-ring" role="progressbar" aria-label="500-hour usable audio goal" aria-valuemin="0" aria-valuemax="500" aria-valuenow="'.h((string)($a['hours']??0)).'" style="--pct:'.number_format((float)$a['pct'],3,'.','').'%"><div class="ring-inside"><strong>'.h($pct).($a['verified']?'%':'').'</strong><small>usable goal</small></div></div><div class="ring-stat"><span>Usable audio toward 500-hour target</span><strong>'.h($usable).' <small>/ 500 h</small></strong><small>'.($a['verified']?'Verified against DigitalOcean final QC labels':'Final QC not available; unknown, not zero').'</small></div></div>';
 $html.='<div class="goalbar"><div style="width:'.h((string)$a['pct']).'%"></div></div><p class="tiny">Last successful metadata sync: '.h($a['last']?date_ml($a['last']):'None').'. QC fields are read-only on Hostinger.</p></section>';
 return $html;
}
function overview_page(array $u): string {
 // Admin and supervisors use the established comprehensive Overview.
 // Public progress charts belong exclusively to the ZaZo AI Projects page.
 return msk1490_overview_page($u);
}
function production_page(array $u): string {
 [$where,$params]=scope_sql($u);$counts=[];
 foreach(['pending','needs_review','rejected','accepted'] as $st)$counts[$st]=count_value('SELECT COUNT(*) FROM recordings r WHERE r.qc_status=?'.$where,array_merge([$st],$params));
 return page_top('Production snapshot','Production quality statuses. Recording access is restricted to your assigned contributors.').progress_panel().'<div class="metrics four">'.box_metric('QC pending',(string)$counts['pending'],'Production QC','voices',['qc'=>'pending']).box_metric('Needs human review',(string)$counts['needs_review'],'Production QC','voices',['qc'=>'needs_review']).box_metric('QC rejected',(string)$counts['rejected'],'Production QC','voices',['qc'=>'rejected']).box_metric('QC accepted',(string)$counts['accepted'],'Production QC','voices',['qc'=>'accepted']).'</div>';
}
/** Complete V109 contributors feature is implemented in the versioned helper. */
function contributors_page(array $u): string {
 return ch115_contributors_page($u);
}
/** Each supervisor can see only assigned contributor recording metadata. */
function contributor_clock(int $ms): string {
 $seconds=intdiv(max(0,$ms),1000);
 return sprintf('%02d:%02d:%02d',intdiv($seconds,3600),intdiv($seconds%3600,60),$seconds%60);
}
require_once __DIR__.'/contributor_information_v137.php'; // MSK_V137_CONTRIBUTOR_INFORMATION
require_once __DIR__.'/contributor_card_v138.php'; // MSK_V138_CONTRIBUTOR_INFO_CARD
function contributor_detail_page(array $u,string $pid): string {
 if(!preg_match('/^[A-Za-z0-9_-]{1,80}$/',$pid)){http_response_code(404);return page_top('Contributor unavailable');}
 // R156: contributor visibility is not a recording-level review permission.
 if(($u['role']??'')!=='admin' && !msk1460_authorized($u,$pid)){
  http_response_code(404);return page_top('Contributor unavailable','This contributor is not assigned to your active review allocation.');
 }
 $where='c.participant_id=?';$params=[$pid];
 if($u['role']!=='admin'){
  if(msk1470_active_batch_id()>0)$where.=' AND EXISTS (SELECT 1 FROM qc_sample_items_v1470 si WHERE si.batch_id='.(int)msk1470_active_batch_id().' AND si.supervisor_id=? AND si.participant_id=c.participant_id)';
  else $where.=' AND EXISTS (SELECT 1 FROM supervisor_assignments sa WHERE sa.supervisor_id=? AND sa.participant_id=c.participant_id)';
  $params[]=(int)$u['id'];
 }
 $contributor=query('SELECT c.participant_id,c.status,c.contributor_type FROM contributors c WHERE '.$where,$params)->fetch();
 if(!$contributor){http_response_code(404);return page_top('Contributor unavailable','This contributor is not assigned to your account or does not exist.');}


 $tier3=recording_cache_sql('qc_tier3','recordings'); // nullable expression for older Hostinger caches
 $data=query("SELECT COUNT(*) AS total, COALESCE(SUM(file_status='stored'),0) AS stored,
    COALESCE(SUM({$tier3}='accept'),0) AS accepted,
    COALESCE(SUM({$tier3}='reject'),0) AS rejected,
    COALESCE(SUM(CASE WHEN {$tier3} IS NULL AND qc_status<>'rejected' AND file_status='stored' AND is_test=0 AND duplicate_of IS NULL AND duration_ms>0 THEN 1 ELSE 0 END),0) AS pending,
    COALESCE(SUM(qc_status='needs_review'),0) AS needs_review,
    COALESCE(SUM(CASE WHEN file_status='stored' AND duration_ms>0 THEN duration_ms ELSE 0 END),0) AS recorded_ms,
    COALESCE(SUM(CASE WHEN file_status='stored' AND {$tier3}='accept' AND is_test=0 AND duplicate_of IS NULL AND duration_ms>0 THEN duration_ms ELSE 0 END),0) AS accepted_ms,
    COALESCE(SUM(CASE WHEN file_status='stored' AND {$tier3}='reject' AND duration_ms>0 THEN duration_ms ELSE 0 END),0) AS rejected_ms
   FROM recordings WHERE participant_id=?",[$pid])->fetch();
 $html=page_top('Contributor '.$pid,'Recorded speech and quality decisions for this assigned contributor.','CONTRIBUTOR · PRODUCTION');
 $html.=msk1460_profile_header($u,$pid);
 $html.='<div class="metrics four">'.box_metric('All recordings',number_format((int)$data['total']),'Stored: '.number_format((int)$data['stored']),'voices',['search'=>$pid]).box_metric('Total recorded duration',contributor_clock((int)$data['recorded_ms']),prompt_hours((int)$data['recorded_ms']).' hours of stored audio').box_metric('Tier 3 accepted duration',contributor_clock((int)$data['accepted_ms']),prompt_hours((int)$data['accepted_ms']).' hours · Tier 3 accepted, real, non-duplicate').box_metric('Rejected duration',contributor_clock((int)$data['rejected_ms']),prompt_hours((int)$data['rejected_ms']).' hours rejected by supervisors').'</div>';
 // The production target is fixed at one hour of final Gold/Silver audio for every real contributor.
 $ch107IsReal=($contributor['contributor_type']??'')==='real';
 $ch106Available=setting('qc_final_available','0')==='1' && cache_column('recordings','qc_final');
 $ch106FinalSql=recording_cache_sql('qc_final','r');
 $ch106Usable=(int)query("SELECT COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0 AND LOWER(COALESCE({$ch106FinalSql},'')) IN ('gold','silver') THEN r.duration_ms ELSE 0 END),0) FROM recordings r WHERE r.participant_id=?",[$pid])->fetchColumn();
 $html.=ch106_styles();
 $html.='<div class="metrics four">'
 .box_metric('Usable Gold/Silver',$ch107IsReal && $ch106Available?ch111_usable_text($ch106Usable):'—','Stored, non-test, non-duplicate final-QC audio')
 .box_metric('Usable target',$ch107IsReal?'1.00 h':'Not applicable','Standard target per real production contributor')
 .box_metric('Remaining usable',$ch107IsReal?ch111_remaining_plain($ch106Usable,$ch106Available):'—','One hour minus final Gold/Silver audio').''
  /* MSK_V138_CONTRIBUTOR_INFO_CARD: fourth card, exact ID */
  .'</div>';
 if($ch107IsReal){
    $html.='<section class="panel"><div class="panel-head"><div><h2>Usable audio progress</h2><p>One hour of Gold/Silver final-QC audio is required. Recorded hours that are not usable do not count toward completion.</p></div></div>'
    .ch111_progress_bar($ch106Usable,$ch106Available).'</section>';
 }
 $html.='<div class="metrics four">'.box_metric('Accepted',(string)(int)$data['accepted'],'Supervisor decisions','voices',['search'=>$pid,'human'=>'accept']).box_metric('Rejected',(string)(int)$data['rejected'],'Supervisor decisions','voices',['search'=>$pid,'human'=>'reject']).box_metric('Awaiting review',(string)(int)$data['pending'],'Awaiting supervisor decision','voices',['search'=>$pid,'human'=>'pending']).box_metric('Needs review',(string)(int)$data['needs_review'],'Flagged for QC','voices',['search'=>$pid,'qc'=>'needs_review']).'</div>';
 $isSampleView=($u['role']??'')==='supervisor' && msk1470_active_batch_id()>0;
 $html.=panel_start($isSampleView?'My assigned contributor recordings':'Contributor recordings',
   $isSampleView?'Only your own active 10% sample clips appear below. The summary cards above describe the contributor’s overall production progress, which includes audio allocated to other supervisors.':'Latest 25 recordings. Open a recording to listen or review.');
 // R156: apply the exact same parameterized assignment scope as review queue,
 // audio preflight, streaming and the recording detail page.
 [$recordScope,$recordArgs]=scope_sql($u,'r');
 $recent=query('SELECT r.id,r.prompt_type,r.received_at,r.duration_ms,r.qc_status FROM recordings r WHERE r.participant_id=?'.$recordScope.' ORDER BY r.received_at DESC,r.id DESC LIMIT 25',array_merge([$pid],$recordArgs))->fetchAll();
 // R157: contributor permission permits the PROFILE, not every contributor clip.
 // Recheck each link against the exact recording-level assignment.
 if($isSampleView)$recent=msk157_visible_rows($u,$recent,'id');
 $html.='<div class="table-scroll"><table><thead><tr><th>Recording</th><th>Prompt type</th><th>Main domain</th><th>Topic</th><th>Received (Malawi)</th><th>Duration</th><th>QC status</th><th>Action</th></tr></thead><tbody>';
 foreach($recent as $r){$rptLabel=rpt_label_for_recording((int)$r['id'], $r['prompt_type']??null);$html.='<tr><td>#'.(int)$r['id'].'</td><td>'.h(prompt_label($r['prompt_type']??null)).'</td><td>'.rpt_display_cell($rptLabel,'domain').'</td><td>'.rpt_display_cell($rptLabel,'topic').'</td><td>'.h(date_ml($r['received_at'])).'</td><td>'.h(duration($r['duration_ms']===null?null:(int)$r['duration_ms'])).'</td><td>'.h(status_label($r['qc_status'])).'</td><td><a class="btn small outline" href="'.h(linkto('voice',['id'=>$r['id']])).'">Listen & review →</a></td></tr>';}
 if(!$recent)$html.='<tr><td colspan="8">No recordings yet.</td></tr>';
 return $html.'</tbody></table></div><p class="tiny"><a href="'.h(linkto('voices',['search'=>$pid])).'">'.($isSampleView?'View all my assigned recordings for ':'View all recordings for ').h($pid).' →</a></p></section>';
}
/** Find next not-yet-reviewed eligible recording without bypassing supervisor scoping. */
function next_eligible_review_id(array $u,int $justReviewed): ?int {
 // MSK_V141_REVIEW_SEQUENCE: stay inside the contributor of the saved recording.
 // The assignment and state filters are unchanged; we only add the exact ID scope.
 $participantId=query('SELECT participant_id FROM recordings WHERE id=?',[$justReviewed])->fetchColumn();
 if(!is_string($participantId) || $participantId==='')return null;
 [$scope,$args]=scope_sql($u,'r');
 $tier3=recording_cache_sql('qc_tier3');
 $sampleSql=msk1470_sample_sql('r');
 $draftPending=cache_column('review_drafts','production_state')?"AND (d.production_state IN ('pending','failed','confirmed') OR d.decision='flag')":"AND d.decision='flag'";
 $row=query("SELECT r.id FROM recordings r
    WHERE r.participant_id=? AND r.id<>? AND {$tier3} IS NULL
      AND r.qc_status<>'rejected' AND r.duration_ms>0
      AND r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL
      AND NOT EXISTS (SELECT 1 FROM review_drafts d WHERE d.recording_id=r.id {$draftPending})
      $scope $sampleSql
    ORDER BY CASE WHEN r.qc_status='needs_review' THEN 0 ELSE 1 END, r.received_at ASC,r.id ASC
    LIMIT 1",array_merge([$participantId,$justReviewed],$args))->fetchColumn();
 return $row===false?null:(int)$row;
}

function msk142_mobile_review_style(): string {
 // MSK_V142_COMPACT_MOBILE_REVIEW: visual-only mobile layout; no review rules changed.
 return <<<'HTML'
<style id="msk142-mobile-review-style">
.msk142-mobile-overview {display:none}
@media (max-width: 720px) {
 .msk142-mobile-review-page {min-width:0}
 .msk142-mobile-review-page .page-heading {margin:0 0 6px!important;padding:0!important}
 .msk142-mobile-review-page .page-heading h1 {font-size:clamp(22px,6vw,27px)!important;line-height:1.12!important;margin:4px 0!important}
 .msk142-mobile-review-page .page-heading .eyebrow {font-size:10px!important;letter-spacing:.10em!important;margin-bottom:4px!important}
 .msk142-mobile-review-page .page-heading p {display:none!important}
 .msk142-mobile-overview {display:flex;align-items:center;gap:6px;flex-wrap:wrap;line-height:1.3;margin:0 0 8px;padding:6px 8px;border-radius:10px;background:rgba(125,153,175,.11);border:1px solid rgba(125,153,175,.18);font-size:12px}
 .msk142-mobile-overview .msk142-pill {display:inline-flex;align-items:center;max-width:100%;min-width:0;gap:4px;padding:3px 6px;border-radius:7px;background:rgba(125,153,175,.1)}
 .msk142-mobile-overview a {color:inherit;text-decoration:underline;text-underline-offset:2px}
 .msk142-review-layout {display:flex!important;flex-direction:column!important;gap:9px!important;min-width:0}
 .msk142-player-block {order:0;min-width:0}
 .msk142-review-form {order:1;min-width:0}
 .msk142-context-cards {order:2;min-width:0}
 .msk142-review-history {order:3;min-width:0}
 .msk142-player-block>.panel,.msk142-review-form>.panel {margin:0!important;padding:11px 12px!important;border-radius:13px!important;min-width:0}
 .msk142-player-block h2,.msk142-review-form h2 {font-size:17px!important;line-height:1.25!important;margin:3px 0 7px!important}
 .msk142-player-block>.panel>p.tiny:first-child {font-size:10px!important;line-height:1.25!important;margin:0 0 5px!important}
 .msk142-player-block>.panel>p.muted,.msk142-review-form>.panel>p.muted {display:none!important}
 .msk142-player-block audio.audio-player {display:block!important;width:100%!important;max-width:100%!important;height:42px!important;min-height:42px!important;margin:7px 0!important}
 .msk142-player-block [data-audio-message] {font-size:11px!important;margin:5px 0!important;line-height:1.35!important}
 .msk142-player-block [data-audio-retry] {font-size:11px!important;min-height:30px!important;padding:4px 9px!important}
 .msk142-review-form form.stack {gap:8px!important}
 .msk142-review-form .formgrid {grid-template-columns:1fr!important;gap:7px!important}
 .msk142-review-form label {font-size:12px!important;line-height:1.35!important}
 .msk142-review-form select {font-size:14px!important;min-height:40px!important;padding:8px!important}
 .msk142-review-form textarea {font-size:14px!important;min-height:64px!important;max-height:180px!important}
 .msk142-review-form .confirm-row {margin:3px 0!important;gap:8px!important}
 .msk142-review-form .confirm-row small {font-size:10px!important}
 .msk142-review-form button[type="submit"] {width:100%;min-height:43px!important}
 .msk142-context-cards .metrics {display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:7px!important;margin:0 0 7px!important}
 .msk142-context-cards .metric-card {min-width:0!important;min-height:0!important;height:auto!important;padding:9px 10px!important;border-radius:12px!important}
 .msk142-context-cards .metric-card .metric-label {font-size:11px!important;line-height:1.25!important;letter-spacing:0!important}
 .msk142-context-cards .metric-card .metric-value {font-size:clamp(14px,3.8vw,17px)!important;line-height:1.22!important;margin:5px 0 0!important;overflow-wrap:break-word!important;word-break:normal!important}
 .msk142-context-cards .metric-card .metric-desc {display:none!important}
 .msk142-context-cards .msk138-contributor-card .msk138-meta-line {display:flex!important;flex-wrap:wrap!important;align-items:baseline!important;gap:2px 6px!important;font-size:12px!important;line-height:1.34!important;margin-top:6px!important}
 .msk142-context-cards .msk138-contributor-card .msk138-meta-line span {white-space:normal!important}
 .msk142-context-cards .msk138-contributor-card .msk138-meta-line strong {min-width:0!important;max-width:100%!important;overflow-wrap:break-word!important;word-break:normal!important}
 .msk142-review-history .panel {margin-top:0!important}
}
@media (max-width: 360px) {
 .msk142-mobile-overview {font-size:11px;padding:5px}
 .msk142-mobile-review-page .page-heading h1 {font-size:21px!important}
 .msk142-context-cards .metrics {gap:6px!important}
 .msk142-context-cards .metric-card {padding:8px!important}
 .msk142-context-cards .metric-card .metric-value {font-size:14px!important}
}
</style>
HTML;
}

function msk145_noise_review_styles(): string {
 // MSK_V145_REVIEW_NOISE_UI: additive, accessible compact controls.
 return <<<'HTML'
<style id="msk145-noise-review-styles">
.msk145-review .msk145-choice-grid{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:7px;margin:9px 0 13px}
.msk145-review .msk145-choice{font:inherit;font-size:12px;font-weight:700;line-height:1.35;min-height:49px;padding:9px 8px;color:inherit;background:transparent;border:1px solid rgba(125,153,175,.45);border-radius:9px;cursor:pointer;text-align:center}
.msk145-review .msk145-choice[aria-pressed="true"]{background:#147c73;color:#fff;border-color:#147c73}
.msk145-review .msk145-choice:focus-visible,.msk145-review .msk145-tag:focus-within{outline:3px solid #38bdf8;outline-offset:2px}
.msk145-review .msk145-fieldset{border:0;min-width:0;padding:0;margin:8px 0}
.msk145-review .msk145-fieldset legend{font-size:13px;font-weight:700;margin:0 0 6px}
.msk145-review .msk145-tag-grid{display:flex;flex-wrap:wrap;gap:7px}
.msk145-review .msk145-tag{position:relative;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;padding:8px 10px;border:1px solid rgba(125,153,175,.45);border-radius:8px;font-size:12px;line-height:1.3;color:inherit;background:transparent;max-width:100%;font-weight:600}
.msk145-review .msk145-tag input{position:absolute;left:8px;width:1px;height:1px;opacity:0}
.msk145-review .msk145-tag:has(input:checked){background:rgba(15,118,110,.20);border-color:#0f9489}
.msk145-review .msk145-note{font-size:12px;line-height:1.45;margin:6px 0}
.msk145-review .msk145-preview{padding:8px 11px;border:1px solid rgba(125,153,175,.3);border-radius:9px;font-size:12px;white-space:pre-wrap;overflow-wrap:anywhere;margin:6px 0}
.msk145-review label textarea,.msk145-review label select,.msk145-review label input{max-width:100%}
.msk145-review [hidden]{display:none!important}
.msk145-review .msk145-selectors{margin:9px 0}
.msk145-review .msk145-followup{font-size:12px;line-height:1.4;margin:0 0 8px}
@media(max-width:1000px){.msk145-review .msk145-choice-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:720px){
 .msk145-review .msk145-choice-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:5px;margin:5px 0 8px}
 .msk145-review .msk145-choice{min-height:37px;font-size:11px;padding:6px 7px}
 .msk145-review .msk145-tag-grid{gap:5px}
 .msk145-review .msk145-tag{font-size:11px;padding:5px 7px}
 .msk145-review .msk145-fieldset legend{font-size:12px}
 .msk145-review .msk145-followup,.msk145-review .msk145-note{font-size:11px}
 .msk145-review .msk145-preview{font-size:11px;padding:6px 8px}
 .msk145-review .msk145-choice:last-child{grid-column:span 2}
}

/* V145.3 visible noise selection — chips behave as accessible checkboxes. */
.msk1453-wide-review .msk1453-heard{margin:9px 0 12px;padding:10px 12px;border:1px solid rgba(125,153,175,.25);border-radius:12px;min-width:0}
.msk1453-wide-review .msk1453-small-hint{font-size:12px;font-weight:500;opacity:.8}
.msk1453-wide-review .msk1453-heard-count{font-size:11px;margin:7px 0 0;opacity:.8}
.msk1453-wide-review .msk145-tag{font-size:12px;white-space:normal;overflow-wrap:normal;min-height:37px}
.msk1453-wide-review .msk145-tag.is-selected{background:rgba(15,118,110,.20);border-color:#0f9489;box-shadow:inset 0 0 0 1px rgba(15,118,110,.27)}
.msk1453-wide-review .msk145-choice{overflow-wrap:normal;word-break:normal}
@media (max-width:720px){
 .msk1453-wide-review .msk1453-heard{padding:7px 8px;margin:5px 0}
 .msk1453-wide-review .msk1453-small-hint{font-size:10px}
 .msk1453-wide-review .msk145-tag{font-size:11px;min-height:31px}
 .msk1453-wide-review .msk145-choice-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
}
</style>
HTML;
}

function voice_page(array $u,int $id): string {
 // R157: no browser or shared cache may retain a supervisor's old allocation.
 if(!headers_sent())header('Cache-Control: private, no-store, max-age=0');
 if(!allowed_record($id,$u)){
  // Old bookmarks, browser history and pasted URLs can still contain a former
  // assignment. They must NEVER expose a clip or show a stale review form.
  if(($u['role']??'')==='supervisor' && msk1470_active_batch_id()>0){
   notify('warning','That recording is not in your current allocation. Only your assigned recordings appear in the review queue.');
   redirect('review');
  }
  http_response_code(404);
  return page_top('Recording unavailable','This recording is not accessible to your account.');
 }
 $r=query('SELECT * FROM recordings WHERE id=?',[$id])->fetch();
 if(!$r){http_response_code(404);return page_top('Recording unavailable','Recording not found.');}
 // R159: a supervisor opening an already-confirmed or flagged clip (including
 // an old bookmark, browser Refresh or Back) must go forward, never back into
 // an editable already-approved review. Keep admin's history/reversal UI intact.
 if(($u['role']??'')==='supervisor'){
  $msk159State=msk159_review_disposition($u,$id,$r['qc_tier3']??null);
  if($msk159State!=='reviewable'){
   if($msk159State==='needs_recovery')msk159_skip_finished_review($u,$id,[],$msk159State);
   try{$msk159Context=msk1519_review_context($_GET);}
   catch(Throwable $e){
    error_log('R159 stale review navigation context: '.get_class($e));
    notify('warning','This recording was already reviewed. Open your current assigned queue to continue.');
    redirect('review');
   }
   msk159_skip_finished_review($u,$id,$msk159Context,$msk159State);
  }
 }
 $logs=query('SELECT d.*,s.display_name FROM review_drafts d JOIN supervisors s ON s.id=d.reviewer_id WHERE d.recording_id=? ORDER BY d.id DESC LIMIT 50',[$id])->fetchAll();
 $html='<div class="msk142-mobile-review-page msk1453-wide-review">'.msk1453_review_width_style().page_top('Recording #'.$id,'Listen and record an assigned Tier 3 human quality review.','PRODUCTION · SUPERVISOR REVIEW').msk142_mobile_review_style().msk145_noise_review_styles();
 $html.='<div class="msk142-mobile-overview" aria-label="Recording summary">'.'<span class="msk142-pill">Contributor <strong><a href="'.h(linkto('contributor',['id'=>$r['participant_id']])).'">'.h($r['participant_id']).'</a></strong></span>'.'<span class="msk142-pill">'.h(prompt_label($r['prompt_type']??null)).'</span>'.'<span class="msk142-pill">'.h(duration($r['duration_ms']===null?null:(int)$r['duration_ms'])).'</span>'.'</div><div class="msk142-review-layout"><div class="msk142-context-cards">';
 $html.='<div class="metrics four">'.msk1460_identity_card($u,(string)$r['participant_id']).box_metric('Prompt type',prompt_label($r['prompt_type']??null),'Verified production metadata').box_metric('Duration',duration($r['duration_ms']===null?null:(int)$r['duration_ms'])).box_metric('Arrival QC',status_label($r['qc_status']),'Tier 1 · bot').'</div>';
 $rptLabel=rpt_label_for_recording($id, $r['prompt_type']??null);
 $html.=rpt_styles();
 $html.='<div class="metrics two">'.box_metric('Main domain',$rptLabel['domain_label']).box_metric('Topic',$rptLabel['topic_label']).'</div>';
 $html.='<div class="metrics four">'.box_metric('Tier 2 ASR',($r['qc_tier2']??null)!==null?(string)$r['qc_tier2'].' / 4':'—',h($r['band_reason']??'Awaiting ASR')).box_metric('Tier 3 supervisor',($r['qc_tier3']??null)===null?'Not reviewed':ucfirst($r['qc_tier3']),h($r['qc_tier3_reason']??'')).box_metric('Final QC',($r['qc_final']??null)!==null?ucfirst($r['qc_final']):'Not yet available','Owner database triggers').'' /* MSK_V141_REVIEW_CONTEXT_CARD */ .'</div>';

 $html.='</div><div class="msk142-player-block">';
 $html.='<section class="panel"><p class="tiny">Received (Malawi): '.h(date_ml($r['received_at'])).' · File status: '.h($r['file_status']).'</p><h2>Listen to the recording</h2><p class="muted">Audio remains private on DigitalOcean and is streamed through the assigned contributor permission checks.</p>';
 if(!sync_ready())$html.='<div class="notice warning">Secure production audio gateway is unavailable.</div>';
 elseif($r['file_status']!=='stored')$html.='<div class="notice warning">This recording is not stored.</div>';
 else $html.='<audio class="audio-player" controls preload="none" data-production-audio data-audio-src="'.h(linkto('audio',['id'=>$id])).'"></audio><p class="tiny" data-audio-message role="status" aria-live="polite">Checking private audio availability…</p><button class="btn outline small" type="button" data-audio-retry>Retry audio</button>';
 $html.='</section></div><div class="msk142-review-form">'.(msk1498_is_admin($u) ? msk1498_admin_assessment_panel($u,$id).'<div class="notice warning"><strong>Separate official Tier 3 controls below.</strong> Any active production Tier 3 controls can change official QC; the independent admin assessment above never does.</div>' : '').'<section class="panel msk145-review"><h2>Tier 3 human review</h2><p class="muted">Listen first. Save a decision or flag uncertainty for the administrator.</p>';
 $writeReady=official_write_status()==='ready';
 $msk1497CanTier3 = msk1470_active_batch_id()===0 || msk1470_can_review($u,$id);
 if(!$msk1497CanTier3){
  $html.='<div class="notice"><strong>Listen-only recording.</strong> This clip is outside your assigned 10% Tier 3 sample. Administrators may listen; no Tier 3 decision can be saved for this clip.</div>';
 }elseif($r['qc_status']==='rejected' || $r['file_status']!=='stored' || (int)$r['is_test']===1 || $r['duplicate_of']!==null || (int)$r['duration_ms']<=0){
  // WhatsApp Tier-1 rejection is terminal for this Tier-3 queue, including too short/too long.
  $html.='<div class="notice warning"><strong>Ineligible for supervisor QC.</strong> Arrival-rejected, test, duplicate and unavailable recordings remain in history but cannot be reviewed here.</div>';
 }else{
  if(!$writeReady)$html.='<div class="notice warning">Tier 3 production decisions are currently disabled. Flags are still available.</div>';
  if(($r['qc_tier3']??null)!==null)$html.='<div class="notice">Current Tier 3 decision: <strong>'.h(ucfirst((string)$r['qc_tier3'])).'</strong>. A change requires explicit reversal confirmation.</div>';
  $html.='<form method="post" action="'.h(linkto('save_review')).'" class="stack" data-tier3-form data-v145-review'.(($u['role']??'')==='supervisor'?' data-r159-supervisor-review':'').'>'.csrf_input().'<input type="hidden" name="recording_id" value="'.$id.'"><input type="hidden" name="review_kind" value="" data-v145-kind>';
  // R158: generated once per rendered form and saved in the unique operation ledger.
  $html.='<input type="hidden" name="submission_key" value="'.h(new_operation_key()).'">';
  // Preserve selected cohort when auto-advancing; validate again in post_action().
  if(($u['role']??'')==='supervisor'){
   try {
    $msk158Ctx=msk1519_review_context($_GET);
    $html.='<input type="hidden" name="review_type" value="cohort">';
    foreach($msk158Ctx['review_cohort'] as $slug)$html.='<input type="hidden" name="review_cohort[]" value="'.h($slug).'">';
   }catch(Throwable $e){error_log('R158 review navigation context: '.get_class($e));}
  }
  $html.='<div class="msk145-followup"><strong>Select a decision:</strong> you can also tag sounds you hear below.</div><div class="msk145-choice-grid" role="group" aria-label="Review decision">';
  $buttons=$writeReady?[
   'clear_accept'=>'1 Accept · clear',
   'noisy_accept'=>'2 Accept · noisy but clear',
   'noise_reject'=>'3 Reject · noise',
   'other_reject'=>'4 Reject · other',
   'flag'=>'5 Flag · unsure',
  ]:['flag'=>'5 Flag · unsure'];
  foreach($buttons as $kind=>$label){$html.='<button type="button" class="msk145-choice" data-v145-choice="'.h($kind).'" aria-pressed="false">'.h($label).'</button>';}
  $html.='</div>';
  $tags=[
    'background'=>'Background (traffic, crowd, fan)',
    'steady'=>'Steady noise',
    'bursts'=>'Brief bursts / knocks',
    'handling'=>'Handling / rubbing',
    'crackle'=>'Crackle / distortion',
    'voices'=>'Background voices',
    'music'=>'Music / TV',
    'wind'=>'Wind',
    'echo'=>'Echo',
    'quiet_far'=>'Quiet / far',
  ];
  $html.='<div data-v145-noise class="msk1453-heard"><fieldset class="msk145-fieldset"><legend>What you hear <span class="msk1453-small-hint">(optional; required for a noisy decision)</span></legend><div class="msk145-tag-grid">';
  foreach($tags as $code=>$label)$html.='<label class="msk145-tag"><input type="checkbox" name="noise_tags[]" value="'.h($code).'" data-v145-tag> '.h($label).'</label>';
  $html.='</div><p class="msk1453-heard-count" data-v145-count aria-live="polite">No noise types selected</p></fieldset><label data-v145-noise-detail-wrap hidden>Noise detail (optional)<input name="noise_detail" type="text" maxlength="250" data-v145-noise-detail disabled placeholder="e.g. several words lost, fan running, mic crackle"></label><div class="msk145-preview" aria-live="polite"><strong>Comment preview:</strong> <span data-v145-preview>Choose any noise you hear, or select a review decision.</span></div></div>';
  $reasons=[''=>'Select reason','wrong_sentence'=>'Wrong sentence','no_speech'=>'No speech','unclear'=>'Unclear / unintelligible','not_own_voice'=>'Wrong speaker','not_chichewa'=>'Not Chichewa','other'=>'Other (explain)'];
  $html.='<label data-v145-other-reason hidden>Rejection reason <span aria-hidden="true">*</span><select name="reason_code" data-v145-reason disabled>'.select_options($reasons,'').'</select></label>';
  $html.='<label data-v145-note-wrap hidden><span data-v145-note-label>Comment</span><textarea name="notes" data-v145-note minlength="0" maxlength="500" rows="2" disabled placeholder="Explain the reason, or why you are unsure."></textarea></label>';
  if(($r['qc_tier3']??null)!==null)$html.='<label class="confirm-row"><input type="checkbox" name="reversal_confirm" value="1"><span><strong>This changes an existing decision and creates a new audit entry.</strong></span></label>';
  $html.='<label class="confirm-row"><input type="checkbox" name="listened" value="1" required><span><strong>I have listened to this recording.</strong></span></label>';
  $html.='<div><button class="btn primary" type="submit" data-v145-submit disabled>Save review / flag</button><p class="tiny" role="status" aria-live="polite" data-v158-submit-status hidden></p><p class="tiny" data-v158-review-link hidden><a href="'.h(linkto('review_submissions')).'" target="_blank" rel="noopener">Check review submission status</a> if the network response is delayed. Do not submit again.</p></div><noscript>This review form requires JavaScript to select a decision.</noscript></form>';
  $html.='<script defer src="assets/tier3-noise-v145.js?v=159-20261212-stale-history-gate"></script>';
 }
 $html.='</section></div><div class="msk142-review-history">';
 $html.=panel_start('Online review submissions','DigitalOcean is authoritative for confirmed human decisions; unconfirmed drafts never count as QC.');
 $html.='<div class="table-scroll"><table><thead><tr><th>Date (Malawi)</th><th>Reviewer</th><th>Decision</th><th>Production status</th><th>Reason / note</th></tr></thead><tbody>';
 foreach($logs as $log){
  $state=(string)($log['production_state']??'draft');$badge=match($state){'confirmed'=>'Confirmed','pending'=>'Awaiting confirmation','failed'=>'Unconfirmed','conflict'=>'State conflict',default=>'Online note'};
  $html.='<tr><td>'.h(date_ml($log['created_at'])).'</td><td>'.h($log['display_name']).'</td><td>'.h(ucfirst($log['decision'])).'</td><td><span class="pill '.($state==='confirmed'?'accepted':($state==='failed'||$state==='conflict'?'rejected':'pending')).'">'.h($badge).'</span></td><td>'.h(trim((string)($log['reason_code']??'').' · '.(string)$log['notes']));
  if(($state==='failed'||$state==='pending') && in_array($log['decision'],['accept','reject'],true) && ($u['role']==='admin'||(int)$log['reviewer_id']===(int)$u['id']))$html.='<form method="post" action="'.h(linkto('retry_review')).'" class="retry-review">'.csrf_input().'<input type="hidden" name="review_id" value="'.(int)$log['id'].'"><button class="btn small outline" type="submit">Retry same operation</button></form>';
  $html.='</td></tr>';
 }
 if(!$logs)$html.='<tr><td colspan="5" class="no-data">No reviews have been submitted for this recording.</td></tr>';
 return $html.'</tbody></table></div></section></div></div></div>';
}

function followups_page(array $u): string {
 [$scope,$args]=scope_sql($u);
 $attention=query("SELECT r.id,r.participant_id,r.received_at,r.qc_status FROM recordings r WHERE r.qc_status='needs_review' $scope ORDER BY r.received_at DESC LIMIT 100",$args)->fetchAll();
 $q="SELECT f.*,s.display_name,r.participant_id FROM followups f JOIN supervisors s ON s.id=f.created_by JOIN recordings r ON r.id=f.recording_id WHERE 1=1 $scope ORDER BY f.id DESC LIMIT 100";
 $followups=query($q,$args)->fetchAll();
 // R157: neither escalation nor manual follow-up panels show a clickable link
 // unless the same recording-detail authorization rule allows it.
 $attention=msk157_visible_rows($u,$attention,'id');
 $followups=msk157_visible_rows($u,$followups,'recording_id');
 $html=page_top('Escalation follow-ups','Review flagged production recordings and confirmed supervisor escalations.');
 $html.='<div class="metrics two">'.box_metric('Needs human review',(string)count($attention),'Production arrival-QC flags','queue',['qc'=>'needs_review']).box_metric('Saved online follow-up actions',(string)count($followups),'Confirmed escalations and online follow-ups','audit').'</div>';
 if($u['role']==='admin'){
  // V145: a flag is a local note, never a QC verdict. Admin decides through standard Tier 3 workflow.
  $tier3Flag=recording_cache_sql('qc_tier3','r');
  $flags=query("SELECT d.recording_id,d.notes,d.created_at,s.display_name,r.participant_id FROM review_drafts d JOIN recordings r ON r.id=d.recording_id JOIN supervisors s ON s.id=d.reviewer_id WHERE d.decision='flag' AND {$tier3Flag} IS NULL AND r.qc_status<>'rejected' ORDER BY d.id DESC LIMIT 100")->fetchAll();
  $html.=panel_start('Flagged for administrator decision',count($flags).' unresolved supervisor flag(s).');
  $html.='<div class="table-scroll"><table><thead><tr><th>Recording</th><th>Contributor</th><th>Flagged by</th><th>Comment</th><th>Action</th></tr></thead><tbody>';
  foreach($flags as $flag)$html.='<tr><td>#'.(int)$flag['recording_id'].'</td><td>'.h($flag['participant_id']).'</td><td>'.h($flag['display_name']).'</td><td>'.h($flag['notes']).'</td><td><a class="btn small outline" href="'.h(linkto('voice',['id'=>$flag['recording_id']])).'">Decide</a></td></tr>';
  if(!$flags)$html.='<tr><td colspan="5" class="no-data">No unresolved supervisor flags.</td></tr>';
  $html.='</tbody></table></div></section>';
 }
 $html.=panel_start('Arrival QC attention','Flagged by the production collector. These do not automatically become escalations.');
 $html.='<div class="table-scroll"><table><thead><tr><th>Recording</th><th>Contributor</th><th>Received</th><th>QC</th><th></th></tr></thead><tbody>';
 foreach($attention as $r)$html.='<tr><td>#'.h($r['id']).'</td><td>'.h($r['participant_id']).'</td><td>'.h(date_ml($r['received_at'])).'</td><td>'.h(status_label($r['qc_status'])).'</td><td><a class="btn small outline" href="'.h(linkto('voice',['id'=>$r['id']])).'">Listen & review →</a></td></tr>';
 if(!$attention)$html.='<tr><td colspan="5" class="no-data">No visible recordings currently flagged for human review.</td></tr>';
 $html.='</tbody></table></div></section>';
 $html.=panel_start('Manual online follow-up history','Audited online follow-ups. WhatsApp delivery remains a separate approved workflow.');
 $html.='<div class="table-scroll"><table><thead><tr><th>Recording</th><th>Contributor</th><th>State</th><th>Reviewer</th><th>Notes</th><th>Date</th></tr></thead><tbody>';
 foreach($followups as $f)$html.='<tr><td><a href="'.h(linkto('voice',['id'=>$f['recording_id']])).'">#'.h($f['recording_id']).'</a></td><td>'.h($f['participant_id']).'</td><td>'.h(ucfirst($f['state'])).'</td><td>'.h($f['display_name']).'</td><td>'.h($f['notes']).'</td><td>'.h(date_ml($f['created_at'])).'</td></tr>';
 if(!$followups)$html.='<tr><td colspan="6" class="no-data">No manual follow-up records yet.</td></tr>';
 return $html.'</tbody></table></div></section>';
}
// Daily report and CSV are maintained as a complete independent module.
/** The local review-drafts ledger is independent of the production QC verdict.
 * A pending entry must never be counted as confirmed Tier 3.
 */
function review_submissions_page(array $u): string {
 [$scope,$args]=scope_sql($u,'r');
 $state=get_str('state');
 if(!in_array($state,['','draft','pending','failed','conflict','confirmed'],true))$state='';
 $where=' WHERE 1=1'.$scope;
 if($state!==''){$where.=' AND d.production_state=?';$args[]=$state;}
 $total=count_value('SELECT COUNT(*) FROM review_drafts d JOIN recordings r ON r.id=d.recording_id'.$where,$args);
 $page=max(1,min(10000,(int)($_GET['p']??1)));$per=25;$offset=($page-1)*$per;
 $msg=cache_column('review_drafts','production_message')?'d.production_message':'NULL';
 $tier3=recording_cache_sql('qc_tier3','r');$final=recording_cache_sql('qc_final','r');
 $rows=query('SELECT d.id,d.recording_id,d.reviewer_id,d.decision,d.reason_code,d.notes,d.production_state,'.$msg.' AS production_message,d.created_at,d.confirmed_at,r.participant_id,'.$tier3.' AS qc_tier3,'.$final.' AS qc_final,s.display_name FROM review_drafts d JOIN recordings r ON r.id=d.recording_id JOIN supervisors s ON s.id=d.reviewer_id'.$where.' ORDER BY d.id DESC LIMIT '.$per.' OFFSET '.$offset,$args)->fetchAll();
 $rows=msk157_visible_rows($u,$rows,'recording_id');
 $html=page_top('Review submissions','Local review submissions and their DigitalOcean confirmation status. Only confirmed production decisions count as Tier 3.');
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="review_submissions"><label>Production confirmation status<select name="state">'.select_options([''=>'All submissions','pending'=>'Pending confirmation','failed'=>'Unconfirmed / failed','conflict'=>'State conflict','confirmed'=>'Confirmed by DigitalOcean','draft'=>'Online notes only'],$state).'</select></label><div class="form-buttons"><button class="btn primary" type="submit">Load submissions</button><a class="btn outline" href="'.h(linkto('review_submissions')).'">Clear</a></div></form></div>';
 $html.=panel_start('Submission history',number_format($total).' local record(s). A pending record is not an accepted or rejected QC decision.');
 $html.='<div class="table-scroll"><table><thead><tr><th>Submitted (Malawi)</th><th>Recording</th><th>Contributor</th><th>Supervisor</th><th>Decision</th><th>Local delivery state</th><th>Tier 3</th><th>Final QC</th><th>Action</th></tr></thead><tbody>';
 foreach($rows as $r){
  $status=(string)$r['production_state'];
  $label=match($status){'confirmed'=>'Confirmed by DigitalOcean','pending'=>'Awaiting confirmation','failed'=>'Unconfirmed — retry same request','conflict'=>'Conflict — recheck recording',default=>'Online note only'};
  $html.='<tr><td>'.h(date_ml($r['created_at'])).'</td><td><a href="'.h(linkto('voice',['id'=>$r['recording_id']])).'">#'.(int)$r['recording_id'].'</a></td><td>'.h($r['participant_id']).'</td><td>'.h($r['display_name']).'</td><td>'.h(ucfirst((string)$r['decision'])).'</td>';
  $html.='<td><span class="pill '.($status==='confirmed'?'accepted':($status==='failed'||$status==='conflict'?'rejected':'pending')).'" title="'.h($r['production_message']??'').'">'.h($label).'</span></td>';
  $html.='<td>'.h($r['qc_tier3']??'Not confirmed').'</td><td>'.h($r['qc_final']??'Not graded').'</td><td><a class="btn small outline" href="'.h(linkto('voice',['id'=>$r['recording_id']])).'">View recording</a>';
  if(in_array($status,['pending','failed'],true)&&in_array($r['decision'],['accept','reject'],true)&&($u['role']==='admin'||(int)$r['reviewer_id']===(int)$u['id'])){
   $html.='<form method="post" action="'.h(linkto('retry_review')).'" class="retry-review">'.csrf_input().'<input type="hidden" name="review_id" value="'.(int)$r['id'].'"><button class="btn small outline" type="submit">Retry original operation</button></form>';
  }
  $html.='</td></tr>';
 }
 if(!$rows)$html.='<tr><td colspan="9" class="no-data">No local submissions match these filters.</td></tr>';
 $html.='</tbody></table></div>'.pagination($page,$total,$per,['page'=>'review_submissions','state'=>$state]).'</section>';
 $html.='<p class="hint">When a production response is interrupted, a retry reuses the original operation UUID. Never create a second decision merely because a submission is pending.</p>';
 return $html;
}

/** Preserve the established supervisor overview and its task shortcuts. */
function supervisor_legacy_overview_page(array $u): string {
 [$sc,$arg]=scope_sql($u);
 $sc.=msk1480_scope_sql('r');
 $tot=count_value('SELECT COUNT(*) FROM recordings r WHERE 1=1'.$sc,$arg);
 $pending=count_value("SELECT COUNT(*) FROM recordings r WHERE r.qc_status='pending'".$sc,$arg);
 $need=count_value("SELECT COUNT(*) FROM recordings r WHERE r.qc_status='needs_review'".$sc,$arg);
 $rejected=count_value("SELECT COUNT(*) FROM recordings r WHERE r.qc_status='rejected'".$sc,$arg);
 $accepted=count_value("SELECT COUNT(*) FROM recordings r WHERE r.qc_status='accepted'".$sc,$arg);
 $drafts=count_value('SELECT COUNT(*) FROM review_drafts d JOIN recordings r ON r.id=d.recording_id WHERE 1=1'.$sc,$arg);
 $humanApproved=count_value("SELECT COUNT(*) FROM recordings r WHERE ".recording_cache_sql('qc_tier3')."='accept'".$sc,$arg);
 $humanRejected=count_value("SELECT COUNT(*) FROM recordings r WHERE ".recording_cache_sql('qc_tier3')."='reject'".$sc,$arg);
 $html=page_top('Overview','Collection quality, collected and usable speech progress and authorized production activity.');
 $html.=msk1480_filter_html($u);
 if(($u['role']??'')==='supervisor')$html.=msk1472_workload_html($u);
 $tier2Count=count_value('SELECT COUNT(*) FROM recordings r WHERE '.recording_cache_sql('qc_tier2').' IS NOT NULL'.$sc,$arg);
 $finalCount=count_value('SELECT COUNT(*) FROM recordings r WHERE '.recording_cache_sql('qc_final').' IS NOT NULL'.$sc,$arg);
 $humanCount=$humanApproved+$humanRejected;
 $html.='<div class="metrics four">'.box_metric('Tier 1 · Arrival QC',number_format($tot),'Automated QC on synchronized recordings','voices',msk1480_recording_link_params()).box_metric('Tier 2 · ASR scored',number_format($tier2Count),'Read from DigitalOcean qc_tier2','voices',array_merge(['tier2'=>'4'],msk1480_recording_link_params())).box_metric('Tier 3 · Reviewed',number_format($humanCount),'Recorded supervisor decisions','voices',array_merge(['state'=>'reviewed'],msk1480_recording_link_params())).box_metric('Final QC · Graded',number_format($finalCount),'Gold / Silver / Bronze / Rejected','voices',array_merge(['final'=>'gold'],msk1480_recording_link_params())).'</div>';
 $html.=prompt_type_pies($u);
 $html.='<div class="metrics four">'.box_metric('QC pending',(string)$pending,'Awaiting arrival checks','voices',array_merge(['qc'=>'pending'],msk1480_recording_link_params())).box_metric('Needs human review',(string)$need,'Flagged by production QC','voices',array_merge(['qc'=>'needs_review'],msk1480_recording_link_params())).box_metric('QC rejected',(string)$rejected,'Rejected on arrival','voices',array_merge(['qc'=>'rejected'],msk1480_recording_link_params())).box_metric('QC accepted',(string)$accepted,'Accepted on arrival (Tier 1)','voices',array_merge(['qc'=>'accepted'],msk1480_recording_link_params())).'</div>';
 $html.='<div class="metrics two">'.box_metric('Tier 3 accepted recordings',(string)$humanApproved,'Confirmed independent human decisions','voices',array_merge(['human'=>'accept'],msk1480_recording_link_params())).box_metric('Tier 3 rejected recordings',(string)$humanRejected,'Confirmed independent human decisions','voices',array_merge(['human'=>'reject'],msk1480_recording_link_params())).'</div>';
 $html.='<div class="metrics three">'.box_metric('Visible recordings',(string)$tot,'Your authorized production catalog','voices',msk1480_recording_link_params()).box_metric('Review submissions',(string)$drafts,'All local submissions, including those awaiting confirmation','review_submissions').box_metric('Follow-ups', (string)count_value('SELECT COUNT(*) FROM followups f JOIN recordings r ON r.id=f.recording_id WHERE 1=1'.$sc,$arg),'Online follow-up entries','followups').'</div>';
 $html.=panel_start('Review priorities','Production QC flags and confirmed supervisor decisions are shown separately.');
 $html.='<div class="action-tiles"><a href="'.h(linkto('voices',array_merge(['qc'=>'needs_review'],msk1480_recording_link_params()))).'">'.svg_icon('shield').'<strong>Needs review</strong><span>'.h((string)$need).' flagged recordings</span></a><a href="'.h(linkto('notifications')).'">'.svg_icon('bell').'<strong>New recordings</strong><span>Check recent uploads and unread items</span></a><a href="'.h(linkto('reports',['day'=>ml_today()])).'">'.svg_icon('chart').'<strong>Daily reports</strong><span>Malawi dates and recording totals</span></a></div></section>';
 return $html;
}
