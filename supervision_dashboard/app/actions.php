<?php
declare(strict_types=1);
/** MSK1519_CONTINUOUS_REVIEW_NAVIGATION
 * Continue across contributor IDs, in the supervisor's original active sample.
 * No new assignments, no QC changes, no reviewer impersonation.
 */
function msk1519_review_context(array $input): array {
    $catalog=msk1494_catalog();
    if (!is_array($catalog) || !$catalog) throw new DomainException('Production cohort registry unavailable.');
    $keys=array_fill_keys(array_keys($catalog),true);
    if (($input['review_type']??'')==='cohort') {
        if (function_exists('msk1506_review_context')) {
            $ctx=msk1506_review_context($input);
            if (!isset($ctx['review_cohort']) || !is_array($ctx['review_cohort'])) throw new DomainException('Invalid review cohort.');
            $chosen=$ctx['review_cohort'];
        } else {
            $chosen=$input['review_cohort']??[];
            if (!is_array($chosen) || !$chosen || count($chosen)>30) throw new DomainException('Invalid review cohort.');
        }
    } else {
        // Historic recording forms did not submit navigation context.
        // Default to registered production cohorts only, never Pilot or QC Calibration.
        $chosen=array_values(array_filter(array_keys($catalog), static function($slug):bool {
            return is_string($slug) && preg_match('/^cohort-[0-9]+$/D',$slug)===1;
        }));
    }
    if (!$chosen || count($chosen)>30) throw new DomainException('No verified production cohorts selected.');
    $verified=[];
    foreach ($chosen as $slug) {
        if (!is_string($slug) || !isset($keys[$slug])) throw new DomainException('Unknown review cohort.');
        // An explicitly selected Pilot queue is allowed ONLY within its own sample;
        // the default auto-continuation never expands from production into Pilot.
        $verified[$slug]=true;
    }
    return ['review_cohort'=>array_keys($verified)];
}
function msk1519_queue_params(array $ctx): array {
    return ['state'=>'open','type'=>'cohort','recording_filter'=>'1','cohort'=>$ctx['review_cohort']];
}
function msk1519_voice_params(int $id,array $ctx): array {
    return ['id'=>$id,'review_type'=>'cohort','review_cohort'=>$ctx['review_cohort']];
}
function msk1519_unreviewed_sample_count(array $u,array $ctx): int {
    if (msk1470_active_batch_id()<=0) return 0;
    [$scope,$args]=scope_sql($u,'r');
    $sample=msk1470_sample_sql('r');
    $cohort=msk1494_scope_sql('r',$ctx['review_cohort']);
    $tier3=recording_cache_sql('qc_tier3','r');
    return count_value("SELECT COUNT(*) FROM recordings r WHERE {$tier3} IS NULL {$scope} {$sample} {$cohort}",$args);
}
function msk1519_next_assigned_recording(array $u,int $justReviewed,array $ctx): ?int {
    // Fail closed, rather than using the unrestricted production or contributor list.
    if (msk1470_active_batch_id()<=0) return null;
    $pid=query('SELECT participant_id FROM recordings WHERE id=?',[$justReviewed])->fetchColumn();
    if (!is_string($pid)) $pid='';
    [$scope,$args]=scope_sql($u,'r');
    $sample=msk1470_sample_sql('r');
    $cohort=msk1494_scope_sql('r',$ctx['review_cohort']);
    $tier3=recording_cache_sql('qc_tier3','r');
    $draftCondition=cache_column('review_drafts','production_state')
        ? "AND (d.production_state IN ('pending','failed','confirmed') OR d.decision='flag')"
        : "AND d.decision='flag'";
    // Do not constrain r.participant_id: crossing into the next assigned
    // contributor is the primary purpose of V1519.
    $rows=query("SELECT r.id FROM recordings r WHERE r.id<>? AND {$tier3} IS NULL
          AND r.file_status='stored' AND r.qc_status<>'rejected'
          AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0
          AND NOT EXISTS (SELECT 1 FROM review_drafts d
              WHERE d.recording_id=r.id {$draftCondition})
          {$scope} {$sample} {$cohort}
          ORDER BY CASE WHEN r.participant_id=? THEN 0 ELSE 1 END,
                   r.participant_id ASC,
                   CASE WHEN r.qc_status='needs_review' THEN 0 ELSE 1 END,
                   r.received_at ASC,r.id ASC
          LIMIT 10000",array_merge([$justReviewed],$args,[$pid]))->fetchAll();
    foreach ($rows as $row) {
        $candidate=(int)($row['id']??0);
        // The record-level access wrapper is the final permission authority.
        if ($candidate>0 && allowed_record($candidate,$u)
            && msk1470_can_review($u,$candidate)) return $candidate;
    }
    return null;
}
function msk1519_continue_after_saved_review(array $u,int $id,array $ctx): never {
    $queue=msk1519_queue_params($ctx);
    try {
        $next=msk1519_next_assigned_recording($u,$id,$ctx);
        if ($next!==null) redirect('voice',msk1519_voice_params($next,$ctx));
        $left=msk1519_unreviewed_sample_count($u,$ctx);
        if ($left===0) {
            notify('success','All assigned reviews completed. No recordings remain in your selected sample.');
        } else {
            notify('warning','No further eligible recordings are ready in this selection. '
                .$left.' assigned recording(s) still have no confirmed Tier 3 decision. '
                .'Check pending submissions, audio availability and synchronization.');
        }
    } catch (Throwable $e) {
        error_log('V1519 supervisor continuation error: '.get_class($e).': '.$e->getMessage());
        notify('warning','Your decision was saved, but the next recording could not be opened automatically. '
            .'Use the assigned review queue. Do not submit the same decision again.');
    }
    // Never bounce back to Overview or the contributor's unfiltered 126 recordings.
    redirect('review',$queue);
}

/** R158: One review operation per form, even across retries, tabs and slow networks.
 * The review_drafts.operation_key already has a UNIQUE database constraint.
 * GET_LOCK serializes the short DB reservation only; network delivery happens
 * after releasing it, and uses the same saved operation key on every retry.
 */
function msk158_submission_key(array $input): string {
    $key=(string)($input['submission_key']??'');
    if($key==='')return new_operation_key(); // Older open browser tab (R157 form).
    if(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/Di',$key)!==1){
        throw new DomainException('Invalid submission token. Refresh the review form.');
    }
    return strtolower($key);
}
function msk158_existing_submission(array $u,int $id,string $decision,string $key): ?array {
    $same=query('SELECT id,recording_id,reviewer_id,decision,production_state FROM review_drafts WHERE operation_key=? LIMIT 1',[$key])->fetch();
    if($same){
        if((int)$same['recording_id']!==$id || (int)$same['reviewer_id']!==(int)$u['id'] || $same['decision']!==$decision){
            throw new DomainException('Submission token belongs to a different review. Refresh the page.');
        }
        return ['id'=>(int)$same['id'],'state'=>(string)$same['production_state'],
            'decision'=>(string)$same['decision'],'existing'=>true];
    }
    // Other tabs can hold different tokens. Look up incomplete and already
    // confirmed same-review operations before attempting to create a new one.
    $previous=query('SELECT id,decision,production_state FROM review_drafts
        WHERE recording_id=? AND reviewer_id=?
        ORDER BY id DESC LIMIT 1',[$id,(int)$u['id']])->fetch();
    if(!$previous)return null;
    // Do not mistake an OLD confirmed accept for a duplicate after a more
    // recent confirmed reject (or vice versa): genuine reversals remain valid.
    if(!in_array((string)$previous['production_state'],['pending','failed'],true)
        && (string)$previous['decision']!=='flag'
        && !($previous['production_state']==='confirmed' && $previous['decision']===$decision))return null;
    return ['id'=>(int)$previous['id'],'state'=>(string)$previous['production_state'],
        'decision'=>(string)$previous['decision'],'existing'=>true];
}
function msk158_reserve_review(array $u,int $id,string $decision,?string $reason,string $notes,array $record,string $key): array {
    // Fail closed if the operation-key database safeguard is unavailable.
    if(!cache_column('review_drafts','operation_key') || !cache_column('review_drafts','production_state')){
        throw new RuntimeException('Review idempotency storage unavailable. No new decision was sent.');
    }
    $name='msk158_review_'.(string)$id;
    $locked=query('SELECT GET_LOCK(?,5)',[$name])->fetchColumn();
    if((int)$locked!==1)throw new RuntimeException('Another request is processing this recording. Check Review submissions; do not submit again.');
    try {
        $previous=msk158_existing_submission($u,$id,$decision,$key);
        if($previous!==null)return $previous;
        // No other in-flight or equivalent operation. Save the immutable UUID
        // before attempting DigitalOcean; DO already deduplicates this UUID.
        $values=['recording_id'=>$id,'reviewer_id'=>$u['id'],'decision'=>$decision,'notes'=>$notes,'listened'=>1];
        $optional=['reviewer_name_snapshot'=>$u['display_name'],
            'production_state'=>$decision==='flag'?'draft':'pending',
            'operation_key'=>$key,'expected_qc'=>$record['qc_status'],
            'reason_code'=>$reason,'expected_tier3'=>$record['qc_tier3']];
        foreach($optional as $column=>$value)if(cache_column('review_drafts',$column))$values[$column]=$value;
        $columns=implode(',',array_map(static fn($column)=>'`'.$column.'`',array_keys($values)));
        $marks=implode(',',array_fill(0,count($values),'?'));
        query('INSERT INTO review_drafts ('.$columns.') VALUES ('.$marks.')',array_values($values));
        $draftId=(int)db()->lastInsertId();
        audit('review_created','recording',(string)$id,$decision.' · request '.$draftId);
        return ['id'=>$draftId,'state'=>$decision==='flag'?'draft':'pending','decision'=>$decision,'existing'=>false];
    } finally {
        // The lock is held only for the reservation, never for the remote call.
        try {query('SELECT RELEASE_LOCK(?)',[$name]);}
        catch(Throwable $e){error_log('Review lock release: '.get_class($e));}
    }
}
function msk158_advance_after_decision(array $u,int $id,array $context): never {
    if(($u['role']??'')==='supervisor')msk1519_continue_after_saved_review($u,$id,$context);
    $next=next_eligible_review_id($u,$id);
    if($next!==null)redirect('voice',['id'=>$next]);
    $pid=query('SELECT participant_id FROM recordings WHERE id=?',[$id])->fetchColumn();
    if(is_string($pid) && $pid!=='')redirect('contributor',['id'=>$pid]);
    redirect('queue');
}
function msk158_handle_existing(array $u,int $id,array $context,array $existing,string $decision): never {
    $state=(string)$existing['state'];
    $savedDecision=(string)$existing['decision'];
    // Successfully confirmed operation, or an already saved flag, goes forward.
    if(($state==='confirmed' && $savedDecision===$decision)
        || ($savedDecision==='flag' && $decision==='flag' && $state==='draft')){
        notify('success','This review was already saved. Opening the next assigned recording.');
        msk158_advance_after_decision($u,$id,$context);
    }
    // Never silently send a second decision while an earlier operation is
    // awaiting or missing its owner's acknowledgement.
    if(in_array($state,['pending','failed'],true)){
        notify('warning','A Tier 3 submission is already recorded for #'.$id.'. Its production confirmation is pending or uncertain. Use Retry same operation in Review submissions; do not create another decision.');
        redirect('review_submissions');
    }
    if($savedDecision==='flag'){
        notify('warning','This recording is already flagged for administrator review. No second decision was created.');
        msk158_advance_after_decision($u,$id,$context);
    }
    notify('warning','An earlier submission exists. Check Review submissions before making changes.');
    redirect('review_submissions');
}


/** R159: Server-authoritative routing for completed/flagged Tier 3 reviews.
 * A browser URL is never proof that a recording is still awaiting review.
 * In-flight submissions MUST NOT auto-advance; a retry uses the saved UUID.
 * Admin access and the separate correction/audit flow remain available.
 */
function msk159_review_disposition(array $u,int $recordingId,?string $ownerDecision): string {
    if (($u['role']??'')!=='supervisor' || $recordingId<=0) return 'reviewable';
    $latest=query('SELECT decision,production_state FROM review_drafts
        WHERE recording_id=? AND reviewer_id=? ORDER BY id DESC LIMIT 1',
        [$recordingId,(int)$u['id']])->fetch();
    $state=(string)($latest['production_state']??'');
    $decision=(string)($latest['decision']??'');
    // Pending, failed and conflicting reversals are always resolved first;
    // even an older cached owner verdict must never hide an in-flight operation.
    if (in_array($state,['pending','failed','conflict'],true)) return 'needs_recovery';
    if (in_array($ownerDecision,['accept','reject'],true)) return 'finished';
    if ($state==='confirmed' && in_array($decision,['accept','reject'],true)) return 'finished';
    if ($state==='draft' && $decision==='flag') return 'finished';
    return 'reviewable';
}
function msk159_skip_finished_review(array $u,int $recordingId,array $context,string $disposition): never {
    if ($disposition==='needs_recovery') {
        notify('warning','This recording has a pending or uncertain submission. Review the existing operation; do not submit another decision.');
        redirect('review_submissions');
    }
    // A completed/flagged recording never renders a fresh supervisor decision form.
    // Using a GET navigation keeps browser Refresh and Back safe (POST -> 303 -> GET).
    msk1519_continue_after_saved_review($u,$recordingId,$context);
}

function post_action(string $page,array $u): never {
 check_csrf();
 switch($page){
 case 'cohort_register':
  require_admin();
  try{$n=msk1494_register_cohort((string)($_POST['cohort_number']??''));audit('cohort_registered','collection',$n);notify('success',$n.' registered. The cohort filter now appears automatically. Recording totals require verified enrollment metadata.');}
  catch(Throwable $e){error_log('V1494 cohort registration: '.get_class($e));notify('error',$e instanceof DomainException?$e->getMessage():'Unable to register cohort. No recordings were modified.');}
  redirect('overview');
 case 'sampling_activate':
  require_admin();
  try{$r=msk1470_create_sample($u,(string)($_POST['confirm']??''));notify('success','Sample activated: '.number_format($r['sample']).' of '.number_format($r['pool']).' recordings from '.number_format($r['contributors']).' contributors. Old contributor assignments safely archived.');}
  catch(Throwable $e){error_log('Sampling activation: '.get_class($e));notify('error',$e instanceof DomainException?$e->getMessage():'Sampling not activated. No partial reset was saved.');}
  redirect('qc_sampling');
 case 'sampling_reviewer_roster':
  require_admin();
  try{$n=msk1471_save_roster($u,is_array($_POST['reviewers']??null)?$_POST['reviewers']:[]);notify('success',$n.' approved Tier 3 audio supervisor(s) saved. Annotators are excluded from the allocation table.');}
  catch(Throwable $e){error_log('Tier 3 reviewer roster: '.get_class($e));notify('error',$e instanceof DomainException?$e->getMessage():'Reviewer list not changed.');}
  redirect('qc_sampling');
 case 'sampling_distribute':
  require_admin();
  try{$r=msk1470_assign($u,is_array($_POST['share']??null)?$_POST['share']:[]);notify('success',number_format($r['assigned']).' recordings allocated; '.number_format($r['remaining']).' unassigned.');}
  catch(Throwable $e){error_log('Sampling distribution: '.get_class($e));notify('error',$e instanceof DomainException?$e->getMessage():'Assignments unchanged.');}
  redirect('qc_sampling');
 case 'sampling_restore':
  require_admin();
  try{$n=msk1470_restore($u,(string)($_POST['confirm']??''));notify('success',$n.' original contributor assignments restored.');}
  catch(Throwable $e){error_log('Sampling restore: '.get_class($e));notify('error',$e instanceof DomainException?$e->getMessage():'Original assignments not restored.');}
  redirect('qc_sampling');
 case 'sync':
  require_admin();
  if(!sync_ready()){notify('warning','Production HTTPS gateway is not connected yet. No data was imported. Open Integration status to complete the secure setup.');redirect('integration');}
  if(!isset($_SESSION['last_manual_sync'])||time()-(int)$_SESSION['last_manual_sync']>=45){
   $_SESSION['last_manual_sync']=time();try{$r=sync_production_compatible();audit('production_sync','system',null,'Stored '.$r['stored'].'; imported '.$r['rows']);notify('success','Production metadata synchronized successfully: '.$r['stored'].' recordings.');}catch(Throwable $e){error_log('Manual sync error: '.$e->getMessage());sync_failed('Secure production connection failed');notify('error','Synchronization failed. No new data was imported. Check the secure production connection and sync log.');}
  }else notify('warning','Sync is rate-limited to once every 45 seconds.');redirect('integration');
 case 'save_review':
  if(msk1470_active_batch_id()>0 && !msk1470_can_review($u,(int)($_POST['recording_id']??0))){http_response_code(403);exit('This recording is outside the assigned 10% sample.');}
  $id=(int)($_POST['recording_id']??0);
  try {
  $msk1519Context=(($u['role']??'')==='supervisor') ? msk1519_review_context($_POST) : [];
  if(!allowed_record($id,$u)){http_response_code(403);exit('Recording not accessible');}
  // MSK_V145_NOISE_CONTRACT: all decisions validated server-side, independent of browser JavaScript.
  $kind=(string)($_POST['review_kind']??'');
  $map=['clear_accept'=>'accept','noisy_accept'=>'accept','noise_reject'=>'reject','other_reject'=>'reject','flag'=>'flag'];
  if(!isset($map[$kind])){notify('error','Choose a review decision on the updated form. Refresh this page if necessary.');redirect('voice',['id'=>$id]);}
  $decision=$map[$kind];
  if(empty($_POST['listened'])){notify('error','Confirm that you listened to this recording.');redirect('voice',['id'=>$id]);}
  $notes=trim((string)($_POST['notes']??''));
  $reason='';
  $noiseKinds=['background','steady','voices','music','bursts','crackle','handling','wind','echo','quiet_far'];
  $tags=$_POST['noise_tags']??[];
  if(!is_array($tags)||count($tags)>count($noiseKinds)){notify('error','Invalid noise tags.');redirect('voice',['id'=>$id]);}
  foreach($tags as $tag)if(!is_string($tag)||!in_array($tag,$noiseKinds,true)){
   notify('error','Select a valid noise type.');redirect('voice',['id'=>$id]);
  }
  $tags=array_values(array_unique($tags));
  $noiseDetail=trim((string)($_POST['noise_detail']??''));
  if($noiseDetail!=='' && !$tags){notify('error','Choose a sound type to include a noise detail.');redirect('voice',['id'=>$id]);}
  if(review_note_length($noiseDetail)>250){notify('error','Noise detail must be 250 characters or fewer.');redirect('voice',['id'=>$id]);}
  $noisePrefix=$tags?'NOISY: '.implode(', ',$tags).($noiseDetail!==''?' — '.$noiseDetail:''):'';
  if(in_array($kind,['noisy_accept','noise_reject'],true)){
   if(!$tags){notify('error','Select at least one noise type.');redirect('voice',['id'=>$id]);}
   $notes=$noisePrefix;
   $reason=$kind==='noise_reject'?'noise':null;
  }elseif($kind==='other_reject'){
   $reason=(string)($_POST['reason_code']??'');
   if(!in_array($reason,['wrong_sentence','no_speech','unclear','not_own_voice','not_chichewa','other'],true)){
    notify('error','Select a valid rejection reason.');redirect('voice',['id'=>$id]);
   }
   if($reason==='other'&&review_note_length($notes)<5){notify('error','Explain an Other rejection.');redirect('voice',['id'=>$id]);}
   if($noisePrefix!=='')$notes=$noisePrefix.($notes!==''?' — '.$notes:'');
  }elseif($kind==='flag'){
   if(review_note_length($notes)<5){notify('error','Explain what needs administrator review.');redirect('voice',['id'=>$id]);}
   if($noisePrefix!=='')$notes=$noisePrefix.' — '.$notes;
  }else{
   // Clear acceptance cannot silently carry noise tags.
   if($tags){notify('error','Choose Accept noisy to save detected noise labels.');redirect('voice',['id'=>$id]);}
  }
  if(review_note_length($notes)>500){notify('error','Review comment must be 500 characters or fewer.');redirect('voice',['id'=>$id]);}
  if($decision!=='reject')$reason=null;
  $record=query('SELECT qc_status,'.recording_cache_sql('qc_tier3','recordings').' AS qc_tier3,file_status,is_test,duplicate_of,duration_ms FROM recordings WHERE id=?',[$id])->fetch();
  if(!$record||$record['file_status']!=='stored'){
    notify('error','Recording is not stored.');redirect('voice',['id'=>$id]);
  }
  // MSK_V145_POST_GATE: WhatsApp automated rejections are never supervisor review items.
  if($record['qc_status']==='rejected' || (int)$record['is_test']===1 || $record['duplicate_of']!==null || (int)$record['duration_ms']<=0){
   notify('error','The recording is not eligible for supervisor review (arrival rejection, test, duplicate or invalid duration).');
   redirect('voice',['id'=>$id]);
  }
  // R159: stale browser-history forms must not offer a second QC decision.
  // Confirmed/flagged supervisor reviews advance even when the old form is POSTed.
  // Unconfirmed operations are recovered under their original idempotency key.
  if(($u['role']??'')==='supervisor'){
   $msk159State=msk159_review_disposition($u,$id,$record['qc_tier3']);
   if($msk159State!=='reviewable')msk159_skip_finished_review($u,$id,$msk1519Context,$msk159State);
  }
  if($decision!=='flag' && $record['qc_tier3']===$decision){
   notify('success','This Tier 3 decision is already current. No duplicate was created. Opening the next assigned recording.');
   msk158_advance_after_decision($u,$id,$msk1519Context);
  }
  // Resolve an existing request before an additional remote write-status check.
  // In particular, a slow network must not turn a successful prior decision
  // into another attempt or strand the reviewer on the same recording.
  $key=msk158_submission_key($_POST);
  $already=msk158_existing_submission($u,$id,$decision,$key);
  if($already!==null)msk158_handle_existing($u,$id,$msk1519Context,$already,$decision);
  if($decision!=='flag' && official_write_status()!=='ready'){
   notify('warning','Production QC write-back is not ready. No new decision was submitted.');redirect('voice',['id'=>$id]);
  }
  if($decision!=='flag' && $record['qc_tier3']!==null && empty($_POST['reversal_confirm'])){
   notify('error','A reversal requires explicit confirmation.');redirect('voice',['id'=>$id]);
  }
  if($decision==='accept'&&((int)$record['is_test']===1||$record['duplicate_of']!==null)){
   notify('error','Test and duplicate recordings cannot be accepted.');redirect('voice',['id'=>$id]);
  }
  // R158: reserve the unique operation in MySQL before contacting the owner.
  // Repeated clicks, another tab or a lost HTTP response never create a new row.
  $reservation=msk158_reserve_review($u,$id,$decision,$reason,$notes,$record,$key);
  if($reservation['existing'])msk158_handle_existing($u,$id,$msk1519Context,$reservation,$decision);
  $draftId=(int)$reservation['id'];
  if($decision==='flag'){
   notify('success','Recording flagged for administrator review. No production QC decision was changed.');
   msk158_advance_after_decision($u,$id,$msk1519Context);
  }
  $state=deliver_review($draftId,$u);
  if($state==='confirmed'){
   notify('success','Recording #'.$id.' '.($decision==='accept'?'accepted':'rejected').' and confirmed by DigitalOcean.');
   msk158_advance_after_decision($u,$id,$msk1519Context);
  }
  elseif($state==='conflict')notify('error','Tier 3 state changed. Check the existing submission before attempting a deliberate reversal.');
  else notify('warning','The production confirmation is uncertain. Your review request was saved with its original operation key. Do not submit a new decision; use Retry same operation in Review submissions.');
  redirect('review_submissions');
  } catch(Throwable $reviewError) {
    // The insert may already exist. Never invent a second operation key here.
    error_log('Masakhane review submission failed (recording #'.$id.'): '.get_class($reviewError).': '.$reviewError->getMessage());
    notify('error','The review request did not complete locally. Inspect Review submissions and retry the existing operation if it is unconfirmed. Do not submit a second new review.');
    redirect('review_submissions');
  }
 case 'retry_review':
  $draftId=(int)($_POST['review_id']??0);
  $d=query('SELECT recording_id,reviewer_id,decision,production_state FROM review_drafts WHERE id=?',[$draftId])->fetch();
  if(!$d || (int)$d['reviewer_id']!==(int)$u['id'] && $u['role']!=='admin' || !allowed_record((int)$d['recording_id'],$u)){
   http_response_code(403);exit('Review not accessible');
  }
  if(!in_array($d['decision'],['accept','reject'],true)){
   notify('warning','Historical approvals and online notes cannot be sent as Tier 3 decisions.');redirect('review_submissions');
  }
  if($d['production_state']==='confirmed'){
    notify('success','This decision was already confirmed. Opening the next assigned recording.');
    $msk158Ctx=(($u['role']??'')==='supervisor')?msk1519_review_context($_POST):[];
    msk158_advance_after_decision($u,(int)$d['recording_id'],$msk158Ctx);
  }
  if($d['production_state']!=='failed' && $d['production_state']!=='pending'){
    notify('warning','Only unconfirmed submissions can be retried.');redirect('review_submissions');
  }
  $arrival=query('SELECT qc_status,file_status,is_test,duplicate_of,duration_ms FROM recordings WHERE id=?',[(int)$d['recording_id']])->fetch();
  if(!$arrival || $arrival['qc_status']==='rejected' || $arrival['file_status']!=='stored' || (int)$arrival['is_test']===1 || $arrival['duplicate_of']!==null || (int)$arrival['duration_ms']<=0){
   notify('error','Arrival-QC rejected recordings cannot be retried as Tier 3 reviews.');
   redirect('voice',['id'=>$d['recording_id']]);
  }
  try{$state=deliver_review($draftId,$u);}
  catch(Throwable $e){
   error_log('Masakhane review retry #'.$draftId.' failed: '.get_class($e).': '.$e->getMessage());
   notify('error','The saved review could not be reconciled. It remains unconfirmed. No new operation was created.');
   redirect('review_submissions');
  }
  notify($state==='confirmed'?'success':($state==='conflict'?'error':'warning'),
    $state==='confirmed'?'Supervisor decision confirmed by DigitalOcean.':'Delivery unsuccessful or uncertain. Do not submit a new decision; retry the saved operation.');
  if($state==='confirmed'){
    $msk158Ctx=(($u['role']??'')==='supervisor')?msk1519_review_context($_POST):[];
    msk158_advance_after_decision($u,(int)$d['recording_id'],$msk158Ctx);
  }
  redirect('review_submissions');
 case 'mark_seen':
  [$seenScope,$seenArgs]=scope_sql($u);$highest=(int)query('SELECT COALESCE(MAX(r.id),0) FROM recordings r WHERE 1=1'.$seenScope,$seenArgs)->fetchColumn();
  query('INSERT INTO notification_state(user_id,last_seen_recording_id) VALUES (?,?) ON DUPLICATE KEY UPDATE last_seen_recording_id=GREATEST(last_seen_recording_id,VALUES(last_seen_recording_id))',[$u['id'],$highest]);audit('notifications_seen','recordings',(string)$highest);notify('success','Available recordings marked as seen for your account.');redirect('notifications');
 case 'create_supervisor':
  require_admin();
  $email=strtolower(trim((string)($_POST['email']??'')));
  $name=trim((string)($_POST['name']??''));
  $pass=(string)($_POST['password']??'');
  if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($name)<2||strlen($name)>120||strlen($pass)<14||strlen($pass)>128){
   notify('error','Enter a valid name, email and password of 14–128 characters.');redirect('supervisors');
  }
  // V33 password read-back verification: refuse accounts with truncated/invalid hashes.
  $dbh=db();
  try {
   $hash=password_hash($pass,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
   if(!is_string($hash)||!password_verify($pass,$hash))throw new RuntimeException('Password hashing failed');
   $dbh->beginTransaction();
   query("INSERT INTO supervisors(display_name,email,password_hash,role) VALUES (?,?,?,'supervisor')",[$name,$email,$hash]);
   $newId=(int)$dbh->lastInsertId();
   $saved=query('SELECT password_hash FROM supervisors WHERE id=?',[$newId])->fetchColumn();
   if(!is_string($saved)||!password_verify($pass,$saved))throw new RuntimeException('Stored password hash verification failed');
   $dbh->commit();
   audit('supervisor_created','account',(string)$newId);
   notify('success','Supervisor account created. Assign permitted contributor IDs before use.');
  }catch(Throwable $e){
   if($dbh->inTransaction())$dbh->rollBack();
   error_log('Supervisor creation failed: '.get_class($e));
   notify('error','Could not safely create this supervisor. Check the email is unique and the account storage is valid.');
  }
  redirect('supervisors');
 case 'assignment_batch':
  if(msk1470_active_batch_id()>0){require_admin();notify('warning','Contributor allocation has been replaced by recording percentages.');redirect('qc_sampling');}
  require_admin();$supervisorId=(int)($_POST['user']??0);
  if(!query("SELECT 1 FROM supervisors WHERE id=? AND role='supervisor' AND active=1",[$supervisorId])->fetchColumn()){
   notify('error','Choose an active supervisor.');redirect('supervisors');
  }
  $raw=$_POST['contributors']??[];
  if(!is_array($raw)||!$raw||count($raw)>150){notify('error','Select between 1 and 150 contributors.');redirect('assignments',['user'=>$supervisorId]);}
  $ids=[];
  foreach($raw as $value){
   if(!is_string($value)||!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$value)){
    notify('error','The selection contains an invalid contributor.');redirect('assignments',['user'=>$supervisorId]);
   }
   $ids[$value]=true;
  }
  $ids=array_keys($ids);sort($ids,SORT_STRING);
  $pdo=db();$pdo->beginTransaction();
  try {
   $holders=implode(',',array_fill(0,count($ids),'?'));
   $available=query("SELECT participant_id FROM contributors WHERE participant_id IN ($holders) ORDER BY participant_id FOR UPDATE",$ids)->fetchAll(PDO::FETCH_COLUMN);
   if(count($available)!==count($ids))throw new DomainException('One or more contributor IDs are not synchronized');
   $sharedCount=count_value("SELECT COUNT(DISTINCT participant_id) FROM supervisor_assignments WHERE supervisor_id<>? AND participant_id IN ($holders)",array_merge([$supervisorId],$ids));
   $existing=query("SELECT participant_id FROM supervisor_assignments WHERE supervisor_id=? AND participant_id IN ($holders)",array_merge([$supervisorId],$ids))->fetchAll(PDO::FETCH_COLUMN);
   $already=array_fill_keys($existing,true);
   $insert=$pdo->prepare('INSERT INTO supervisor_assignments(supervisor_id,participant_id) VALUES (?,?) ON DUPLICATE KEY UPDATE assigned_at=assigned_at');
   $added=0;
   foreach($ids as $pid){
    if(isset($already[$pid]))continue;
    $insert->execute([$supervisorId,$pid]);
    if($insert->rowCount()>0)$added++;
   }
   $pdo->commit();
   audit('assignment_bulk','supervisor',(string)$supervisorId,$added.' newly granted; '.count($existing).' already here; '.$sharedCount.' assigned elsewhere; prior access retained');
   notify('success',$added.' new contributor assignment(s) added. '.count($existing).' already assigned here. Existing supervisors kept their access.');
  }catch(Throwable $e){
   if($pdo->inTransaction())$pdo->rollBack();
   error_log('Assignment batch: '.$e->getMessage());notify('error','Assignment was not completed. No partial assignments were saved.');
  }
  redirect('assignments',['user'=>$supervisorId]);
 case 'assignment_add': case 'assignment_remove':
  if(msk1470_active_batch_id()>0){require_admin();notify('warning','Legacy contributor assignments are disabled during sampled reviews.');redirect('qc_sampling');}
  require_admin();$id=(int)($_POST['user']??0);$pid=trim((string)($_POST['participant_id']??''));
  if(!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$pid)||!query("SELECT 1 FROM supervisors WHERE id=? AND role='supervisor'",[$id])->fetchColumn()){
   notify('error','Invalid assignment request.');redirect('supervisors');
  }
  if($page==='assignment_add'){
   if(!query('SELECT 1 FROM contributors WHERE participant_id=?',[$pid])->fetchColumn()){
    notify('error','This contributor ID is not in the synchronized catalog.');redirect('assignments',['user'=>$id]);
   }
   if(!query("SELECT 1 FROM supervisors WHERE id=? AND role='supervisor' AND active=1",[$id])->fetchColumn()){
    notify('error','This supervisor must be active before assigning contributors.');redirect('assignments',['user'=>$id]);
   }
   $result=query('INSERT INTO supervisor_assignments(supervisor_id,participant_id) VALUES (?,?) ON DUPLICATE KEY UPDATE assigned_at=assigned_at',[$id,$pid]);
   if($result->rowCount()>0){audit('assignment_add','contributor',$pid,'Additional access granted to supervisor #'.$id.'; other supervisors retained');notify('success','Access granted. Existing supervisor assignments were preserved.');}
   else notify('success','This contributor is already assigned to the selected supervisor. No changes made.');
  }else{
   $result=query('DELETE FROM supervisor_assignments WHERE supervisor_id=? AND participant_id=?',[$id,$pid]);
   if($result->rowCount()>0){audit('assignment_remove','contributor',$pid,'Access removed only for supervisor #'.$id);notify('success','Access removed for this supervisor only. Other assignments were preserved.');}
   else notify('warning','This contributor is not assigned to the selected supervisor. No changes made.');
  }
  redirect('assignments',['user'=>$id]);
 case 'toggle_supervisor':
  require_admin();$id=(int)($_POST['user']??0);query("UPDATE supervisors SET active=1-active WHERE id=? AND role='supervisor'",[$id]);audit('supervisor_active_toggle','account',(string)$id);redirect('assignments',['user'=>$id]);
 case 'contributor_hours_target':
  require_admin();
  notify('warning','Every real contributor now has the same fixed goal: 1.00 hour of usable Gold/Silver audio. Individual goal editing has been disabled.');
  redirect('contributors');
 case 'save_settings':
  require_admin();$n=(int)($_POST['refresh_seconds']??5);
  if(!in_array($n,[5,10,15,30,60],true)){notify('error','Choose a valid refresh interval.');redirect('settings');}
  set_setting('refresh_seconds',(string)$n);audit('settings_change','refresh_seconds',(string)$n);notify('success','Online settings saved for the dashboard.');redirect('settings');
 case 'update_profile':
  $name=trim((string)($_POST['name']??''));
  if(strlen($name)<2||strlen($name)>120){notify('error','Display name must contain 2–120 characters.');redirect('profile');}
  query('UPDATE supervisors SET display_name=? WHERE id=?',[$name,$u['id']]);
  audit('profile_update','supervisor',(string)$u['id']);notify('success','Profile updated successfully.');redirect('profile');
 case 'change_password':
  $cur=(string)($_POST['current_password']??'');$new=(string)($_POST['new_password']??'');$confirm=(string)($_POST['confirm_password']??'');
  $hash=(string)query('SELECT password_hash FROM supervisors WHERE id=?',[$u['id']])->fetchColumn();
  if(!password_verify($cur,$hash)){notify('error','Current password is incorrect. No changes were made.');redirect('profile');}
  if(strlen($new)<12||strlen($new)>128||!hash_equals($new,$confirm)||password_verify($new,$hash)){
   notify('error','Use a different password of 12–128 characters and confirm it correctly.');redirect('profile');
  }
  $newHash=password_hash($new,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
  query('UPDATE supervisors SET password_hash=? WHERE id=?',[$newHash,$u['id']]);
  $_SESSION['pwd_fp']=hash('sha256',$newHash);
  session_regenerate_id(true);audit('password_change','supervisor',(string)$u['id']);
  notify('success','Password changed. Other existing sessions will be signed out.');redirect('profile');
 case 'profile_photo':
  try { profile_photo_upload($u);audit('avatar_update','supervisor',(string)$u['id']);notify('success','Profile photo updated successfully.'); }
  catch(Throwable $err) {error_log('Profile image update: '.$err->getMessage());notify('error','Profile photo could not be saved: '.$err->getMessage());}
  redirect('profile');
 case 'remove_profile_photo':
  $file=profile_photo_file((int)$u['id']);
  if(is_file($file) && !@unlink($file)){notify('error','Could not remove the profile photo. Check hosting file permissions.');redirect('profile');}
  audit('avatar_removed','supervisor',(string)$u['id']);notify('success','Profile photo removed.');redirect('profile');
 default: http_response_code(404);exit('Unknown action');
 }
}
