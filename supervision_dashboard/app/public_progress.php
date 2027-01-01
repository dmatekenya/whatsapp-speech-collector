<?php
declare(strict_types=1);
/** Publishes aggregate-only project progress. No direct public DB/gateway access. */
function public_progress_payload(): array {
    if(!function_exists('prompt_chart_data'))require_once __DIR__.'/pages.php';
    if(!function_exists('speaker_stats_groups'))require_once __DIR__.'/speaker_stats.php';
    $admin=['role'=>'admin','id'=>0];
    $prompt=prompt_chart_data($admin);
    $keys=[
        'sentence'=>'Reading sentences',
        'image'=>'Pictures',
        'free_speech'=>'Free speech',
        'conversation_starter'=>'Conversation starter'
    ];
    $promptOutput=[];
    $recorded=0;
    foreach($keys as $key=>$label){
        $d=$prompt[$key]??[];
        $duration=max(0,(int)($d['recorded_ms']??0));$recorded+=$duration;
        $promptOutput[]=['name'=>$label,'duration_ms'=>$duration,'usable_ms'=>max(0,(int)($d['accepted_ms']??0)),'recordings'=>max(0,(int)($d['recordings']??0))];
    }
    $unclassified=max(0,(int)($prompt['unclassified']['recorded_ms']??0));
    $recorded+=$unclassified;
    $verified=setting('qc_final_available','0')==='1';
    $usable=$verified?max(0,(int)setting('usable_ms','0')):null;
    $totals=speaker_stats_overall($admin);
    $categoryOutput=[];
    $ready=speaker_stats_table_ready();
    $minimumSpeakers=5;
    foreach(['gender','first_language','age_group','district'] as $field){
        // Privacy threshold for the public site: do not reveal labels tied to
        // fewer than 5 different speakers; pool their duration instead.
        $groups=[];
        if($ready){
            $q="SELECT COALESCE(NULLIF(TRIM(d.$field),''),'Not provided') AS category,COALESCE(SUM(r.duration_ms),0) AS duration_ms,COUNT(DISTINCT r.participant_id) AS speakers ".
              'FROM recordings r LEFT JOIN speaker_demographics d ON d.participant_id=r.participant_id '.
              "WHERE r.file_status='stored' AND r.is_test=0 AND r.duplicate_of IS NULL AND r.duration_ms>0 GROUP BY category ORDER BY duration_ms DESC";
            $groups=query($q)->fetchAll();
        }
        $included=[];$withheld=0;$missing=0;
        foreach($groups as $g){
            $name=trim((string)$g['category']);$ms=max(0,(int)$g['duration_ms']);
            if($name==='Not provided'){$missing+=$ms;continue;}
            if((int)$g['speakers']<$minimumSpeakers){$withheld+=$ms;continue;}
            $included[]=['name'=>mbcut($name,100),'duration_ms'=>$ms];
        }
        if(!$ready)$missing=(int)$totals['ms'];
        if($withheld>0)$included[]=['name'=>'Other / withheld','duration_ms'=>$withheld];
        if($missing>0)$included[]=['name'=>'Not provided','duration_ms'=>$missing];
        // Cap public cardinality and retain exact duration sum.
        usort($included,static fn($a,$b)=>$b['duration_ms']<=>$a['duration_ms']);
        if(count($included)>18){
            $overflow=array_slice($included,17);$included=array_slice($included,0,17);
            $included[]=['name'=>'Other categories','duration_ms'=>array_sum(array_column($overflow,'duration_ms'))];
        }
        $categoryOutput[$field]=$included;
    }
    $synced=sync_timestamp();
    $snapshot=[
        'version'=>1,
        'generated_at'=>gmdate('c'),
        'synced_at'=>$synced?gmdate('c',strtotime($synced.' UTC')):null,
        'target_hours'=>APP_TARGET_HOURS,
        'recorded_ms'=>$recorded,
        'usable_ms'=>$usable,
        'qc_verified'=>$verified,
        'unclassified_ms'=>$unclassified,
        'recordings'=>(int)$totals['recordings'],
        'prompt_types'=>$promptOutput,
        'speaker_dimensions'=>$categoryOutput,
        'demographics_available'=>$ready,
        'privacy_rule'=>'Categories representing fewer than five unique speakers are withheld from the public breakdown.'
    ];
    return $snapshot;
}
function publish_public_progress(): void {
    // Only locally generated aggregate JSON is written to the protected area.
    $private=realpath(dirname(__DIR__).'/private');
    if($private===false||!is_dir($private))throw new RuntimeException('Private directory unavailable');
    $destination=$private.'/public_progress.json';
    if(is_link($destination))throw new RuntimeException('Refusing symlink output');
    $payload=public_progress_payload();
    $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if(strlen($json)>80000)throw new RuntimeException('Public aggregate is unexpectedly large');
    $tmp=tempnam($private,'.public-progress-');
    if($tmp===false)throw new RuntimeException('Cannot create snapshot file');
    try {
        chmod($tmp,0600);
        if(file_put_contents($tmp,$json,LOCK_EX)===false)throw new RuntimeException('Cannot write snapshot');
        if(!rename($tmp,$destination))throw new RuntimeException('Cannot publish snapshot');
        chmod($destination,0600);
    }finally{if(is_file($tmp))@unlink($tmp);}
}
/** Never let publication failure interrupt legitimate production synchronization. */
function publish_public_progress_safe(): void {
    try{publish_public_progress();}
    catch(Throwable $e){error_log('Speech public progress publication failed: '.get_class($e).' (check permissions and schema)');}
}
