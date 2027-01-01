<?php
/**
 * Masakhane production recording provenance boundary — complete V23 replacement.
 *
 * Only IDs positively confirmed by the restricted DigitalOcean main_recordings
 * source may appear in Hostinger production queries. No participant-level,
 * date-level, prompt-type or batch-level assumptions are made.
 *
 * Read-only against both databases. Does not alter the study check system.
 */
declare(strict_types=1);

/** How old the saved recording list may be when a refresh fails. */
const MAIN_SCOPE_MAX_STALE_SECONDS = 6 * 3600;

function main_scope_valid_ids(mixed $value): array {
    if (!is_array($value) || count($value) > 250000) {
        throw new RuntimeException('Invalid recording inventory length');
    }
    $ids=[];
    foreach ($value as $id) {
        if (!is_int($id) || $id < 1) {
            throw new RuntimeException('Invalid recording ID in provenance inventory');
        }
        $ids[$id]=$id;
    }
    ksort($ids, SORT_NUMERIC);
    return array_values($ids);
}

function main_scope_excluded_ids(array $cached, array $authoritativeMain): array {
    $main = array_fill_keys(main_scope_valid_ids($authoritativeMain), true);
    $excluded=[];
    foreach (main_scope_valid_ids($cached) as $id) {
        if (!isset($main[$id])) $excluded[]=$id;
    }
    if (count($excluded)>40000) {
        throw new RuntimeException('Provenance exclusion set exceeds safe SQL limit');
    }
    return $excluded;
}

/** Trusted gateway request; no raw tokens, URLs, or private data in output. */
function main_scope_request(string $path): array {
    $conf=cfg();
    $base=rtrim((string)($conf['api_url']??''),'/');
    $token=(string)($conf['api_token']??'');
    if (!preg_match('~^https://[A-Za-z0-9.:-]+(?:/[^?#]*)?$~D',$base) || strlen($token)<24) {
        throw new RuntimeException('Authorized production source unavailable');
    }
    if (!extension_loaded('curl')) throw new RuntimeException('cURL unavailable');
    $ch=curl_init($base.$path);
    if ($ch===false) throw new RuntimeException('Source connection unavailable');
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>20,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_USERAGENT=>'Masakhane-MainProvenanceBoundary/22'
    ]);
    $body=curl_exec($ch);
    $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($body) || $http!==200 || strlen($body)>2000000) {
        throw new RuntimeException('Main-only provenance endpoint unavailable or invalid');
    }
    try { $data=json_decode($body,true,64,JSON_THROW_ON_ERROR); }
    catch(Throwable) { throw new RuntimeException('Invalid authoritative production response'); }
    if(!is_array($data)) throw new RuntimeException('Invalid production inventory shape');
    return $data;
}

function main_scope_revision(): array {
    $data=main_scope_request('/v1/supervision/revision');
    if (!is_int($data['recordings']??null) || $data['recordings']<0 || $data['recordings']>250000
        || !is_int($data['newest_id']??null) || $data['newest_id']<0
        || !is_string($data['latest_update']??null)) {
        throw new RuntimeException('Production revision incomplete');
    }
    return [ 'count'=>$data['recordings'], 'max_id'=>$data['newest_id'],
             'update'=>$data['latest_update'] ];
}

/**
 * Collect every authorized main-study recording ID from the existing bounded
 * /changes endpoint, with a fixed pagination watermark and revision checks.
 * No extra DO endpoints, DB privileges or Caddy changes are necessary.
 */
function main_scope_fetch_main_ids(): array {
    for ($attempt=0; $attempt<2; $attempt++) {
        $before=main_scope_revision();
        $after='1970-01-01T00:00:00Z';$afterId=0;$until=null;$seen=[];
        $more=true;$valid=true;
        for($page=0; $page<520 && $more; $page++) {
            $args=['after'=>$after,'after_id'=>$afterId,'limit'=>500];
            if($until!==null)$args['until']=$until;
            $payload=main_scope_request('/v1/supervision/changes?'.http_build_query($args,'','&',PHP_QUERY_RFC3986));
            if(!is_array($payload['recordings']??null) || !is_array($payload['cursor']??null)
              || !is_bool($payload['has_more']??null) || !is_string($payload['until']??null)
              || count($payload['recordings'])>500 || count($payload['recordings'])===0 && $payload['has_more']) {
                throw new RuntimeException('Incomplete main-study inventory page');
            }
            if($until===null) $until=$payload['until'];
            if($until!==$payload['until'])throw new RuntimeException('Changing inventory watermark');
            foreach($payload['recordings'] as $rec) {
                $id=$rec['id']??null;
                if(!is_int($id) || $id<1 || isset($seen[$id])) {
                    throw new RuntimeException('Malformed or duplicated main-study ID');
                }
                $seen[$id]=true;
            }
            if(!is_string($payload['cursor']['after']??null)
                || !is_int($payload['cursor']['after_id']??null)
                || $payload['cursor']['after_id']<0) {
                throw new RuntimeException('Invalid main-study cursor');
            }
            $nextAfter=$payload['cursor']['after'];
            $nextId=$payload['cursor']['after_id'];
            if($nextAfter===$after && $nextId===$afterId && $payload['has_more']) {
                throw new RuntimeException('Main-study catalogue cursor did not advance');
            }
            $after=$nextAfter;$afterId=$nextId;$more=$payload['has_more'];
        }
        if($more)throw new RuntimeException('Main-study inventory exceeds supported pagination');
        $afterRevision=main_scope_revision();
        $max=count($seen)?max(array_keys($seen)):0;
        if($before===$afterRevision && count($seen)===$before['count'] && $max===$before['max_id']) {
            $ids=array_keys($seen);
            sort($ids,SORT_NUMERIC);
            return $ids;
        }
        // A recording was added/edited while fetching; retry once, never guess.
    }
    throw new RuntimeException('Production inventory changed during validation');
}

