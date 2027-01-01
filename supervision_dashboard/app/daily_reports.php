<?php
declare(strict_types=1);
/** Malawi-local day reports. Recording ARRIVALS and REVIEW EVENTS are separate timelines. */
function report_data(array $u,string $day): array {
 [$start,$end]=ml_day_bounds($day);
 [$scope,$args]=scope_sql($u,'r');
 $tier2=recording_cache_sql('qc_tier2','r');
 $tier3=recording_cache_sql('qc_tier3','r');
 $final=recording_cache_sql('qc_final','r');
 $sql="SELECT r.participant_id, COUNT(*) AS total,
  COALESCE(SUM(CASE WHEN r.qc_status='pending' THEN 1 ELSE 0 END),0) AS pending,
  COALESCE(SUM(CASE WHEN r.qc_status='needs_review' THEN 1 ELSE 0 END),0) AS flagged,
  COALESCE(SUM(CASE WHEN r.qc_status='rejected' THEN 1 ELSE 0 END),0) AS rejected,
  COALESCE(SUM(CASE WHEN r.qc_status='accepted' THEN 1 ELSE 0 END),0) AS accepted,
  COALESCE(SUM(CASE WHEN $tier2 IS NOT NULL THEN 1 ELSE 0 END),0) AS tier2_scored,
  COALESCE(SUM(CASE WHEN $tier3='accept' THEN 1 ELSE 0 END),0) AS tier3_accepted,
  COALESCE(SUM(CASE WHEN $tier3='reject' THEN 1 ELSE 0 END),0) AS tier3_rejected,
  COALESCE(SUM(CASE WHEN $final IN ('gold','silver') AND COALESCE(r.is_test,0)=0 AND r.duplicate_of IS NULL THEN 1 ELSE 0 END),0) AS usable_clips,
  ROUND(COALESCE(SUM(CASE WHEN $final IN ('gold','silver') AND COALESCE(r.is_test,0)=0 AND r.duplicate_of IS NULL THEN COALESCE(r.duration_ms,0) ELSE 0 END),0)/3600000,4) AS usable_hours,
  ROUND(COALESCE(SUM(COALESCE(r.duration_ms,0)),0)/3600000,4) AS recorded_hours
  FROM recordings r WHERE r.received_at>=? AND r.received_at<? $scope
  GROUP BY r.participant_id ORDER BY total DESC,r.participant_id";
 return query($sql,array_merge([$start,$end],$args))->fetchAll();
}
/** Review submissions and authoritative confirmations performed on this Malawi day.
 * Includes actions for earlier recordings; never counts a pending local draft as QC.
 */
