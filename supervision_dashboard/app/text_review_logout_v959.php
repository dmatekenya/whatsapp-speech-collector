<?php
declare(strict_types=1);
/** Release this authenticated browser's unfinished PRIMARY claim on explicit logout.
 * Uses the existing signed heartbeat path with release=true. Does not expose
 * secrets or access other accounts' sessions. No new database schema required.
 */
function sqm_v959_release_on_logout(?array $user): void {
    try {
        if (!is_array($user) || (int)($user['id'] ?? 0) <= 0) return;
        $actorId = (int)$user['id'];
        if ((int)($_SESSION['tr_v95_actor'] ?? 0) !== $actorId) return;
        $worker = $_SESSION['tr_v95_worker'] ?? null;
        if (!is_string($worker) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $worker)) return;
        $configFile = dirname(__DIR__).'/private/text_review_config.php';
        if (!is_file($configFile) || is_link($configFile)) return;
        $config = require $configFile;
        if (!is_array($config) || empty($config['enabled']) || ($config['api_base'] ?? '') !== 'https://bot.zazoai.com') return;
        $key = $config['signing_key'] ?? null;
        if (!is_string($key) || strlen($key) < 48 || !function_exists('curl_init')) return;
        $path = '/v1/text-review/parallel/heartbeat';
        $role = ($user['role'] ?? '') === 'admin' ? 'coordinator' : 'supervisor';
        $body = json_encode(['worker_session_id' => $worker, 'release' => true], JSON_THROW_ON_ERROR);
        $timestamp = (string)time();
        $signed = implode("\n", ['POST',$path,hash('sha256',$body),(string)$actorId,$role,$timestamp]);
        $signature = hash_hmac('sha256',$signed,$key);
        $request = curl_init('https://bot.zazoai.com'.$path);
        if ($request === false) return;
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json', 'Content-Type: application/json',
                'X-Text-Actor: '.$actorId, 'X-Text-Role: '.$role,
                'X-Text-Timestamp: '.$timestamp,'X-Text-Signature: '.$signature,
            ],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($request);
        $status = (int)curl_getinfo($request, CURLINFO_RESPONSE_CODE);
        curl_close($request);
        $confirmed = $response !== false && $status === 200 ? json_decode($response, true) : null;
        if (!is_array($confirmed) || !isset($confirmed['released']) || !is_int($confirmed['released'])) {
            // Release is best-effort, and reservations still expire naturally.
            // Never log credentials, query text, HTTP bodies or signatures.
            error_log('Masakhane logout release deferred: text review API did not confirm session release');
        }
    } catch (Throwable $e) {
        // Logout must succeed even during an API outage. No sensitive log data.
        error_log('Masakhane logout release deferred: remote service unavailable');
    }
}
