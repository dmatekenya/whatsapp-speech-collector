<?php
declare(strict_types=1);
/**
 * Show the droplet's review queue (review_items) to supervisors, in place of the 10% sample.
 *
 * Runs on Hostinger from the git clone; tools/load-review-queue.sh sends it the open items.
 *   php load_review_items.php SITE_DIR            dry run: says what would change, writes nothing
 *   php load_review_items.php SITE_DIR --apply    add the items (safe to repeat; only adds new ones)
 *   php load_review_items.php SITE_DIR --restore  switch supervisors back to the previous sample
 *
 * The dashboard already lets supervisors open only the clips in its active sample. This adds a
 * second sample holding the review queue and makes it the active one. The old sample, reviews
 * and accounts are not changed. All of a speaker's clips go to one supervisor.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const OURS = 'review_items_batch_id';
const PREVIOUS = 'review_items_previous_batch_id';
const ACTIVE = 'qc_sample_batch_v1470';
const REVIEWERS = 'qc_sample_tier3_reviewers_v1471';

function stop(string $why): never { fwrite(STDERR, "STOP: $why Nothing was changed.\n"); exit(1); }

$site = rtrim($argv[1] ?? '', '/');
$mode = $argv[2] ?? '--dry-run';
if (!is_file("$site/private/config.php") || !in_array($mode, ['--dry-run', '--apply', '--restore'], true)) {
    stop('usage: load_review_items.php SITE_DIR [--dry-run|--apply|--restore].');
}
$c = require "$site/private/config.php";
$db = new PDO(
    'mysql:host='.$c['db_host'].';port='.(int)($c['db_port'] ?? 3306).';dbname='.$c['db_name'].';charset=utf8mb4',
    $c['db_user'], $c['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);
$run = static function (string $sql, array $args = []) use ($db): PDOStatement { $s = $db->prepare($sql); $s->execute($args); return $s; };
$get = static fn(string $key): ?string => ($v = $run('SELECT setting_value FROM app_settings WHERE setting_key=?', [$key])->fetchColumn()) === false ? null : (string)$v;
$set = static fn(string $key, string $value) => $run('INSERT INTO app_settings(setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)', [$key, $value]);

// Same lock as the dashboard's own sampling page.
if ((int)$run("SELECT GET_LOCK('masakhane_v1470_sampling',10)")->fetchColumn() !== 1) stop('the sampling page is busy; try again.');

$active = (int)$get(ACTIVE);
$ours = (int)$get(OURS);
echo "Active sample now: ", $active ?: 'none', $ours && $active === $ours ? ' (the review queue)' : '', "\n";

// =======
// RESTORE
// =======
if ($mode === '--restore') {
    if (!$ours || $active !== $ours) stop('the review queue is not the active sample.');
    $previous = (string)(int)$get(PREVIOUS);
    $set(ACTIVE, $previous);
    echo "Supervisors are back on sample ", $previous === '0' ? 'none' : $previous, ". Decisions already made are kept.\n";
    exit;
}

// ======================
// CHECK THE TABLE LAYOUT
// ======================
$batchColumns = ['sample_percent', 'pool_count', 'sample_count', 'contributor_count', 'random_seed', 'pool_digest', 'created_by', 'created_at'];
$itemColumns = ['batch_id', 'recording_id', 'participant_id', 'supervisor_id', 'assigned_at'];
foreach (['qc_sample_batches_v1470' => $batchColumns, 'qc_sample_items_v1470' => $itemColumns] as $table => $wanted) {
    $columns = $run('SELECT COLUMN_NAME n, IS_NULLABLE nullable, COLUMN_DEFAULT d, EXTRA x FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?', [$table])->fetchAll();
    if ($missing = array_diff($wanted, array_column($columns, 'n'))) stop("$table lacks ".implode(', ', $missing).'.');
    foreach ($columns as $col) {
        if (!in_array($col['n'], $wanted, true) && $col['nullable'] === 'NO' && $col['d'] === null && !str_contains($col['x'], 'auto_increment')) {
            stop("$table has a required column this tool doesn't know: {$col['n']}.");
        }
    }
}

// ========================
// READ THE DROPLET'S ITEMS
// ========================
if (fgetcsv(STDIN, 0, ',', '"', '') !== ['recording_id', 'participant_id', 'priority', 'rules']) stop('unexpected input from the droplet.');
$items = [];
$complete = false;
while (($row = fgetcsv(STDIN, 0, ',', '"', '')) !== false) {
    if ($row[0] === 'END') { $complete = (int)$row[1] === count($items); break; }
    if (count($row) !== 4 || !ctype_digit($row[0]) || !preg_match('/^P[0-9]{4,8}$/D', $row[1])) stop('bad row from the droplet.');
    $items[(int)$row[0]] = ['pid' => $row[1], 'priority' => (int)$row[2], 'rules' => $row[3]];
}
if (!$complete) stop('the list from the droplet is incomplete.');
if (!$items) stop('the droplet has no open review items.');

// =================
// KEEP USABLE CLIPS
// =================
$already = $ours ? array_fill_keys($run('SELECT recording_id FROM qc_sample_items_v1470 WHERE batch_id=?', [$ours])->fetchAll(PDO::FETCH_COLUMN), true) : [];
$local = [];
foreach ($run('SELECT id, participant_id, qc_tier3, (file_status=\'stored\' AND is_test=0 AND duplicate_of IS NULL AND duration_ms>0 AND qc_status IN (\'accepted\',\'needs_review\')) ok FROM recordings') as $r) $local[(int)$r['id']] = $r;
$skipped = ['not on the dashboard yet' => 0, 'already reviewed' => 0, 'not reviewable on the dashboard' => 0];
$new = [];
foreach ($items as $id => $item) {
    if (isset($already[$id])) continue;
    $r = $local[$id] ?? null;
    if ($r === null) $skipped['not on the dashboard yet']++;
    elseif ($r['participant_id'] !== $item['pid']) stop("recording $id belongs to different speakers on the two servers.");
    elseif ($r['qc_tier3'] !== null) $skipped['already reviewed']++;
    elseif (!$r['ok']) $skipped['not reviewable on the dashboard']++;
    else $new[$id] = $item;
}

// ==========
// ALLOCATION
// ==========
$names = [];
foreach ($run("SELECT id, display_name FROM supervisors WHERE role='supervisor' AND active=1 ORDER BY id") as $s) $names[(int)$s['id']] = $s['display_name'];
$approved = json_decode($get(REVIEWERS) ?? '[]', true);
$load = [];
foreach (is_array($approved) ? $approved : [] as $id) if (isset($names[$id])) $load[$id] = 0;
if (!$load) stop('no approved reviewers. Tick them under "Sampling & allocations" first.');

$owner = [];
if ($ours) {
    foreach ($run('SELECT si.participant_id p, si.supervisor_id s, SUM(r.qc_tier3 IS NULL) waiting FROM qc_sample_items_v1470 si JOIN recordings r ON r.id=si.recording_id WHERE si.batch_id=? GROUP BY si.participant_id, si.supervisor_id', [$ours]) as $r) {
        if (!isset($load[(int)$r['s']])) continue;
        $owner[$r['p']] = (int)$r['s'];
        $load[(int)$r['s']] += (int)$r['waiting'];
    }
}
$bySpeaker = [];
foreach ($new as $id => $item) $bySpeaker[$item['pid']][] = $id;
uasort($bySpeaker, static fn($a, $b) => count($b) <=> count($a));
foreach ($bySpeaker as $pid => $ids) {
    if (!isset($owner[$pid])) $owner[$pid] = array_keys($load, min($load), true)[0];
    $load[$owner[$pid]] += count($ids);
}

// ======
// REPORT
// ======
echo "Open items on the droplet: ", count($items), " clips\n";
echo "Already in the dashboard queue: ", count(array_intersect_key($items, $already)), "\n";
foreach ($skipped as $why => $n) if ($n) echo "Skipped, $why: $n\n";
echo "To add: ", count($new), " clips from ", count($bySpeaker), " speakers\n";
foreach ($load as $id => $n) echo "  {$names[$id]}: $n clips waiting\n";
if ($mode === '--dry-run') { echo "Dry run. Nothing was changed.\n"; exit; }
if (!$new && $ours && $active === $ours) { echo "Nothing to add.\n"; exit; }
if (!$new && !$ours) stop('there are no clips to add.');

// =====
// WRITE
// =====
$db->beginTransaction();
try {
    if (!$ours) {
        $run('INSERT INTO qc_sample_batches_v1470(sample_percent,pool_count,sample_count,contributor_count,random_seed,pool_digest,created_by,created_at) SELECT 10,?,0,0,?,?,MIN(id),UTC_TIMESTAMP() FROM supervisors WHERE role=\'admin\' AND active=1',
            [count($local), bin2hex(random_bytes(16)), hash('sha256', 'review_items')]);
        $ours = (int)$db->lastInsertId();
        if ($ours <= 0) throw new RuntimeException('no new sample id');
        // The page's "restore previous allocations" button reads this copy, so it must come along.
        $run('INSERT INTO qc_sample_old_assignments_v1470(batch_id,supervisor_id,participant_id,assigned_at) SELECT ?,supervisor_id,participant_id,assigned_at FROM qc_sample_old_assignments_v1470 WHERE batch_id=?', [$ours, $active]);
        $set(OURS, (string)$ours);
    }
    $insert = $db->prepare('INSERT INTO qc_sample_items_v1470(batch_id,recording_id,participant_id,supervisor_id,assigned_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
    foreach ($new as $id => $item) $insert->execute([$ours, $id, $item['pid'], $owner[$item['pid']]]);
    $run('UPDATE qc_sample_batches_v1470 SET pool_count=?, sample_count=(SELECT COUNT(*) FROM qc_sample_items_v1470 WHERE batch_id=?), contributor_count=(SELECT COUNT(DISTINCT participant_id) FROM qc_sample_items_v1470 WHERE batch_id=?) WHERE id=?', [count($local), $ours, $ours, $ours]);
    if ($active !== $ours) { $set(PREVIOUS, (string)$active); $set(ACTIVE, (string)$ours); }
    $run('INSERT INTO audit_log(actor_id,action,subject_type,subject_id,details) VALUES (NULL,?,?,?,?)', ['review_items_loaded', 'batch', (string)$ours, count($new).' clips added']);
    $db->commit();
} catch (Throwable $e) {
    $db->rollBack();
    stop('the database refused the change ('.$e->getMessage().').');
}
echo "Done. Supervisors now see the review queue (sample $ours).\n";