/** Read Hostinger's already-stored ID cache, not name/batch/label metadata. */
function main_scope_cached_ids(): array {
    $cursor=db()->query('SELECT id FROM recordings');
    $ids=[];
    while(($item=$cursor->fetch(PDO::FETCH_NUM))!==false) {
        $id=(int)$item[0];
        if($id<1)throw new RuntimeException('Invalid local recording ID');
        $ids[]=$id;
        if(count($ids)>250000)throw new RuntimeException('Local recording inventory too large');
    }
    return main_scope_valid_ids($ids);
}

/**
 * Cache a POSITIVE allowlist of authoritative main recording IDs. Inserting a
 * new trial row into the Hostinger cache cannot expose it during this TTL;
 * until the source refreshes, *new legitimate main rows* are delayed instead.
 */
function main_study_main_ids(): array {
    static $memo=null;
    if($memo!==null)return $memo;
    $private=dirname(__DIR__).'/private';
    if(!is_dir($private) || is_link($private))throw new RuntimeException('Private cache directory missing');
    $file=$private.'/main_scope_v23_allow.php';
    $lock=$private.'/main_scope_v23_allow.lock';
    $handle=@fopen($lock,'c');
    if(!$handle)throw new RuntimeException('Cannot acquire provenance lock');
    @chmod($lock,0600);
    try {
        if(!flock($handle,LOCK_EX))throw new RuntimeException('Cannot lock provenance inventory');
        $data=null;$stale=null;
        if(is_file($file) && !is_link($file)) {
            $candidate=require $file;
            if(is_array($candidate) && is_int($candidate['generated_at']??null)
                && $candidate['generated_at']<=time()+5
                && $candidate['generated_at']>=time()-MAIN_SCOPE_MAX_STALE_SECONDS
                && is_array($candidate['main_ids']??null)) {
                $known=main_scope_valid_ids($candidate['main_ids']);
                if(count($known)!==($candidate['source_count']??-1)) {
                    throw new RuntimeException('Production allowlist cache incomplete');
                }
                if($candidate['generated_at']>=time()-60)$data=$known;
                else $stale=$known;
                // A refresh failed in the last two minutes: don't make every page load retry it.
                clearstatcache(true,$lock);
                if($stale!==null && filemtime($lock)>time()-120)$data=$stale;
            }
        }
        if($data===null){
            // Clips keep arriving during collection, so a refresh can fail. Keep using the last
            // good list for a while (new clips only appear later) instead of failing the page.
            try { $data=main_scope_fetch_main_ids(); }
            catch(Throwable $e) {
                if($stale===null)throw $e;
                @touch($lock);
                error_log('Main-study list refresh failed; using the last good list: '.$e->getMessage());
                $memo=$stale;
                return $stale;
            }
            $payload='<?php return '.var_export([
                'generated_at'=>time(), 'source_count'=>count($data), 'main_ids'=>$data,
            ],true).";\n";
            $tmp=@tempnam($private,'.scope-v23-');
            if(!$tmp || file_put_contents($tmp,$payload,LOCK_EX)===false){
                if($tmp)@unlink($tmp);
                throw new RuntimeException('Cannot safely cache production provenance');
            }
            @chmod($tmp,0600);
            if(!rename($tmp,$file)){
                @unlink($tmp);throw new RuntimeException('Cannot atomically update provenance');
            }
        }
        $memo=$data;
        flock($handle,LOCK_UN);
        return $data;
    } finally { fclose($handle); }
}

/** Diagnostic compatibility for V13 tools; production never uses a negative list. */
function main_study_trial_ids(): array {
    return main_scope_excluded_ids(main_scope_cached_ids(),main_study_main_ids());
}

