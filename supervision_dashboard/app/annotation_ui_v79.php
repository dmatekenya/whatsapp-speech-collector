<?php
declare(strict_types=1);
/**
 * Masakhane V79 unified annotation navigation and task deadlines.
 * No database/schema or DigitalOcean changes. Only explicit permissions confer access.
 */
function sqm_v79_annotation_tasks(array $user): array {
    $tasks = [];
    if (($user['role'] ?? '') === 'admin') return ['picture','sentence','conversation_starter'];
    if (($user['role'] ?? '') !== 'supervisor') return $tasks;
    // Picture reviewers and primary text annotators have distinct role stores.
    if (function_exists('pr_member_role') && pr_member_role($user) === 'annotator') $tasks[] = 'picture';
    if (function_exists('tr_nav_permissions')) {
        $p = tr_nav_permissions($user);
        if (!empty($p['sentence']) && empty($p['qc_only'])) $tasks[] = 'sentence';
        if (!empty($p['starter']) && empty($p['qc_only'])) $tasks[] = 'conversation_starter';
    }
    return $tasks;
}
function sqm_v79_annotation_only(array $user): bool {
    return ($user['role'] ?? '') !== 'admin'
        && ($user['role'] ?? '') === 'supervisor'
        && count(sqm_v79_annotation_tasks($user)) > 0;
}
function sqm_v79_landing_user(array $user): string {
    return sqm_v79_annotation_only($user) ? 'prompt_annotations' : 'overview';
}
function sqm_v79_deadline_file(): string {
    return dirname(__DIR__) . '/private/annotation_deadlines_v79.php';
}
function sqm_v79_read_deadlines(): array {
    $path = sqm_v79_deadline_file();
    if (!is_file($path) || is_link($path) || filesize($path) > 8192) return [];
    try {
        $data = require $path;
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['deadlines'] ?? null)) return [];
        $out = [];
        foreach (['picture','sentence','conversation_starter'] as $task) {
            $value = $data['deadlines'][$task] ?? null;
            if ($value === null) continue;
            if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:00\+02:00$/', $value)) continue;
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
            if ($dt && $dt->format('Y-m-d\TH:i:sP') === $value) $out[$task] = $value;
        }
        return $out;
    } catch (Throwable $e) {
        error_log('Masakhane V79 task deadline configuration could not be read');
        return [];
    }
}
function sqm_v79_format_deadline_input(?string $iso): string {
    if (!$iso) return '';
    try { return (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Africa/Blantyre'))->format('Y-m-d\TH:i'); }
    catch (Throwable $e) { return ''; }
}
function sqm_v79_parse_deadline(string $raw): ?string {
    if ($raw === '') return null;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $raw)) throw new InvalidArgumentException('Use a valid date and time.');
    $zone = new DateTimeZone('Africa/Blantyre');
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $raw, $zone);
    if (!$dt || $dt->format('Y-m-d\TH:i') !== $raw || (int)$dt->format('Y') < 2026 || (int)$dt->format('Y') > 2100)
        throw new InvalidArgumentException('Use a valid Malawi-local deadline between 2026 and 2100.');
    return $dt->format('Y-m-d\TH:i:sP');
}
function sqm_v79_save_deadlines(array $values, array $user): void {
    if (($user['role'] ?? '') !== 'admin') throw new DomainException('Administrator access required');
    $dir = dirname(sqm_v79_deadline_file());
    if (!is_dir($dir) || is_link($dir)) throw new RuntimeException('Private application directory not available');
    $path = sqm_v79_deadline_file();
    if (file_exists($path) && (!is_file($path) || is_link($path))) throw new RuntimeException('Unsafe task deadline configuration path');
    $out = ['version'=>1, 'updated_at'=>gmdate('c'), 'updated_by'=>(int)($user['id']??0), 'deadlines'=>$values];
    $json = "<?php\nreturn " . var_export($out, true) . ";\n";
    $temp = tempnam($dir, '.annotation-v79-');
    if ($temp === false) throw new RuntimeException('Could not create private temporary file');
    try {
        if (file_put_contents($temp, $json, LOCK_EX) !== strlen($json) || !chmod($temp, 0600) || !rename($temp, $path))
            throw new RuntimeException('Could not save task deadlines');
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}
function sqm_v79_deadline_labels(): array {
    return ['picture'=>'Pictures', 'sentence'=>'Sentences', 'conversation_starter'=>'Conversation starters'];
}
/** Header badge is shown only to task-assigned annotation users. */
function sqm_v79_header_countdown(array $user): string {
    $tasks = sqm_v79_annotation_tasks($user);
    if (!$tasks || !sqm_v79_annotation_only($user)) return '';
    $deadlines = sqm_v79_read_deadlines();
    $labels = sqm_v79_deadline_labels();
    $rows = '';
    foreach ($tasks as $task) {
        $when = $deadlines[$task] ?? '';
        $rows .= '<li class="sqm79-countdown-item" data-sqm79-task="'.h($task).'" data-sqm79-until="'.h($when).'">'
               .'<span>'.h($labels[$task]).'</span><strong data-sqm79-clock>'.($when ? 'Calculating…' : 'Not scheduled').'</strong></li>';
    }
    return '<details class="sqm79-countdown" data-sqm79-countdown data-sqm79-server-ms="'.(int)round(microtime(true)*1000).'">'
         .'<summary aria-label="View annotation task deadlines"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>'
         .'<span class="sqm79-countdown-summary"><small data-sqm79-title>Task deadline</small><strong data-sqm79-main>Not scheduled</strong></span>'
         .'<span class="sqm79-countdown-arrow" aria-hidden="true">⌄</span></summary>'
         .'<div class="sqm79-countdown-panel"><div class="sqm79-countdown-heading">Your annotation deadlines <small>Malawi time (CAT)</small></div><ul>'.$rows.'</ul></div></details>';
}
/** Only authenticated administrators can edit the deadline configuration. */
function sqm_v79_deadline_admin_page(array $user): never {
    if (($user['role'] ?? '') !== 'admin') { http_response_code(403); exit('Administrator access required'); }
    $error = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            check_csrf();
            $values = [];
            foreach (sqm_v79_deadline_labels() as $task=>$label) {
                $raw = (string)($_POST['deadline_'.$task] ?? '');
                $values[$task] = sqm_v79_parse_deadline(trim($raw));
            }
            sqm_v79_save_deadlines($values, $user);
            notify('success', 'Annotation deadlines updated successfully.');
            redirect('annotation_deadlines');
        } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
        catch (Throwable $e) { error_log('Masakhane V79 task deadline save failed: '.get_class($e)); $error = 'Could not save deadlines. Check private folder permissions.'; }
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { http_response_code(405); exit('Method not allowed'); }
    $stored = sqm_v79_read_deadlines();
    $body = page_top('Annotation task deadlines', 'Set a separate completion date for Pictures, Sentences and Conversation Starters.', 'PROMPT ANNOTATION · ADMINISTRATION');
    $body .= '<section class="panel sqm79-deadline-admin"><div class="panel-head"><div><h2>Task completion dates</h2><p>Deadline countdowns are shown only to users assigned to each annotation type. Clearing a date removes its countdown.</p></div></div>';
    if ($error !== '') $body .= '<div class="sqm79-deadline-error" role="alert">'.h($error).'</div>';
    $body .= '<form method="post" action="'.h(linkto('annotation_deadlines')).'">'.csrf_input().'<div class="sqm79-deadline-grid">';
    foreach (sqm_v79_deadline_labels() as $task=>$label) {
        $value = isset($_POST['deadline_'.$task]) ? (string)$_POST['deadline_'.$task] : sqm_v79_format_deadline_input($stored[$task]??null);
        $body .= '<label for="deadline-'.h($task).'">'.h($label).'<span>Completion date and time · Africa/Blantyre</span><input id="deadline-'.h($task).'" type="datetime-local" name="deadline_'.h($task).'" value="'.h($value).'" step="60"></label>';
    }
    $body .= '</div><div class="sqm79-admin-actions"><p>Deadlines do not stop an annotator from working or delete assignments. They are progress reminders only.</p><button class="btn primary" type="submit">Save all task deadlines</button></div></form></section>';
    app_layout('annotation_deadlines', 'Annotation task deadlines', $body, $user);
    exit;
}
