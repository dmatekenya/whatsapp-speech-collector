<?php
declare(strict_types=1);
/**
 * V106 contributor audio-duration reporting.
 * Read-only durations come from the existing authorized production-recordings cache.
 * Targets are administrator-selected and saved in the existing app_settings table.
 */
function ch106_goal_key(string $pid): string {
    if(!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$pid)) throw new InvalidArgumentException('Invalid contributor identifier');
    return 'contributor_hours_goal_'.$pid;
}
function ch106_format_ms(int $ms): string {
    return number_format(max(0,$ms)/3600000,2,'.',',');
}
function ch106_target_string(float $hours): string {
    return number_format($hours,2,'.','');
}
function ch106_goal_from_setting(mixed $value): ?float {
    if(!is_scalar($value) || !preg_match('/^(?:0|[1-9][0-9]{0,2})(?:\.[0-9]{1,2})?$/D',trim((string)$value)))return null;
    $n=(float)$value;
    return $n>0 && $n<=500 ? $n : null;
}
function ch106_all_goals(): array {
    $out=[];
    $rows=query("SELECT setting_key,setting_value FROM app_settings WHERE setting_key LIKE 'contributor_hours_goal_%'")->fetchAll();
    $prefix='contributor_hours_goal_';
    foreach($rows as $r){
        $key=(string)$r['setting_key'];
        if(!str_starts_with($key,$prefix))continue;
        $pid=substr($key,strlen($prefix));
        if(!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$pid))continue;
        $target=ch106_goal_from_setting($r['setting_value']);
        if($target!==null)$out[$pid]=$target;
    }
    return $out;
}
function ch106_goal_widget(?float $target,int $usableMs,bool $available): string {
    if($target===null)return '<span class="ch106-muted">No target set</span>';
    if(!$available)return '<span class="ch106-muted">Awaiting final QC</span>';
    $done=max(0,$usableMs/3600000);
    $pct=min(100.0,100.0*$done/$target);
    $remaining=max(0.0,$target-$done);
    return '<div class="ch106-progress" role="progressbar" aria-label="Usable audio progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.h(number_format($pct,1,'.','')).'">'
        .'<span style="width:'.h(number_format($pct,2,'.','')).'%"></span></div>'
        .'<div class="ch106-small">'.h(number_format($pct,1,'.','')).'% complete · '.h(number_format($remaining,2,'.',',')).' h left</div>';
}
function ch106_styles(): string {
 return '<style>
  .ch106-helper{margin:10px 0 14px;font-size:13px;line-height:1.6;color:#516078}
  .ch106-progress{height:8px;background:#e9edf6;border-radius:99px;overflow:hidden;min-width:98px}
  .ch106-progress>span{display:block;height:100%;background:#5d53df;border-radius:99px}
  .ch106-muted{color:#66758e;font-size:12px}
  .ch106-small{display:block;margin-top:5px;font-size:11px;color:#5e6780;white-space:nowrap}
  .ch106-right{font-variant-numeric:tabular-nums;white-space:nowrap}
  .ch106-goal-form{display:flex;gap:5px;align-items:center;flex-wrap:nowrap}
  .ch106-goal-form input[type=number]{width:84px;min-width:70px;padding:6px 7px;font-size:12px}
  .ch106-goal-form button{padding:6px 9px;white-space:nowrap}
  .ch106-type-note{font-size:12px;color:#68758a}
  .ch106-project{margin-top:12px}
  @media(max-width:700px){.ch106-goal-form{flex-wrap:wrap}.ch106-goal-form input[type=number]{width:98px}}
  </style>';
}
function ch106_goal_form(string $pid,?float $target,bool $admin): string {
    if(!$admin)return $target===null?'—':h(number_format($target,2,'.',',')).' h';
    return '<form class="ch106-goal-form" method="post" action="'.h(linkto('contributor_hours_target')).'">'
       .csrf_input().'<input type="hidden" name="participant_id" value="'.h($pid).'">'
       .'<label class="sr-only" for="ch106-goal-'.h($pid).'">Goal hours for '.h($pid).'</label>'
       .'<input id="ch106-goal-'.h($pid).'" type="number" inputmode="decimal" name="goal_hours" min="0.01" max="500" step="0.01" value="'.h($target===null?'':ch106_target_string($target)).'" placeholder="Not set" aria-label="Target hours for '.h($pid).'">'
       .'<button type="submit" class="btn small outline">Save</button></form>';
}
