<?php
declare(strict_types=1);
/** Masakhane V1497. Admin-only listening outside the active 10% review sample. */
function msk1497_audio_library_page(array $user): string {
    if (($user['role'] ?? '') !== 'admin') {
        http_response_code(403);
        return page_top('Access denied','Administrator permissions are required.');
    }
    header('Cache-Control: private, no-store, max-age=0');
    $participant = strtoupper(trim((string)($_GET['contributor'] ?? '')));
    $recording = trim((string)($_GET['recording'] ?? ''));
    $prompt = trim((string)($_GET['prompt'] ?? ''));
    $allowedPrompts = ['', 'sentence', 'image', 'free_speech', 'conversation_starter'];
    if ($participant !== '' && !preg_match('/^P[0-9]{4,8}$/D',$participant)) $participant='';
    if ($recording !== '' && !preg_match('/^[1-9][0-9]{0,9}$/D',$recording)) $recording='';
    if (!in_array($prompt,$allowedPrompts,true)) $prompt='';
    $where="r.file_status='stored' AND r.duration_ms>0";
    $params=[];
    if ($participant !== '') {$where.=' AND r.participant_id=?';$params[]=$participant;}
    if ($recording !== '') {$where.=' AND r.id=?';$params[]=(int)$recording;}
    if ($prompt !== '') {$where.=' AND r.prompt_type=?';$params[]=$prompt;}
    // query() enforces the project's authoritative main-study recording allowlist.
    // No QC Calibration, off-source recordings, or direct file paths are exposed.
    $count=count_value('SELECT COUNT(*) FROM recordings r WHERE '.$where,$params);
    $page=max(1,min(1000,(int)($_GET['p']??1)));$per=25;
    $offset=($page-1)*$per;
    $random=((string)($_GET['random']??''))==='1';
    $selectedId=(int)($_GET['selected']??0);
    if ($random && $count>0) {
        // Randomizing a bounded main-study catalog does not change the frozen review sample.
        $picked=query('SELECT r.id FROM recordings r WHERE '.$where.' ORDER BY RAND() LIMIT 1',$params)->fetchColumn();
        $selectedId=(int)($picked?:0);
    }
    $selected=null;
    if ($selectedId>0) {
        $rows=query('SELECT r.id,r.participant_id,r.prompt_type,r.duration_ms,r.qc_status,r.file_status, r.received_at FROM recordings r WHERE r.id=? AND '.$where,
             array_merge([$selectedId],$params))->fetchAll();
        $selected=$rows[0]??null;
    }
    $items=query('SELECT r.id,r.participant_id,r.prompt_type,r.duration_ms,r.qc_status,r.received_at FROM recordings r WHERE '.$where.' ORDER BY r.received_at DESC,r.id DESC LIMIT '.$per.' OFFSET '.$offset,$params)->fetchAll();
    $batch=msk1470_active_batch_id();
    $sample=[];
    if ($batch>0) {
        $identifiers=array_values(array_unique(array_merge($selected?[(int)$selected['id']]:[],array_map(static fn($r)=>(int)$r['id'],$items))));
        if($identifiers) {
            $placeholders=implode(',',array_fill(0,count($identifiers),'?'));
            $queryParams=array_merge([$batch],$identifiers);
            $matched=query('SELECT recording_id FROM qc_sample_items_v1470 WHERE batch_id=? AND recording_id IN ('.$placeholders.')',$queryParams)->fetchAll(PDO::FETCH_COLUMN);
            foreach($matched as $rid)$sample[(int)$rid]=true;
        }
    }
    $linkParams=['page'=>'audio_library'];
    if($participant!=='')$linkParams['contributor']=$participant;
    if($recording!=='')$linkParams['recording']=$recording;
    if($prompt!=='')$linkParams['prompt']=$prompt;
    $url=static fn(array $additional=[]):string=>'index.php?'.http_build_query(array_merge($linkParams,$additional),'','&',PHP_QUERY_RFC3986);
    $esc=static fn(mixed $s):string=>h($s);
    $html='<style>
    .msk1497-library{max-width:1600px;margin-inline:auto}.msk1497-form{display:grid;grid-template-columns:repeat(3,minmax(130px,1fr)) auto;gap:10px;align-items:end}.msk1497-form label{display:grid;gap:6px;font-weight:600;font-size:12px}.msk1497-form input,.msk1497-form select{width:100%;min-width:0}.msk1497-actions{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.msk1497-audio{width:100%;min-height:44px;margin:8px 0}.msk1497-scope{font-size:12px;color:var(--muted,#64748b)}.msk1497-list th,.msk1497-list td{white-space:nowrap}.msk1497-readonly{border-left:4px solid #1b9388;padding:10px 12px;background:rgba(24,148,132,.08);border-radius:9px}.msk1497-form .btn{white-space:nowrap}
    @media(max-width:950px){.msk1497-form{grid-template-columns:repeat(2,minmax(0,1fr))}.msk1497-actions{grid-column:1/-1}}@media(max-width:560px){.msk1497-form{grid-template-columns:1fr}}
    </style><div class="msk1497-library">';
    $html.=page_top('Admin audio library','Listen to any authorized production recording, including recordings outside the 10% Tier 3 sample.','PRODUCTION · ADMIN LISTENING');
    $html.='<section class="panel"><div class="panel-head"><div><h2>Recording access</h2><p>Listening here is read-only. It does not assign, review, reject or change QC outcomes.</p></div></div>';
    $html.='<div class="msk1497-readonly"><strong>Sample boundary:</strong> The 10% sample still controls Tier 3 reviews. Only administrators may listen to other main-collection recordings. QC Calibration remains separate.</div>';
    $html.='<p class="msk1497-scope">'.number_format($count).' stored main-collection recordings match these filters.</p>';
    $html.='<form class="msk1497-form" method="get" action="index.php"><input type="hidden" name="page" value="audio_library">';
    $html.='<label>Contributor ID<input name="contributor" maxlength="9" value="'.$esc($participant).'" placeholder="P0033"></label>';
    $html.='<label>Recording ID<input name="recording" type="number" min="1" value="'.$esc($recording).'" placeholder="7308"></label>';
    $options=[''=>'All prompt types','sentence'=>'Reading sentences','image'=>'Pictures','free_speech'=>'Free speech','conversation_starter'=>'Conversation starter'];
    $html.='<label>Prompt type<select name="prompt">'.select_options($options,$prompt).'</select></label>';
    $html.='<div class="msk1497-actions"><button type="submit" class="btn outline">Apply filters</button><button type="submit" name="random" value="1" class="btn primary">Randomly select audio</button><a class="btn outline" href="'.h(linkto('audio_library')).'">Clear</a></div></form></section>';
    if($selected){
        $rid=(int)$selected['id'];$inSample=$batch===0?null:isset($sample[$rid]);
        $html.='<section class="panel"><h2>Selected recording #'.$rid.'</h2><p>Contributor <strong>'.$esc($selected['participant_id']).'</strong> · '.$esc(prompt_label($selected['prompt_type'])).' · '.$esc(duration((int)$selected['duration_ms'])).' · Arrival QC: '.$esc(status_label($selected['qc_status'])).'</p>';
        $html.='<p><strong>'.($inSample===true?'Inside the 10% sample':($inSample===false?'Outside the 10% sample':'No active sample')).'</strong> · Administrator listening only</p>';
        $html.='<audio class="msk1497-audio" controls preload="none" data-production-audio data-audio-src="'.$esc(linkto('audio',['id'=>$rid])).'"></audio><p class="tiny" data-audio-message role="status" aria-live="polite">Checking private audio availability…</p><button type="button" class="btn outline small" data-audio-retry>Retry audio</button>';
        $html.='<p><a class="btn outline" href="'.$esc(linkto('voice',['id'=>$rid])).'">Open recording details</a> <a class="btn outline" href="'.$esc($url(['random'=>1])).'">Listen to another random recording</a></p></section>';
    }
    $html.='<section class="panel"><div class="panel-head"><div><h2>Browse all production recordings</h2><p>Listening does not alter the review queue.</p></div></div><div class="table-scroll"><table class="msk1497-list"><thead><tr><th>Recording</th><th>Contributor</th><th>Prompt</th><th>Duration</th><th>Received (Malawi)</th><th>Arrival QC</th><th>Sample</th><th>Action</th></tr></thead><tbody>';
    foreach($items as $r){$rid=(int)$r['id'];$inSample=$batch===0?'Not active':(isset($sample[$rid])?'In sample':'Outside sample');
        $html.='<tr><td><b>#'.$rid.'</b></td><td>'.$esc($r['participant_id']).'</td><td>'.$esc(prompt_label($r['prompt_type'])).'</td><td>'.$esc(duration((int)$r['duration_ms'])).'</td><td>'.$esc(date_ml($r['received_at'])).'</td><td>'.$esc(status_label($r['qc_status'])).'</td><td>'.$esc($inSample).'</td><td><a class="btn outline small" href="'.$esc($url(['selected'=>$rid,'p'=>$page])).'">Listen</a></td></tr>';
    }
    if(!$items)$html.='<tr><td colspan="8">No matching main-collection recordings.</td></tr>';
    $html.='</tbody></table></div>';
    $html.=pagination($page,$count,$per,$linkParams).'</section></div>';
    $html .= ($selectedId > 0 ? msk1498_admin_assessment_panel($user, (int)$selectedId) : '');
    return $html;
}
