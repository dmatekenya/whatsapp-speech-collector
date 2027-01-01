<?php
declare(strict_types=1);
/** Hostinger's local delivery ledger. Never infer a production decision from a pending row. */
function reconciliation_counts(): array {
 $counts=['confirmed'=>0,'pending'=>0,'failed'=>0,'conflict'=>0,'draft'=>0,'canonical_unconfirmed'=>0,'legacy_unconfirmed'=>0];
 $rows=query("SELECT production_state, decision, COUNT(*) AS n FROM review_drafts GROUP BY production_state,decision")->fetchAll();
 foreach($rows as $r){
  $state=(string)$r['production_state'];$n=(int)$r['n'];
  if(isset($counts[$state]) && ($state!=='confirmed' || in_array($r['decision'],['accept','reject'],true)))$counts[$state]+=$n;
  if(in_array($state,['pending','failed','conflict'],true)){
   if(in_array($r['decision'],['accept','reject'],true))$counts['canonical_unconfirmed']+=$n;
   else $counts['legacy_unconfirmed']+=$n;
  }
 }
 return $counts;
}
function reconciliation_recent(string $filter,int $page): array {
 $where=" WHERE d.production_state IN ('pending','failed','conflict')";$params=[];
 if($filter==='all')$where=' WHERE 1=1';
 elseif(in_array($filter,['pending','failed','conflict','confirmed','draft'],true)){$where=' WHERE d.production_state=?';$params[]=$filter;}
 $total=count_value('SELECT COUNT(*) FROM review_drafts d'.$where,$params);
 $offset=($page-1)*25;
 $sql='SELECT d.id,d.created_at,d.confirmed_at,d.recording_id,d.reviewer_id,d.decision,d.production_state,d.operation_key,d.production_message,d.notes,r.participant_id,r.qc_tier3,r.qc_final,s.display_name FROM review_drafts d JOIN recordings r ON r.id=d.recording_id LEFT JOIN supervisors s ON s.id=d.reviewer_id'.$where.' ORDER BY d.id DESC LIMIT 25 OFFSET '.$offset;
 return [$total,query($sql,$params)->fetchAll()];
}
function reconciliation_page(array $u): string {
 require_admin();
 $filter=get_str('state','attention');
 if(!in_array($filter,['attention','all','pending','failed','conflict','confirmed','draft'],true))$filter='attention';
 $page=max(1,min(10000,(int)($_GET['p']??1)));
 $counts=reconciliation_counts();
 [$total,$rows]=reconciliation_recent($filter,$page);
 $html=page_top('Reconciliation status','Track Hostinger submissions against DigitalOcean-confirmed human reviews. A local pending or failed submission is not official Tier 3 QC.','ADMINISTRATION · REVIEW INTEGRITY');
 $html.='<div class="metrics four">'.box_metric('Confirmed',number_format($counts['confirmed']),'DigitalOcean-confirmed local decisions','reconciliation',['state'=>'confirmed']).box_metric('Awaiting confirmation',number_format($counts['pending']),'Local submission not yet verified','reconciliation',['state'=>'pending']).box_metric('Delivery failed',number_format($counts['failed']),'Unconfirmed; reuse original operation','reconciliation',['state'=>'failed']).box_metric('State conflicts',number_format($counts['conflict']),'Manual assessment before any further action','reconciliation',['state'=>'conflict']).'</div>';
 $html.=panel_start('Reconciliation checks','Official Tier 3 outcomes come from DigitalOcean; local status describes the delivery and confirmation history.');
 $html.='<div class="checklist"><div>Last successful metadata sync <b>'.h(sync_timestamp()?date_ml(sync_timestamp()):'Never').'</b></div>';
 $html.='<div>Live metadata status <b>'.h(sync_timestamp()?(sync_fresh()?'Synchronized':'Delayed — check sync'):'Not yet synchronized').'</b></div>';
 $html.='<div>Canonical Accept/Reject submissions needing attention <b>'.number_format($counts['canonical_unconfirmed']).'</b></div>';
 $html.='<div>Historical or note-only unresolved entries <b>'.number_format($counts['legacy_unconfirmed']).'</b></div>';
 $html.='<div>Online notes (not QC) <b>'.number_format($counts['draft']).'</b></div></div>';
 $html.='<p class="hint">Use the original operation UUID when retrying an eligible unconfirmed Accept/Reject. The server must never create a second operation merely because the response was interrupted. Conflicts require examining the latest recording state before any new decision. Legacy Approve entries are historical and must not be converted into new Tier 3 decisions automatically.</p></section>';
 $html.='<div class="panel filters"><form method="get" class="filter-grid"><input type="hidden" name="page" value="reconciliation"><label>Delivery status<select name="state">'.select_options(['attention'=>'Needs attention (pending / failed / conflict)','all'=>'All local submissions','pending'=>'Awaiting confirmation','failed'=>'Failed / unconfirmed','conflict'=>'State conflict','confirmed'=>'Confirmed by DigitalOcean','draft'=>'Notes only'],$filter).'</select></label><div class="form-buttons"><button class="btn primary" type="submit">Load submissions</button><a class="btn outline" href="'.h(linkto('reconciliation')).'">Clear</a><a class="btn outline" href="'.h(linkto('review_submissions')).'">Full review history</a></div></form></div>';
 $html.=panel_start('Local review delivery ledger',number_format($total).' matching submission(s). No write operation is performed when this page loads.');
 $html.='<div class="table-scroll"><table><thead><tr><th>Submitted</th><th>Recording</th><th>Contributor</th><th>Reviewer</th><th>Decision</th><th>Delivery</th><th>Tier 3</th><th>Final QC</th><th>Action</th></tr></thead><tbody>';
 foreach($rows as $r){
  $state=(string)$r['production_state'];
  $label=match($state){'confirmed'=>'Confirmed','pending'=>'Awaiting confirmation','failed'=>'Delivery failed / unconfirmed','conflict'=>'State conflict',default=>'Note only'};
  $isCanonical=in_array($r['decision'],['accept','reject'],true);
  $operationKey=(string)($r['operation_key']??'');
  $retryable=in_array($state,['pending','failed'],true) && $isCanonical && preg_match('/^[a-f0-9-]{36}$/iD',$operationKey);
  $html.='<tr><td>'.h(date_ml($r['created_at'])).'</td><td><a href="'.h(linkto('voice',['id'=>$r['recording_id']])).'">#'.(int)$r['recording_id'].'</a></td><td>'.h($r['participant_id']).'</td><td>'.h($r['display_name']??'Unknown').'</td><td>'.h(ucfirst((string)$r['decision'])).'</td><td><span class="pill '.($state==='confirmed'?'accepted':(in_array($state,['failed','conflict'],true)?'rejected':'pending')).'" title="'.h($r['production_message']??'').'">'.h($label).'</span></td><td>'.h($r['qc_tier3']??'Not confirmed').'</td><td>'.h($r['qc_final']??'Not graded').'</td><td><a class="btn small outline" href="'.h(linkto('voice',['id'=>$r['recording_id']])).'">View recording</a>';
  if($retryable){
   $html.='<form method="post" action="'.h(linkto('retry_review')).'" class="retry-review">'.csrf_input().'<input type="hidden" name="review_id" value="'.(int)$r['id'].'"><button class="btn small outline" type="submit">Retry original operation</button></form>';
  }elseif(in_array($state,['pending','failed','conflict'],true)){
   $html.='<span class="muted">'.h($isCanonical?'Check state before retry':'Historical / no automatic retry').'</span>';
  }
  $html.='</td></tr>';
 }
 if(!$rows)$html.='<tr><td colspan="9" class="no-data">No submissions match this status. This page does not alter production QC.</td></tr>';
 $html.='</tbody></table></div>'.pagination($page,$total,25,['page'=>'reconciliation','state'=>$filter]).'</section>';
 return $html;
}
