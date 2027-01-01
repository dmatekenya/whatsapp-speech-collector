<?php
/**
 * QC Trial V90 administration and recording allocation.
 * Read-only feedback is obtained from the authenticated existing QC gateway.
 * Allocations are private, Hostinger-only, JSON records, independent from production.
 * This module is included by calibration-study.php AFTER dashboard bootstrap.
 */
declare(strict_types=1);

function cal90_dir(): string {
    // /home/ACCOUNT/domains/zazoai.com/public_html/masakhane/app -> /home/ACCOUNT
    $home = dirname(__DIR__, 5);
    if (!is_dir($home) || str_starts_with($home, '/var/www')) {
        throw new RuntimeException('Unexpected hosting account path');
    }
    return $home.'/.masakhane-qc-trial-v90';
}
function cal90_file(): string { return cal90_dir().'/allocation.json'; }
function cal90_load(): ?array {
    $path = cal90_file();
    if (!file_exists($path)) return null;
    if (is_link($path) || !is_file($path) || filesize($path) > 250000) {
        throw new RuntimeException('Private QC allocation state needs owner review');
    }
    $raw = file_get_contents($path);
    if (!is_string($raw)) throw new RuntimeException('QC allocation state unavailable');
    $state = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($state) || ($state['schema'] ?? null) !== 1 ||
        !is_bool($state['active'] ?? null) || !is_array($state['assignments'] ?? null) ||
        !preg_match('/^[0-9a-f]{32}$/D', (string)($state['revision'] ?? ''))) {
        throw new RuntimeException('QC allocation state validation failed');
    }
    foreach ($state['assignments'] as $rid=>$assigned) {
        if (!ctype_digit((string)$rid) || (int)$rid < 1 ||
            !is_array($assigned) || count($assigned) < 1 || count($assigned) > 2 ||
            count(array_unique($assigned)) !== count($assigned))
            throw new RuntimeException('QC allocation contains invalid recording or reviewers');
        foreach ($assigned as $id) if (!is_int($id) || $id < 1)
            throw new RuntimeException('QC allocation reviewer invalid');
    }
    return $state;
}
function cal90_current(): ?array {
    static $read=false, $state=null;
    if (!$read) { $state=cal90_load(); $read=true; }
    return $state;
}
function cal90_can_clip(array $user, array $clip): bool {
    if (($user['role'] ?? '') === 'admin') return true;
    if (($user['role'] ?? '') !== 'supervisor') return false;
    $plan=cal90_current();
    if (is_array($plan) && $plan['active']) {
        $id=(int)($clip['recording_id'] ?? 0);
        $allocated=$plan['assignments'][(string)$id] ?? [];
        return in_array((int)$user['id'], $allocated, true);
    }
    // Until an owner explicitly activates a dedicated plan, retain V89 access.
    return cal_can_review($user, (string)($clip['participant_id'] ?? ''));
}
function cal90_reviewers(bool $onlyActive=false): array {
    $rows=query("SELECT id,display_name,role,active FROM supervisors WHERE role IN ('supervisor','admin') ORDER BY display_name,id LIMIT 200")
        ->fetchAll(PDO::FETCH_ASSOC);
    $people=[];
    foreach ($rows as $row) {
        $id=(int)($row['id'] ?? 0);
        if ($id < 1 || $id > 999999999 || !in_array($row['role'] ?? null, ['admin','supervisor'],true)) continue;
        if ($onlyActive && ((int)($row['active'] ?? 0) !== 1 || $row['role'] !== 'supervisor')) continue;
        $people[$id]=['id'=>$id, 'name'=>(string)$row['display_name'],
                       'role'=>(string)$row['role'], 'active'=>(int)($row['active'] ?? 0)===1];
    }
    return $people;
}
function cal90_clips(int $adminId): array {
    $reply=cal_api('/v1/supervision/calibration/clips?'.http_build_query([
        'reviewer'=>'dashboard-user:'.$adminId, 'limit'=>2000, 'offset'=>0,
        'status'=>'all','task'=>'all',
    ],'','&',PHP_QUERY_RFC3986));
    $items=$reply['items'] ?? null;
    if (!is_array($items) || count($items)>2000 || (int)($reply['total'] ?? -1)!==count($items) ||
        empty($reply['history_available'])) throw new RuntimeException('Verified complete study inventory unavailable');
    $indexed=[];
    foreach ($items as $row) {
        $id=$row['recording_id'] ?? null;
        if (!is_int($id) || $id<1 || isset($indexed[$id]) ||
            !array_key_exists((string)($row['condition_code'] ?? ''),cal_conditions()) ||
            !preg_match('/^[A-Za-z0-9_-]{1,80}$/D',(string)($row['participant_id']??'')))
            throw new RuntimeException('Invalid study inventory');
        $indexed[$id]=$row;
    }
    ksort($indexed,SORT_NUMERIC);
    return $indexed;
}
function cal90_my_checks(int $reviewer, array $validClips): array {
    $resp=cal_api('/v1/supervision/calibration/clips?'.http_build_query([
        'reviewer'=>'dashboard-user:'.$reviewer,'limit'=>2000,'offset'=>0,
        'status'=>'all','task'=>'all',
    ],'','&',PHP_QUERY_RFC3986));
    if (empty($resp['history_available']) || !is_array($resp['items'] ?? null) ||
        count($resp['items'])!==count($validClips)) throw new RuntimeException('Independent history is incomplete for reviewer '.$reviewer);
    $results=[]; $seen=[];
    foreach ($resp['items'] as $item) {
        $rid=$item['recording_id']??null;
        if (!is_int($rid) || !isset($validClips[$rid]) || isset($seen[$rid]))
            throw new RuntimeException('Independent reviewer inventory mismatch');
        $seen[$rid]=true;
        $answer=$item['my_check'] ?? null;
        if ($answer!==null) {
            if (!in_array($answer,['yes','no','unclear'],true)) throw new RuntimeException('Unknown saved QC outcome');
            $results[$rid]=['answer'=>$answer, 'time'=>(string)($item['my_checked_at']??'')];
        }
    }
    return $results;
}
function cal90_all_checks(array $people, array $clips): array {
    if (count($people)>30) throw new RuntimeException('Select a reviewer: too many accounts for an all-reviewer live report');
    $out=[];
    foreach ($people as $id=>$row) $out[(int)$id]=cal90_my_checks((int)$id,$clips);
    return $out;
}
function cal90_signature(array $clips, array $checks, array $reviewers, int $pct): string {
    $recordings=[];
    foreach ($clips as $id=>$clip) $recordings[]=[(int)$id,(string)$clip['condition_code'],(string)$clip['participant_id']];
    return hash('sha256',json_encode([$recordings,$checks,array_values($reviewers),$pct],JSON_THROW_ON_ERROR));
}
function cal90_balanced(array $clips, array $checks, array $reviewers, int $overlap): array {
    if (count($reviewers)<1 || count($reviewers)>30 || $overlap<0 || $overlap>100)
        throw new RuntimeException('Select 1–30 eligible reviewers and a 0–100% overlap');
    $ids=array_values(array_unique(array_map('intval',$reviewers)));
    sort($ids,SORT_NUMERIC);
    if (count($ids)!==count($reviewers)) throw new RuntimeException('Duplicate reviewer in allocation');
    $total=array_fill_keys($ids,0);$byCondition=[];
    $ordered=array_values($clips);
    usort($ordered,static function($a,$b){
        $x=(string)$a['condition_code']; $y=(string)$b['condition_code'];
        return strcmp($x,$y) ?: strcmp(hash('sha256','qc-v90-pool:'.$a['recording_id']),hash('sha256','qc-v90-pool:'.$b['recording_id']));
    });
    $assign=[];
    foreach ($ordered as $row) {
        $rid=(int)$row['recording_id'];$cond=(string)$row['condition_code'];
        if (!isset($byCondition[$cond])) $byCondition[$cond]=array_fill_keys($ids,0);
        $previous=[];
        foreach ($ids as $person) if (isset($checks[$person][$rid])) $previous[]=$person;
        $pool=$previous ?: $ids;
        usort($pool,static fn($a,$b) => ($byCondition[$cond][$a] <=> $byCondition[$cond][$b])
            ?: ($total[$a] <=> $total[$b]) ?: ($a <=> $b));
        $main=$pool[0];
        $assign[(string)$rid]=[$main];
        $total[$main]++;$byCondition[$cond][$main]++;
    }
    if (count($ids)>1 && $overlap>0) {
        $buckets=[];
        foreach ($clips as $id=>$row) $buckets[(string)$row['condition_code']][]=(int)$id;
        ksort($buckets);
        foreach ($buckets as $cond=>$rids) {
            usort($rids,static fn($a,$b) => strcmp(hash('sha256','qc-v90-overlap:'.$a),hash('sha256','qc-v90-overlap:'.$b)));
            $target=(int)round(count($rids)*$overlap/100,0,PHP_ROUND_HALF_UP);
            foreach (array_slice($rids,0,$target) as $rid) {
                $primary=$assign[(string)$rid][0];
                $others=array_values(array_filter($ids,static fn($x)=>$x!==$primary));
                // Prefer an existing independent check instead of new duplicate work.
                usort($others,static fn($a,$b)=>(int)isset($checks[$b][$rid]) <=>(int)isset($checks[$a][$rid])
                    ?: ($byCondition[$cond][$a] <=> $byCondition[$cond][$b])
                    ?: ($total[$a] <=> $total[$b]) ?: ($a <=> $b));
                $secondary=$others[0];
                $assign[(string)$rid][]=$secondary;
                $total[$secondary]++;$byCondition[$cond][$secondary]++;
            }
        }
    }
    ksort($assign,SORT_NUMERIC);
    return ['assignments'=>$assign,'workloads'=>$total,'conditions'=>$byCondition,
            'total_tasks'=>array_sum($total),
            'double_count'=>count(array_filter($assign,static fn($a)=>count($a)===2))];
}
function cal90_make_preview(int $actor, array $reviewers, int $pct, array $clips, array $allReviewers): array {
    $valid=[];
    foreach ($reviewers as $id) {
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]{0,9}$/D',(string)$id)) throw new RuntimeException('Invalid reviewer selection');
        $id=(int)$id;
        if (!isset($allReviewers[$id]) || !$allReviewers[$id]['active'] || $allReviewers[$id]['role']!=='supervisor')
            throw new RuntimeException('Reviewer is not an active supervisor');
        $valid[]=$id;
    }
    if (!$valid || count(array_unique($valid))!==count($valid)) throw new RuntimeException('Choose distinct active supervisors');
    sort($valid,SORT_NUMERIC);
    $checks=cal90_all_checks(array_intersect_key($allReviewers,array_fill_keys($valid,true)),$clips);
    $balanced=cal90_balanced($clips,$checks,$valid,$pct);
    // Completed work shown in preview is counted only when the user is
    // assigned to that clip in the proposed plan (never a stale global total).
    $done=array_fill_keys($valid,0);
    foreach ($balanced['assignments'] as $recording=>$assigned) {
        foreach ($assigned as $reviewer) {
            if (isset($checks[$reviewer][(int)$recording])) $done[$reviewer]++;
        }
    }
    $old=cal90_load();
    return ['token'=>bin2hex(random_bytes(16)), 'created'=>time(), 'actor'=>$actor,
            'expected_revision'=>$old['revision']??null,
            'signature'=>cal90_signature($clips,$checks,$valid,$pct),
            'users'=>$valid,'overlap'=>$pct,
            'pool_count'=>count($clips),'workloads'=>$balanced['workloads'],
            'double_count'=>$balanced['double_count'],'assignments'=>$balanced['assignments'],
            'per_user_done'=>$done,
            'completed_existing'=>array_sum(array_map('count',$checks))];
}
function cal90_write(array $state, ?string $expected): void {
    $dir=cal90_dir();
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) throw new RuntimeException('Unable to create private allocation directory');
    if (is_link($dir) || !is_dir($dir)) throw new RuntimeException('Unsafe private allocation directory');
    chmod($dir,0700);
    $lock=fopen($dir.'/lock','c');
    if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('Unable to lock QC allocations');
    try {
        $previous=cal90_load();
        if (($previous['revision']??null)!==$expected) throw new RuntimeException('QC allocations changed; create a new preview');
        $state['schema']=1;
        $state['revision']=bin2hex(random_bytes(16));
        $state['updated_utc']=gmdate('c');
        if ($previous!==null) {
            $archive=$dir.'/previous-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(4)).'.json';
            if (!copy(cal90_file(),$archive)) throw new RuntimeException('QC allocation backup failed');
            chmod($archive,0600);
        }
        $data=json_encode($state,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if (strlen($data)>240000) throw new RuntimeException('QC allocation state exceeds safety limit');
        $temp=$dir.'/pending-'.bin2hex(random_bytes(12));
        $handle=fopen($temp,'x');
        if (!$handle) throw new RuntimeException('Unable to stage QC allocation');
        try {
            chmod($temp,0600);
            if (fwrite($handle,$data)!==strlen($data) || !fflush($handle)) throw new RuntimeException('QC allocation staging failed');
        } finally { fclose($handle); }
        if (!rename($temp,cal90_file())) { @unlink($temp); throw new RuntimeException('QC allocation activation failed'); }
        chmod(cal90_file(),0600);
    } finally { flock($lock,LOCK_UN); fclose($lock); }
}
function cal90_notes(int $person, array $recordings): array {
    if (!$recordings) return [];
    $result=[];
    $ids=array_values(array_unique(array_map('intval',$recordings)));
    foreach (array_chunk($ids,40) as $chunk) {
        $response=cal_api('/v1/supervision/calibration/checks',[
            'action'=>'get_my_notes','reviewer'=>'dashboard-user:'.$person,'recording_ids'=>$chunk,
        ]);
        if (($response['reviewer']??null)!=='dashboard-user:'.$person || !is_array($response['notes']??null))
            throw new RuntimeException('Independent note gateway scope mismatch');
        foreach ($response['notes'] as $r) {
            $id=$r['recording_id']??null;
            if (!is_int($id) || !in_array($id,$chunk,true) || isset($result[$id]) ||
                !in_array($r['as_intended']??null,['yes','no','unclear'],true))
                throw new RuntimeException('Invalid independent note response');
            $note=$r['note']??'';
            if ($note!==null && (!is_string($note) || strlen($note)>3000))
                throw new RuntimeException('Invalid saved QC note');
            $result[$id]=['note'=>(string)$note,'answer'=>(string)$r['as_intended'],
                          'time'=>(string)($r['checked_at']??'')];
        }
    }
    return $result;
}
function cal90_href(array $changes=[]): string {
    $params=['mode'=>'qc_admin','tab'=>'feedback'];
    foreach (['reviewer','condition','result','rid','p'] as $key) if (isset($_GET[$key]) && is_scalar($_GET[$key])) $params[$key]=(string)$_GET[$key];
    foreach ($changes as $k=>$v) {if ($v===null) unset($params[$k]); else $params[$k]=(string)$v;}
    return 'calibration-study.php?'.http_build_query($params,'','&',PHP_QUERY_RFC3986);
}
function cal90_render_admin(array $u): never {
    if (($u['role']??null)!=='admin') { http_response_code(403);exit('Administrator access required'); }
    $tab=(($_GET['tab']??'feedback')==='allocations')?'allocations':'feedback';
    $allPeople=cal90_reviewers(false);
    $activePeople=cal90_reviewers(true);
    $clips=cal90_clips((int)$u['id']);
    $plan=cal90_load();
    $body=page_top('QC Trial administration', 'Supervisor feedback, independent-review coverage and dedicated study allocations.', 'RESEARCH · AUDIO CALIBRATION');
    $body.='<div class="cal-actions"><a class="btn outline" href="calibration-study.php">Recording checks</a><a class="btn outline" href="calibration-study.php?mode=report">Trial reports</a></div>';
    $body.='<nav class="cal-report-switcher" aria-label="Trial administration tabs">';
    foreach (['feedback'=>'Supervisor feedback','allocations'=>'Recording allocations'] as $k=>$name)
        $body.='<a href="calibration-study.php?mode=qc_admin&amp;tab='.$k.'"'.($tab===$k?' aria-current="page"':'').'>'.h($name).'</a>';
    $body.='</nav>';
    if ($tab==='allocations') {
        $preview=$_SESSION['cal90_preview']??null;
        if (!is_array($preview) || ($preview['actor']??0)!==(int)$u['id'] || time()-(int)($preview['created']??0)>900) $preview=null;
        $body.='<section class="cal-report-panel"><h2>Independent recording allocation</h2><p>Balanced primary reviews across the ten recorded conditions. Optional blind second reviews go to a different eligible supervisor. Existing review decisions are never erased.</p>';
        $body.='<div class="cal90-stats"><div><span>Study recordings</span><strong>'.count($clips).'</strong></div><div><span>Plan status</span><strong>'.($plan===null?'Not configured':($plan['active']?'Active':'Paused')).'</strong></div><div><span>Configured overlap</span><strong>'.(int)($plan['overlap']??0).'%</strong></div></div>';
        $body.='<form class="cal90-form" method="post" action="calibration-study.php?mode=qc_admin&amp;tab=allocations">'.csrf_input().'<input type="hidden" name="cal90_action" value="preview"><fieldset><legend>Choose independent supervisors</legend><div class="cal90-reviewer-grid">';
        $selected=$preview['users']??($plan['users']??[]);
        foreach ($activePeople as $person) {
            $id=(int)$person['id'];
            $body.='<label><input type="checkbox" name="reviewers[]" value="'.$id.'"'.(in_array($id,$selected,true)?' checked':'').'> '.h($person['name']).' <small>#'.$id.'</small></label>';
        }
        $body.='</div></fieldset><label>Blind double-review sample (%) <input type="number" min="0" max="100" step="1" name="overlap" required value="'.(int)($preview['overlap']??($plan['overlap']??10)).'"></label>';
        $body.='<button class="btn primary" type="submit">Preview balanced allocation</button></form>';
        if ($preview!==null) {
            $body.='<div class="cal90-preview"><h3>Allocation preview — not yet active</h3><p>'.(int)$preview['pool_count'].' study recordings · '.(int)$preview['double_count'].' double-check recordings · '.(int)$preview['total_tasks'] .'</p><div class="cal-table-scroll"><table class="cal-table"><thead><tr><th>Supervisor</th><th>Assigned checks</th><th>Existing saved checks</th></tr></thead><tbody>';
            foreach ($preview['workloads'] as $rid=>$number) {
                $existing=(int)($preview['per_user_done'][$rid]??0);
                $body.='<tr><td>'.h($allPeople[(int)$rid]['name']??('Reviewer #'.$rid)).'</td><td>'.(int)$number.'</td><td>'.$existing.'</td></tr>';
            }
            $body.='</tbody></table></div><form method="post" action="calibration-study.php?mode=qc_admin&amp;tab=allocations">'.csrf_input().'<input type="hidden" name="cal90_action" value="activate"><input type="hidden" name="preview_token" value="'.h($preview['token']).'"><button class="btn primary" type="submit">Activate this allocation</button></form></div>';
        }
        if ($plan && $plan['active']) {
            $body.='<form method="post" action="calibration-study.php?mode=qc_admin&amp;tab=allocations">'.csrf_input().'<input type="hidden" name="cal90_action" value="pause"><button class="btn outline" type="submit">Pause dedicated allocations</button></form>';
        }
        if ($plan) {
            $assignedCounts=[];
            foreach ($plan['assignments'] as $arr) foreach ($arr as $person) $assignedCounts[$person]=($assignedCounts[$person]??0)+1;
            $body.='<h3>Current saved allocation</h3><p>Revision '.h(substr((string)$plan['revision'],0,8)).' · '.count($plan['assignments']).' recordings · '.(int)$plan['overlap'].'% overlap</p>';
            $body.='<div class="cal-table-scroll"><table class="cal-table"><thead><tr><th>Supervisor</th><th>Assigned tasks</th></tr></thead><tbody>';
            foreach ($assignedCounts as $rid=>$n) $body.='<tr><td>'.h($allPeople[$rid]['name']??('Reviewer #'.$rid)).'</td><td>'.(int)$n.'</td></tr>';
            $body.='</tbody></table></div>';
            if (count($plan['assignments'])!==count($clips)) $body.='<p class="cal90-warning">The study pool has changed since the allocation was saved. Preview a refreshed plan to include newly added recordings.</p>';
        }
        $body.='<p class="cal-help">This allocation applies only to QC Calibration. It does not change production supervisor assignments. Rebalancing preserves all past check decisions and note revisions.</p></section>';
        cal_render_page($body,$u);
    }
    $requested=(string)($_GET['reviewer']??'all');
    $filterReviewer=preg_match('/^[1-9][0-9]{0,9}$/D',$requested)?(int)$requested:null;
    if ($filterReviewer!==null && !isset($allPeople[$filterReviewer])) throw new RuntimeException('Unknown QC reviewer');
    $people=$filterReviewer!==null?[$filterReviewer=>$allPeople[$filterReviewer]]:$allPeople;
    $checks=cal90_all_checks($people,$clips);
    $condition=(string)($_GET['condition']??'all');
    if ($condition!=='all' && !isset(cal_conditions()[$condition])) $condition='all';
    $result=(string)($_GET['result']??'all');
    if (!in_array($result,['all','yes','no','unclear'],true)) $result='all';
    $rid=(string)($_GET['rid']??'');
    if ($rid!=='' && (!ctype_digit($rid) || strlen($rid)>17)) $rid='';
    $rows=[];$unique=[];$conflicting=[];
    foreach ($checks as $person=>$myChecks) foreach ($myChecks as $id=>$entry) {
        if (!isset($clips[$id])) continue;
        $unique[$id]=true;
        $conflicting[$id][$person]=$entry['answer'];
        $clip=$clips[$id];
        if ($rid!=='' && (string)$id!==$rid) continue;
        if ($condition!=='all' && $condition!==$clip['condition_code']) continue;
        if ($result!=='all' && $result!==$entry['answer']) continue;
        $rows[]=['rid'=>(int)$id,'reviewer'=>(int)$person,'outcome'=>$entry['answer'],
                 'time'=>$entry['time'],'clip'=>$clip];
    }
    usort($rows,static fn($a,$b)=>strcmp($b['time'],$a['time']) ?: ($b['rid'] <=> $a['rid']));
    $coverage=count(array_filter($clips,static fn($r)=>!empty($r['globally_checked'])));
    $disagreements=count(array_filter($conflicting,static fn($x)=>count($x)>1 && count(array_unique($x))>1));
    $body.='<div class="cal90-stats"><div><span>Study clips</span><strong>'.count($clips).'</strong></div><div><span>Reviewed clips (any rater)</span><strong>'.$coverage.'</strong></div><div><span>Not yet reviewed</span><strong>'.(count($clips)-$coverage).'</strong></div><div><span>Conflicting latest checks*</span><strong>'.$disagreements.'</strong></div></div>';
    $body.='<section class="cal-report-panel"><div class="cal-report-section-head"><div><h2>Independent supervisors’ latest feedback</h2><p>Administrator-only record of saved Yes / No / Unclear checks and notes. Previous revisions remain in the append-only database.</p></div></div>';
    $body.='<form method="get" class="cal90-filters" action="calibration-study.php"><input type="hidden" name="mode" value="qc_admin"><input type="hidden" name="tab" value="feedback">';
    $choices=['all'=>'All reviewers'];
    foreach ($allPeople as $person) $choices[(string)$person['id']]=$person['name'].' (#'.$person['id'].')';
    $body.=cal_filter_select('reviewer',$filterReviewer!==null?(string)$filterReviewer:'all',$choices,'Supervisor');
    $body.=cal_filter_select('condition',$condition,['all'=>'All conditions']+cal_conditions(),'Condition');
    $body.=cal_filter_select('result',$result,['all'=>'Any result','yes'=>'Yes','no'=>'No','unclear'=>'Unclear'],'Decision');
    $body.='<label>Recording ID<input name="rid" type="search" pattern="[0-9]*" maxlength="17" placeholder="e.g. 1501" value="'.h($rid).'"></label>';
    $body.='<button class="btn primary" type="submit">Apply filters</button><a class="btn outline" href="calibration-study.php?mode=qc_admin&amp;tab=feedback">Reset</a></form>';
    $export=(string)($_GET['export']??'');
    if ($export==='csv') {
        if (count($rows)>2000) throw new RuntimeException('Feedback export exceeds safe limit');
        $notes=[];$wanted=[];
        foreach ($rows as $r) $wanted[$r['reviewer']][]=$r['rid'];
        foreach ($wanted as $person=>$list) $notes[$person]=cal90_notes((int)$person,$list);
        $csv=[];
        foreach ($rows as $r) {
            $note=$notes[$r['reviewer']][$r['rid']]??null;
            if ($note===null || $note['answer']!==$r['outcome']) throw new RuntimeException('Feedback export verification failed');
            $csv[]=[(string)$r['rid'],(string)$r['clip']['participant_id'],
                    (string)$r['clip']['condition_code'],(string)$r['clip']['task_type'],
                    $allPeople[$r['reviewer']]['name']??('Reviewer #'.$r['reviewer']),
                    'dashboard-user:'.$r['reviewer'],$r['outcome'],$note['note'],$r['time']];
        }
        cal_report_csv('supervisor-feedback',['Recording ID','Contributor ID','Condition','Prompt type','Supervisor','Reviewer ID','Decision','Latest note','Checked at UTC'],$csv);
    }
    $body.='<p class="cal90-note">*Conflicts are calculated only from the reviewer accounts included in the selected supervisor filter. Ratings are never displayed to another independent reviewer.</p>';
    $page=max(1,min(9999,(int)($_GET['p']??1)));$pageSize=20;
    $page=min($page,max(1,(int)ceil(count($rows)/$pageSize)));
    $current=array_slice($rows,($page-1)*$pageSize,$pageSize);
    $wanted=[];foreach ($current as $r) $wanted[$r['reviewer']][]=$r['rid'];
    $notes=[];
    foreach ($wanted as $person=>$list) $notes[(int)$person]=cal90_notes((int)$person,$list);
    $body.='<div class="cal-table-header"><strong>'.count($rows).' saved latest checks</strong><a class="btn outline" href="'.h(cal90_href(['export'=>'csv'])).'">Export filtered CSV</a></div>';
    $body.='<div class="cal-table-scroll"><table class="cal-table cal90-table"><thead><tr><th>Recording</th><th>Contributor / condition</th><th>Supervisor</th><th>Decision</th><th>Saved note</th><th>Checked at (Malawi)</th></tr></thead><tbody>';
    foreach ($current as $r) {
        $id=$r['rid'];$person=$r['reviewer'];$note=$notes[$person][$id]??null;
        if (!$note || $note['answer']!==$r['outcome']) throw new RuntimeException('Reviewer feedback and saved note mismatch');
        $body.='<tr><td><strong>#'.$id.'</strong></td><td>'.h((string)$r['clip']['participant_id']).'<small>'.h((string)$r['clip']['condition_code']).' · '.h(cal_condition_name((string)$r['clip']['condition_code'])).'</small></td><td>'.h($allPeople[$person]['name']??('Reviewer #'.$person)).'<small>Reviewer #'.$person.'</small></td><td><span class="cal-status cal-'.h($r['outcome']).'">'.h(strtoupper($r['outcome'])).'</span></td><td class="cal90-saved-note">'.h($note['note']!==''?$note['note']:'—').'</td><td>'.h($r['time']!==''?date_ml($r['time']):'—').'</td></tr>';
    }
    if (!$rows) $body.='<tr><td colspan="6">No reviewer checks match the selected filters.</td></tr>';
    $body.='</tbody></table></div>';
    $pages=max(1,(int)ceil(count($rows)/$pageSize));
    $body.='<nav class="cal90-pages" aria-label="Feedback pages"><span>Page '.$page.' of '.$pages.'</span>';
    if ($page>1) $body.='<a class="btn outline" href="'.h(cal90_href(['p'=>$page-1])).'">Previous</a>';
    if ($page<$pages) $body.='<a class="btn outline" href="'.h(cal90_href(['p'=>$page+1])).'">Next</a>';
    $body.='</nav><p class="cal-help">This view is restricted to administrators. Normal supervisors remain blinded to each other’s reviews; the trial feedback is independent from production QC.</p></section>';
    cal_render_page($body,$u);
}
function cal90_post_admin(array $user): never {
    if (($user['role']??'')!=='admin') {http_response_code(403);exit('Access denied');}
    check_csrf();
    $action=(string)($_POST['cal90_action']??'');
    if (!in_array($action,['preview','activate','pause'],true)) throw new RuntimeException('Invalid QC admin action');
    $clips=cal90_clips((int)$user['id']);
    $people=cal90_reviewers(false);
    if ($action==='preview') {
        $selected=$_POST['reviewers']??[];
        $overlap=filter_var($_POST['overlap']??null,FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>100]]);
        if (!is_array($selected) || $overlap===false) throw new RuntimeException('Invalid QC allocation settings');
        $preview=cal90_make_preview((int)$user['id'],$selected,$overlap,$clips,$people);
        $preview['total_tasks']=array_sum($preview['workloads']);
        $_SESSION['cal90_preview']=$preview;
        notify('success','QC allocation preview prepared. Nothing has been changed yet.');
    } elseif ($action==='activate') {
        $preview=$_SESSION['cal90_preview']??null;
        if (!is_array($preview) || !hash_equals((string)($preview['token']??''),(string)($_POST['preview_token']??'')) ||
            ($preview['actor']??0)!==(int)$user['id'] || time()-(int)($preview['created']??0)>900)
            throw new RuntimeException('Allocation preview expired. Create a new preview');
        $currentChecks=cal90_all_checks(array_intersect_key($people,array_fill_keys($preview['users'],true)),$clips);
        if (!hash_equals($preview['signature'],cal90_signature($clips,$currentChecks,$preview['users'],(int)$preview['overlap'])))
            throw new RuntimeException('Study recordings or saved checks changed; preview again before activating');
        // Existing check history preserved. Only this private allocation file changes.
        cal90_write(['active'=>true, 'users'=>$preview['users'], 'overlap'=>$preview['overlap'],
                     'pool_signature'=>$preview['signature'],'assignments'=>$preview['assignments'],
                     'actor_id'=>(int)$user['id']],$preview['expected_revision']);
        unset($_SESSION['cal90_preview']);
        notify('success','Balanced QC allocations activated. Existing checks preserved.');
    } else {
        $old=cal90_load();
        if (!$old) throw new RuntimeException('No allocation to pause');
        $old['active']=false;
        cal90_write($old,$old['revision']);
        unset($_SESSION['cal90_preview']);
        notify('success','Dedicated QC allocation paused. Previous checks preserved.');
    }
    header('Location: calibration-study.php?mode=qc_admin&tab=allocations',true,303);
    exit;
}
