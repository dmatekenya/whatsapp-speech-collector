<?php
/**
 * Masakhane V4 verified and provisional recording taxonomy.
 * Both states originate from a recording-to-original-prompt match; provisional
 * means an annotator's usable label still awaits independent supervisor review.
 * No values are inferred from recording type, and no DB writes occur here.
 */
declare(strict_types=1);

function rpt_mapping_path(): string {
    return dirname(__DIR__,3).'/masakhane_recording_prompt_taxonomy.csv';
}

function rpt_pretty(string $code): string {
    return ucwords(str_replace(['_', '-'],' ',$code));
}

/** Parse the entire CSV first; a malformed snapshot must not partly publish. */
function rpt_read_mapping(string $path): array {
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Private taxonomy mapping missing');
    $size = filesize($path);
    if ($size === false || $size > 15_000_000) throw new RuntimeException('Mapping file size invalid');
    $fp = fopen($path,'rb');
    if ($fp === false) throw new RuntimeException('Mapping unreadable');
    $map = [];
    try {
        $head = fgetcsv($fp, 0, ',', '"', '');
        if (!is_array($head)) throw new RuntimeException('Mapping header missing');
        $head = array_map(static fn($v)=>trim((string)$v),$head);
        if (isset($head[0])) $head[0] = ltrim($head[0],"\xef\xbb\xbf");
        $legacy = ['recording_id','main_domain','topic'];
        $latest = ['recording_id','main_domain','topic','classification_status'];
        if ($head !== $legacy && $head !== $latest)
            throw new RuntimeException('Unexpected mapping columns');
        $v4 = ($head === $latest);
        $count = 0;
        while (($values = fgetcsv($fp,0,',','"','')) !== false) {
            if ($values === [null]) continue;
            if (count($values) !== count($head)) throw new RuntimeException('Incomplete mapping CSV row');
            $row = array_combine($head,$values);
            if (!is_array($row)) throw new RuntimeException('Malformed CSV row');
            $idraw = trim((string)$row['recording_id']);
            if (!preg_match('/^[1-9][0-9]{0,9}$/D',$idraw)) throw new RuntimeException('Invalid recording ID');
            $id = (int)$idraw;
            if (array_key_exists($id,$map)) throw new RuntimeException('Duplicate recording ID');
            $domain = trim((string)$row['main_domain']);
            $topic = trim((string)$row['topic']);
            if (!preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,120}$/D',$domain)
                || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]{0,120}$/D',$topic))
                throw new RuntimeException('Invalid domain or topic');
            $status = $v4 ? trim((string)$row['classification_status']) : 'verified';
            if (!in_array($status,['verified','pending_verification'],true))
                throw new RuntimeException('Invalid classification status');
            $map[$id] = [
                'domain'=>$domain,'topic'=>$topic,'status'=>$status,
                'domain_label'=>rpt_pretty($domain),'topic_label'=>rpt_pretty($topic)
            ];
            $count++;
            if ($count > 50000) throw new RuntimeException('Too many mapping rows');
        }
    } finally {
        fclose($fp);
    }
    return $map;
}

function rpt_map(): array {
    static $map = null;
    if ($map !== null) return $map;
    try { $map = rpt_read_mapping(rpt_mapping_path()); }
    catch (Throwable $exc) {
        error_log('Masakhane recording classification unavailable: '.get_class($exc));
        $map = [];
    }
    return $map;
}

function rpt_label_for_id(int $id): array {
    return rpt_map()[$id] ?? [
      'domain'=>'','topic'=>'','status'=>'unclassified',
      'domain_label'=>'Not classified','topic_label'=>'Not classified'
    ];
}

function rpt_label_for_recording(int $id, ?string $promptType): array {
    $label=rpt_label_for_id($id);
    if ($label['domain'] !== '' && $label['topic'] !== '') return $label;
    $type = strtolower(trim((string)$promptType));
    if ($type==='free_speech') {
        $label['status']='not_applicable';
        $label['domain_label']='Not applicable';$label['topic_label']='Not applicable';
    } elseif ($type==='' || $type==='unclassified') {
        $label['status']='no_prompt';
        $label['domain_label']='No assigned prompt';$label['topic_label']='No assigned prompt';
    }
    return $label;
}

function rpt_catalog(): array {
    $out=[];
    foreach (rpt_map() as $row) {
        $d=$row['domain'];$t=$row['topic'];
        if (!isset($out[$d])) $out[$d]=['label'=>$row['domain_label'],'topics'=>[]];
        if (!isset($out[$d]['topics'][$t])) $out[$d]['topics'][$t]=$row['topic_label'];
    }
    uasort($out,static fn($a,$b)=>strcasecmp($a['label'],$b['label']));
    foreach ($out as &$group) asort($group['topics'],SORT_NATURAL|SORT_FLAG_CASE);
    unset($group);
    return $out;
}

