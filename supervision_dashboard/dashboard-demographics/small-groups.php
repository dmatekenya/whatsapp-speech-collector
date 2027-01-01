<?php
declare(strict_types=1);
/** Protected category-only small-group report; never exposed to public API. */
require_once dirname(__DIR__) . '/app/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store, no-cache, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Vary: Cookie');
function respond(int $status, array $body): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') respond(405, ['status'=>'method_not_allowed']);
$user = viewer();
if (!$user) respond(401, ['status'=>'authentication_required']);
if (($user['role'] ?? '') !== 'admin') respond(403, ['status'=>'access_denied']);
$field = $_GET['dimension'] ?? '';
if (!is_string($field) || !in_array($field, ['gender','first_language','age_group','district'], true)) {
    respond(400, ['status'=>'invalid_dimension']);
}
$path = dirname(__DIR__) . '/private/admin_demographics.json';
if (!is_file($path) || is_link($path) || !is_readable($path) || filesize($path) > 100000) {
    respond(503, ['status'=>'awaiting_private_snapshot']);
}
try {
    $document = json_decode((string)file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    $generated = strtotime((string)($document['generated_at'] ?? ''));
    if (($document['version'] ?? null) !== 1 || $generated === false
        || $generated > time()+300 || $generated < time()-1200) {
        throw new RuntimeException('Stale or invalid snapshot');
    }
    $total = $document['eligible_ms'] ?? null;
    $groups = $document['private_dimensions'][$field] ?? null;
    if (!is_int($total) || $total < 0 || !is_array($groups) || count($groups) > 100) {
        throw new RuntimeException('Invalid aggregate');
    }
    $selected = [];
    $ms = 0;
    $people = 0;
    foreach ($groups as $r) {
        if (!is_array($r) || !is_string($r['name'] ?? null)
            || !is_int($r['duration_ms'] ?? null) || $r['duration_ms'] < 0
            || !is_int($r['contributors'] ?? null) || $r['contributors'] < 1) {
            throw new RuntimeException('Invalid group row');
        }
        if ($r['contributors'] >= 3) continue;
        $selected[] = $r;
        $ms += $r['duration_ms'];
        $people += $r['contributors'];
    }
    usort($selected, static function($a,$b) { return $b['duration_ms'] <=> $a['duration_ms']; });
    respond(200, [
        'status'=>'live', 'dimension'=>$field, 'generated_at'=>$document['generated_at'],
        'total_ms'=>$total, 'other_ms'=>$ms, 'other_contributors'=>$people,
        'subgroups'=>$selected,
    ]);
} catch (Throwable $e) {
    error_log('Masakhane restricted demographics rejected: '.get_class($e));
    respond(503, ['status'=>'restricted_snapshot_unavailable']);
}
