<?php
declare(strict_types=1);
/** Read-only check by default, explicit opt-in to refresh Hostinger QC metadata.
 * Does not update the DigitalOcean database or enable human-review write-back.
 */
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__).'/app/bootstrap.php';
require dirname(__DIR__).'/app/integration.php';
$mode=$argv[1]??'--check';
if(!in_array($mode,['--check','--apply'],true)){fwrite(STDERR,"Usage: php tools/refresh_qc_catalog.php --check|--apply\n");exit(2);}
$required=['qc_tier2','qc_tier3','qc_tier3_reason','qc_final','source_updated_at'];
foreach($required as $col){
 if(!cache_column('recordings',$col)){
  fwrite(STDERR,"MISSING Hostinger cache column: $col\nBack up MySQL and run php tools/upgrade_online.php (local schema only).\n");exit(1);
 }
}
$counts=query("SELECT COUNT(*) AS stored, SUM(qc_tier2 IS NOT NULL) AS tier2, SUM(qc_tier3 IS NOT NULL) AS tier3, SUM(qc_final IS NOT NULL) AS finalqc FROM recordings")->fetch();
echo "Local Hostinger metadata: ".json_encode($counts,JSON_THROW_ON_ERROR)."\n";
echo "Current incremental cursor: ".(setting('tier3_cursor_after','not set'))."\n";
if($mode==='--check'){
 echo "CHECK PASSED. Production and Hostinger metadata unchanged.\n";exit(0);
}
// These three settings are Hostinger-side checkpoints only; no DigitalOcean writes.
// Administrator must confirm MySQL backup before --apply.
$pdo=db();$pdo->beginTransaction();
try {
 set_setting('tier3_cursor_after','1970-01-01T00:00:00Z');
 set_setting('tier3_cursor_id','0');
 set_setting('tier3_sync_until','');
 $pdo->commit();
} catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
echo "Full QC metadata replay requested. Existing recordings and reviews were not deleted.\n";
echo "Run php cron/sync.php or use Sync now after the new DigitalOcean gateway is deployed.\n";
