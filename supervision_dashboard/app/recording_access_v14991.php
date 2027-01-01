<?php
declare(strict_types=1);
/**
 * R156 — one authoritative sampled-recording read scope.
 *
 * A contributor may have clips allocated to several supervisors. Contributor
 * membership is therefore NEVER sufficient to authorize an individual clip.
 * The recording list, detail page and media endpoints must use the same exact
 * (active batch, recording ID, supervisor ID) assignment check.
 *
 * Official Tier 3 QC submission eligibility is deliberately separate and
 * remains protected by msk1470_can_review(), including QC state checks.
 */
function msk14991_sample_assigned(array $u, int $recordingId): bool {
    if ($recordingId <= 0 || ($u['role'] ?? '') !== 'supervisor' || (int)($u['id'] ?? 0) <= 0) return false;
    $batch=msk1470_active_batch_id();
    if ($batch <= 0 || !msk1471_is_eligible($u)) return false;
    // Read authorization uses the immutable sample assignment, not current QC.
    // Previously reviewed assigned clips remain visible in the history even
    // after the official QC verdict changes.
    return (bool)query('SELECT 1 FROM qc_sample_items_v1470 si
        JOIN recordings r ON r.id=si.recording_id
        WHERE si.batch_id=? AND si.recording_id=? AND si.supervisor_id=? LIMIT 1',
        [$batch,$recordingId,(int)$u['id']])->fetchColumn();
}
function msk14991_can_open_record(int $id, array $user): bool {
    if($id<=0) return false;
    if(msk1470_active_batch_id()>0){
        if(($user['role']??'')==='admin') return msk14991_original_allowed_record($id,$user);
        return msk14991_sample_assigned($user,$id);
    }
    return msk14991_original_allowed_record($id,$user);
}
function msk14991_scope_sql(array $u, string $alias='r'): array {
    if (!preg_match('/^[a-z][a-z0-9_]*$/D',$alias)) throw new InvalidArgumentException('Invalid recording alias');
    $batch=msk1470_active_batch_id();
    // Inactive sampling: preserve the original contributor-based policy.
    if ($batch <= 0) return msk14991_original_scope_sql($u,$alias);
    if (($u['role'] ?? '')==='admin') return ['',[]];
    // Being an ordinary supervisor/annotator is not sufficient; roster approval
    // is needed to read allocated Tier 3 recording rows.
    if (($u['role'] ?? '')!=='supervisor' || (int)($u['id']??0)<=0 || !msk1471_is_eligible($u)) return [' AND 1=0',[]];
    return [' AND EXISTS (SELECT 1 FROM qc_sample_items_v1470 msk156_si
       WHERE msk156_si.batch_id=? AND msk156_si.supervisor_id=?
         AND msk156_si.recording_id='.$alias.'.id)',[$batch,(int)$u['id']]];
}

/**
 * R157: second, batched recording-level guard for user-facing link collections.
 * Lists are already scoped by msk14991_scope_sql(); this deliberately verifies
 * the exact active (batch, recording, supervisor) assignment again before any
 * URL is rendered. One query for all visible rows rather than one per clip.
 * Returns all rows unchanged for admins and when the sample is inactive.
 */
function msk157_visible_rows(array $u, array $rows, string $idKey='id'): array {
    if (!$rows || ($u['role']??'')!=='supervisor') return $rows;
    $batch=msk1470_active_batch_id();
    if ($batch<=0) return $rows;
    $sid=(int)($u['id']??0);
    if ($sid<=0 || !msk1471_is_eligible($u)) return [];
    $ids=[];
    foreach($rows as $row){
        $rid=(int)($row[$idKey]??0);
        if($rid>0)$ids[$rid]=true;
    }
    if(!$ids)return [];
    $values=array_keys($ids);
    $places=implode(',',array_fill(0,count($values),'?'));
    $params=array_merge([$batch,$sid],$values);
    $allowedIds=query('SELECT si.recording_id FROM qc_sample_items_v1470 si
         JOIN recordings r ON r.id=si.recording_id
         WHERE si.batch_id=? AND si.supervisor_id=?
           AND si.recording_id IN ('.$places.')',$params)->fetchAll(PDO::FETCH_COLUMN);
    $allowed=array_fill_keys(array_map('intval',$allowedIds),true);
    $visible=array_values(array_filter($rows,static fn(array $r): bool =>
        isset($allowed[(int)($r[$idKey]??0)])));
    if(count($visible)!==count($rows))error_log('R157 suppressed unassigned/stale supervisor recording links (count only)');
    return $visible;
}
