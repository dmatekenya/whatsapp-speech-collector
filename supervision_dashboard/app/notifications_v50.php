<?php
declare(strict_types=1);
/**
 * Masakhane notification feed V50 — authenticated, scoped, MAIN STUDY ONLY.
 * Uses the existing notification_state high-water cursor. No new database
 * tables, background jobs, recording writes or changes to QC decisions.
 */
function notifications_v50_feed(array $user): never {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    try {
        [$scope,$args]=scope_sql($user);
        $uid=(int)$user['id'];
        // query() applies the authoritative main-study positive ID allowlist
        // to SELECTs from recordings, never exposing calibration trial clips.
        $cursorSql='COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)';
        $where=' WHERE r.id > '.$cursorSql.$scope;
        $params=array_merge([$uid],$args);
        $total=count_value('SELECT COUNT(*) FROM recordings r'.$where,$params);
        $rows=query('SELECT r.id,r.participant_id,r.prompt_type,r.received_at FROM recordings r'.$where.' ORDER BY r.id DESC LIMIT 8',$params)->fetchAll(PDO::FETCH_ASSOC);
        // R157: never emit an unassigned URL in real-time notifications.
        $rows=msk157_visible_rows($user,$rows,'id');
        $items=[];
        foreach($rows as $r) {
            $id=(int)$r['id'];
            if($id<1)continue;
            $items[]=[
                'id'=>$id,
                'contributor'=>(string)($r['participant_id']??''),
                'prompt_type'=>prompt_label($r['prompt_type']??null),
                'received_ml'=>date_ml($r['received_at']??null),
                'url'=>linkto('voice',['id'=>$id]),
            ];
        }
        echo json_encode(['ok'=>true,'unread'=>$total,'items'=>$items],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch(Throwable $e) {
        error_log('Masakhane notifications V50 feed failed: '.get_class($e));
        http_response_code(503);
        echo json_encode(['ok'=>false,'error'=>'Notification list temporarily unavailable. Open New recordings to continue.']);
    }
    exit;
}
