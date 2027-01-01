<?php
declare(strict_types=1);
/**
 * Aggregated, authenticated speaker breakdowns from verified cached recordings.
 * Demographics are categorical metadata keyed solely by contributor ID, never
 * identity, telephone, or voice content. No participant metadata is guessed.
 */
function speaker_stats_table_ready(): bool {
    static $present=null;
    if ($present===null) {
        $present=(bool)query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='speaker_demographics' LIMIT 1")->fetchColumn();
    }
    return $present;
}
function speaker_stats_field(string $dimension): string {
    if (!in_array($dimension,['gender','first_language','age_group','district'],true)) {
        throw new InvalidArgumentException('Unsupported speaker statistic');
    }
    return $dimension;
}
function speaker_stats_hours(int $ms): string {
    return number_format($ms/3600000,3,'.',',');
}
function speaker_stats_duration_scope(array $u): array {
    [$scope,$args]=scope_sql($u);
    return ["r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0".$scope,$args];
}
function speaker_stats_overall(array $u): array {
    [$where,$args]=speaker_stats_duration_scope($u);
    $row=query('SELECT COALESCE(SUM(r.duration_ms),0) AS total_ms, COUNT(*) AS recordings, COUNT(DISTINCT r.participant_id) AS speakers FROM recordings r WHERE '.$where,$args)->fetch();
    return ['ms'=>(int)($row['total_ms']??0),'recordings'=>(int)($row['recordings']??0),'speakers'=>(int)($row['speakers']??0)];
}
/** Returns strictly categorical aggregate durations; never returns participant IDs. */
function speaker_stats_groups(array $u,string $dimension): array {
    $field=speaker_stats_field($dimension);
    [$where,$args]=speaker_stats_duration_scope($u);
    $sql="SELECT COALESCE(NULLIF(TRIM(d.$field),''),'Not provided') AS category, ".
         "COALESCE(SUM(r.duration_ms),0) AS total_ms, COUNT(*) AS clips ".
         'FROM recordings r LEFT JOIN speaker_demographics d ON d.participant_id=r.participant_id '.
         'WHERE '.$where.' GROUP BY category ORDER BY total_ms DESC, category ASC';
    $rows=query($sql,$args)->fetchAll();
    $out=[];
    foreach($rows as $row){
        $key=(string)$row['category'];
        if (trim($key)==='')$key='Not provided';
        $out[$key]=['ms'=>(int)$row['total_ms'],'clips'=>(int)$row['clips']];
    }
    return $out;
}
/** Keep exact group totals when rendering the ten largest categories. */
function speaker_stats_compact_groups(array $groups,int $limit,string $otherLabel): array {
    if(count($groups)<=$limit)return $groups;
    $out=[];$other=['ms'=>0,'clips'=>0];
    foreach($groups as $name=>$group){
        // Do not hide unmatched duration inside an 'other' category.
        if($name==='Not provided')continue;
        if(count($out)<$limit){$out[$name]=$group;}
        else{$other['ms']+=$group['ms'];$other['clips']+=$group['clips'];}
    }
    if($other['ms']>0)$out[$otherLabel]=$other;
    if(isset($groups['Not provided']))$out['Not provided']=$groups['Not provided'];
    return $out;
}
function speaker_stats_ring_css(array $groups,int $total): string {
    if($total<=0)return 'background:conic-gradient(#e5e9f2 0% 100%)';
    $palette=['#6857ec','#2db59b','#e5a143','#4c94ed','#e2778a','#a07bde','#4bb7c9','#76889f','#b7bb52','#dd7c49','#457f69','#9f6c85'];
    $parts=[];$position=0.0;$index=0;
    foreach($groups as $label=>$row){
        $next=min(100.0,$position+100.0*(int)$row['ms']/$total);
        $color=$label==='Not provided'?'#c7cedb':$palette[$index++%count($palette)];
        $parts[]=$color.' '.number_format($position,5,'.','').'% '.number_format($next,5,'.','').'%';
        $position=$next;
    }
    // Catch rounding drift and ensure the visual covers the entire accounted duration.
    if($position<99.999)$parts[]='#c7cedb '.number_format($position,5,'.','').'% 100%';
    return 'background:conic-gradient('.implode(',',$parts).')';
}
function speaker_stats_single_chart(string $title,array $allGroups,int $total,int $categoryLimit,string $otherLabel): string {
    $groups=speaker_stats_compact_groups($allGroups,$categoryLimit,$otherLabel);
    $covered=0;
    foreach($allGroups as $name=>$part)if($name!=='Not provided')$covered+=(int)$part['ms'];
    $coverage=$total>0?100*$covered/$total:0.0;
    $description=$title.'; '.speaker_stats_hours($total).' hours in eligible recordings; '.number_format($coverage,1).'% attributed';
    $html='<article class="speaker-card"><div class="speaker-card-head"><h3>'.h($title).'</h3><span>'.number_format($coverage,1).'% identified</span></div>';
    if($total<=0){
        return $html.'<div class="speaker-no-data">No eligible recorded audio yet.</div></article>';
    }
    $html.='<div class="speaker-chart-layout"><div class="speaker-donut" style="'.h(speaker_stats_ring_css($groups,$total)).'" role="img" aria-label="'.h($description).'"><div class="speaker-donut-inner"><strong>'.speaker_stats_hours($total).' h</strong><small>recorded</small></div></div>';
    $colors=['#6857ec','#2db59b','#e5a143','#4c94ed','#e2778a','#a07bde','#4bb7c9','#76889f','#b7bb52','#dd7c49','#457f69','#9f6c85'];
    $html.='<div class="speaker-legend" role="list" aria-label="'.h($title).' recorded duration">';
    $i=0;
    foreach($groups as $name=>$part){
        $color=$name==='Not provided'?'#c7cedb':$colors[$i++%count($colors)];
        $ms=(int)$part['ms'];$percent=$total>0?100*$ms/$total:0;
        $html.='<div class="speaker-legend-item" role="listitem" title="'.h($name.': '.speaker_stats_hours($ms).' hours').'"><span class="speaker-legend-dot" style="background:'.h($color).'"></span><span class="speaker-legend-name">'.h($name).'</span><strong>'.speaker_stats_hours($ms).' h</strong><small>'.number_format($percent,1).'%</small></div>';
    }
    $html.='</div></div>';
    return $html.'</article>';
}
/** Shown only inside the authenticated admin overview. */
function speaker_statistics_panel(array $u): string {
    if(($u['role']??'')!=='admin')return '';
    $totals=speaker_stats_overall($u);
    $html='<section class="panel speaker-panel" aria-labelledby="speaker-title"><div class="panel-head"><div><div class="eyebrow">SPEAKER COVERAGE · RECORDED AUDIO</div><h2 id="speaker-title">Recorded voices by speaker characteristics</h2><p>Breakdown of real, stored, non-duplicate audio by recording duration. Each chart includes unattributed audio as “Not provided”. These are recorded hours, not numbers of participants or final accepted hours.</p></div></div>';
    $html.='<div class="speaker-scope"><span><b>'.number_format($totals['recordings']).'</b> eligible recordings</span><span><b>'.number_format($totals['speakers']).'</b> contributing speakers</span><span><b>'.speaker_stats_hours($totals['ms']).' h</b> recorded duration</span></div>';
    if(!speaker_stats_table_ready()){
        $html.='<div class="notice warning">Speaker demographics have not been imported. All recorded audio is currently unattributed. Import the protected contributor-ID metadata CSV to populate these charts; recording totals will continue updating automatically.</div>';
    }
    $dimensions=[
        ['Gender','gender',6,'Other gender categories'],
        ['First language','first_language',10,'Other languages'],
        ['Age group','age_group',22,'Other age groups'],
        ['District','district',9,'Other districts']
    ];
    $html.='<div class="speaker-stat-grid">';
    foreach($dimensions as [$title,$field,$limit,$other]){
        $groups=speaker_stats_table_ready()?speaker_stats_groups($u,$field):($totals['ms']>0?['Not provided'=>['ms'=>$totals['ms'],'clips'=>$totals['recordings']]]:[]);
        $html.=speaker_stats_single_chart($title,$groups,$totals['ms'],$limit,$other);
    }
    $html.='</div><p class="speaker-footnote">Source: synchronized recording metadata combined by contributor ID with privately imported demographic categories. The charts refresh when production recordings are synchronized. Missing speaker details are not estimated.</p></section>';
    return $html;
}
