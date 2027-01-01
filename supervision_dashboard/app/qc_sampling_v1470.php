<?php
declare(strict_types=1);
require_once __DIR__.'/msk161_cohort_progress.php'; // MSK161_COHORT_PROGRESS_COMPLETE_REPLACEMENT
/**
 * Masakhane V1470. Recording-level stratified sampling with contributor coverage.
 * All contact/recording data remains in the existing private production DB.
 * Legacy allocations can be restored; neither recordings nor review decisions are deleted.
 */
const MSK1470_PERCENT = 10;
function msk1470_ready(): bool {
    static $ready=null;
    if ($ready!==null) return $ready;
    try {
        $s=db()->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('qc_sample_batches_v1470','qc_sample_items_v1470','qc_sample_old_assignments_v1470')");
        $s->execute();$ready=(int)$s->fetchColumn()===3;
    } catch(Throwable $e) { $ready=false; }
    return $ready;
}
function msk1470_active_batch_id(): int {
    static $id=null;
    if ($id===null) {
        $id=max(0,(int)setting('qc_sample_batch_v1470','0'));
        if($id>0 && !msk1470_ready())throw new RuntimeException('Sampling is active but its database tables are missing. Review is disabled until repaired.');
    }
    return $id;
}

/** V1471: explicit Tier 3 reviewer roster; generic supervisor login does not prove QC reviewer status. */
function msk1471_account_candidates(): array {
    return query("SELECT id,display_name FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY display_name,id")->fetchAll();
}
function msk1471_default_ids(): array {
    // Pre-reset assignment history is evidence of real audio supervisor work.
    // Pure text annotators with generic login role do not automatically qualify.
    $batch=msk1470_active_batch_id();
    if($batch<=0)return [];
    $rows=query("SELECT DISTINCT s.id FROM supervisors s
      JOIN qc_sample_old_assignments_v1470 a ON a.supervisor_id=s.id
      WHERE a.batch_id=? AND s.role='supervisor' AND s.active=1 ORDER BY s.id",[$batch])->fetchAll();
    return array_map(static fn($r)=>(int)$r['id'],$rows);
}
function msk1471_roster_ids(): array {
    $saved=setting('qc_sample_tier3_reviewers_v1471',null);
    // Fail closed: old reviewer assignments alone do not prove the current job role.
    if($saved===null) $ids=[];
    else {
        $ids=json_decode($saved,true);
        if(!is_array($ids)||count($ids)>500)throw new RuntimeException('Tier 3 reviewer roster is invalid; allocations disabled.');
    }
    $candidates=msk1471_account_candidates();
    $allowed=[];
    foreach($candidates as $r)$allowed[(int)$r['id']]=true;
    $seen=[];
    foreach($ids as $id){
        if(!is_int($id)||$id<=0)throw new RuntimeException('Invalid reviewer ID in saved roster.');
        if(isset($allowed[$id]))$seen[$id]=true;
    }
    return array_keys($seen);
}
function msk1471_reviewer_accounts(): array {
    $ids=array_fill_keys(msk1471_roster_ids(),true);
    return array_values(array_filter(msk1471_account_candidates(),static fn($r)=>isset($ids[(int)$r['id']])));
}
function msk1471_is_eligible(array $user): bool {
    if(($user['role']??'')==='admin')return true;
    if(($user['role']??'')!=='supervisor')return false;
    return in_array((int)($user['id']??0),msk1471_roster_ids(),true);
}
function msk1471_save_roster(array $actor,array $selected): int {
    if(($actor['role']??'')!=='admin')throw new DomainException('Only administrators may designate Tier 3 supervisors.');
    if(count($selected)>500)throw new DomainException('Too many reviewer selections.');
    $allowed=[];foreach(msk1471_account_candidates() as $r)$allowed[(int)$r['id']]=true;
    $ids=[];
    foreach($selected as $entry){
        if(!is_scalar($entry)||!preg_match('/^[1-9][0-9]*$/D',(string)$entry))throw new DomainException('Invalid supervisor selection.');
        $id=(int)$entry;
        if(!isset($allowed[$id]))throw new DomainException('An account is not an active supervisor. No changes saved.');
        $ids[$id]=true;
    }
    $new=array_keys($ids);sort($new,SORT_NUMERIC);
    $lock=(int)db()->query("SELECT GET_LOCK('masakhane_v1470_sampling',5)")->fetchColumn();
    if($lock!==1)throw new RuntimeException('Supervisor reviewer settings are busy.');
    try {
        $conn=db();$conn->beginTransaction();
        try {
            $batch=msk1470_active_batch_id();
            if($batch>0){
                $assigned=query('SELECT DISTINCT supervisor_id FROM qc_sample_items_v1470 WHERE batch_id=? AND supervisor_id IS NOT NULL FOR UPDATE',[$batch])->fetchAll();
                foreach($assigned as $row)if(!isset($ids[(int)$row['supervisor_id']]))throw new DomainException('A selected supervisor already has allocated recordings. Reassign those recordings before removing reviewer eligibility.');
            }
            set_setting('qc_sample_tier3_reviewers_v1471',json_encode($new,JSON_THROW_ON_ERROR));
            $conn->commit();
        }catch(Throwable $e){if($conn->inTransaction())$conn->rollBack();throw $e;}
        audit('qc_sample_reviewer_roster','setting','qc_sample_tier3_reviewers_v1471','Eligible audio supervisors: '.count($new));
        return count($new);
    }finally {db()->query("SELECT RELEASE_LOCK('masakhane_v1470_sampling')");}
}

function msk1470_pool(): array {
    // Only real, active, non-test, nonduplicate stored recordings that passed Tier 1
    // or were referred to a human. QC-rejected or pending material is excluded.
    return query("SELECT r.id,r.participant_id FROM recordings r JOIN contributors c ON c.participant_id=r.participant_id
      WHERE c.contributor_type='real' AND c.status='active'
        AND r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL
        AND r.duration_ms>0 AND r.qc_status IN ('accepted','needs_review')
      ORDER BY r.participant_id ASC,r.id ASC")->fetchAll();
}
function msk1470_pool_digest(array $pool): string {
    $lines=[];
    foreach ($pool as $row) $lines[]=(string)$row['id'].':'.(string)$row['participant_id'];
    return hash('sha256',implode('|',$lines));
}
function msk1470_plan(array $pool,string $seed): array {
    if(!preg_match('/^[a-f0-9]{32}$/D',$seed))throw new DomainException('Invalid sampling seed');
    $N=count($pool);if($N===0)throw new DomainException('No eligible recordings are available. Synchronize production first.');
    $groups=[];
    foreach($pool as $r){
        $pid=(string)($r['participant_id']??'');$rid=(int)($r['id']??0);
        if(!preg_match('/^P[0-9]{4,8}$/D',$pid)||$rid<=0)throw new DomainException('Invalid contributor or recording ID in eligible catalog.');
        $groups[$pid][]=$rid;
    }
    ksort($groups,SORT_STRING);
    $C=count($groups);$K=intdiv($N*MSK1470_PERCENT+99,100);
    if($C>$K)throw new DomainException("A {$K}-recording (10%) sample cannot cover {$C} contributors. Increase the eligible pool or use a higher sample rate.");
    $remainder=$K-$C;$capacity=$N-$C;
    $quota=[];$fraction=[];$used=0;
    foreach($groups as $pid=>$ids){
        $weight=count($ids)-1;
        $raw=$capacity>0?$remainder*$weight/$capacity:0.0;
        $floor=(int)floor($raw);
        $quota[$pid]=1+$floor;$fraction[$pid]=$raw-$floor;$used+=$quota[$pid];
    }
    $order=array_keys($groups);
    usort($order,static fn($a,$b)=>($fraction[$b]<=>$fraction[$a]) ?: strcmp($a,$b));
    foreach($order as $pid){
        if($used>=$K)break;
        if($quota[$pid]<count($groups[$pid])){$quota[$pid]++;$used++;}
    }
    if($used!==$K)throw new RuntimeException('Stratified quotas could not be reconciled.');
    $chosen=[];
    foreach($groups as $pid=>$ids){
        usort($ids,static fn($a,$b)=>strcmp(hash_hmac('sha256','clip:'.$a,$seed),hash_hmac('sha256','clip:'.$b,$seed)) ?: ($a<=>$b));
        foreach(array_slice($ids,0,$quota[$pid]) as $id)$chosen[]=['id'=>$id,'participant_id'=>$pid];
    }
    usort($chosen,static fn($a,$b)=>($a['id']<=>$b['id']));
    if(count($chosen)!==$K)throw new RuntimeException('Sampling failed size validation.');
    return ['pool'=>$N,'contributors'=>$C,'sample'=>$K,'items'=>$chosen,'quota'=>$quota];
}
function msk1470_create_sample(array $actor,string $confirmation): array {
    if(($actor['role']??'')!=='admin')throw new DomainException('Administrator access required.');
    if($confirmation!=='RESET AND SAMPLE 10%')throw new DomainException('Type RESET AND SAMPLE 10% to confirm changing existing supervisor allocations.');
    if(!msk1470_ready())throw new DomainException('Sampling database tables are not installed.');
    if(msk1470_active_batch_id()>0)throw new DomainException('A sample is already active; restore the previous allocation before creating a replacement.');
    $lock=(int)db()->query("SELECT GET_LOCK('masakhane_v1470_sampling',5)")->fetchColumn();
    if($lock!==1)throw new RuntimeException('Sampling is locked by another administrator.');
    try{
        $pool=msk1470_pool();$seed=bin2hex(random_bytes(16));$plan=msk1470_plan($pool,$seed);
        $db=db();$db->beginTransaction();
        try {
            // Revalidate the synchronized eligible set at commit time, not just preview.
            if(msk1470_pool_digest($pool)!==msk1470_pool_digest(msk1470_pool()))throw new DomainException('Recording catalog changed during sampling. Refresh and try again.');
            $exists=query('SELECT setting_value FROM app_settings WHERE setting_key=? FOR UPDATE',['qc_sample_batch_v1470'])->fetchColumn();
            if($exists!==false && (int)$exists>0)throw new DomainException('Another sample was already activated.');
            query('INSERT INTO qc_sample_batches_v1470(sample_percent,pool_count,sample_count,contributor_count,random_seed,pool_digest,created_by,created_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())', [10,$plan['pool'],$plan['sample'],$plan['contributors'],$seed,msk1470_pool_digest($pool),(int)$actor['id']]);
            $batch=(int)$db->lastInsertId();
            if($batch<=0)throw new RuntimeException('Missing new sample ID.');
            $insert=$db->prepare('INSERT INTO qc_sample_items_v1470(batch_id,recording_id,participant_id) VALUES (?,?,?)');
            foreach($plan['items'] as $record)$insert->execute([$batch,$record['id'],$record['participant_id']]);
            // Lock existing contributor assignments while snapshotting and clearing.
            query('SELECT supervisor_id,participant_id FROM supervisor_assignments FOR UPDATE')->fetchAll();
            // Exact snapshot of old contributor-level assignments, before clearing.
            query('INSERT INTO qc_sample_old_assignments_v1470(batch_id,supervisor_id,participant_id,assigned_at) SELECT ?,supervisor_id,participant_id,assigned_at FROM supervisor_assignments',[$batch]);
            $saved=(int)query('SELECT COUNT(*) FROM qc_sample_old_assignments_v1470 WHERE batch_id=?',[$batch])->fetchColumn();
            $oldCount=(int)query('SELECT COUNT(*) FROM supervisor_assignments')->fetchColumn();
            if($saved!==$oldCount)throw new RuntimeException('Could not verify backup of previous supervisor allocations; nothing was reset.');
            query('DELETE FROM supervisor_assignments');
            set_setting('qc_sample_batch_v1470',(string)$batch);
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        audit('qc_sample_activation','batch',(string)$batch,"10 percent {$plan['sample']}/{$plan['pool']}; contributors {$plan['contributors']}; legacy assignments saved {$saved}");
        return ['batch'=>$batch,'pool'=>$plan['pool'],'sample'=>$plan['sample'],'contributors'=>$plan['contributors'],'old_assignments'=>$saved];
    }finally{db()->query("SELECT RELEASE_LOCK('masakhane_v1470_sampling')");}
}
function msk1470_can_review(array $u,int $id): bool {
    $batch=msk1470_active_batch_id();if($batch===0)return true;
    if($id<=0 || !msk1471_is_eligible($u))return false;
    $row=query("SELECT i.recording_id FROM qc_sample_items_v1470 i JOIN recordings r ON r.id=i.recording_id
      WHERE i.batch_id=? AND i.recording_id=? AND r.is_test=0 AND r.duplicate_of IS NULL
        AND r.file_status='stored' AND r.duration_ms>0 AND r.qc_status IN ('accepted','needs_review')
        AND (?='admin' OR i.supervisor_id=?) LIMIT 1",[$batch,$id,(string)($u['role']??''),(int)($u['id']??0)])->fetchColumn();
    return $row!==false;
}
function msk1470_sample_sql(string $alias='r'): string {
    $batch=msk1470_active_batch_id();
    if(!$batch)return '';
    if(!preg_match('/^[a-z][a-z0-9_]*$/D',$alias))throw new InvalidArgumentException('Unsupported SQL alias');
    return ' AND EXISTS (SELECT 1 FROM qc_sample_items_v1470 si WHERE si.batch_id='.(int)$batch.' AND si.recording_id='.$alias.'.id)';
}
function msk1470_share_counts(int $n,array $percents): array {
    $sum=array_sum($percents);
    if($sum>10000)throw new DomainException('Supervisor allocations exceed 100%.');
    $target=intdiv($n*$sum+5000,10000);$used=0;$quotas=[];$remainders=[];
    foreach($percents as $id=>$basisPoints){
        if(!is_int($basisPoints)||$basisPoints<0||$basisPoints>10000)throw new DomainException('Invalid allocation percent.');
        $whole=$n*$basisPoints;
        $quotas[$id]=intdiv($whole,10000);$remainders[$id]=$whole%10000;$used+=$quotas[$id];
    }
    $ordered=array_keys($quotas);
    usort($ordered,static fn($a,$b)=>($remainders[$b]<=>$remainders[$a]) ?: ($a<=>$b));
    foreach($ordered as $id){if($used>=$target)break;$quotas[$id]++;$used++;}
    if($used!==$target)throw new RuntimeException('Allocation rounding could not be reconciled.');
    return $quotas;
}
function msk1470_assign(array $actor,array $input): array {
    if(($actor['role']??'')!=='admin')throw new DomainException('Administrator access required.');
    $batch=msk1470_active_batch_id();if(!$batch)throw new DomainException('Activate a sample first.');
    if(!msk1470_ready())throw new RuntimeException('Sampling tables unavailable.');
    $sup=msk1471_reviewer_accounts();
    $allowedIds=[];foreach($sup as $account)$allowedIds[(string)(int)$account['id']]=true;
    // A forged share for a generic annotation account must be rejected outright.
    foreach($input as $incomingId=>$value){
        if(!isset($allowedIds[(string)$incomingId]))throw new DomainException('Allocation contains an account not approved for Tier 3 audio review.');
    }
    $percents=[];
    foreach($sup as $s){
        $id=(int)$s['id'];$raw=trim((string)($input[(string)$id]??'0'));
        if(!preg_match('/^(?:[0-9]{1,3})(?:\.[0-9]{1,2})?$/D',$raw))throw new DomainException('Percentages must be 0–100 with up to two decimal places.');
        [$whole,$part]=array_pad(explode('.',$raw,2),2,'');
        $bp=(int)$whole*100+(int)str_pad($part,2,'0');if($bp>10000)throw new DomainException('A supervisor cannot exceed 100%.');
        $percents[$id]=$bp;
    }
    if(array_sum($percents)>10000)throw new DomainException('The supervisor percentages must total 100% or less.');
    $lock=(int)db()->query("SELECT GET_LOCK('masakhane_v1470_sampling',5)")->fetchColumn();if($lock!==1)throw new RuntimeException('Assignment update currently locked.');
    try{
        $db=db();$db->beginTransaction();
        try{
            $rows=query('SELECT recording_id,participant_id,supervisor_id FROM qc_sample_items_v1470 WHERE batch_id=? ORDER BY recording_id FOR UPDATE',[$batch])->fetchAll();
            if(!$rows)throw new DomainException('Selected sample contains no recordings.');
            $n=count($rows);$counts=msk1470_share_counts($n,$percents);
            // Once anyone has reviewed this sample, freeze all assignment changes
            // so submitted decisions cannot be silently reassigned.
            $recent=(int)query("SELECT COUNT(*) FROM review_drafts d JOIN qc_sample_items_v1470 i ON i.recording_id=d.recording_id WHERE i.batch_id=? AND d.created_at >= (SELECT created_at FROM qc_sample_batches_v1470 WHERE id=?)",[$batch,$batch])->fetchColumn();
            if($recent>0)throw new DomainException('Sampling assignments are locked because reviews have started. Contact the administrator for a new reviewed-work preservation plan.');
            $seed=(string)query('SELECT random_seed FROM qc_sample_batches_v1470 WHERE id=?',[$batch])->fetchColumn();
            $groups=[];
            foreach($rows as $r)$groups[$r['participant_id']][]=(int)$r['recording_id'];
            ksort($groups);
            foreach($groups as $pid=>&$ids)usort($ids,static fn($a,$b)=>strcmp(hash_hmac('sha256','assign:'.$a,$seed),hash_hmac('sha256','assign:'.$b,$seed)) ?: ($a<=>$b));
            unset($ids);
            $order=[];
            $keep=true;
            while($keep){$keep=false;foreach($groups as &$ids){if($ids){$keep=true;$order[]=array_shift($ids);}}unset($ids);}
            $assignMap=[];$offset=0;
            foreach($counts as $id=>$count){for($i=0;$i<$count;$i++)$assignMap[$order[$offset++]]=$id;}
            query('UPDATE qc_sample_items_v1470 SET supervisor_id=NULL,assigned_at=NULL WHERE batch_id=?',[$batch]);
            $update=$db->prepare('UPDATE qc_sample_items_v1470 SET supervisor_id=?,assigned_at=UTC_TIMESTAMP() WHERE batch_id=? AND recording_id=?');
            foreach($assignMap as $rid=>$sid)$update->execute([$sid,$batch,$rid]);
            $verify=(int)query('SELECT COUNT(*) FROM qc_sample_items_v1470 WHERE batch_id=? AND supervisor_id IS NOT NULL',[$batch])->fetchColumn();
            if($verify!==count($assignMap))throw new RuntimeException('Allocated recording count does not match the requested quota.');
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        audit('qc_sample_percent_allocation','batch',(string)$batch,'Recording quotas: '.json_encode($counts));
        return ['counts'=>$counts,'assigned'=>count($assignMap),'remaining'=>$n-count($assignMap),'total'=>$n];
    } finally{db()->query("SELECT RELEASE_LOCK('masakhane_v1470_sampling')");}
}
function msk1470_restore(array $actor,string $confirm): int {
    if(($actor['role']??'')!=='admin'||$confirm!=='RESTORE PREVIOUS ALLOCATIONS')throw new DomainException('Administrator must confirm previous allocations restore.');
    $batch=msk1470_active_batch_id();if(!$batch)throw new DomainException('No active sample to restore.');
    $lock=(int)db()->query("SELECT GET_LOCK('masakhane_v1470_sampling',5)")->fetchColumn();if($lock!==1)throw new RuntimeException('Another assignment operation is underway.');
    try{
        $db=db();$db->beginTransaction();
        try{
            query('SELECT setting_value FROM app_settings WHERE setting_key=? FOR UPDATE',['qc_sample_batch_v1470']);
            $n=(int)query('SELECT COUNT(*) FROM qc_sample_old_assignments_v1470 WHERE batch_id=?',[$batch])->fetchColumn();
            query('DELETE FROM supervisor_assignments');
            query('INSERT INTO supervisor_assignments(supervisor_id,participant_id,assigned_at) SELECT supervisor_id,participant_id,assigned_at FROM qc_sample_old_assignments_v1470 WHERE batch_id=?',[$batch]);
            $got=(int)query('SELECT COUNT(*) FROM supervisor_assignments')->fetchColumn();
            if($n!==$got)throw new RuntimeException('Previous allocations could not be restored completely.');
            set_setting('qc_sample_batch_v1470','0');
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        audit('qc_sample_allocation_restore','batch',(string)$batch,'Previous contributor assignments restored: '.$n.'; review history unchanged');
        return $n;
    } finally{db()->query("SELECT RELEASE_LOCK('masakhane_v1470_sampling')");}
}
function msk1470_help(string $label,string $content): string {
    return '<details class="msk1470-help"><summary aria-label="More information about '.h($label).'" title="Click for explanation">?</summary><div class="msk1470-help-popover">'.h($content).'</div></details>';
}
/**
 * R160: Read-only, recording-level progress within the ACTIVE frozen sample.
 * "reviewed" uses the same synchronized QC Tier-3 rule as the four metric cards.
 * "own_confirmed" is narrower: a confirmed local Tier-3 decision from the
 * assigned supervisor during this batch. Historical decisions are not claimed
 * as the supervisor's personal work; repeated review log rows never add counts.
 */
function msk160_supervisor_progress(int $batch): array {
    if($batch<=0)return [];
    return query("SELECT si.supervisor_id,
            COALESCE(NULLIF(s.display_name,''),CONCAT('Supervisor #',si.supervisor_id)) AS display_name,
            COUNT(*) AS assigned_count,
            SUM(CASE WHEN r.qc_tier3 IS NOT NULL THEN 1 ELSE 0 END) AS reviewed_count,
            SUM(CASE WHEN EXISTS (
                SELECT 1 FROM review_drafts d
                WHERE d.recording_id=si.recording_id
                  AND d.reviewer_id=si.supervisor_id
                  AND d.decision IN ('accept','reject')
                  AND d.production_state='confirmed'
                  AND d.created_at >= b.created_at
            ) THEN 1 ELSE 0 END) AS own_confirmed_count
        FROM qc_sample_items_v1470 si
        JOIN qc_sample_batches_v1470 b ON b.id=si.batch_id
        JOIN recordings r ON r.id=si.recording_id
        LEFT JOIN supervisors s ON s.id=si.supervisor_id
        WHERE si.batch_id=? AND si.supervisor_id IS NOT NULL
        GROUP BY si.supervisor_id,s.display_name
        ORDER BY display_name,si.supervisor_id",[$batch])->fetchAll();
}
function msk160_progress_numbers(array $row): array {
    $assigned=max(0,(int)($row['assigned_count']??0));
    $reviewed=max(0,min($assigned,(int)($row['reviewed_count']??0)));
    $own=max(0,min($assigned,(int)($row['own_confirmed_count']??0)));
    $remaining=$assigned-$reviewed;
    $percent=$assigned>0?round(100*$reviewed/$assigned,1):0.0;
    return ['assigned'=>$assigned,'reviewed'=>$reviewed,'remaining'=>$remaining,'own'=>$own,'percent'=>$percent];
}
function msk160_progress_cell(array $counts): string {
    return '<div class="msk160-progress" role="progressbar" aria-label="Tier 3 QC completion" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.h((string)$counts['percent']).'">'
        .'<div class="msk160-progress-fill" style="width:'.h((string)$counts['percent']).'%"></div></div>'
        .'<span class="msk160-progress-percent">'.h(number_format((float)$counts['percent'],1)).'%</span>';
}

function msk1470_admin_page(array $u): string {
    if(($u['role']??'')!=='admin'){http_response_code(403);return page_top('Access denied');}
    if(!headers_sent())header('Cache-Control: private, no-store, max-age=0');
    $html=page_top('Tier 3 sampling & allocation','10% recording sample · every eligible contributor represented.');
    if(!msk1470_ready())return $html.'<div class="notice warning">Sampling tables are not installed. Run the additive schema installation described in the release instructions.</div>';
    $batch=msk1470_active_batch_id();
    if(!$batch){
        $pool=msk1470_pool();$n=count($pool);$groups=[];
        foreach($pool as $r)$groups[$r['participant_id']]=true;
        $k=intdiv($n*MSK1470_PERCENT+99,100);$c=count($groups);
        $legacy=(int)query('SELECT COUNT(*) FROM supervisor_assignments')->fetchColumn();
        $html.='<div class="metrics four">'
            .box_metric('Eligible recordings',number_format($n),'Stored real production clips')
            .box_metric('Sample size · 10%',number_format($k),'Rounded up to whole recordings')
            .box_metric('Contributors',(string)$c,'Minimum one clip each')
            .box_metric('Current allocations',(string)$legacy,'Will be backed up and cleared on activation')
            .'</div>';
        $html.=panel_start('Activate the 10% sample','No recording or review decisions will be deleted. Old contributor allocations will be snapshotted and cleared.');
        if($n===0||$c>$k)$html.='<div class="notice warning">The current catalog cannot supply one clip for every contributor within 10%. No sample can be activated.</div>';
        else $html.='<form method="post" action="'.h(linkto('sampling_activate')).'" class="stack">'.csrf_input()
            .'<label>Type RESET AND SAMPLE 10%<input required name="confirm" autocomplete="off" placeholder="RESET AND SAMPLE 10%"></label>'
            .'<button class="btn primary" type="submit">Activate 10% sample and reset assignments</button></form>';
        return $html.'</section>';
    }
    $batchInfo=query('SELECT id,pool_count,sample_count,contributor_count,created_at FROM qc_sample_batches_v1470 WHERE id=?',[$batch])->fetch();
    if(!$batchInfo)throw new RuntimeException('Active sample references an unavailable batch.');
    $total=(int)$batchInfo['sample_count'];$assigned=(int)query('SELECT COUNT(*) FROM qc_sample_items_v1470 WHERE batch_id=? AND supervisor_id IS NOT NULL',[$batch])->fetchColumn();
    $reviewed=(int)query("SELECT COUNT(*) FROM qc_sample_items_v1470 si JOIN recordings r ON r.id=si.recording_id WHERE si.batch_id=? AND r.qc_tier3 IS NOT NULL",[$batch])->fetchColumn();
    $html.='<div class="metrics four">'.box_metric('Sampled recordings',number_format($total),'Of '.number_format((int)$batchInfo['pool_count']).' eligible')
        .box_metric('Contributors covered',number_format((int)$batchInfo['contributor_count']),'At least one recording from each')
        .box_metric('Assigned recordings',number_format($assigned),'Unallocated: '.number_format($total-$assigned))
        .box_metric('Already reviewed',number_format($reviewed),'Historical + current QC state').'</div>';
        $approvedIds=array_fill_keys(msk1471_roster_ids(),true);
    $previousIds=array_fill_keys(msk1471_default_ids(),true);
    $candidates=msk1471_account_candidates();
    $html.='<details class="panel msk1471-roster" style="margin:0 0 16px"><summary style="cursor:pointer;font-weight:700">Manage Tier 3 reviewer eligibility · '.number_format(count($approvedIds)).' approved</summary>'
        .'<p class="tiny" style="margin:10px 0">Only checked staff are eligible for audio sampling assignments. Other staff may have a general supervisor login but work as annotators. Select only actual audio QC supervisors.</p>'
        .'<form method="post" action="'.h(linkto('sampling_reviewer_roster')).'">'.csrf_input()
        .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:8px;margin:10px 0">';
    foreach($candidates as $account){$sid=(int)$account['id'];
        $html.='<label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="reviewers[]" value="'.$sid.'"'.(isset($approvedIds[$sid])?' checked':'').'>'.h($account['display_name']).(isset($previousIds[$sid])?' <small>(previously assigned)</small>':'').'</label>';
    }
    $html.='</div><button class="btn primary" type="submit">Save eligible supervisors</button></form></details>';
    $html.=msk161_progress_render($batch); // MSK161_COHORT_PROGRESS_COMPLETE_REPLACEMENT
    $html.=panel_start('Allocate sample by recording percentage','For example, 20% of '.number_format($total).' = '.number_format((int)round($total*0.2)).' recordings. Leave total under 100% to keep a reserve.');
    // Read-only progress is calculated from the same sample assignments used by
    // the supervisor queue. It does not alter review outcomes or allocations.
    $progressRows=msk160_supervisor_progress($batch);
    $progressMap=[];$progressTotals=['assigned'=>0,'reviewed'=>0,'remaining'=>0,'own'=>0];
    foreach($progressRows as $progressRow){
        $sid=(int)$progressRow['supervisor_id'];$numbers=msk160_progress_numbers($progressRow);
        $progressMap[$sid]=['label'=>(string)$progressRow['display_name'],'counts'=>$numbers];
        foreach($progressTotals as $field=>&$sum)$sum+=$numbers[$field];
        unset($sum);
    }
    $sups=msk1471_reviewer_accounts();
    $html.='<div class="msk160-progress-summary" role="status"><strong>Supervisor review progress</strong>'
        .'<span>'.number_format($progressTotals['reviewed']).' / '.number_format($progressTotals['assigned']).' assigned recordings reviewed</span>'
        .'<span>'.number_format($progressTotals['remaining']).' remaining</span></div>';
    $html.='<form method="post" action="'.h(linkto('sampling_distribute')).'">'.csrf_input()
        .'<div class="table-scroll"><table class="msk160-progress-table"><thead><tr>'
        .'<th scope="col">Supervisor</th><th scope="col">Share of sample (%)</th>'
        .'<th scope="col">Assigned</th><th scope="col">Reviewed</th>'
        .'<th scope="col">Remaining</th><th scope="col">Completion</th>'
        .'</tr></thead><tbody>';
    if(!$sups && !$progressMap)$html.='<tr><td colspan="6">No eligible Tier 3 supervisors. Open Manage Tier 3 reviewer eligibility above, then select approved supervisors.</td></tr>';
    $shown=[];
    foreach($sups as $sp){
        $sid=(int)$sp['id'];$shown[$sid]=true;
        $counts=$progressMap[$sid]['counts']??msk160_progress_numbers([]);
        $curr=$counts['assigned'];$guess=$total>0?number_format(100*$curr/$total,2,'.',''):'0.00';
        $html.='<tr><th scope="row">'.h($sp['display_name']).'</th>'
            .'<td><input aria-label="Share for '.h($sp['display_name']).'" type="number" min="0" max="100" step="0.01" name="share['.$sid.']" value="'.$guess.'" style="max-width:130px"></td>'
            .'<td>'.number_format($curr).'</td>'
            .'<td><strong>'.number_format($counts['reviewed']).'</strong><span class="msk160-subcount">'.number_format($counts['own']).' confirmed by this reviewer</span></td>'
            .'<td>'.number_format($counts['remaining']).'</td><td>'.msk160_progress_cell($counts).'</td></tr>';
    }
    foreach($progressMap as $sid=>$item){
        if(isset($shown[$sid]))continue;
        $counts=$item['counts'];
        $html.='<tr><th scope="row">'.h($item['label']).' <span class="msk160-subcount">Not on active reviewer roster</span></th>'
            .'<td>—</td><td>'.number_format($counts['assigned']).'</td>'
            .'<td><strong>'.number_format($counts['reviewed']).'</strong><span class="msk160-subcount">'.number_format($counts['own']).' confirmed by this reviewer</span></td>'
            .'<td>'.number_format($counts['remaining']).'</td><td>'.msk160_progress_cell($counts).'</td></tr>';
    }
    $html.='</tbody><tfoot><tr><th scope="row">Total assigned</th><td>—</td>'
        .'<td>'.number_format($progressTotals['assigned']).'</td>'
        .'<td>'.number_format($progressTotals['reviewed']).'</td>'
        .'<td>'.number_format($progressTotals['remaining']).'</td>'
        .'<td>'.msk160_progress_cell(['percent'=>$progressTotals['assigned']>0?round(100*$progressTotals['reviewed']/$progressTotals['assigned'],1):0.0]).'</td>'
        .'</tr></tfoot></table></div>'
        .'<div class="msk160-progress-note">'
        .msk1470_help('Reviewed count','Reviewed counts recordings whose synchronized Tier 3 QC status is present, grouped by the supervisor currently assigned to each recording. It does not necessarily prove that supervisor personally made every historical decision. The smaller confirmed count requires a confirmed review submission by that same supervisor during this sample. Flagged, pending, and unconfirmed decisions are not included in the reviewed total until Tier 3 QC is recorded.')
        .'<span>Reviewed = finalized Tier 3 QC; remaining = assigned minus reviewed.</span>'
        .'<a href="'.h(linkto('review_submissions')).'">View individual review submissions</a></div>'
        .'<p class="tiny">Shares are allocated randomly over the frozen sample, with contributor-balanced ordering. No recording is assigned twice. Assignment changes remain locked once reviewing has started.</p>'
        .($sups?'<button type="submit" class="btn primary">Save recording percentages</button>':'').'</form></section>';
    $coverage=query("SELECT si.participant_id,COUNT(*) AS clips,
      SUM(si.supervisor_id IS NOT NULL) AS allocated,
      SUM(r.qc_tier3 IS NOT NULL) AS reviewed
      FROM qc_sample_items_v1470 si JOIN recordings r ON r.id=si.recording_id
      WHERE si.batch_id=? GROUP BY si.participant_id ORDER BY si.participant_id",[$batch])->fetchAll();
    $html.='<details class="panel msk1470-coverage"><summary>Contributor coverage · '.number_format(count($coverage)).' contributors (expand to inspect selected recordings)</summary><div class="table-scroll"><table><thead><tr><th>Contributor</th><th>Sampled</th><th>Allocated</th><th>Already reviewed</th></tr></thead><tbody>';
    foreach($coverage as $cov){$html.='<tr><td><a href="'.h(linkto('contributor',['id'=>$cov['participant_id']])).'">'.h($cov['participant_id']).'</a></td><td>'.(int)$cov['clips'].'</td><td>'.(int)$cov['allocated'].'</td><td>'.(int)$cov['reviewed'].'</td></tr>';}
    $html.='</tbody></table></div></details>';
    $html.=panel_start('Sample monitoring','Your sample stays fixed until intentionally replaced. New synchronized recordings are not automatically added.')
        .'<p><a class="btn outline" href="'.h(linkto('queue')).'">View sampled review queue</a></p></section>';
    $html.=panel_start('Restore original assignments','Restores the backed-up contributor assignments, without deleting audio or prior review decisions.')
        .'<form method="post" action="'.h(linkto('sampling_restore')).'" class="stack">'.csrf_input().'<label>Type RESTORE PREVIOUS ALLOCATIONS<input name="confirm" required autocomplete="off"></label><button type="submit" class="btn outline">Restore previous allocations</button></form></section>';
    return $html;
}
