<?php
declare(strict_types=1);
/**
 * Masakhane V110: complete contributor tables with clickable 2-way server-side sorting.
 * Preserves V109 authority scope, private directory, and existing exact final-QC criteria.
 * No recording, database, consent, or annotation writes.
 */

function ch110_styles(): string {
 return '<style>
 .ch110-sortlink{display:inline-flex;gap:5px;align-items:center;color:inherit;text-decoration:none;font-weight:700;white-space:nowrap}
 .ch110-sortlink:hover,.ch110-sortlink:focus-visible{color:#5847dc;text-decoration:underline}
 .ch110-sortlink:focus-visible{outline:2px solid #5847dc;outline-offset:3px;border-radius:2px}
 .ch110-arrow{font-size:12px;color:#7a879c;letter-spacing:-2px;line-height:1}
 .ch110-arrow.ch110-current{color:#5544d9;font-weight:900}
 .ch110-status{font-size:11px;font-weight:650;color:#394a69}
 .ch110-status.complete{color:#147345}
 .ch110-status.short{color:#a05b09}
 .ch110-precise{white-space:nowrap;font-variant-numeric:tabular-nums}
 .ch110-note{display:block;font-size:11px;color:#69758a;margin-top:4px;white-space:normal}
 .ch110-explanation{margin:12px 0;padding:11px 13px;border-radius:9px;background:#f6f7fb;font-size:12px;color:#475569;line-height:1.55}
 .ch110-explanation strong{color:#27364d}
 .ch110-table th{vertical-align:middle}
 .ch110-table td{vertical-align:middle}
 </style>';
}

/** Exact milliseconds determine completion. Rounded display figures never determine status. */
function ch110_complete(int $usableMs, bool $verified, bool $real=true): bool {
 return $verified && $real && $usableMs>=CH109_TARGET_MS;
}

function ch110_seconds(int $ms): string {
 $s=max(0,$ms)/1000;
 if($s<60) {
  if($s<1) return number_format($s,3,'.','').' sec';
  return rtrim(rtrim(number_format($s,1,'.',''),'0'),'.').' sec';
 }
 $min=intdiv((int)$s,60);$sec=$s-$min*60;
 return $min.' min '.rtrim(rtrim(number_format($sec,1,'.',''),'0'),'.').' sec';
}
function ch110_usable_text(int $ms): string {
 $ms=max(0,$ms);
 $h=$ms/3600000;
 // 0.995 h would appear as 1.00 h with ordinary 2-decimal rounding.
 // Truncate rather than round in this narrow pre-completion window.
 if($ms<CH109_TARGET_MS && $h>=0.995) {
  return number_format(floor($h*1000000)/1000000,6,'.','').' h';
 }
 return ch106_format_ms($ms).' h';
}
function ch110_remaining_plain(int $ms,bool $verified): string {
 if(!$verified)return '—';
 $left=max(0,CH109_TARGET_MS-max(0,$ms));
 if($left===0)return 'Completed · 0 sec';
 if($left<36000)return ch110_seconds($left).' left';
 return ch106_format_ms($left).' h';
}
function ch110_remaining_text(int $ms,bool $verified): string {
 if(!$verified)return '—';
 $left=max(0,CH109_TARGET_MS-max(0,$ms));
 if($left===0)return '<span class="ch110-status complete">Completed · 0 sec</span>';
 if($left<36000)return '<span class="ch110-status short">'.h(ch110_seconds($left)).' left</span>';
 return '<span class="ch110-precise">'.h(ch106_format_ms($left)).' h</span>';
}
function ch110_progress_bar(int $ms,bool $verified): string {
 if(!$verified)return '<span class="ch107-muted">Final QC unavailable</span>';
 $p=max(0,min(100,100*$ms/CH109_TARGET_MS));
 $done=$ms>=CH109_TARGET_MS;
 // A fractional shortfall must never be displayed as 100.0%.
 $pct=($done?'100.0':($p>=99.95
    ?number_format(floor($p*10000)/10000,4,'.','')
    :number_format($p,1,'.','')));
 $barWidth=number_format($p,6,'.','');
 $left=max(0,CH109_TARGET_MS-max(0,$ms));
 $label=$done?'Completed · target reached':$pct.'% · '.($left<36000?ch110_seconds($left):ch106_format_ms($left).' h').' remaining';
 return '<div class="ch107-progress" role="progressbar" aria-label="Progress toward one hour of usable audio" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.h($pct).'">'
    .'<span style="width:'.h($barWidth).'%"></span></div>'
    .'<span class="ch107-progress-label">'.h($label).'</span>';
}

/** All sortable data headings, including database-backed, derived and privacy-scoped values. */
function ch110_main_columns(): array {
 return [
  'id'=>'Contributor ID', 'status'=>'Status', 'type'=>'Type', 'voices'=>'Voices',
  'recorded'=>'Recorded (h)', 'usable'=>'Usable (h)', 'target'=>'Target (h)',
  'remaining'=>'Remaining (h)', 'progress_pct'=>'Progress',
  'qc_pending'=>'QC pending', 'needs_review'=>'Needs review', 'recent'=>'Most recent (Malawi)'
 ];
}
function ch110_directory_columns(): array {
 return [
  'id'=>'Contributor ID','name'=>'Name','phone'=>'Phone number','district'=>'District',
  'status'=>'Status','voices'=>'Recordings','usable'=>'Usable (h)',
  'remaining'=>'Remaining (h)','progress_pct'=>'Progress'
 ];
}
function ch110_sort_options(bool $directory=false): array {
 $out=[];
 foreach(($directory?ch110_directory_columns():ch110_main_columns()) as $key=>$title){
  $out[$key.'_asc']=$title.' · ascending';
  $out[$key.'_desc']=$title.' · descending';
 }
 return $out;
}
function ch110_sort_key(string $sort,bool $directory=false): string {
 return isset(ch110_sort_options($directory)[$sort])?$sort:'id_asc';
}
function ch110_header(string $key,string $label,string $activeSort,array $filters): string {
 $asc=$key.'_asc';$desc=$key.'_desc';
 $current=$activeSort===$asc?'ascending':($activeSort===$desc?'descending':null);
 $next=$current==='ascending'?$desc:$asc;
 $arrow=$current==='ascending'?'▲':($current==='descending'?'▼':'↕');
 $title=$current==='ascending'?'Sorted ascending. Click to sort descending':
   ($current==='descending'?'Sorted descending. Click to sort ascending':'Click to sort ascending');
 $url=linkto('contributors',array_merge($filters,['sort'=>$next,'p'=>1]));
 return '<th scope="col"'.($current?' aria-sort="'.$current.'"':'').'><a class="ch110-sortlink" href="'.h($url).'" title="'.h($title).'" aria-label="'.h($label.'. '.$title).'">'
   .h($label).' <span aria-hidden="true" class="ch110-arrow'.($current?' ch110-current':'').'">'.$arrow.'</span></a></th>';
}
function ch110_main_sort_sql(string $sort): string {
 // All branches come from a fixed allow-list. Never concatenate user-supplied SQL.
 $usable='COALESCE(stats.usable_ms,0)';
 $recorded='COALESCE(stats.recorded_ms,0)';
 $real="CASE WHEN c.contributor_type='real' THEN 1 ELSE 0 END";
 $isRealLast="CASE WHEN c.contributor_type='real' THEN 0 ELSE 1 END ASC, ";
 $cols=[
  'id'=>'c.participant_id',
  'status'=>'c.status',
  'type'=>'c.contributor_type',
  'voices'=>'COALESCE(stats.n,0)',
  'recorded'=>$recorded,
  'usable'=>$usable,
  'target'=>$real,
  'remaining'=>$isRealLast.'GREATEST(0,'.CH109_TARGET_MS.'-'.$usable.')',
  'progress_pct'=>$isRealLast.'LEAST('.CH109_TARGET_MS.','.$usable.')',
  'qc_pending'=>'COALESCE(stats.pending,0)',
  'needs_review'=>'COALESCE(stats.flagged,0)',
  'recent'=>'stats.newest'
 ];
 $sort=ch110_sort_key($sort);
 $dir=str_ends_with($sort,'_desc')?'DESC':'ASC';
 $key=substr($sort,0,-strlen('_'.$dir));
 // For any field containing a predefined ASC segment, only the final expression gets direction.
 $order=$cols[$key].' '.$dir;
 if($key==='recent')$order='(stats.newest IS NULL) ASC, '.$order;
 return $order.', c.participant_id ASC';
}
function ch110_main_params(array $extra=[]): array {
 return array_merge([
  'search'=>get_str('search'), 'type'=>get_str('type'), 'status'=>get_str('status'),
  'progress'=>get_str('progress','all')
 ],$extra);
}
function ch110_dir_params(array $extra=[]): array {
 return array_merge(['view'=>'directory','search'=>get_str('search'),
  'status'=>get_str('status'), 'progress'=>get_str('progress','all')],$extra);
}

function ch110_contributors_page(array $u): string {
 $admin=($u['role']??'')==='admin';
 if(get_str('view')==='directory'){
  if(!$admin){http_response_code(403);return page_top('Restricted contributor directory','Only administrators may view contributor contact details.');}
  return ch110_directory_page($u);
 }
 $search=get_str('search');$type=get_str('type');$status=get_str('status');
 $progress=get_str('progress','all');$sort=ch110_sort_key(get_str('sort','id_asc'));
 if(!array_key_exists($progress,ch109_filter_options()))$progress='all';
 $verified=ch109_verified();
 [$where,$args]=ch109_scope($u);
 if($search!==''){$where.=' AND c.participant_id LIKE ?';$args[]='%'.$search.'%';}
 if(in_array($type,['real','test'],true)){$where.=' AND c.contributor_type=?';$args[]=$type;}
 if(in_array($status,['active','withdrawn'],true)){$where.=' AND c.status=?';$args[]=$status;}
 $where.=' AND ('.ch109_progress_filter($progress,$verified).')';
 $from=ch109_from_sql();
 $total=count_value('SELECT COUNT(*)'.$from.' WHERE '.$where,$args);
 $per=25;$lastPage=max(1,(int)ceil($total/$per));$page=min($lastPage,max(1,(int)($_GET['p']??1)));$offset=($page-1)*$per;
 $rows=query('SELECT c.*,COALESCE(stats.n,0) AS n,COALESCE(stats.stored,0) AS stored,
   COALESCE(stats.pending,0) AS pending,COALESCE(stats.flagged,0) AS flagged,
   COALESCE(stats.recorded_ms,0) AS recorded_ms,COALESCE(stats.usable_ms,0) AS usable_ms,stats.newest'
   .$from.' WHERE '.$where.' ORDER BY '.ch110_main_sort_sql($sort).' LIMIT '.$per.' OFFSET '.$offset,$args)->fetchAll();
 $hours=hours_info();
 [$scope,$scopeArgs]=scope_sql($u,'r');
 $rawMs=(int)query("SELECT COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0 THEN r.duration_ms ELSE 0 END),0) FROM recordings r WHERE 1=1 $scope",$scopeArgs)->fetchColumn();
 $usableText=$admin&&$hours['verified']?ch106_format_ms((int)$hours['accepted']).' h':'—';
 $remainingText=$admin&&$hours['verified']?number_format(max(0,(float)APP_TARGET_HOURS-(float)$hours['hours']),2,'.',',').' h':'—';
 [$cw,$ca]=ch109_scope($u);
 $complete=$verified?count_value('SELECT COUNT(*)'.$from.' WHERE '.$cw.' AND ('.ch109_progress_filter('completed',true).')',$ca):null;
 $incomplete=$verified?count_value('SELECT COUNT(*)'.$from.' WHERE '.$cw.' AND ('.ch109_progress_filter('incomplete',true).')',$ca):null;
 $html=page_top('Production contributors','Track individual 1.00-hour usable-audio targets, completion and remaining hours.')
  .ch106_styles().ch109_styles().ch110_styles().ch109_nav($admin);
 $html.='<div class="metrics three">'
  .box_metric('Matched contributors',(string)$total,'Current filters','contributors')
  .box_metric('Completed 1-hour target',$complete===null?'—':number_format($complete),$verified?'Final Gold/Silver · all authorized real contributors':'Awaiting final QC')
  .box_metric('Still below target',$incomplete===null?'—':number_format($incomplete),$verified?'Authorized real contributors':'Awaiting final QC')
  .box_metric('Recorded audio',ch106_format_ms($rawMs).' h','Stored, real and non-duplicate · authorized scope')
  .box_metric('Usable Gold/Silver',$usableText,$admin?'Official final-QC total':'Available to project administrators')
  .box_metric('Remaining to 500 h',$remainingText,$admin?'Project-wide usable-audio goal':'Project-wide figure restricted to administrators')
  .box_metric('Individual usable target','1.00 h','Per real contributor · final Gold/Silver audio')
  .box_metric('Project goal','500 h','Usable Gold/Silver final-QC audio','production')
  .'</div>';
 $html.='<div class="ch109-tabs"><a class="btn outline" href="'.h(linkto('contributors',['type'=>'real','progress'=>'completed','sort'=>'usable_desc'])).'">Show completed</a><a class="btn outline" href="'.h(linkto('contributors',['type'=>'real','progress'=>'incomplete','sort'=>'remaining_asc'])).'">Show not completed</a></div>';
 $html.='<p class="ch109-progress-note"><strong>Completed means at least 60:00 of usable final Gold/Silver audio, without rounding.</strong> Recorded audio is shown for comparison. Stored, non-test, non-duplicate recordings only. When a contributor is just seconds below 60:00, the table shows the seconds remaining rather than rounding it to 0.00 hours.</p>';
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="contributors">'
  .'<label>Contributor ID<input name="search" value="'.h($search).'" placeholder="P0020"></label>'
  .'<label>Type<select name="type">'.select_options([''=>'All contributors','real'=>'Real only','test'=>'Test only'],$type).'</select></label>'
  .'<label>Account status<select name="status">'.select_options([''=>'All statuses','active'=>'Active','withdrawn'=>'Withdrawn'],$status).'</select></label>'
  .'<label>Completion<select name="progress">'.select_options(ch109_filter_options(),$progress).'</select></label>'
  .'<label>Sort by<select name="sort">'.select_options(ch110_sort_options(),$sort).'</select></label>'
  .'<div class="form-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(linkto('contributors')).'">Clear</a></div></form></div>';
 $html.='<div class="ch109-count" role="status">'.number_format($total).' contributor'.($total===1?'':'s').' match the selected filters. Select any data-column heading to sort; click it again to reverse the direction.</div>';
 $html.=panel_start('Contributor usable hours and target progress','Remaining = max(0, 60:00 − final Gold/Silver usable audio); unrounded milliseconds determine completion.');
 $headers='';$filters=ch110_main_params();
 foreach(ch110_main_columns() as $key=>$label)$headers.=ch110_header($key,$label,$sort,$filters);
 $html.='<div class="table-scroll"><table class="ch110-table"><thead><tr>'.$headers.'<th scope="col">Action</th></tr></thead><tbody>';
 foreach($rows as $r){
  $pid=(string)$r['participant_id'];$real=($r['contributor_type']??'')==='real';$ms=(int)$r['usable_ms'];
  $html.='<tr><td><a href="'.h(linkto('contributor',['id'=>$pid])).'"><strong>'.h($pid).'</strong></a></td>'
   .'<td>'.h(ucfirst((string)$r['status'])).'</td><td><span class="pill">'.h(ucfirst((string)$r['contributor_type'])).'</span></td>'
   .'<td>'.(int)$r['n'].'</td><td class="ch109-inline">'.ch106_format_ms((int)$r['recorded_ms']).'</td>'
   .'<td>'.($verified&&$real?h(ch110_usable_text($ms)):'—').'</td>'
   .'<td>'.($real?'1.00':'—').'</td>'
   .'<td>'.($real?ch110_remaining_text($ms,$verified):'—').'</td>'
   .'<td>'.($real?ch110_progress_bar($ms,$verified):'<span class="ch109-muted">Test · excluded</span>').'</td>'
   .'<td>'.(int)$r['pending'].'</td><td>'.(int)$r['flagged'].'</td>'
   .'<td>'.h(date_ml($r['newest'])).'</td>'
   .'<td><a class="btn small outline" href="'.h(linkto('contributor',['id'=>$pid])).'">View details</a></td></tr>';
 }
 if(!$rows){
  $note=$progress==='completed'&&$verified
    ?'No contributors have reached a full 60:00 of usable Gold/Silver audio within these filters. A displayed 1.00 h in the older view may have been rounded; check the unrounded seconds remaining under All progress.'
    :'No contributors match these filters.';
  $html.='<tr><td colspan="13" class="no-data">'.h($note).'</td></tr>';
 }
 $pager=array_merge(['page'=>'contributors'],ch110_main_params(),['sort'=>$sort]);
 return $html.'</tbody></table></div>'.pagination($page,$total,$per,$pager).'</section>';
}

function ch110_dir_compare(array $a,array $b,string $sort): int {
 $sort=ch110_sort_key($sort,true);
 $desc=str_ends_with($sort,'_desc');$key=substr($sort,0,-strlen($desc?'_desc':'_asc'));
 $cmp=match($key){
  'id'=>strcasecmp((string)$a['participant_id'],(string)$b['participant_id']),
  'name','phone','district','status'=>strcasecmp((string)($a[$key]??''),(string)($b[$key]??'')),
  'voices'=>((int)$a['n'])<=>((int)$b['n']),
  'usable','progress_pct'=>((int)$a['usable_ms'])<=>((int)$b['usable_ms']),
  'remaining'=>max(0,CH109_TARGET_MS-(int)$a['usable_ms'])<=>max(0,CH109_TARGET_MS-(int)$b['usable_ms']),
  default=>0
 };
 if($desc)$cmp=-$cmp;
 return $cmp?:strcasecmp((string)$a['participant_id'],(string)$b['participant_id']);
}
function ch110_directory_page(array $u): string {
 if(($u['role']??'')!=='admin'){
  http_response_code(403);return page_top('Restricted contributor directory','Only administrators may view contributor contact details.');
 }
 if(!headers_sent()){
  header('Cache-Control: private, no-store, max-age=0');
  header('Referrer-Policy: no-referrer');
  header('X-Robots-Tag: noindex, nofollow');
 }
 $contacts=ch109_contacts();$map=$contacts['map'];$verified=ch109_verified();
 $all=query('SELECT c.participant_id,c.status,c.contributor_type,COALESCE(stats.n,0) AS n,
    COALESCE(stats.recorded_ms,0) AS recorded_ms,COALESCE(stats.usable_ms,0) AS usable_ms,stats.newest'
    .ch109_from_sql()." WHERE c.contributor_type='real' ORDER BY c.participant_id ASC")->fetchAll();
 $search=ch109_fold(get_str('search'));
 $progress=get_str('progress','all');$status=get_str('status');$sort=ch110_sort_key(get_str('sort','id_asc'),true);
 if(!array_key_exists($progress,ch109_filter_options()))$progress='all';
 $filtered=[];$matched=0;
 foreach($all as $r){
  $pid=strtoupper((string)$r['participant_id']);
  $contact=$map[$pid]??['name'=>'','phone'=>'','district'=>''];
  if($contact['name']!=='' || $contact['phone']!=='')$matched++;
  $r['name']=$contact['name'];$r['phone']=$contact['phone'];$r['district']=$contact['district'];
  if(in_array($status,['active','withdrawn'],true) && strtolower((string)$r['status'])!==$status)continue;
  if($search!==''&&!str_contains(ch109_fold($pid.' '.$r['name'].' '.$r['phone'].' '.$r['district']),$search))continue;
  $ms=(int)$r['usable_ms'];
  if($progress!=='all'){
   if(!$verified && $progress!=='unknown')continue;
   if($verified && $progress==='unknown')continue;
   if($verified && $progress==='completed' && !ch110_complete($ms,true))continue;
   if($verified && $progress==='incomplete' && $ms>=CH109_TARGET_MS)continue;
   if($verified && $progress==='in_progress' && ($ms<=0||$ms>=CH109_TARGET_MS))continue;
   if($verified && $progress==='not_started' && $ms!==0)continue;
  }
  $filtered[]=$r;
 }
 usort($filtered,static fn($a,$b)=>ch110_dir_compare($a,$b,$sort));
 $total=count($filtered);$per=25;$lastPage=max(1,(int)ceil($total/$per));$page=min($lastPage,max(1,(int)($_GET['p']??1)));
 $shown=array_slice($filtered,($page-1)*$per,$per);
 $html=page_top('Admin contributor directory','Private contact details linked by contributor ID for follow-up.')
    .ch106_styles().ch109_styles().ch110_styles().ch109_nav(true,true);
 $html.='<div class="metrics three">'
   .box_metric('Real contributors',number_format(count($all)),'Production contributor IDs')
   .box_metric('Contact records linked',number_format($matched),'Exact participant ID match')
   .box_metric('Contacts not linked',number_format(max(0,count($all)-$matched)),'No linked name or phone')
   .'</div>';
 if($contacts['state']!=='loaded')$html.='<div class="notice warning"><strong>Contact data is not available.</strong> The recording cache supplies IDs, not personal details. Import the authorized private CSV to display names and phone numbers.</div>';
 elseif($contacts['conflicts']>0)$html.='<div class="notice warning">'.(int)$contacts['conflicts'].' conflicting contributor IDs were withheld from contact display.</div>';
 $html.='<p class="ch109-private">Admin-only contact data is loaded from a permissions-restricted file outside public_html; other roles cannot open this page.</p>';
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="contributors"><input type="hidden" name="view" value="directory">'
   .'<label>Contributor ID, name, phone or district<input name="search" value="'.h(get_str('search')).'" placeholder="Search contributor"></label>'
   .'<label>Completion<select name="progress">'.select_options(ch109_filter_options(),$progress).'</select></label>'
   .'<label>Account status<select name="status">'.select_options([''=>'All','active'=>'Active','withdrawn'=>'Withdrawn'],$status).'</select></label>'
   .'<label>Sort by<select name="sort">'.select_options(ch110_sort_options(true),$sort).'</select></label>'
   .'<div class="form-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(linkto('contributors',['view'=>'directory'])).'">Clear</a></div></form></div>';
 $html.='<div class="ch109-count">'.number_format($total).' matching contributors. Click any data heading to sort, then click again to reverse.</div>';
 $html.=panel_start('Contact and follow-up list','Usable hours and completion follow exact Gold/Silver final-QC duration.');
 $heads='';$filters=ch110_dir_params();
 foreach(ch110_directory_columns() as $key=>$label)$heads.=ch110_header($key,$label,$sort,$filters);
 $html.='<div class="table-scroll"><table class="ch110-table"><thead><tr>'.$heads.'<th scope="col">Action</th></tr></thead><tbody>';
 foreach($shown as $r){
  $pid=(string)$r['participant_id'];$ms=(int)$r['usable_ms'];
  $html.='<tr><td><strong>'.h($pid).'</strong></td>'
    .'<td>'.($r['name']!==''?h($r['name']):'<span class="ch109-muted">Not linked</span>').'</td>'
    .'<td class="ch109-contact">'.($r['phone']!==''?h($r['phone']):'<span class="ch109-muted">Not linked</span>').'</td>'
    .'<td>'.($r['district']!==''?h($r['district']):'—').'</td>'
    .'<td>'.h(ucfirst((string)$r['status'])).'</td>'
    .'<td>'.(int)$r['n'].'</td>'
    .'<td>'.($verified?h(ch110_usable_text($ms)):'—').'</td>'
    .'<td>'.ch110_remaining_text($ms,$verified).'</td>'
    .'<td>'.ch110_progress_bar($ms,$verified).'</td>'
    .'<td><a class="btn small outline" href="'.h(linkto('contributor',['id'=>$pid])).'">Recording details</a></td></tr>';
 }
 if(!$shown){
  $note=$verified&&$progress==='completed'?'No contributors have reached the complete 60:00 usable-audio target within these filters. Check seconds remaining under All progress.':'No real contributors match these filters.';
  $html.='<tr><td colspan="10" class="no-data">'.h($note).'</td></tr>';
 }
 return $html.'</tbody></table></div>'.pagination($page,$total,$per,array_merge(['page'=>'contributors'],ch110_dir_params(),['sort'=>$sort])).'</section>';
}
