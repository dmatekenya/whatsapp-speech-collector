<?php
declare(strict_types=1);
/** Local Hostinger feature switch only. Does not grant database permissions or change recordings. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$mode = $argv[1] ?? '--status';
if (!in_array($mode, ['--status','--enable','--disable'], true)) {
    fwrite(STDERR, "Usage: php tools/toggle_qc_writeback.php --status|--enable|--disable\n"); exit(2);
}
$private = realpath(__DIR__.'/../private');
if ($private === false || !is_file($private.'/config.php') || !is_file($private.'/.htaccess')) {
    fwrite(STDERR, "Protected configuration missing; no changes made.\n"); exit(2);
}
$dest = $private.'/qc_writeback_state.php';
if (is_link($dest)) { fwrite(STDERR, "Refusing symlink destination.\n"); exit(2); }
if ($mode === '--status') {
    require __DIR__.'/../app/bootstrap.php';
    require __DIR__.'/../app/integration.php';
    require __DIR__.'/../app/reviews.php';
    $enabled = production_write_configured();
    echo "Hostinger human-review switch: ".($enabled ? 'enabled locally' : 'disabled')."\n";
    echo "Authenticated production endpoint: ".official_write_status()."\n";
    exit($enabled && official_write_status()==='ready' ? 0 : 2);
}
if ($mode === '--enable') {
    // Require a private review credential and configured metadata gateway first.
    $tokenFile = $private.'/qc_review_token.php';
    if (!is_file($tokenFile) || is_link($tokenFile)) { fwrite(STDERR, "Install private review token first.\n"); exit(3); }
    $token = require $tokenFile;
    if (!is_string($token) || !preg_match('/^[0-9a-f]{96}$/D', $token)) { fwrite(STDERR, "Review token invalid.\n"); exit(3); }
    $config = require $private.'/config.php';
    if (!is_array($config) || empty($config['api_url']) || empty($config['api_token'])) { fwrite(STDERR, "Metadata gateway not configured.\n"); exit(3); }
}
$old = is_file($dest) ? file_get_contents($dest) : null;
if ($old === false) { fwrite(STDERR, "Cannot inspect previous activation state.\n"); exit(3); }
$contents = "<?php\ndeclare(strict_types=1);\nreturn ".($mode==='--enable'?'true':'false').";\n";
$temp = tempnam($private,'.qc-toggle-');
if ($temp === false || file_put_contents($temp,$contents,LOCK_EX)===false || !chmod($temp,0600) || !rename($temp,$dest)) {
    if ($temp !== false) @unlink($temp);
    fwrite(STDERR,"Unable to update protected activation state.\n");exit(3);
}
if ($mode === '--disable') { echo "Hostinger QC write-back disabled. No production decision changed.\n"; exit(0); }
require __DIR__.'/../app/bootstrap.php';
require __DIR__.'/../app/integration.php';
require __DIR__.'/../app/reviews.php';
try {
    $status=official_write_status();
    if ($status !== 'ready') throw new RuntimeException("Production write-status is not ready (".$status.")");
    echo "PASS: Hostinger enabled, independent DigitalOcean write-status verified READY.\n";
} catch(Throwable $e) {
    // Fail closed; rollback feature switch atomically.
    $rollback=$old??"<?php\ndeclare(strict_types=1);\nreturn false;\n";
    $t=tempnam($private,'.qc-toggle-');
    if($t===false || file_put_contents($t,$rollback,LOCK_EX)===false || !chmod($t,0600) || !rename($t,$dest)) {
        fwrite(STDERR,"CRITICAL: cannot restore previous state; manually run --disable.\n");exit(5);
    }
    fwrite(STDERR,"Activation rejected; previous switch restored: ".$e->getMessage()."\n");
    exit(4);
}
