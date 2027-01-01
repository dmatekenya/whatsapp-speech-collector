<?php
/** Bootstrap for Masakhane admin Overview demographics v6. Never writes QC or database data. */
if (defined('MASAKHANE_DEMOGRAPHICS_V6_BOOTED')) { return; }
define('MASAKHANE_DEMOGRAPHICS_V6_BOOTED', true);
$masakhanePage = strtolower(trim((string)($_GET['page'] ?? 'overview')));
if ($masakhanePage !== 'overview') { return; }

// Buffer the already-rendered Overview HTML. This works even if app/pages.php
// assembles the view as a PHP string, and does not modify that source file.
ob_start(static function ($html) {
    if (!is_string($html) || $html === '') { return $html; }
    if (stripos($html, '<html') === false && stripos($html, '<body') === false) { return $html; }
    $css = '<link rel="stylesheet" href="/dashboard-demographics/overview-demographics-v6.css?v=6.0.1">';
    $js = '<script defer src="/dashboard-demographics/overview-demographics-v6.js?v=6.0.1"></script>';
    if (stripos($html, 'overview-demographics-v6.js') !== false) { return $html; }
    if (stripos($html, '</head>') !== false) {
        $html = preg_replace('~</head\s*>~i', $css.'\n</head>', $html, 1) ?? $html;
    } else {
        $html = $css.$html;
    }
    if (stripos($html, '</body>') !== false) {
        $html = preg_replace('~</body\s*>~i', $js.'\n</body>', $html, 1) ?? $html;
    } else {
        $html .= $js;
    }
    return $html;
});
