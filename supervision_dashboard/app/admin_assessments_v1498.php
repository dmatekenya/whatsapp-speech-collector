<?php
declare(strict_types=1);
/**
 * V1498: administrator second opinions only. NEVER writes to production DB,
 * review_drafts, qc_tier3, final QC, cohort, sample, or DigitalOcean.
 * Each event is separately saved to a private, append-only audit journal.
 */
function msk1498_is_admin(array $u): bool {
    return (string)($u['role'] ?? '') === 'admin' && (int)($u['id'] ?? 0) > 0;
}
function msk1498_private_dir(): string {
    if (PHP_SAPI === 'cli' && defined('MSK1498_TEST_STORAGE_ROOT')) {
        return (string)MSK1498_TEST_STORAGE_ROOT;
    }
    $path = str_replace('\\', '/', __DIR__);
    if (!preg_match('~^(/home/[^/]+)/domains/[^/]+/public_html/~D', $path, $m)) {
        throw new RuntimeException('Private assessment storage location cannot be verified.');
    }
    return $m[1] . '/.masakhane_v1498_private';
}
function msk1498_journal_file(): string {
    return msk1498_private_dir() . '/admin_audio_assessments.jsonl';
}
function msk1498_tag_options(): array {
    return [
      'background'=>'Background (traffic, crowd, fan)',
      'steady'=>'Steady noise',
      'bursts'=>'Brief bursts / knocks',
      'handling'=>'Handling / rubbing',
      'crackle'=>'Crackle / distortion',
      'voices'=>'Background voices',
      'music'=>'Music / TV',
      'wind'=>'Wind',
      'echo'=>'Echo',
      'quiet_far'=>'Quiet / far',
    ];
}
function msk1498_decision_options(): array {
    return [
        'clear_accept'=>'1 Accept · clear',
        'noisy_accept'=>'2 Accept · noisy but clear',
        'noise_reject'=>'3 Reject · noise',
        'other_reject'=>'4 Reject · other',
        'flag'=>'5 Flag · unsure / unavailable',
    ];
}
function msk1498_available_recording(int $id, array $u): ?array {
    if (!msk1498_is_admin($u) || $id <= 0 || !allowed_record($id, $u)) return null;
    // This is only a SELECT of the original production catalog; no writes or QC updates.
    $r = query('SELECT id,participant_id,file_status,duration_ms FROM recordings WHERE id=? LIMIT 1', [$id])->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : null;
}
function msk1498_history(int $id, int $limit=10): array {
    if ($id<=0 || $limit<1 || $limit>100) return [];
    $file=msk1498_journal_file();
    if (is_link($file) || !is_file($file)) return [];
    $h=@fopen($file,'rb'); if ($h===false) throw new RuntimeException('Assessment journal is not readable.');
    $result=[];
    try {
        if (!flock($h,LOCK_SH)) throw new RuntimeException('Assessment journal lock unavailable.');
        while (($line=fgets($h,8192))!==false) {
            $event=json_decode($line,true);
            if (is_array($event) && (int)($event['recording_id']??0)===$id) {
                $result[]=$event;
                if (count($result)>$limit) array_shift($result);
            }
        }
        flock($h,LOCK_UN);
    } finally { fclose($h); }
    return array_reverse($result);
}
function msk1498_strlen(string $str): int {
    return function_exists('mb_strlen') ? mb_strlen($str,'UTF-8') : strlen($str);
}
function msk1498_save_record(array $u, array $input): array {
    if (!msk1498_is_admin($u)) throw new DomainException('Administrator access is required.');
    $id=filter_var($input['recording_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($id===false || $id===null) throw new DomainException('Choose a valid recording.');
    $record=msk1498_available_recording((int)$id,$u);
    if (!$record) throw new DomainException('This production recording is not accessible.');
    $choice=$input['review_kind']??'';
    if (!is_string($choice) || !array_key_exists($choice,msk1498_decision_options())) throw new DomainException('Choose a valid administrator decision.');
    $tags=$input['noise_tags']??[];
    if (!is_array($tags)||count($tags)>count(msk1498_tag_options())) throw new DomainException('Invalid sound tags.');
    foreach ($tags as $tag) if (!is_string($tag)||!array_key_exists($tag,msk1498_tag_options())) throw new DomainException('Invalid sound tag.');
    $tags=array_values(array_unique($tags));
    $note=$input['notes']??'';
    if (!is_string($note)) throw new DomainException('Invalid comment.');
    $note=trim($note);
    if (msk1498_strlen($note)>500) throw new DomainException('Comment must be 500 characters or fewer.');
    if (in_array($choice,['noisy_accept','noise_reject'],true) && !$tags) throw new DomainException('Select a sound type for noisy decisions.');
    if ($choice==='clear_accept' && $tags) throw new DomainException('Use Accept noisy when sound tags are selected.');
    if ($choice==='flag' && msk1498_strlen($note)<5) throw new DomainException('A flag requires an explanation (at least five characters).');
    if ($choice==='other_reject' && msk1498_strlen($note)<5) throw new DomainException('Explain why the recording was rejected.');
    $listened=!empty($input['listened']);
    if ($choice!=='flag' && !$listened) throw new DomainException('Confirm that you listened before accepting or rejecting.');
    if ($choice!=='flag' && (string)($record['file_status']??'')!=='stored') throw new DomainException('Only stored recordings can be accepted or rejected. Flag an inaccessible recording instead.');
    $nonce=$input['assessment_nonce']??'';
    if (!is_string($nonce)||!preg_match('/^[a-f0-9]{32}$/D',$nonce)) throw new DomainException('Expired submission form. Reload the recording page.');
    $decision=match($choice){'clear_accept','noisy_accept'=>'accept','noise_reject','other_reject'=>'reject',default=>'flag'};
    $prefix=$tags?'NOISY: '.implode(', ',$tags):'';
    $comment=trim($prefix.($prefix!=='' && $note!==''?' — ':'').$note);
    $event=[
       'schema'=>'msk_admin_assessment_v1498',
       'time_utc'=>gmdate('c'),
       'recording_id'=>(int)$id,
       'contributor_id'=>(string)$record['participant_id'],
       'admin_user_id'=>(int)$u['id'],
       'admin_name'=>msk1498_substr((string)($u['display_name']??'Administrator'),120),
       'review_kind'=>$choice,
       'decision'=>$decision,
       'noise_tags'=>$tags,
       'comment'=>$comment,
       'listened'=>$listened,
       'nonce'=>$nonce,
       'production_effect'=>false,
    ];
    $root=msk1498_private_dir();
    if (is_link($root)||!is_dir($root)) throw new RuntimeException('Private journal directory has not been installed.');
    if (!is_writable($root)) throw new RuntimeException('Private journal directory is not writable by PHP.');
    $file=msk1498_journal_file();
    if (is_link($file)) throw new RuntimeException('Assessment journal is not a regular file.');
    $f=@fopen($file,'c+b');if ($f===false) throw new RuntimeException('Private assessment journal is not writable.');
    try {
        if (!flock($f,LOCK_EX)) throw new RuntimeException('Could not lock private assessment journal.');
        $stat=fstat($f);
        if (!$stat||($stat['size']??0)>20000000) throw new RuntimeException('Assessment journal is full; ask IT to archive it.');
        rewind($f);
        while(($line=fgets($f,8192))!==false){
            $old=json_decode($line,true);
            if (is_array($old) && hash_equals((string)($old['nonce']??''),$nonce) && (int)($old['admin_user_id']??0)===(int)$u['id']) {
                flock($f,LOCK_UN);return $old; // replay is idempotent
            }
        }
        $line=json_encode($event,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR)."\n";
        fseek($f,0,SEEK_END);
        if (fwrite($f,$line)!==strlen($line)) throw new RuntimeException('Could not save the administrator assessment.');
        fflush($f);if(function_exists('fsync')) fsync($f);
        @chmod($file,0600);
        flock($f,LOCK_UN);
    } finally {fclose($f);}
    return $event;
}
function msk1498_substr(string $value,int $limit): string {
    return function_exists('mb_substr') ? mb_substr($value,0,$limit,'UTF-8') : substr($value,0,$limit);
}
function msk1498_admin_assessment_panel(array $u, int $id): string {
    if (!msk1498_is_admin($u)) return '';
    $record=msk1498_available_recording($id,$u);
    if (!$record) return '<div class="notice warning">This recording is not authorized for administrator assessment.</div>';
    // V1504: Keep compact administrator decisions and align the sound-tag section
    // more closely with Gloria's Tier 3 review presentation.
    $style=<<<'MSK1504CSS'
.msk1501-admin{--msk-line:#dce5ee;--msk-ink:#203148;--msk-muted:#66768a;--msk-accent:#147d75;--msk-hover:#f3faf8;min-width:0;max-width:100%;border-top:3px solid var(--msk-accent);overflow:visible;container:msk-admin-panel / inline-size}
.msk1501-admin,.msk1501-admin *{box-sizing:border-box}
.msk1501-admin .msk1501-heading{display:flex;align-items:center;justify-content:space-between;gap:14px;padding-bottom:12px;margin-bottom:13px;border-bottom:1px solid var(--msk-line)}
.msk1501-admin .msk1501-heading h2{font-size:1.12rem;line-height:1.35;letter-spacing:-.02em;margin:0;font-weight:750;color:var(--msk-ink)}
.msk1501-admin .msk1501-help{position:relative;flex:none}
.msk1501-admin .msk1501-help summary{list-style:none;display:grid;place-items:center;width:30px;height:30px;border-radius:999px;border:1px solid #cad5e2;color:#52657d;background:#fff;cursor:pointer;font-weight:700}
.msk1501-admin .msk1501-help summary::-webkit-details-marker{display:none}
.msk1501-admin .msk1501-help[open] summary{border-color:#7ab9b1;color:#16534e;background:#eff9f6}
.msk1501-admin .msk1501-tip{position:absolute;right:0;top:36px;z-index:4;width:min(360px,78vw);padding:12px 13px;border-radius:10px;border:1px solid #d3e4e0;background:#fff;box-shadow:0 10px 28px rgba(19,35,53,.12);font-size:.8rem;line-height:1.45;color:#33455c}
.msk1501-admin .msk1501-form{display:grid;gap:16px;min-width:0}
.msk1501-admin .msk1501-group{display:grid;gap:10px;margin:0;padding:0;border:0;min-inline-size:0}
.msk1501-admin .msk1501-group>legend{padding:0;margin:0;font-size:.95rem;font-weight:760;color:var(--msk-ink)}
.msk1501-admin .msk1501-group>legend small{font-weight:400;color:var(--msk-muted)}
.msk1501-admin .msk1501-decisions{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;align-items:stretch;min-width:0}
.msk1501-admin .msk1501-choice{position:relative;display:flex;align-items:center;justify-content:center;min-height:42px;padding:8px 8px;border:1px solid #d4dde7;border-radius:8px;background:#fff;color:#2f4157;font-size:.76rem;font-weight:620;line-height:1.2;text-align:center;cursor:pointer;transition:border-color .16s ease,background-color .16s ease,color .16s ease,box-shadow .16s ease;overflow:hidden}
.msk1501-admin .msk1501-choice:hover{border-color:#8bc6bf;background:var(--msk-hover)}
.msk1501-admin .msk1501-choice:has(input:checked){background:#147d75;border-color:#147d75;color:#fff;box-shadow:0 0 0 1px #147d75 inset}
.msk1501-admin .msk1501-choice:focus-within{outline:2px solid #6db9b3;outline-offset:2px}
.msk1501-admin .msk1501-choice input{position:absolute;inline-size:1px;block-size:1px;overflow:hidden;opacity:0;clip-path:inset(50%);white-space:nowrap;pointer-events:none}
.msk1501-admin .msk1501-choice strong{display:inline;font-weight:760;margin-right:.2em}
.msk1501-admin .msk1501-noisecard{display:grid;gap:10px;padding:12px 12px 11px;border:1px solid var(--msk-line);border-radius:12px;background:#fff;min-width:0}
.msk1501-admin .msk1501-tags{display:flex;flex-wrap:wrap;align-items:stretch;gap:8px;min-width:0}
.msk1501-admin .msk1501-tag{position:relative;display:inline-flex;align-items:center;justify-content:center;min-height:36px;padding:8px 12px;border:1px solid #d4dde7;border-radius:8px;background:#fff;color:#33455c;font-size:.77rem;font-weight:590;line-height:1.3;cursor:pointer;text-align:center;transition:border-color .16s ease,background-color .16s ease,color .16s ease;overflow:hidden}
.msk1501-admin .msk1501-tag:hover{border-color:#88c3bc;background:var(--msk-hover)}
.msk1501-admin .msk1501-tag:has(input:checked){border-color:#147d75;background:#e8f7f4;color:#16534e;box-shadow:0 0 0 1px #147d75 inset}
.msk1501-admin .msk1501-tag:focus-within{outline:2px solid #6db9b3;outline-offset:2px}
.msk1501-admin .msk1501-tag input{position:absolute;inline-size:1px;block-size:1px;overflow:hidden;opacity:0;clip-path:inset(50%);white-space:nowrap;pointer-events:none}
.msk1501-admin .msk1501-noise-meta,.msk1501-admin .msk1501-preview{font-size:.79rem;line-height:1.45;color:var(--msk-muted)}
.msk1501-admin .msk1501-preview{padding:8px 10px;border-radius:8px;border:1px solid #e4ebf2;background:#fbfcfe}
.msk1501-admin .msk1501-preview strong{color:var(--msk-ink)}
.msk1501-admin .msk1501-comment-inline{display:grid;gap:6px;color:var(--msk-ink);font-size:.83rem}
.msk1501-admin .msk1501-comment-inline strong{font-weight:700}
.msk1501-admin .msk1501-comment-inline small{font-weight:400;color:var(--msk-muted)}
.msk1501-admin .msk1501-comment-inline textarea{width:100%;min-width:0;min-height:76px;max-width:100%;border:1px solid #cbd5e1;border-radius:10px;padding:10px 11px;line-height:1.45;font:inherit;resize:vertical;background:#fff;color:#15283e}
.msk1501-admin .msk1501-counter{font-size:.76rem;color:var(--msk-muted)}
.msk1501-admin .msk1501-listened{display:flex;align-items:center;gap:10px;padding:12px 14px;border:1px solid #ded9f0;border-radius:9px;background:#f8f7ff;color:#34445d;font-size:.81rem;line-height:1.4;cursor:pointer}
.msk1501-admin .msk1501-listened input{width:17px;height:17px;flex:none;margin:0;accent-color:var(--msk-accent)}
.msk1501-admin .msk1501-listened small{display:block;color:#64748b}
.msk1501-admin .msk1501-actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.msk1501-admin .msk1501-actions button{min-height:42px;border-radius:9px;font-size:.84rem}
.msk1501-admin .msk1501-history{border-top:1px solid var(--msk-line);padding-top:14px;margin-top:18px}
.msk1501-admin .msk1501-history h3{font-size:.96rem;margin:0 0 11px;color:var(--msk-ink)}
.msk1501-admin .msk1501-history article{padding:11px 0;border-bottom:1px solid var(--msk-line);font-size:.82rem;line-height:1.45;overflow-wrap:anywhere;white-space:pre-wrap}
.msk1501-admin .msk1501-history .muted{font-size:.84rem}
@container msk-admin-panel (max-width:740px){.msk1501-admin .msk1501-decisions{grid-template-columns:repeat(3,minmax(0,1fr))}}
@container msk-admin-panel (max-width:500px){.msk1501-admin .msk1501-decisions{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:520px){.msk1501-admin{padding:14px!important}.msk1501-admin .msk1501-heading h2{font-size:1rem}.msk1501-admin .msk1501-decisions{gap:6px}.msk1501-admin .msk1501-choice{padding:7px 5px;min-height:42px;font-size:.74rem}.msk1501-admin .msk1501-tag{font-size:.75rem;padding:8px 10px}.msk1501-admin .msk1501-actions button{width:100%}}
@media(prefers-reduced-motion:reduce){.msk1501-admin .msk1501-choice,.msk1501-admin .msk1501-tag{transition:none}}
html[data-theme="dark"] .msk1501-admin{--msk-line:#425066;--msk-ink:#e7edf6;--msk-muted:#a5b1c4}
html[data-theme="dark"] .msk1501-admin .msk1501-choice,html[data-theme="dark"] .msk1501-admin .msk1501-tag,html[data-theme="dark"] .msk1501-admin .msk1501-noisecard,html[data-theme="dark"] .msk1501-admin .msk1501-comment-inline textarea,html[data-theme="dark"] .msk1501-admin .msk1501-preview{background:#1d293a;color:#e7edf6;border-color:#536378}
html[data-theme="dark"] .msk1501-admin .msk1501-choice:has(input:checked){background:#147d75;color:#fff;border-color:#61b2a8}
html[data-theme="dark"] .msk1501-admin .msk1501-tag:has(input:checked){background:#18423d;border-color:#61b2a8}
html[data-theme="dark"] .msk1501-admin .msk1501-help .msk1501-tip{background:#1d293a;color:#e7edf6}
html[data-theme="dark"] .msk1501-admin .msk1501-listened{background:#2a2940;color:#e7edf6;border-color:#565277}
MSK1504CSS;
    $script=<<<'MSK1504JS'
<script>
(()=>{
  const root=document.querySelector('[data-msk1501-admin]');
  if(!root)return;
  const tags=[...root.querySelectorAll('input[name="noise_tags[]"]')];
  const note=root.querySelector('textarea[name="notes"]');
  const selected=root.querySelector('[data-msk1504-selected]');
  const preview=root.querySelector('[data-msk1504-preview]');
  const count=root.querySelector('[data-msk1504-count]');
  const getLabel=input=>input.closest('label')?.querySelector('.msk1501-tag-label')?.textContent?.trim()||input.value;
  const sync=()=>{
    const names=tags.filter(tag=>tag.checked).map(getLabel);
    if(selected)selected.textContent=names.length?names.join(' • '):'No sound types selected';
    const noteText=(note?.value||'').trim();
    const parts=[];
    if(names.length)parts.push('NOISY: '+names.join(', '));
    if(noteText)parts.push(noteText);
    if(preview)preview.textContent=parts.length?parts.join(' — '):'No noise comment selected.';
    if(count && note)count.textContent=String(note.value.length);
  };
  tags.forEach(tag=>tag.addEventListener('change',sync));
  if(note)note.addEventListener('input',sync);
  sync();
})();
</script>
MSK1504JS;
    $base='<section class="panel msk1498-admin msk1501-admin" id="admin-assessment" style="margin-bottom:16px"><style>'.$style.'</style>';
    $base.='<div class="msk1501-heading"><h2>Administrator independent assessment</h2>';
    $base.='<details class="msk1501-help"><summary aria-label="About independent administrator assessments" title="About this assessment">?</summary><div class="msk1501-tip"><strong>Independent opinion only.</strong> Saving here does not change supervisor Tier 3 decisions, Gold/Silver classification, contributor targets, the 10% sample, reports or DigitalOcean data.</div></details></div>';
    $base.='<form method="post" action="'.h(linkto('admin_assessment_save')).'" class="msk1501-form" data-msk1501-admin>'.csrf_input().'<input type="hidden" name="recording_id" value="'.$id.'"><input type="hidden" name="assessment_nonce" value="'.bin2hex(random_bytes(16)).'">';
    $base.='<fieldset class="msk1501-group"><legend>My independent decision</legend><div class="msk1501-decisions">';
    foreach(msk1498_decision_options() as $kind=>$label) {
        $number='';$copy=$label;
        if(preg_match('/^([1-5])\s+(.*)$/u',$label,$part)){ $number=$part[1];$copy=$part[2]; }
        $base.='<label class="msk1501-choice"><input type="radio" name="review_kind" value="'.h($kind).'" required><span>'.($number!==''?'<strong>'.h($number).'</strong> ':'').h($copy).'</span></label>';
    }
    $base.='</div></fieldset><fieldset class="msk1501-group"><legend>What you hear <small>(optional; required for a noisy decision)</small></legend><div class="msk1501-noisecard"><div class="msk1501-tags">';
    foreach(msk1498_tag_options() as $tag=>$label){
        $base.='<label class="msk1501-tag"><input type="checkbox" name="noise_tags[]" value="'.h($tag).'"><span class="msk1501-tag-label">'.h($label).'</span></label>';
    }
    $base.='</div><div class="msk1501-noise-meta" data-msk1504-selected aria-live="polite">No sound types selected</div><div class="msk1501-preview"><strong>Comment preview:</strong> <span data-msk1504-preview>No noise comment selected.</span></div><label class="msk1501-comment-inline"><span><strong>Comment</strong> <small>Required for Reject other or Flag</small></span><textarea name="notes" rows="3" maxlength="500" placeholder="Describe the noise, missing words or reason for uncertainty."></textarea></label><div class="msk1501-counter"><span data-msk1504-count>0</span> / 500 characters</div></div></fieldset>';
    $base.='<label class="msk1501-listened"><input type="checkbox" name="listened" value="1"><span><strong>I listened to this recording.</strong><small>Required for Accept or Reject. If inaccessible, choose Flag and explain.</small></span></label>';
    $base.='<div class="msk1501-actions"><button type="submit" class="btn primary">Save independent admin assessment</button></div></form>'.$script;
    try {$events=msk1498_history($id,15);} catch(Throwable $e){$events=[];$base.='<p class="notice warning">Administrator assessment history is temporarily unavailable.</p>';}
    $base.='<section class="msk1501-history"><h3>Independent assessment history</h3>';
    if (!$events)$base.='<p class="muted">No independent administrator assessments have been saved for this clip.</p>';
    foreach ($events as $e){
        $base.='<article><strong>'.h((string)($e['decision']??'')).'</strong> · '.h((string)($e['admin_name']??'')).' · '.h((string)($e['time_utc']??'')).'<div>'.h((string)($e['comment']??'')).'</div></article>';
    }
    return $base.'</section></section>';
}
function msk1498_admin_assessment_page(array $u,int $id): string {
    if(!msk1498_is_admin($u)){http_response_code(403);return page_top('Access denied');}
    $panel=msk1498_admin_assessment_panel($u,$id);
    $record=$id>0 ? msk1498_available_recording($id,$u) : null;
    $audio='';
    if($record){
        $audio='<section class="panel"><h2>Listen to recording #'.$id.'</h2><p class="muted">Contributor '.h($record['participant_id']).' · File status: '.h($record['file_status']).'</p>';
        if((string)$record['file_status']==='stored'){
            $deferred=function_exists('msk1497_audio_library_page');
            $audio.='<audio controls class="audio-player" preload="none" data-production-audio '.($deferred?'data-audio-src':'src').'="'.h(linkto('audio',['id'=>$id])).'" style="width:100%"></audio><p class="tiny" data-audio-message role="status" aria-live="polite">Checking private audio availability…</p><button type="button" class="btn outline small" data-audio-retry>Retry audio</button>';
        }else $audio.='<p class="notice warning">Audio is not stored. Use Flag with an explanation; do not approve or reject without listening.</p>';
        $audio.='<p><a class="btn outline small" href="'.h(linkto('voice',['id'=>$id])).'">Open production recording details</a></p></section>';
    }
    return page_top('Independent administrator assessment','Choose a production recording and save a separate, non-production opinion.','PRODUCTION · ADMIN')
    .'<section class="panel"><form method="get" action="index.php"><input type="hidden" name="page" value="admin_assessment"><label>Recording ID <input type="number" min="1" name="id" value="'.($id>0?$id:'').'"></label><button class="btn outline" type="submit">Open recording</button></form><p><a href="'.h(linkto(function_exists('msk1497_audio_library_page')?'audio_library':'voices')).'">Browse production recordings</a></p></section>'
    .$audio.($id>0?$panel:'<section class="panel"><p>Enter a recording ID from the production collection.</p></section>');
}
function msk1498_admin_assessment_post(array $u): never {
    if(($_SERVER['REQUEST_METHOD']??'GET')!=='POST'){http_response_code(405);exit('POST required');}
    if(!msk1498_is_admin($u)){http_response_code(403);exit('Administrator access required');}
    check_csrf();
    $id=max(0,(int)($_POST['recording_id']??0));
    try {
        $event=msk1498_save_record($u,$_POST);
        notify('success','Independent admin assessment saved for recording #'.(int)$event['recording_id'].'. Production QC was not changed.');
    } catch(DomainException $e){notify('error',$e->getMessage());}
      catch(Throwable $e){error_log('Masakhane V1498 independent admin assessment error: '.get_class($e));notify('error','Assessment could not be saved to its private audit store. Production data was not changed.');}
    redirect('admin_assessment',['id'=>$id]);
}
