<?php
/** Masakhane admin Overview demographics v7, display only. Compatible with PHP 7.2+. */
if (defined('MASAKHANE_DEMOGRAPHICS_V7_BOOTED')) { return; }
define('MASAKHANE_DEMOGRAPHICS_V7_BOOTED', true);
$page = strtolower(trim((string)(isset($_GET['page']) ? $_GET['page'] : 'overview')));
if ($page !== 'overview') { return; }
// Start before the existing dashboard route executes; no changes to QC or session handlers.
ob_start(static function ($html) {
    if (!is_string($html) || $html === '') { return $html; }
    // Only inject scripts on actual Overview output, not API responses / other pages.
    if (stripos($html, 'Recording progress by prompt type') === false &&
        stripos($html, 'SOURCE CLASSIFICATION') === false) { return $html; }
    if (stripos($html, 'overview-demographics-v7.js') !== false) { return $html; }
    $css = '<link rel="stylesheet" href="/dashboard-demographics/overview-demographics-v7.css?v=7.0.0">';
    $js = '<script defer src="/dashboard-demographics/overview-demographics-v7.js?v=7.0.0"></script>';
    if (stripos($html, '</head>') !== false) {
        $html = preg_replace('~</head\s*>~i', $css."\n</head>", $html, 1);
    } else { $html = $css."\n".$html; }
    if (stripos($html, '</body>') !== false) {
        $html = preg_replace('~</body\s*>~i', $js."\n</body>", $html, 1);
    } else { $html .= "\n".$js; }
    return $html;
});