function rpt_id_predicate(array $ids, bool $exclude=false): string {
    if (!$ids) return $exclude ? '' : ' AND 1=0';
    $ids=array_values(array_unique(array_map('intval',$ids)));
    foreach ($ids as $id) if ($id<1) throw new RuntimeException('Invalid filter ID');
    $sql=[];
    foreach (array_chunk($ids,500) as $chunk) {
        $sql[]='r.id '.($exclude?'NOT IN':'IN').' ('.implode(',',$chunk).')';
    }
    return ' AND ('.implode($exclude?' AND ':' OR ',$sql).')';
}

/** Retains the existing user-specific scope_sql filter in the calling page. */
function rpt_filter_sql(string $domain,string $topic,string $classification=''): string {
    if ($domain==='' && $topic!=='') return ' AND 1=0';
    $valid=['','verified','pending_verification','unclassified','not_applicable','no_prompt'];
    if (!in_array($classification,$valid,true)) return ' AND 1=0';
    $map=rpt_map();
    if ($classification==='not_applicable') {
        if ($domain!==''||$topic!=='') return ' AND 1=0';
        return " AND LOWER(COALESCE(r.prompt_type,''))='free_speech'";
    }
    if ($classification==='no_prompt') {
        if ($domain!==''||$topic!=='') return ' AND 1=0';
        return " AND (r.prompt_type IS NULL OR LOWER(r.prompt_type)='unclassified')";
    }
    if ($classification==='unclassified') {
        if ($domain!==''||$topic!=='') return ' AND 1=0';
        return " AND LOWER(COALESCE(r.prompt_type,'')) IN ('sentence','conversation_starter','image')"
          .rpt_id_predicate(array_keys($map),true);
    }
    if ($domain==='' && $classification==='') return '';
    $ids=[];
    foreach ($map as $id=>$r) {
        if ($domain!=='' && ($r['domain']!==$domain || ($topic!=='' && $r['topic']!==$topic))) continue;
        if ($classification!=='' && $r['status']!==$classification) continue;
        $ids[]=$id;
    }
    return rpt_id_predicate($ids);
}

function rpt_filter_fields(string $domain,string $topic): string {
    $catalog=rpt_catalog();
    $out='<label>Main domain<select name="domain" id="rpt-domain"><option value="">All main domains</option>';
    foreach ($catalog as $key=>$entry) $out.='<option value="'.h((string)$key).'"'.($key===$domain?' selected':'').'>'.h($entry['label']).'</option>';
    $out.='</select></label><label>Topic<select name="topic" id="rpt-topic"><option value="">All topics</option>';
    foreach ($catalog as $key=>$entry) foreach ($entry['topics'] as $t=>$label)
        $out.='<option data-parent="'.h((string)$key).'" value="'.h((string)$t).'"'.($key===$domain && (string)$t===$topic?' selected':'').'>'.h($label).'</option>';
    return $out.'</select></label>';
}
function rpt_filter_script(): string {
    return '<script>(function(){"use strict";var d=document.getElementById("rpt-domain"),t=document.getElementById("rpt-topic");if(!d||!t)return;function change(){for(var i=1;i<t.options.length;i++){var o=t.options[i],ok=!!d.value&&o.dataset.parent===d.value;o.hidden=!ok;o.disabled=!ok;}var s=t.selectedOptions[0];if(!d.value||(s&&s.disabled))t.value="";t.disabled=!d.value;}d.addEventListener("change",change);change();})();</script>';
}
function rpt_styles(): string {
    return '<style>.rpt-summary{font-size:12px;color:var(--text-muted,#667085);margin:8px 0 13px}.rpt-summary b{color:inherit}.rpt-text{display:block}</style>';
}
/** Only display the classified value. Review state stays in the private mapping. */
function rpt_display_cell(array $row,string $field): string {
    $label=(string)($row[$field.'_label']??'Not classified');
    return '<span class="rpt-text">'.h($label).'</span>';
}
function rpt_status_caption(array $row): string {
    if($row['status']==='verified')return 'Approved prompt annotation';
    if($row['status']==='pending_verification')return 'Provisional annotator label — awaiting supervisor verification';
    if($row['status']==='not_applicable')return 'Free speech without assigned classification';
    if($row['status']==='no_prompt')return 'No assigned prompt';
    return 'No reliable annotation-to-recording link';
}
function rpt_summary_html(): string {
    $counts=['verified'=>0,'pending_verification'=>0];
    foreach(rpt_map() as $r)$counts[$r['status']]++;
    $mtime=@filemtime(rpt_mapping_path());
    $when=$mtime!==false?' · Mapping updated '.gmdate('d M Y, H:i',$mtime).' UTC':'';
    $available=$counts['verified']+$counts['pending_verification'];
    return '<p class="rpt-summary"><b>Prompt classifications:</b> '.number_format($available)
      .' recording labels available. Unmatched prompts remain unclassified'.h($when).'.</p>';
}