/** Efficient positive filtering: 1,2,3,6,8,9 => BETWEEN 1 AND 3 OR id=6 OR BETWEEN 8 AND 9. */
function main_scope_positive_predicate(array $mainIds): string {
    $ids=main_scope_valid_ids($mainIds);
    if(!$ids)return '1=0';
    $ranges=[];$first=$ids[0];$last=$first;
    for($i=1,$n=count($ids);$i<$n;$i++){
        if($ids[$i]===$last+1){$last=$ids[$i];continue;}
        $ranges[]=$first===$last?'id='.$first:'id BETWEEN '.$first.' AND '.$last;
        $first=$last=$ids[$i];
    }
    $ranges[]=$first===$last?'id='.$first:'id BETWEEN '.$first.' AND '.$last;
    if(count($ranges)>5000)throw new RuntimeException('Main-study ID intervals exceed safe SQL size');
    return '('.implode(' OR ',$ranges).')';
}

function main_study_allow_select_sql(string $sql,array $mainIds): string {
    if(!preg_match('/^\s*(?:SELECT|WITH)\b/i',$sql) ||
       !preg_match('/\b(?:FROM|JOIN)\s+`?recordings`?(?=\s|\)|,|;|$)/i',$sql))return $sql;
    $predicate=main_scope_positive_predicate($mainIds);
    $reserved=['WHERE','ON','INNER','LEFT','RIGHT','FULL','OUTER','CROSS','JOIN',
      'GROUP','ORDER','HAVING','LIMIT','OFFSET','UNION','EXCEPT','INTERSECT',
      'FOR','USE','STRAIGHT_JOIN','LOCK','AS'];
    $pat='/\b(FROM|JOIN)\s+`?recordings`?(?=\s|\)|,|;|$)/i';
    return (string)preg_replace_callback($pat,function(array $m)use($sql,$reserved,$predicate){
        $offset=$m[0][1]+strlen($m[0][0]);
        $following=substr($sql,$offset);
        $aliased=false;
        if(preg_match('/^\s+AS\s+([A-Za-z_][A-Za-z0-9_]*)\b/i',$following)){
            $aliased=true;
        } elseif(preg_match('/^\s+([A-Za-z_][A-Za-z0-9_]*)\b/i',$following,$n)){
            $aliased=!in_array(strtoupper($n[1]),$reserved,true);
        }
        return $m[1][0].' (SELECT * FROM recordings WHERE '.$predicate.')'.($aliased?'':' AS recordings');
    },$sql,-1,$count,PREG_OFFSET_CAPTURE);
}

/**
 * Whole-table source replacement for SELECT references only; never modifies
 * DML statements. Compatible with the current V13 bootstrap query() boundary.
 */
function main_study_filter_select_sql(string $sql,array $excluded): string {
    if(!preg_match('/^\s*(?:SELECT|WITH)\b/i',$sql) ||
       !preg_match('/\b(?:FROM|JOIN)\s+`?recordings`?(?=\s|\)|,|;|$)/i',$sql))return $sql;
    $excluded=main_scope_valid_ids($excluded);
    if(!$excluded)return $sql;
    $notIn=implode(',',$excluded);
    $reserved=['WHERE','ON','INNER','LEFT','RIGHT','FULL','OUTER','CROSS','JOIN',
      'GROUP','ORDER','HAVING','LIMIT','OFFSET','UNION','EXCEPT','INTERSECT',
      'FOR','USE','STRAIGHT_JOIN','LOCK','AS'];
    $pat='/\b(FROM|JOIN)\s+`?recordings`?(?=\s|\)|,|;|$)/i';
    return (string)preg_replace_callback($pat,function(array $m)use($sql,$reserved,$notIn){
        $offset=$m[0][1]+strlen($m[0][0]);
        $following=substr($sql,$offset);
        $aliased=false;
        if(preg_match('/^\s+AS\s+([A-Za-z_][A-Za-z0-9_]*)\b/i',$following)){
            $aliased=true;
        } elseif(preg_match('/^\s+([A-Za-z_][A-Za-z0-9_]*)\b/i',$following,$n)){
            $aliased=!in_array(strtoupper($n[1]),$reserved,true);
        }
        return $m[1][0].' (SELECT * FROM recordings WHERE id NOT IN ('.$notIn.'))'.($aliased?'':' AS recordings');
    },$sql,-1,$count,PREG_OFFSET_CAPTURE);
}

function main_study_guard_sql(string $sql): string {
    if(!preg_match('/^\s*(?:SELECT|WITH)\b/i',$sql) ||
       !preg_match('/\b(?:FROM|JOIN)\s+`?recordings`?(?=\s|\)|,|;|$)/i',$sql))return $sql;
    return main_study_allow_select_sql($sql,main_study_main_ids());
}
