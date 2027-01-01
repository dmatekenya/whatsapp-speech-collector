<?php
declare(strict_types=1);
/**
 * CLI-only, id-only speaker demographic import. No private names, numbers,
 * dates of birth, or raw ages are stored in the dashboard.
 */
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
function speaker_import_usage(): never {
    fwrite(STDERR,"Usage:\n php tools/import_speaker_demographics.php --check /absolute/path/file.csv\n php tools/import_speaker_demographics.php --apply /absolute/path/file.csv\n php tools/import_speaker_demographics.php --status\n");
    exit(2);
}
function speaker_import_clean(?string $raw,int $limit): ?string {
    $str=trim((string)$raw);
    if($str==='' || in_array(strtolower($str),['na','n/a','none','unknown','not provided','null','-'],true))return null;
    if(strlen($str)>$limit || preg_match('/[\x00-\x1f\x7f]/',$str))throw new RuntimeException('Invalid category value (length or control character)');
    return $str;
}
function speaker_import_gender(?string $raw): ?string {
    $v=speaker_import_clean($raw,60);if($v===null)return null;
    return match(strtolower($v)){'m','male'=>'Male','f','female'=>'Female','non-binary','nonbinary'=>'Non-binary','other'=>'Other',default=>$v};
}
function speaker_import_age(?string $raw,bool $rawAge): ?string {
    $v=speaker_import_clean($raw,60);if($v===null)return null;
    if(!$rawAge)return $v;
    if(!ctype_digit($v)||(int)$v>120)throw new RuntimeException('Age must be a whole number from 0 to 120');
    $age=(int)$v;
    if($age<4)return 'Under 4';
    if($age<=9)return '4–9';
    if($age>=80)return '80+';
    $lower=(int)(10+5*floor(($age-10)/5));
    return $lower.'–'.($lower+4);
}
function speaker_import_read(string $path): array {
    $real=realpath($path);
    if($real===false||!is_file($real)||!is_readable($real))throw new RuntimeException('CSV file not found or unreadable');
    $webroot=realpath(dirname(__DIR__));
    // Never stage raw contributor metadata in a publicly served directory.
    if($webroot && str_starts_with($real,$webroot.DIRECTORY_SEPARATOR))throw new RuntimeException('CSV must be stored OUTSIDE the public dashboard directory');
    $publicRoot=$webroot?realpath(dirname($webroot)):false;
    if($publicRoot && str_starts_with($real,$publicRoot.DIRECTORY_SEPARATOR))throw new RuntimeException('CSV must be stored OUTSIDE public_html (including the public website)');
    if(filesize($real)>2097152)throw new RuntimeException('CSV file exceeds 2 MB limit');
    $fp=fopen($real,'rb');if(!$fp)throw new RuntimeException('Cannot open the input file');
    try {
        $header=fgetcsv($fp,0,',','"','\\');
        if(!is_array($header))throw new RuntimeException('Missing CSV header');
        $aliases=['participant_id'=>'participant_id','contributor_id'=>'participant_id','gender'=>'gender','sex'=>'gender','first_language'=>'first_language','first language'=>'first_language','primary_language'=>'first_language','age_group'=>'age_group','age group'=>'age_group','age'=>'age','district'=>'district'];
        $mapping=[];$seen=[];
        foreach($header as $i=>$title){
            $name=strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '',(string)$title)));
            if(!isset($aliases[$name]))throw new RuntimeException('Unexpected CSV column: '.$name.'. Only demographic categories and contributor ID are permitted');
            $key=$aliases[$name];if(isset($seen[$key]))throw new RuntimeException('Duplicate CSV field');
            $seen[$key]=true;$mapping[$key]=$i;
        }
        foreach(['participant_id','gender','first_language','district'] as $required)if(!isset($mapping[$required]))throw new RuntimeException('Missing CSV column: '.$required);
        if(isset($mapping['age'])===isset($mapping['age_group']))throw new RuntimeException('Supply exactly one age or age_group column');
        $rows=[];$n=1;
        while(($cells=fgetcsv($fp,0,',','"','\\'))!==false){
            $n++;
            if(count($cells)===1 && trim((string)$cells[0])==='')continue;
            if(count($cells)!==count($header))throw new RuntimeException('CSV row '.$n.' has an incorrect number of columns');
            $id=trim((string)$cells[$mapping['participant_id']]);
            if(!preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$id))throw new RuntimeException('Invalid contributor ID at CSV row '.$n);
            if(isset($rows[$id]))throw new RuntimeException('Duplicate contributor ID at CSV row '.$n);
            $ageField=isset($mapping['age'])?'age':'age_group';
            $rows[$id]=[
                $id,
                speaker_import_gender((string)$cells[$mapping['gender']]),
                speaker_import_clean((string)$cells[$mapping['first_language']],120),
                speaker_import_age((string)$cells[$mapping[$ageField]],$ageField==='age'),
                speaker_import_clean((string)$cells[$mapping['district']],100)
            ];
            if(count($rows)>30000)throw new RuntimeException('CSV contains more than 30000 speaker IDs');
        }
        return $rows;
    }finally{fclose($fp);}
}
function speaker_import_schema(): void {
    query("CREATE TABLE IF NOT EXISTS speaker_demographics (
        participant_id VARCHAR(80) NOT NULL PRIMARY KEY,
        gender VARCHAR(60) NULL,
        first_language VARCHAR(120) NULL,
        age_group VARCHAR(60) NULL,
        district VARCHAR(100) NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}
try {
    $mode=$argv[1]??'';
    if($mode==='--status'){
        if(count($argv)!==2)speaker_import_usage();
        $table=(int)query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='speaker_demographics'")->fetchColumn();
        if(!$table){echo "Demographic table: not initialized. No imported metadata.\n";exit(0);}
        $row=query("SELECT COUNT(*) AS total, SUM(gender IS NOT NULL) AS gender, SUM(first_language IS NOT NULL) AS first_language, SUM(age_group IS NOT NULL) AS age_group, SUM(district IS NOT NULL) AS district FROM speaker_demographics")->fetch();
        foreach($row as $k=>$v)echo $k.': '.(int)$v."\n";
        exit(0);
    }
    if(!in_array($mode,['--check','--apply'],true)||count($argv)!==3)speaker_import_usage();
    $rows=speaker_import_read((string)$argv[2]);
    echo 'Validated '.count($rows)." contributor ID(s); no private identities or raw ages stored.\n";
    if($mode==='--check'){echo "CHECK PASSED. No database changes.\n";exit(0);}
    if(!count($rows))throw new RuntimeException('No data rows; refusing an empty import');
    speaker_import_schema();
    $db=db();$db->beginTransaction();
    try {
        $statement=$db->prepare('INSERT INTO speaker_demographics(participant_id,gender,first_language,age_group,district) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE gender=VALUES(gender),first_language=VALUES(first_language),age_group=VALUES(age_group),district=VALUES(district)');
        foreach($rows as $row)$statement->execute($row);
        $db->commit();
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    echo 'APPLIED: '.count($rows)." contributor demographic records merged by ID. Existing recording and QC rows untouched.\n";
    echo "The Overview charts will reflect this mapping on the next page refresh and subsequent recording syncs.\n";
}catch(Throwable $error){fwrite(STDERR,'FAILED: '.$error->getMessage()."\n");exit(1);}
