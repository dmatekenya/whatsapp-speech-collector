<?php
declare(strict_types=1);
/** Masakhane V33 authentication guard; never serves unauthenticated data. */
if (!function_exists('sqmLoginKeyV33')) {
    function sqmLoginKeyV33(string $kind, string $value): string {
        return hash('sha256', 'MASAKHANE_LOGIN_V33:' . $kind . ':' . $value);
    }
    function sqmLoginThrottleV33(string $key): ?array {
        $v = query('SELECT attempts,locked_until,window_started FROM login_attempts WHERE ip_digest=?', [$key])->fetch();
        return $v ?: null;
    }
    function sqmLoginIsLockedV33(?array $row): bool {
        return $row !== null && !empty($row['locked_until']) && strtotime((string)$row['locked_until'] . ' UTC') > time();
    }
    function sqmLoginFailureV33(string $key, int $limit): void {
        $old = sqmLoginThrottleV33($key);
        if (sqmLoginIsLockedV33($old)) return; // failed attempts must not extend a lock indefinitely
        $windowStart = $old && !empty($old['window_started']) ? strtotime((string)$old['window_started'] . ' UTC') : false;
        $current = $windowStart !== false && $windowStart > time()-900 ? (int)$old['attempts'] + 1 : 1;
        $lockUntil = $current >= $limit ? gmdate('Y-m-d H:i:s', time()+900) : null;
        query('INSERT INTO login_attempts(ip_digest,attempts,window_started,locked_until) VALUES (?,?,UTC_TIMESTAMP(),?) ' .
              'ON DUPLICATE KEY UPDATE attempts=VALUES(attempts),window_started=IF(?=1,UTC_TIMESTAMP(),window_started),locked_until=VALUES(locked_until)',
              [$key,$current,$lockUntil,$current]);
    }
    function sqmHandleLoginV33(): void {
        $email = strtolower(trim((string)($_POST['email'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        $accountKey = sqmLoginKeyV33('account', $email);
        $ipKey = sqmLoginKeyV33('ip', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $blocked = sqmLoginIsLockedV33(sqmLoginThrottleV33($accountKey)) || sqmLoginIsLockedV33(sqmLoginThrottleV33($ipKey));
        $row = null;
        if (!$blocked && filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 254) {
            // Strictly unique email checks; do not log a password or distinguish invalid users publicly.
            $rows = query('SELECT * FROM supervisors WHERE LOWER(email)=? AND active=1 LIMIT 2', [$email])->fetchAll();
            if (count($rows) === 1) $row = $rows[0];
        }
        if (!$blocked && $row && is_string($row['password_hash'] ?? null) && password_verify($pass, $row['password_hash'])) {
            query('DELETE FROM login_attempts WHERE ip_digest IN (?,?)', [$accountKey,$ipKey]);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$row['id'];
            $_SESSION['pwd_fp'] = hash('sha256', (string)$row['password_hash']);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            query('UPDATE supervisors SET last_login_at=UTC_TIMESTAMP() WHERE id=?', [$row['id']]);
            audit('login','supervisor',(string)$row['id']);
            redirect(sqm_v79_landing_user($row));
        }
        if (!$blocked) {
            // Per-account guard prevents shared-office/mobile IPs from blocking unrelated staff.
            sqmLoginFailureV33($accountKey, 6);
            // Higher-volume per-IP protection against spraying without a six-attempt shared-NAT lock.
            sqmLoginFailureV33($ipKey, 80);
        }
        notify('error', 'Login unsuccessful. Check credentials or try again later.');
    }
}
