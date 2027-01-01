<?php
declare(strict_types=1);
/**
 * V137: authorized contributor district and first language, exact participant-ID match.
 * This file is included only by the already-authorized contributor_detail_page().
 * No names, phones, age, sex, bank or contact fields are imported or rendered.
 */
function msk137_metadata_file(): string {
    // Unit-test override is accepted only by PHP CLI, never by the hosted web application.
    if (PHP_SAPI === 'cli' && getenv('MSK137_TEST_METADATA_FILE')) return (string)getenv('MSK137_TEST_METADATA_FILE');
    // Private storage outside the public website.
    return '/home/u739872438/masakhane_contributor_metadata_private/contributor_metadata.csv';
}
function msk137_contributor_metadata(string $pid): array {
    $result = ['district' => null, 'first_language' => null, 'state' => 'not_linked'];
    if (!preg_match('/^P[0-9]{4,8}$/D', $pid)) return $result;
    $file = msk137_metadata_file();
    if (!is_file($file) || !is_readable($file)) {
        $result['state'] = 'not_synced';
        return $result;
    }
    $handle = @fopen($file, 'rb');
    if ($handle === false) { $result['state'] = 'not_synced'; return $result; }
    try {
        $header = fgetcsv($handle, 0, ',', '"', '');
        if ($header !== ['contributor_id', 'district', 'first_language']) {
            $result['state'] = 'not_synced';
            return $result;
        }
        $found = false;
        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if (count($row) !== 3 || trim($row[0]) !== $pid) continue;
            if ($found) { // Corrupt/ambiguous mapping must never select an arbitrary match.
                return ['district'=>null, 'first_language'=>null, 'state'=>'invalid_mapping'];
            }
            $found = true;
            $result['district'] = trim($row[1]) !== '' ? trim($row[1]) : null;
            $result['first_language'] = trim($row[2]) !== '' ? trim($row[2]) : null;
            $result['state'] = 'linked';
        }
        return $result;
    } finally {
        fclose($handle);
    }
}
function msk137_profile_tabs(string $pid, string $active): string {
    $recordings = htmlspecialchars((string)linkto('contributor', ['id'=>$pid]), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $information = htmlspecialchars((string)linkto('contributor', ['id'=>$pid,'contributor_tab'=>'information']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $links = [
        ['recordings', 'Recordings & QC', $recordings],
        ['information', 'Contributor information', $information],
    ];
    $out = '<nav aria-label="Contributor details" class="msk137-tabs" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:18px 0 20px">';
    foreach ($links as [$key,$label,$href]) {
        $selected = $active === $key;
        $style = $selected
            ? 'background:#573bd1;color:#fff;border:1px solid #573bd1;'
            : 'background:#fff;color:#173a43;border:1px solid #c8d6dc;';
        $out .= '<a href="'.$href.'"'.($selected ? ' aria-current="page"' : '').' style="display:inline-block;padding:11px 17px;border-radius:9px;text-decoration:none;font-weight:650;'.$style.'">'.htmlspecialchars($label,ENT_QUOTES,'UTF-8').'</a>';
    }
    return $out.'</nav>';
}
function msk137_profile_panel(string $pid): string {
    $record = msk137_contributor_metadata($pid);
    $district = $record['district'] ?? 'Not recorded';
    $language = $record['first_language'] ?? 'Not recorded';
    $escape = static function($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
    $notice = '';
    if ($record['state'] === 'not_synced') {
        $notice = '<p style="margin:12px 0;color:#925f12">Contributor metadata has not been synchronized from the registered participant source.</p>';
    } elseif ($record['state'] === 'not_linked') {
        $notice = '<p style="margin:12px 0;color:#925f12">No exact registered participant-ID metadata match is available for this contributor.</p>';
    } elseif ($record['state'] === 'invalid_mapping') {
        $notice = '<p style="margin:12px 0;color:#925f12">The metadata mapping requires administrator verification.</p>';
    }
    return '<section class="panel" id="contributor-information"><h2>Contributor information</h2>'
      .'<p class="muted">District and first language from the authorized participant register.</p>'
      .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:16px;margin:18px 0">'
      .'<div style="background:#f7f8fc;border:1px solid #e1e6ef;border-radius:12px;padding:18px"><div class="tiny">District</div><strong style="display:block;font-size:21px;margin-top:8px">'.$escape($district).'</strong></div>'
      .'<div style="background:#f7f8fc;border:1px solid #e1e6ef;border-radius:12px;padding:18px"><div class="tiny">First language</div><strong style="display:block;font-size:21px;margin-top:8px">'.$escape($language).'</strong></div>'
      .'</div>'.$notice
      .'<p class="tiny">Matched by contributor ID only. Private names and telephone numbers are not shown.</p></section>';
}
