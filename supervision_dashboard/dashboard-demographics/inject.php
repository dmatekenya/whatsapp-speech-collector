<?php
/** Full-file deployment helper: generates and validates an updated index.php
 * from the REAL dashboard index.php on Hostinger; refuses uncertain markup.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {http_response_code(404);exit;}
$path = $argv[1] ?? '';
$action = $argv[2] ?? 'install';
if (!is_file($path) || !is_readable($path) || !is_writable($path)) {
    fwrite(STDERR, "Dashboard index.php not accessible/writable.\n");exit(1);
}
$original = file_get_contents($path);
if ($original === false) {exit(1);}
$start = '<!-- MASAKHANE DEMOGRAPHICS START v1 -->';
$end = '<!-- MASAKHANE DEMOGRAPHICS END v1 -->';
$block = $start . "\n" .
    '<link rel="stylesheet" href="/dashboard-demographics/overview-demographics.css?v=3.0.0">' . "\n" .
    '<script defer src="/dashboard-demographics/overview-demographics.js?v=3.0.0"></script>' . "\n" .
    $end . "\n";
$working = $original;
if (strpos($working,$start) !== false) {
    $pattern = '~' . preg_quote($start,'~') . '.*?' . preg_quote($end,'~') . '\s*~s';
    $working = preg_replace($pattern,'',$working,1);
    if ($working === null) {exit(1);}
}
if ($action === 'install') {
    $pos = strripos($working,'</body>');
    if ($pos === false) {
        fwrite(STDERR,"Cannot safely identify closing </body> in index.php. No file modified.\n");
        exit(2);
    }
    $working = substr($working,0,$pos) . $block . substr($working,$pos);
} elseif ($action !== 'uninstall') {
    fwrite(STDERR,"Unknown action.\n");exit(2);
}
$tmp = $path.'.demographics-test-'.getmypid();
if (file_put_contents($tmp,$working,LOCK_EX) === false) {exit(1);}
@chmod($tmp, fileperms($path) & 0777);
$command = escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($tmp).' 2>&1';
exec($command,$out,$status);
if ($status !== 0) {
    unlink($tmp);
    fwrite(STDERR,"Generated dashboard syntax test failed:\n".implode("\n",$out)."\n");
    exit(3);
}
if (!rename($tmp,$path)) {unlink($tmp);fwrite(STDERR,"Cannot replace index.php.\n");exit(4);}
echo "Whole dashboard index.php regenerated and PHP syntax verified.\n";
