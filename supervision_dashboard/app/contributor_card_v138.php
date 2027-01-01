<?php
declare(strict_types=1);
/**
 * V138: ID-only contributor information card.
 * Called only after existing contributor_detail_page authorization succeeds.
 * Never exposes names, phone numbers or other private fields.
 */
function msk138_private_metadata_path(): string {
    // Only for isolated CLI tests; never remotely configurable via HTTP.
    if (PHP_SAPI === 'cli' && getenv('MSK138_TEST_METADATA_FILE')) {
        return (string)getenv('MSK138_TEST_METADATA_FILE');
    }
    return '/home/u739872438/masakhane_contributor_metadata_private/contributor_metadata.csv';
}
function msk138_contributor_attributes(string $id): array {
    $out = ['district'=>'Not recorded','first_language'=>'Not recorded'];
    if (!preg_match('/^P[0-9]{4,8}$/D', $id)) return $out;
    $path = msk138_private_metadata_path();
    if (!is_file($path) || !is_readable($path)) return $out;
    $fd = @fopen($path,'rb');
    if ($fd === false) return $out;
    try {
        // Exact expected schema: no alternate spreadsheet/name-based joins.
        if (fgetcsv($fd,0,',','"','') !== ['contributor_id','district','first_language']) return $out;
        $match = null;
        while (($row = fgetcsv($fd,0,',','"','')) !== false) {
            if (count($row) !== 3 || $row[0] !== $id) continue;
            if ($match !== null) return $out; // Duplicate IDs mean ambiguous data.
            $match = $row;
        }
        if ($match !== null) {
            $d = trim($match[1]); $l = trim($match[2]);
            if ($d !== '') $out['district'] = $d;
            if ($l !== '') $out['first_language'] = $l;
        }
        return $out;
    } finally { fclose($fd); }
}
function msk138_contributor_card(string $id): string {
    // MSK_V141_THEME_SAFE_METADATA: inherit the actual card text colour in every theme.
    // Two labelled rows remain visible and readable on narrow mobile viewports.
    $r = msk138_contributor_attributes($id);
    $e = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $rowStyle = 'display:grid;grid-template-columns:max-content minmax(0,1fr);column-gap:8px;align-items:baseline;margin-top:9px;font-size:14px;line-height:1.55;min-width:0';
    $valueStyle = 'color:inherit;min-width:0;overflow-wrap:anywhere;word-break:normal';
    $labelStyle = 'color:inherit;opacity:.75;white-space:nowrap';
    return '<div class="metric-card msk138-contributor-card" role="group" aria-label="Contributor information" style="min-width:0">'
       .'<div class="metric-label">Contributor information</div>'
       .'<div class="msk138-meta-line" style="'.$rowStyle.'">'
       .'<span style="'.$labelStyle.'">District:</span>'
       .'<strong style="'.$valueStyle.'">'.$e($r['district']).'</strong></div>'
       .'<div class="msk138-meta-line" style="'.$rowStyle.'">'
       .'<span style="'.$labelStyle.'">First language:</span>'
       .'<strong style="'.$valueStyle.'">'.$e($r['first_language']).'</strong></div>'
       .'</div>';
}
