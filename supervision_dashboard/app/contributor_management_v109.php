<?php
declare(strict_types=1);
/**
 * Masakhane V109: full contributor workload filters plus private admin contact directory.
 * Read-only: no new SQL write operations, no production data edits.
 * This file is intentionally versioned to avoid mixing cached PHP page/helper versions.
 */
const CH109_TARGET_MS = 3600000;

function ch109_styles(): string {
 return '<style>
 .ch109-tabs{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:14px 0 18px}
 .ch109-tabs .btn[aria-current="page"]{background:#5647de;color:white;border-color:#5647de}
 .ch109-progress-note{margin:10px 0 14px;font-size:12px;color:#516078;line-height:1.55}
 .ch109-inline{white-space:nowrap;font-variant-numeric:tabular-nums}
 .ch109-directory-help{margin:12px 0;padding:12px 14px;background:#f5f6fa;border-radius:9px;color:#364456;font-size:13px}
 .ch109-private{color:#475569;font-size:12px;margin-top:12px}
 .ch109-contact{white-space:nowrap;font-variant-numeric:tabular-nums}
 .ch109-muted{color:#69758a;font-size:12px}
 .ch109-pill{display:inline-block;padding:3px 9px;border-radius:999px;font-size:12px;background:#eaf7ee;color:#116d42;font-weight:650}
 .ch109-count{font-size:12px;margin:4px 0 14px;color:#4f5d72}
 </style>';
}
function ch109_nav(bool $admin, bool $directory=false): string {
 $out='<nav class="ch109-tabs" aria-label="Contributor management sections">'
 .'<a class="btn '.($directory?'outline':'primary').'" '.(!$directory?'aria-current="page" ':'').'href="'.h(linkto('contributors')).'">Contributor hours</a>';
 if($admin){
  $out.='<a class="btn '.($directory?'primary':'outline').'" '.($directory?'aria-current="page" ':'').'href="'.h(linkto('contributors',['view'=>'directory'])).'">Admin contributor directory</a>';
 }
 if (!$admin) $out.='<a class="btn outline" href="'.h(linkto('contributors',['view'=>'supervisor'])).'">Supervisor Contributor Summary</a>';
 return $out.'</nav>';
}

/** Reuse the exact V108 QC eligibility and statistics calculations. */
function ch109_from_sql(): string {
 $qcFinal=recording_cache_sql('qc_final','r');
 return " FROM contributors c LEFT JOIN
   (SELECT r.participant_id, COUNT(*) AS n,
     SUM(CASE WHEN r.file_status='stored' THEN 1 ELSE 0 END) AS stored,
     SUM(CASE WHEN r.qc_status='pending' THEN 1 ELSE 0 END) AS pending,
     SUM(CASE WHEN r.qc_status='needs_review' THEN 1 ELSE 0 END) AS flagged,
     COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.duration_ms>0 THEN r.duration_ms ELSE 0 END),0) AS recorded_ms,
     COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0
       AND r.qc_status <> 'rejected' THEN r.duration_ms ELSE 0 END),0) AS eligible_recorded_ms,
     COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0
       AND LOWER(COALESCE({$qcFinal},'')) IN ('gold','silver') THEN r.duration_ms ELSE 0 END),0) AS usable_ms,
     MAX(r.received_at) AS newest
   FROM recordings r GROUP BY r.participant_id) stats ON stats.participant_id=c.participant_id";
}
function ch109_scope(array $u): array {
 if(($u['role']??'')==='admin')return ['1=1',[]];
 if(msk1470_active_batch_id()>0){
  if(($u['role']??'')!=='supervisor' || !msk1471_is_eligible($u))return ['1=0',[]];
  return ['EXISTS (SELECT 1 FROM qc_sample_items_v1470 si WHERE si.batch_id='.(int)msk1470_active_batch_id().' AND si.participant_id=c.participant_id AND si.supervisor_id=?)',[(int)$u['id']]];
 }
 return ['EXISTS (SELECT 1 FROM supervisor_assignments a WHERE a.participant_id=c.participant_id AND a.supervisor_id=?)',[(int)$u['id']]];
}
function ch109_verified(): bool {
 return setting('qc_final_available','0')==='1' && cache_column('recordings','qc_final');
}
function ch109_progress_filter(string $value,bool $verified): string {
 $real="c.contributor_type='real'";
 $usable='COALESCE(stats.usable_ms,0)';
 if(!$verified){
  if($value==='unknown')return $real;
  if(in_array($value,['completed','incomplete','in_progress','not_started'],true))return '0=1';
  return '1=1';
 }
 return match($value){
  'completed'=>"$real AND $usable >= ".CH109_TARGET_MS,
  'incomplete'=>"$real AND $usable < ".CH109_TARGET_MS,
  'in_progress'=>"$real AND $usable > 0 AND $usable < ".CH109_TARGET_MS,
  'not_started'=>"$real AND $usable = 0",
  'unknown'=>'0=1',
  default=>'1=1',
 };
}
function ch109_sort_clause(string $sort): string {
 $usable='COALESCE(stats.usable_ms,0)';
 return match($sort){
  'usable_desc'=>"$usable DESC, c.participant_id ASC",
  'usable_asc'=>"$usable ASC, c.participant_id ASC",
  'remaining_desc'=>"CASE WHEN c.contributor_type='real' THEN 0 ELSE 1 END ASC, GREATEST(0, ".CH109_TARGET_MS."-$usable) DESC, c.participant_id ASC",
  'remaining_asc'=>"CASE WHEN c.contributor_type='real' THEN 0 ELSE 1 END ASC, GREATEST(0, ".CH109_TARGET_MS."-$usable) ASC, c.participant_id ASC",
  'recent_desc'=>'stats.newest DESC, c.participant_id ASC',
  'recorded_desc'=>'COALESCE(stats.recorded_ms,0) DESC, c.participant_id ASC',
  'id_desc'=>'c.participant_id DESC',
  default=>'c.participant_id ASC'
 };
}
function ch109_filter_options(): array {
 return [
  'all'=>'All progress',
  'completed'=>'Completed · 1 hour reached',
  'incomplete'=>'Not completed',
  'in_progress'=>'In progress · some usable audio',
  'not_started'=>'No usable audio yet',
  'unknown'=>'Final QC unavailable'
 ];
}
function ch109_sort_options(): array {
 return [
  'id_asc'=>'Contributor ID · ascending',
  'id_desc'=>'Contributor ID · descending',
  'remaining_desc'=>'Most hours remaining',
  'remaining_asc'=>'Fewest hours remaining',
  'usable_desc'=>'Most usable audio',
  'usable_asc'=>'Least usable audio',
  'recent_desc'=>'Most recently recorded',
  'recorded_desc'=>'Most total audio recorded'
 ];
}
function ch109_contributors_page(array $u): string {
 $admin=($u['role']??'')==='admin';
 $view=get_str('view');
 if($view==='directory'){
  if(!$admin){http_response_code(403);return page_top('Restricted contributor directory','Only administrators may view contributor contact details.');}
  return ch109_directory_page($u);
 }
 $search=get_str('search');$type=get_str('type');$status=get_str('status');
 $progress=get_str('progress','all');$sort=get_str('sort','id_asc');
 if(!array_key_exists($progress,ch109_filter_options()))$progress='all';
 if(!array_key_exists($sort,ch109_sort_options()))$sort='id_asc';
 $verified=ch109_verified();
 [$where,$args]=ch109_scope($u);
 if($search!==''){$where.=' AND c.participant_id LIKE ?';$args[]='%'.$search.'%';}
 if(in_array($type,['real','test'],true)){$where.=' AND c.contributor_type=?';$args[]=$type;}
 if(in_array($status,['active','withdrawn'],true)){$where.=' AND c.status=?';$args[]=$status;}
 $where.=' AND ('.ch109_progress_filter($progress,$verified).')';
 $from=ch109_from_sql();
 $total=count_value('SELECT COUNT(*)'.$from.' WHERE '.$where,$args);
 $page=max(1,min(10000,(int)($_GET['p']??1)));$per=25;$offset=($page-1)*$per;
 $sortSql=ch109_sort_clause($sort);
 $rows=query('SELECT c.*, COALESCE(stats.n,0) AS n, COALESCE(stats.stored,0) AS stored,
    COALESCE(stats.pending,0) AS pending, COALESCE(stats.flagged,0) AS flagged,
    COALESCE(stats.recorded_ms,0) AS recorded_ms, COALESCE(stats.usable_ms,0) AS usable_ms, stats.newest'
    .$from.' WHERE '.$where.' ORDER BY '.$sortSql.' LIMIT '.$per.' OFFSET '.$offset,$args)->fetchAll();
 $hours=hours_info();
 [$scope,$scopeArgs]=scope_sql($u,'r');
 $rawMs=(int)query("SELECT COALESCE(SUM(CASE WHEN r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0 THEN r.duration_ms ELSE 0 END),0) FROM recordings r WHERE 1=1 $scope",$scopeArgs)->fetchColumn();
 $usableText=$admin && $hours['verified']?ch106_format_ms((int)$hours['accepted']).' h':'—';
 $remainingText=$admin && $hours['verified']?number_format(max(0.0,(float)APP_TARGET_HOURS-(float)$hours['hours']),2,'.',',').' h':'—';
 [$countWhere,$countArgs]=ch109_scope($u);
 $completed=$verified?count_value('SELECT COUNT(*)'.$from.' WHERE '.$countWhere.' AND ('.ch109_progress_filter('completed',true).')',$countArgs):null;
 $incomplete=$verified?count_value('SELECT COUNT(*)'.$from.' WHERE '.$countWhere.' AND ('.ch109_progress_filter('incomplete',true).')',$countArgs):null;
 $html=page_top('Production contributors','Track individual 1.00-hour usable-audio targets, completion and remaining hours.')
    .ch106_styles().ch109_styles().ch109_nav($admin);
 $html.='<div class="metrics three">'
    .box_metric('Matched contributors',(string)$total,'Current filters','contributors')
    .box_metric('Completed 1-hour target',$completed===null?'—':number_format($completed),$verified?'Final Gold/Silver · all authorized real contributors':'Awaiting final QC')
    .box_metric('Still below target',$incomplete===null?'—':number_format($incomplete),$verified?'Authorized real contributors':'Awaiting final QC')
    .box_metric('Recorded audio',ch106_format_ms($rawMs).' h','Stored, real and non-duplicate · authorized scope')
    .box_metric('Usable Gold/Silver',$usableText,$admin?'Official final-QC total':'Available to project administrators')
    .box_metric('Remaining to 500 h',$remainingText,$admin?'Project-wide usable-audio goal':'Project-wide figure restricted to administrators')
    .box_metric('Individual usable target','1.00 h','Per real contributor · final Gold/Silver audio')
    .box_metric('Project goal','500 h','Usable Gold/Silver final-QC audio','production')
    .'</div>';
 $html.='<div class="ch109-tabs"><a class="btn outline" href="'.h(linkto('contributors',['type'=>'real','progress'=>'completed','sort'=>'usable_desc'])).'">Show completed</a><a class="btn outline" href="'.h(linkto('contributors',['type'=>'real','progress'=>'incomplete','sort'=>'remaining_asc'])).'">Show not completed</a></div>';
 $html.='<p class="ch109-progress-note"><strong>Only usable Gold/Silver recordings count towards completion.</strong> Recorded duration is for comparison. Only stored, non-test, non-duplicate audio counts. A real contributor is completed only when final QC confirms at least 1.00 usable hour.</p>';
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="contributors">'
  .'<label>Contributor ID<input name="search" value="'.h($search).'" placeholder="P0020"></label>'
  .'<label>Type<select name="type">'.select_options([''=>'All contributors','real'=>'Real only','test'=>'Test only'],$type).'</select></label>'
  .'<label>Account status<select name="status">'.select_options([''=>'All statuses','active'=>'Active','withdrawn'=>'Withdrawn'],$status).'</select></label>'
  .'<label>Completion<select name="progress">'.select_options(ch109_filter_options(),$progress).'</select></label>'
  .'<label>Sort by<select name="sort">'.select_options(ch109_sort_options(),$sort).'</select></label>'
  .'<div class="form-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(linkto('contributors')).'">Clear</a></div>'
  .'</form></div>';
 $html.='<div class="ch109-count" role="status">'.number_format($total).' contributor'.($total===1?'':'s').' match the selected filters.</div>';
 $html.=panel_start('Contributor usable hours and target progress','Remaining = max(0, 1.00 h − final Gold/Silver usable hours).');
 $html.='<div class="table-scroll"><table><thead><tr><th>Contributor ID</th><th>Status</th><th>Type</th><th>Voices</th><th>Recorded (h)</th><th>Usable (h)</th><th>Target (h)</th><th>Remaining (h)</th><th>Progress</th><th>QC pending</th><th>Needs review</th><th>Most recent (Malawi)</th><th>Action</th></tr></thead><tbody>';
 foreach($rows as $r){
  $pid=(string)$r['participant_id'];$isReal=($r['contributor_type']??'')==='real';$ms=(int)$r['usable_ms'];
  $html.='<tr><td><a href="'.h(linkto('contributor',['id'=>$pid])).'"><strong>'.h($pid).'</strong></a></td>'
   .'<td>'.h(ucfirst((string)$r['status'])).'</td><td><span class="pill">'.h(ucfirst((string)$r['contributor_type'])).'</span></td>'
   .'<td>'.(int)$r['n'].'</td><td class="ch109-inline">'.ch106_format_ms((int)$r['recorded_ms']).'</td>'
   .'<td class="ch109-inline">'.($verified && $isReal?ch106_format_ms($ms):'—').'</td>'
   .'<td>'.($isReal?'1.00':'—').'</td>'
   .'<td class="ch109-inline">'.($isReal?ch107_usable_left_text($ms,$verified):'—').'</td>'
   .'<td>'.($isReal?ch107_usable_progress($ms,$verified):'<span class="ch109-muted">Test · excluded</span>').'</td>'
   .'<td>'.(int)$r['pending'].'</td><td>'.(int)$r['flagged'].'</td><td>'.h(date_ml($r['newest'])).'</td>'
   .'<td><a class="btn small outline" href="'.h(linkto('contributor',['id'=>$pid])).'">View details</a></td></tr>';
 }
 if(!$rows)$html.='<tr><td colspan="13" class="no-data">No contributors match these filters.</td></tr>';
 $paginationArgs=['page'=>'contributors','search'=>$search,'type'=>$type,'status'=>$status,'progress'=>$progress,'sort'=>$sort];
 return $html.'</tbody></table></div>'.pagination($page,$total,$per,$paginationArgs).'</section>';
}

/** Hostinger home is five parent directories above app/ for this deployed tree. */
function ch109_contacts_path(): string {
 return dirname(__DIR__,5).'/masakhane_private/contributor_contacts.csv';
}
/** Never load contacts from the publicly served application directory. */
function ch109_contacts(): array {
 $path=ch109_contacts_path();
 if(!is_file($path)||is_link($path))return ['map'=>[],'state'=>'missing','conflicts'=>0];
 $stat=@stat($path);
 if(!$stat || ($stat['mode'] & 0077)!==0 || (int)$stat['size']>3000000){
  return ['map'=>[],'state'=>'unsafe_permissions','conflicts'=>0];
 }
 $file=@fopen($path,'rb');
 if(!$file)return ['map'=>[],'state'=>'unreadable','conflicts'=>0];
 try {
  $header=fgetcsv($file);
  if(!is_array($header))return ['map'=>[],'state'=>'invalid','conflicts'=>0];
  $header=array_map(static fn($v)=>strtolower(trim((string)$v)), $header);
  $ix=array_flip($header);
  foreach(['participant_id','name','phone_number'] as $needed)
   if(!isset($ix[$needed]))return ['map'=>[],'state'=>'invalid','conflicts'=>0];
  $map=[];$blocked=[];$conflicts=0;$rowCount=0;
  while(($row=fgetcsv($file))!==false){
   if(++$rowCount>20000)break;
   $id=strtoupper(trim((string)($row[$ix['participant_id']]??'')));
   if(!preg_match('/^[A-Z0-9_-]{1,80}$/D',$id))continue;
   $name=trim((string)($row[$ix['name']]??''));
   $phone=trim((string)($row[$ix['phone_number']]??''));
   $district=isset($ix['district'])?trim((string)($row[$ix['district']]??'')):'';
   if(strlen($name)>180 || strlen($district)>120 || strlen($phone)>40)continue;
   if($phone!==''&&!preg_match('/^[+0-9 ()\-]{6,40}$/D',$phone))$phone='';
   if(isset($blocked[$id]))continue;
   $next=['name'=>$name,'phone'=>$phone,'district'=>$district];
   if(isset($map[$id]) && $map[$id]!==$next){unset($map[$id]);$blocked[$id]=true;$conflicts++;continue;}
   $map[$id]=$next;
  }
  return ['map'=>$map,'state'=>'loaded','conflicts'=>$conflicts];
 } finally {fclose($file);}
}
function ch109_fold(string $text): string {
 return function_exists('mb_strtolower')?mb_strtolower($text,'UTF-8'):strtolower($text);
}
function ch109_directory_page(array $u): string {
 if(($u['role']??'')!=='admin'){
  http_response_code(403);
  return page_top('Restricted contributor directory','Only administrators may view contributor contact details.');
 }
 if(!headers_sent()){
  header('Cache-Control: private, no-store, max-age=0');
  header('Referrer-Policy: no-referrer');
  header('X-Robots-Tag: noindex, nofollow');
 }
 $contacts=ch109_contacts();$map=$contacts['map'];$verified=ch109_verified();
 // Deliberately restrict the directory to registered REAL contributors.
 $rows=query('SELECT c.participant_id,c.status,c.contributor_type, COALESCE(stats.n,0) AS n,
    COALESCE(stats.recorded_ms,0) AS recorded_ms, COALESCE(stats.usable_ms,0) AS usable_ms, stats.newest'
    .ch109_from_sql()." WHERE c.contributor_type='real' ORDER BY c.participant_id ASC")->fetchAll();
 $search=ch109_fold(get_str('search'));
 $progress=get_str('progress','all');$status=get_str('status');$sort=get_str('sort','id_asc');
 if(!array_key_exists($progress,ch109_filter_options()))$progress='all';
 if(!in_array($sort,['id_asc','name_asc','usable_desc','remaining_asc','remaining_desc','recent_desc'],true))$sort='id_asc';
 $filtered=[];$matched=0;
 foreach($rows as $r){
  $pid=strtoupper((string)$r['participant_id']);
  $person=$map[$pid]??['name'=>'','phone'=>'','district'=>''];
  $hasContact=$person['name']!=='' || $person['phone']!=='';
  if($hasContact)$matched++;
  if($status!=='' && in_array($status,['active','withdrawn'],true) && strtolower((string)$r['status'])!==$status)continue;
  if($search!==''&&!str_contains(ch109_fold($pid.' '.$person['name'].' '.$person['district']),$search))continue;
  $ms=(int)$r['usable_ms'];
  if($progress!=='all'){
   if(!$verified && $progress!=='unknown')continue;
   if($verified && $progress==='unknown')continue;
   if($verified && $progress==='completed' && $ms<CH109_TARGET_MS)continue;
   if($verified && $progress==='incomplete' && $ms>=CH109_TARGET_MS)continue;
   if($verified && $progress==='in_progress' && ($ms<=0||$ms>=CH109_TARGET_MS))continue;
   if($verified && $progress==='not_started' && $ms!==0)continue;
  }
  $r['name']=$person['name'];$r['phone']=$person['phone'];$r['district']=$person['district'];
  $filtered[]=$r;
 }
 usort($filtered,static function($a,$b)use($sort){
  $idCmp=strcmp((string)$a['participant_id'],(string)$b['participant_id']);
  $ua=(int)$a['usable_ms'];$ub=(int)$b['usable_ms'];
  return match($sort){
   'name_asc'=>strcasecmp((string)$a['name'],(string)$b['name'])?:$idCmp,
   'usable_desc'=>($ub<=>$ua)?:$idCmp,
   'remaining_asc'=>(max(0,CH109_TARGET_MS-$ua)<=>max(0,CH109_TARGET_MS-$ub))?:$idCmp,
   'remaining_desc'=>(max(0,CH109_TARGET_MS-$ub)<=>max(0,CH109_TARGET_MS-$ua))?:$idCmp,
   'recent_desc'=>strcmp((string)$b['newest'],(string)$a['newest'])?:$idCmp,
   default=>$idCmp
  };
 });
 $total=count($filtered);$page=max(1,min(10000,(int)($_GET['p']??1)));$per=25;
 $shown=array_slice($filtered,($page-1)*$per,$per);
 $html=page_top('Admin contributor directory','Private contact details linked by verified contributor ID to follow up on usable-audio targets.')
   .ch106_styles().ch109_styles().ch109_nav(true,true);
 $html.='<div class="metrics three">'
   .box_metric('Real contributors',number_format(count($rows)),'Production contributor IDs')
   .box_metric('Contact records linked',number_format($matched),'Exact participant ID match')
   .box_metric('Contacts not linked',number_format(max(0,count($rows)-$matched)),'No verified name or phone on file')
   .'</div>';
 if($contacts['state']!=='loaded'){
  $html.='<div class="notice warning"><strong>Contact data is not available.</strong> The recording system supplies contributor IDs, not names or phone numbers. Install the authorized ID-to-contact CSV under the protected Hostinger account directory to show details; no identity will be guessed.</div>';
 } elseif($contacts['conflicts']>0){
  $html.='<div class="notice warning">'.(int)$contacts['conflicts'].' conflicting contributor IDs were withheld from contact display. Resolve those source-data conflicts before using their details for follow-up.</div>';
 }
 $html.='<p class="ch109-private">Administrator access only. Names and phone numbers are read from a private, permissions-restricted file outside public_html. This page does not expose contact information to general annotators or supervisors.</p>';
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="contributors"><input type="hidden" name="view" value="directory">'
   .'<label>Contributor ID, name or district<input name="search" value="'.h(get_str('search')).'" placeholder="Search contributor"></label>'
   .'<label>Completion<select name="progress">'.select_options(ch109_filter_options(),$progress).'</select></label>'
   .'<label>Account status<select name="status">'.select_options([''=>'All','active'=>'Active','withdrawn'=>'Withdrawn'],$status).'</select></label>'
   .'<label>Sort by<select name="sort">'.select_options(['id_asc'=>'Contributor ID','name_asc'=>'Name A–Z','remaining_asc'=>'Closest to target','remaining_desc'=>'Most remaining','usable_desc'=>'Most usable','recent_desc'=>'Latest recording'],$sort).'</select></label>'
   .'<div class="form-buttons"><button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="'.h(linkto('contributors',['view'=>'directory'])).'">Clear</a></div>'
   .'</form></div>';
 $html.=panel_start('Contact and follow-up list',number_format($total).' matching real contributors · usable Gold/Silver hours only');
 $html.='<div class="table-scroll"><table><thead><tr><th>Contributor ID</th><th>Name</th><th>Phone number</th><th>District</th><th>Status</th><th>Recordings</th><th>Usable (h)</th><th>Remaining (h)</th><th>Progress</th><th>Action</th></tr></thead><tbody>';
 foreach($shown as $r){
  $pid=(string)$r['participant_id'];$ms=(int)$r['usable_ms'];
  $html.='<tr><td><strong>'.h($pid).'</strong></td>'
    .'<td>'.($r['name']!==''?h($r['name']):'<span class="ch109-muted">Not linked</span>').'</td>'
    .'<td class="ch109-contact">'.($r['phone']!==''?h($r['phone']):'<span class="ch109-muted">Not linked</span>').'</td>'
    .'<td>'.($r['district']!==''?h($r['district']):'—').'</td>'
    .'<td>'.h(ucfirst((string)$r['status'])).'</td>'
    .'<td>'.(int)$r['n'].'</td>'
    .'<td class="ch109-inline">'.($verified?ch106_format_ms($ms):'—').'</td>'
    .'<td class="ch109-inline">'.ch107_usable_left_text($ms,$verified).'</td>'
    .'<td>'.ch107_usable_progress($ms,$verified).'</td>'
    .'<td><a class="btn small outline" href="'.h(linkto('contributor',['id'=>$pid])).'">Recording details</a></td></tr>';
 }
 if(!$shown)$html.='<tr><td colspan="10" class="no-data">No real contributors match these filters.</td></tr>';
 $html.='</tbody></table></div>';
 $args=['page'=>'contributors','view'=>'directory','search'=>get_str('search'),'status'=>$status,'progress'=>$progress,'sort'=>$sort];
 return $html.pagination($page,$total,$per,$args).'</section>';
}
