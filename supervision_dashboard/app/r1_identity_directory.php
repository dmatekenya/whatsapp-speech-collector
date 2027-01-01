<?php
declare(strict_types=1);
/**
 * Masakhane Picture R1 — role-independent historical identity directory.
 *
 * Stable actor IDs are signed with the EXISTING R1 private signing key, exactly
 * as the signed Hostinger -> DigitalOcean gateway derives them. That key is
 * never included in HTML or stored in the identity registry.
 *
 * Review attribution is independent from present-day picture roles. Historical
 * identities remain available when roles are changed, disabled, or accounts
 * become inactive. A small private snapshot also protects names if an account
 * is subsequently deleted. It contains only opaque actor IDs and names, no
 * authentication details, emails, keys, allocations, or annotation content.
 *
 * No changes are made to DigitalOcean, picture decisions, audit records,
 * assignment slots, label history, or the actual access-control roles.
 */

function pr_r1_identity_valid_registry(mixed $data): array {
    if (!is_array($data)) return [];
    $result = [];
    foreach ($data as $actor => $name) {
        if (count($result) >= 2000) break;
        if (!is_string($actor) || preg_match('/^h-[a-f0-9]{32}$/D', $actor) !== 1) continue;
        if (!is_string($name)) continue;
        $name = trim($name);
        if ($name === '' || strlen($name) > 240 || preg_match('/[\x00-\x1f\x7f]/', $name)) continue;
        $result[$actor] = $name;
    }
    return $result;
}

function pr_r1_identity_read(string $file): array {
    if (!is_file($file) || is_link($file)) return [];
    if (filesize($file) === false || filesize($file) > 512000) return [];
    try {
        $raw = (static function (string $path): mixed { return require $path; })($file);
        return pr_r1_identity_valid_registry($raw);
    } catch (Throwable $error) {
        error_log('Picture R1 identity snapshot unreadable: '.get_class($error));
        return [];
    }
}

/** Persist a full last-known identity directory; never truncate a previous map. */
function pr_r1_identity_persist(array $current): array {
    $private = dirname(__DIR__).'/private';
    $file = $private.'/picture_r1_identity_registry.php';
    $lockFile = $private.'/picture_r1_identity_registry.lock';
    $previous = pr_r1_identity_read($file);
    if (!is_dir($private) || is_link($private) || !is_writable($private) || is_link($file) || is_link($lockFile)) {
        error_log('Picture R1 identity registry directory is not writable or is unsafe');
        return array_replace($previous, $current);
    }
    $lock = @fopen($lockFile, 'c');
    if ($lock === false) {
        error_log('Picture R1 identity registry lock unavailable');
        return array_replace($previous, $current);
    }
    try {
        @chmod($lockFile, 0600);
        if (!flock($lock, LOCK_EX)) return array_replace($previous, $current);
        try {
            // Re-read after locking to avoid losing another request's snapshot.
            $previous = pr_r1_identity_read($file);
            $merged = pr_r1_identity_valid_registry(array_replace($previous, $current));
            if ($merged !== $previous) {
                $tmp = @tempnam($private, '.picture-r1-identity-');
                if ($tmp === false) {
                    error_log('Picture R1 identity snapshot temporary file unavailable');
                    return $merged;
                }
                $content = "<?php\ndeclare(strict_types=1);\nreturn ".var_export($merged, true).";\n";
                try {
                    if (@file_put_contents($tmp, $content, LOCK_EX) !== strlen($content)
                        || !@chmod($tmp, 0600)
                        || !@rename($tmp, $file)) {
                        error_log('Picture R1 identity snapshot could not be saved');
                    }
                } finally {
                    if (is_file($tmp)) @unlink($tmp);
                }
            }
            return $merged;
        } finally {
            flock($lock, LOCK_UN);
        }
    } finally {
        fclose($lock);
    }
}

/**
 * Used only for coordinator and independent-supervisor pages. Annotators never
 * receive the other reviewers' identities (blind review stays independent).
 */
function pr_r1_identity_directory(string $role): array {
    if (!in_array($role, ['coordinator', 'supervisor'], true)) return [];
    $config = pr_r1_config();
    if (!is_array($config) || !is_string($config['shared_secret'] ?? null)) return [];
    $secret = $config['shared_secret'];
    $current = [];
    try {
        // Deliberately NOT filtered by active status or current picture role.
        // Access-control remains separately enforced by pr_member_role().
        $rows = query('SELECT id, display_name FROM supervisors WHERE id > 0 ORDER BY id')->fetchAll();
        if (!is_array($rows)) $rows = [];
        foreach ($rows as $person) {
            if (count($current) >= 2000) break;
            $id = filter_var($person['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $name = trim((string)($person['display_name'] ?? ''));
            if ($id === false || $name === '' || strlen($name) > 240 || preg_match('/[\x00-\x1f\x7f]/', $name)) continue;
            $actor = 'h-'.substr(hash_hmac('sha256', (string)$id, $secret), 0, 32);
            $current[$actor] = $name;
        }
    } catch (Throwable $error) {
        // Historical snapshot still works even if the account directory is down.
        error_log('Picture R1 account name directory unavailable: '.get_class($error));
    }
    $names = pr_r1_identity_persist($current);
    $items = [];
    foreach ($names as $actor => $name) {
        $items[] = ['actor' => $actor, 'name' => $name];
    }
    usort($items, static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['actor'], $b['actor']));
    return $items;
}