function report_review_activity(array $u,string $day): array {
 [$start,$end]=ml_day_bounds($day);
 [$scope,$args]=scope_sql($u,'r');
 $sql="SELECT d.id,d.recording_id,d.created_at,d.confirmed_at,d.decision,d.production_state,
  d.reason_code,r.participant_id,r.prompt_type,s.display_name
  FROM review_drafts d
  JOIN recordings r ON r.id=d.recording_id
  JOIN supervisors s ON s.id=d.reviewer_id
  WHERE ((d.created_at>=? AND d.created_at<?) OR (d.confirmed_at>=? AND d.confirmed_at<?)) $scope
  ORDER BY COALESCE(d.confirmed_at,d.created_at) DESC,d.id DESC LIMIT 500";
 return query($sql,array_merge([$start,$end,$start,$end],$args))->fetchAll();
}
function report_review_counts(array $rows,string $day): array {
 [$start,$end]=ml_day_bounds($day);
 $out=['submitted'=>0,'confirmed'=>0,'accepted'=>0,'rejected'=>0,'attention'=>0,'notes'=>0];
 foreach($rows as $r){
  $created=isset($r['created_at']) && $r['created_at']>=$start && $r['created_at']<$end;
  $confirmed=isset($r['confirmed_at']) && $r['confirmed_at']>=$start && $r['confirmed_at']<$end && ($r['production_state']??'')==='confirmed';
  if($created){
   ++$out['submitted'];
   if(in_array($r['production_state'],['pending','failed','conflict'],true))++$out['attention'];
   if(($r['decision']??'')==='flag')++$out['notes'];
  }
  if($confirmed && in_array($r['decision'],['accept','reject'],true)){
   ++$out['confirmed'];
   if($r['decision']==='accept')++$out['accepted'];
   if($r['decision']==='reject')++$out['rejected'];
  }
 }
 return $out;
}
/** SQL aggregates are not truncated by the 500-row HTML activity table. */
function report_review_summary(array $u,string $day): array {
 [$start,$end]=ml_day_bounds($day);[$scope,$args]=scope_sql($u,'r');
 $sql="SELECT
  COALESCE(SUM(CASE WHEN d.created_at>=? AND d.created_at<? THEN 1 ELSE 0 END),0) AS submitted,
  COALESCE(SUM(CASE WHEN d.production_state='confirmed' AND d.decision IN ('accept','reject') AND d.confirmed_at>=? AND d.confirmed_at<? THEN 1 ELSE 0 END),0) AS confirmed,
  COALESCE(SUM(CASE WHEN d.production_state='confirmed' AND d.decision='accept' AND d.confirmed_at>=? AND d.confirmed_at<? THEN 1 ELSE 0 END),0) AS accepted,
  COALESCE(SUM(CASE WHEN d.production_state='confirmed' AND d.decision='reject' AND d.confirmed_at>=? AND d.confirmed_at<? THEN 1 ELSE 0 END),0) AS rejected,
  COALESCE(SUM(CASE WHEN d.production_state IN ('pending','failed','conflict') AND d.created_at>=? AND d.created_at<? THEN 1 ELSE 0 END),0) AS attention,
  COALESCE(SUM(CASE WHEN d.decision='flag' AND d.created_at>=? AND d.created_at<? THEN 1 ELSE 0 END),0) AS notes,
  COUNT(*) AS events
  FROM review_drafts d JOIN recordings r ON r.id=d.recording_id
  WHERE ((d.created_at>=? AND d.created_at<?) OR (d.confirmed_at>=? AND d.confirmed_at<?)) $scope";
 $params=[];for($i=0;$i<8;$i++){$params[]=$start;$params[]=$end;}
 $row=query($sql,array_merge($params,$args))->fetch();
 $out=['submitted'=>0,'confirmed'=>0,'accepted'=>0,'rejected'=>0,'attention'=>0,'notes'=>0,'events'=>0];
 if(is_array($row))foreach($out as $key=>$_)$out[$key]=(int)($row[$key]??0);
 return $out;
}
function report_latest_arrival_day(array $u): ?string {
 [$scope,$args]=scope_sql($u,'r');
 $utc=query('SELECT MAX(r.received_at) FROM recordings r WHERE 1=1'.$scope,$args)->fetchColumn();
 if(!$utc)return null;
 try{return (new DateTimeImmutable((string)$utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(APP_TIMEZONE))->format('Y-m-d');}catch(Throwable){return null;}
}
function report_requested_day(): string {
 $day=get_str('day',ml_today());
 try{ml_day_bounds($day);return $day;}catch(InvalidArgumentException){return ml_today();}
}
function report_page(array $u): string {
 $day=report_requested_day();
 $rows=report_data($u,$day);
 $reviews=report_review_activity($u,$day);
 $rc=report_review_summary($u,$day);
 $sum=['total'=>0,'pending'=>0,'flagged'=>0,'rejected'=>0,'accepted'=>0,'tier2_scored'=>0,'tier3_accepted'=>0,'tier3_rejected'=>0,'usable_clips'=>0];
 $recordedHours=0.0;$usableHours=0.0;
 foreach($rows as $r){foreach($sum as $k=>$value)$sum[$k]+=(int)($r[$k]??0);$recordedHours+=(float)($r['recorded_hours']??0);$usableHours+=(float)($r['usable_hours']??0);}
 $latest=report_latest_arrival_day($u);
 $html=page_top('Daily supervision report','Malawi-local recording arrivals and supervisor decisions are reported separately, so review activity is visible even on days without new recordings.');
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="reports"><label>Report date (Malawi)<input type="date" name="day" value="'.h($day).'"></label><div class="form-buttons"><button class="btn primary" type="submit">Load report</button><a class="btn outline" href="'.h(linkto('export',['day'=>$day])).'">Export daily CSV</a><a class="btn outline" href="'.h(linkto('reports',['day'=>ml_today()])).'">Today</a>'.($latest && $latest!==$day?'<a class="btn outline" href="'.h(linkto('reports',['day'=>$latest])).'">Latest recordings · '.h($latest).'</a>':'').'</div></form></div>';
 $html.='<div class="metrics four">'.box_metric('Recordings received',(string)$sum['total'],'Arrived on '.$day,'recordings',['day'=>$day]).box_metric('Tier 3 confirmed on date',(string)$rc['confirmed'],'Accept: '.$rc['accepted'].' · Reject: '.$rc['rejected']).box_metric('Review submissions',(string)$rc['submitted'],'Created on '.$day.' · '.(string)$rc['attention'].' unresolved','review_submissions').box_metric('Usable recording arrivals',number_format($usableHours,3).' h','Gold/silver of recordings received on date').'</div>';
 $html.=panel_start('Recordings received · '.$day,'These totals use recording arrival dates, not dates when a supervisor later reviewed an existing recording. Tier and Final QC reflect the latest synchronized state.');
 $html.='<div class="metrics four">'.box_metric('Tier 1 accepted',(string)$sum['accepted'],'Arrival QC').box_metric('Tier 2 scored',(string)$sum['tier2_scored'],'ASR available').box_metric('Tier 3 reviewed on arrivals',(string)($sum['tier3_accepted']+$sum['tier3_rejected']),'Confirmed for this day’s recordings').box_metric('Arrival QC attention',(string)($sum['pending']+$sum['flagged']+$sum['rejected']),'Pending / needs review / rejected').'</div>';
 $html.='<div class="table-scroll"><table><thead><tr><th>Contributor</th><th>Recordings</th><th>Raw duration</th><th>Tier 1 accepted</th><th>Tier 2 scored</th><th>Tier 3 accept</th><th>Tier 3 reject</th><th>Final usable</th><th>Arrival attention</th></tr></thead><tbody>';
 foreach($rows as $r){
  $html.='<tr><td><a href="'.h(linkto('voices',['search'=>$r['participant_id'],'day'=>$day])).'">'.h($r['participant_id']).'</a></td><td>'.(int)$r['total'].'</td><td>'.h((string)$r['recorded_hours']).' h</td><td>'.(int)$r['accepted'].'</td><td>'.(int)$r['tier2_scored'].'</td><td>'.(int)$r['tier3_accepted'].'</td><td>'.(int)$r['tier3_rejected'].'</td><td>'.h((string)$r['usable_hours']).' h</td><td>'.((int)$r['pending']+(int)$r['flagged']+(int)$r['rejected']).'</td></tr>';
 }
 if(!$rows){
  $html.='<tr><td colspan="9" class="no-data">No new recordings were received on '.h($day).'. This does not mean no supervision took place.'.($latest && $latest!==$day?' <a href="'.h(linkto('reports',['day'=>$latest])).'">View the latest recording date ('.h($latest).')</a>.':'').'</td></tr>';
 }
 $html.='</tbody></table></div></section>';
 $html.=panel_start('Supervisor review activity · '.$day,'Reviews submitted or confirmed on this day, including reviews of recordings received on earlier dates. Only DigitalOcean-confirmed decisions count toward Tier 3.');
 $html.='<div class="metrics four">'.box_metric('Confirmed Accept',(string)$rc['accepted'],'Confirmed on selected date').box_metric('Confirmed Reject',(string)$rc['rejected'],'Confirmed on selected date').box_metric('Needs reconciliation',(string)$rc['attention'],'Unconfirmed submissions created on date','reconciliation',['state'=>'attention']).box_metric('Online notes',(string)$rc['notes'],'Not official QC').'</div>';
 $html.='<div class="table-scroll"><table><thead><tr><th>Recording</th><th>Contributor</th><th>Supervisor</th><th>Decision</th><th>Submitted (Malawi)</th><th>Confirmed (Malawi)</th><th>Production status</th></tr></thead><tbody>';
 foreach($reviews as $r){
  $status=(string)($r['production_state']??'draft');
  $label=match($status){'confirmed'=>'Confirmed','pending'=>'Pending','failed'=>'Unconfirmed / failed','conflict'=>'State conflict',default=>'Note only'};
  $html.='<tr><td><a href="'.h(linkto('voice',['id'=>$r['recording_id']])).'">#'.(int)$r['recording_id'].'</a></td><td>'.h($r['participant_id']).'</td><td>'.h($r['display_name']).'</td><td>'.h(ucfirst((string)$r['decision'])).'</td><td>'.h(date_ml($r['created_at'])).'</td><td>'.h(date_ml($r['confirmed_at'])).'</td><td>'.h($label).'</td></tr>';
 }
 if(!$reviews)$html.='<tr><td colspan="7" class="no-data">No local supervisor submissions or confirmations on this date. Use another date or check <a href="'.h(linkto('review_submissions')).'">Review submissions</a>.</td></tr>';
 $html.='</tbody></table></div></section>';
 $html.=panel_start('How this daily report is calculated','Recording arrivals and review events use Africa/Blantyre local calendar dates.');
 $html.='<p class="hint">A recording can arrive on one day and be accepted or rejected by a supervisor on another. The arrivals section uses received_at; the supervisor activity section uses submitted and confirmed timestamps. A pending or failed local submission is not an official Tier 3 decision. Final QC is the latest DigitalOcean-synchronized classification, not a historical snapshot. The raw recorded duration includes all received clips; usable duration excludes test and duplicate recordings.</p></section>';
 return $html;
}
function report_csv_row($fp,array $values): void {
 foreach($values as &$value){$value=(string)($value??'');if(preg_match('/^[\x00-\x20]*[=+@-]/u',$value))$value="'".$value;}
 unset($value);fputcsv($fp,$values);
}
function export_csv(array $u): never {
 $day=report_requested_day();$rows=report_data($u,$day);$reviews=report_review_activity($u,$day);
 audit('report_export','day',$day,'Daily arrivals and supervisor reviews CSV');
 header('Content-Type: text/csv; charset=utf-8');
 header('Content-Disposition: attachment; filename="supervision-daily-'.$day.'.csv"');
 header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');
 $fp=fopen('php://output','wb');
 report_csv_row($fp,['Masakhane Daily Supervision Report']);report_csv_row($fp,['Malawi date',$day]);report_csv_row($fp,['Generated (Malawi)',(new DateTimeImmutable('now',new DateTimeZone(APP_TIMEZONE)))->format('Y-m-d H:i')]);fputcsv($fp,[]);
 report_csv_row($fp,['RECORDINGS RECEIVED ON SELECTED DATE']);
 report_csv_row($fp,['Contributor','Recordings','Raw duration (hours)','Tier 1 accepted','Tier 2 scored','Tier 3 accepted','Tier 3 rejected','Final usable clips','Final usable hours','Arrival pending','Arrival needs review','Arrival rejected']);
 foreach($rows as $r)report_csv_row($fp,[$r['participant_id'],$r['total'],$r['recorded_hours'],$r['accepted'],$r['tier2_scored'],$r['tier3_accepted'],$r['tier3_rejected'],$r['usable_clips'],$r['usable_hours'],$r['pending'],$r['flagged'],$r['rejected']]);
 fputcsv($fp,[]);report_csv_row($fp,['SUPERVISOR REVIEW EVENTS ON SELECTED DATE']);
 report_csv_row($fp,['Recording ID','Contributor','Supervisor','Decision','Submitted (Malawi)','Confirmed (Malawi)','Production status','Rejection reason']);
 foreach($reviews as $r)report_csv_row($fp,[$r['recording_id'],$r['participant_id'],$r['display_name'],$r['decision'],date_ml($r['created_at']),date_ml($r['confirmed_at']),$r['production_state'],$r['reason_code']]);
 fclose($fp);exit;
}
