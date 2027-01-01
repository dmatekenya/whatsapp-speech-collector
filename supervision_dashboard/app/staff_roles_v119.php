<?php
declare(strict_types=1);
/** Masakhane V119: complete administrator team/role directory and password recovery.
 * Loaded by the authenticated dashboard router, after bootstrap. No raw IDs from cookies trusted.
 */
if (!function_exists('require_admin') || !function_exists('db') || !function_exists('check_csrf')) { http_response_code(404); exit; }

function staff119_escape(mixed $x): string { return htmlspecialchars((string)($x ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function staff119_config_path(): string {
    // Site lives at <account-home>/domains/zazoai.com/public_html/masakhane/app.
    // Resolve from the installed source path, not the web process HOME setting.
    $home = dirname(__DIR__, 5);
    return $home . '/masakhane_workforce_private/config.php';
}
function staff119_workforce_cfg(): array {
    $file = staff119_config_path();
    if (!is_file($file) || is_link($file)) throw new RuntimeException('Workforce configuration is missing or unsafe.');
    $v = require $file;
    if (!is_array($v) || !is_array($v['hr_portal_ids'] ?? null)) throw new RuntimeException('Workforce HR configuration invalid.');
    return $v;
}
function staff119_hr_ids(): array {
    // No payroll settings on the server: nobody is HR. Supervisors must still be able to work.
    if (!file_exists(staff119_config_path())) return [];
    return array_values(array_unique(array_map('intval', staff119_workforce_cfg()['hr_portal_ids'])));
}
function staff119_role_override(int $id): ?string {
    $st = db()->prepare('SELECT staff_role FROM staff119_roles WHERE user_id=?');
    $st->execute([$id]);
    $r = $st->fetchColumn();
    return $r === false ? null : (string)$r;
}
function staff119_infer_role(int $id): string {
    // Read old annotation rosters; never grant access based only on the inferred label.
    try {
        $s = db()->prepare('SELECT prompt_role FROM prompt_review_members WHERE supervisor_id=? AND enabled=1');
        $s->execute([$id]);
        $p = $s->fetchColumn();
        if ($p === 'supervisor') return 'supervisor';
        if ($p === 'annotator') return 'annotator';
    } catch (Throwable) { /* Optional table. */ }
    $private = dirname(__DIR__) . '/private/text_review_roles.php';
    if (is_file($private) && !is_link($private)) {
        try {
            $r = require $private;
            if (is_array($r)) {
                $entry = $r[(string)$id] ?? null;
                if ($entry === 'supervisor' || (is_array($entry) && ($entry['supervisor'] ?? false) === true)) return 'supervisor';
                if (in_array($entry, ['annotator', 'reviewer'], true)) return 'annotator';
                if (is_array($entry) && (($entry['sentence'] ?? false) === true || ($entry['starter'] ?? false) === true)) return 'annotator';
            }
        } catch (Throwable) { /* Failed inference does not imply permissions. */ }
    }
    return 'supervisor';
}
function staff119_role(array $user): string {
    if (($user['role'] ?? '') === 'admin') return 'admin';
    $id = (int)($user['id'] ?? 0);
    $override = staff119_role_override($id);
    if ($override !== null) return $override;
    if (in_array($id, staff119_hr_ids(), true)) return 'hr';
    return staff119_infer_role($id);
}
function staff119_enforced_role(array $user): ?string {
    if (($user['role'] ?? '') === 'admin') return 'admin';
    $v = staff119_role_override((int)$user['id']);
    if ($v !== null) return $v;
    return in_array((int)$user['id'], staff119_hr_ids(), true) ? 'hr' : null;
}
function staff119_pending(int $id): bool {
    $st = db()->prepare('SELECT 1 FROM staff119_password_required WHERE user_id=?');
    $st->execute([$id]);return (bool)$st->fetchColumn();
}
function staff119_guard(string $page, array $user): void {
    if (staff119_pending((int)$user['id']) && !in_array($page, ['staff119_change_password','logout','avatar'], true)) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { http_response_code(403); exit('First change your temporary password.'); }
        redirect('staff119_change_password');
    }
    $role = staff119_enforced_role($user);
    if ($role === 'hr') {
        $allow = ['staff119_change_password','profile','avatar','logout','change_password','update_profile','profile_photo','remove_profile_photo'];
        if (!in_array($page, $allow, true)) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { http_response_code(403); exit('HR users cannot perform supervision actions.'); }
            header('Location: /workforce/', true, 303); exit;
        }
    }
    if ($role === 'annotator') {
        $allow = ['staff119_change_password','profile','avatar','logout','change_password','update_profile','profile_photo','remove_profile_photo','prompt_review','prompt_media','text_review','prompt_annotations'];
        if (!in_array($page, $allow, true)) {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { http_response_code(403); exit('Annotators cannot perform supervision actions.'); }
            redirect('prompt_annotations');
        }
    }
}
function staff119_reauth(array $admin): void {
    $password = (string)($_POST['admin_password'] ?? '');
    $st = db()->prepare('SELECT password_hash FROM supervisors WHERE id=? AND role=\'admin\' AND active=1');
    $st->execute([(int)$admin['id']]);
    $hash = $st->fetchColumn();
    if (!is_string($hash) || !password_verify($password, $hash)) throw new DomainException('Administrator password verification failed. No change made.');
}
function staff119_locked_config_update(array $ids): array {
    $file = staff119_config_path();
    $old = staff119_workforce_cfg();
    $ids = array_values(array_unique(array_filter(array_map('intval',$ids), static fn(int $n): bool => $n > 0)));
    sort($ids, SORT_NUMERIC);
    $dir = dirname($file);
    $backupDir = $dir.'/backups';
    if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) throw new RuntimeException('Could not create protected config backup folder.');
    chmod($backupDir,0700);
    $backup = $backupDir.'/staff119_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(4)).'.php';
    if (!copy($file, $backup)) throw new RuntimeException('Could not back up Workforce configuration.');
    chmod($backup,0600);
    $old['hr_portal_ids'] = $ids;
    $tmp = tempnam($dir, '.staff119_');
    if ($tmp === false) throw new RuntimeException('Could not stage private configuration.');
    try {
        chmod($tmp,0600);
        $text = "<?php\nreturn ".var_export($old,true).";\n";
        if (file_put_contents($tmp,$text,LOCK_EX) !== strlen($text)) throw new RuntimeException('Private config write failed.');
        if (!hash_equals(hash('sha256',json_encode($ids)),hash('sha256',json_encode(array_map('intval',(require $tmp)['hr_portal_ids']))))) throw new RuntimeException('Config verification failed.');
        if (!rename($tmp,$file)) throw new RuntimeException('Could not publish Workforce config.');
        chmod($file,0600);
        return [$backup, $file];
    } finally { if (is_file($tmp)) @unlink($tmp); }
}
function staff119_temp_password(): string {
    $letters='abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $password='';
    for ($i=0; $i<24; $i++) $password.=$letters[random_int(0,strlen($letters)-1)];
    return $password;
}
function staff119_lookup(int $id): array {
    $s = db()->prepare('SELECT id,display_name,email,role,active,password_hash FROM supervisors WHERE id=? FOR UPDATE');
    $s->execute([$id]);
    $user = $s->fetch(PDO::FETCH_ASSOC);
    if (!$user) throw new DomainException('Account not found.');
    return $user;
}
function staff119_set_hr(int $id, bool $enabled): ?string {
    $ids = staff119_hr_ids();
    $new = array_values(array_filter($ids,static fn(int $n):bool=>$n!==$id));
    if ($enabled) $new[]=$id;
    sort($new);
    if ($new === $ids) return null;
    [$backup] = staff119_locked_config_update($new);
    return $backup;
}
function staff119_audit(int $actor,string $operation,int $target,string $info=''): void {
    $s=db()->prepare('INSERT INTO audit_log(actor_id,action,subject_type,subject_id,details) VALUES (?,?,?,?,?)');
    $s->execute([$actor,$operation,'account',(string)$target,substr($info,0,240)]);
}
function staff119_post(string $page,array $user): never {
    if ($page === 'staff119_change_password') {
        check_csrf();
        $old=(string)($_POST['old_password']??'');
        $new=(string)($_POST['new_password']??'');
        $confirm=(string)($_POST['confirm_password']??'');
        if (strlen($new)<14 || strlen($new)>128 || !hash_equals($new,$confirm)) { notify('error','New password must be 14–128 characters and match confirmation.');redirect($page); }
        $pdo=db();$pdo->beginTransaction();
        try {
            $target=staff119_lookup((int)$user['id']);
            if (!password_verify($old,$target['password_hash']) || password_verify($new,$target['password_hash'])) throw new DomainException('Current password is incorrect or new password is unchanged.');
            $hash=password_hash($new,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
            $st=$pdo->prepare('UPDATE supervisors SET password_hash=? WHERE id=?');$st->execute([$hash,(int)$user['id']]);
            $st=$pdo->prepare('DELETE FROM staff119_password_required WHERE user_id=?');$st->execute([(int)$user['id']]);
            staff119_audit((int)$user['id'],'staff119_password_changed',(int)$user['id']);
            $pdo->commit();
            $_SESSION['pwd_fp']=hash('sha256',$hash);session_regenerate_id(true);
            notify('success','Password changed successfully. Other sessions were signed out.');
            if(staff119_role($user)==='hr'){header('Location: /workforce/',true,303);exit;}
            redirect('profile');
        } catch (Throwable $e) {if($pdo->inTransaction())$pdo->rollBack();notify('error',$e instanceof DomainException?$e->getMessage():'Password update failed; no change made.');redirect($page);}
    }
    require_admin();check_csrf();
    try { staff119_reauth($user); }
    catch (Throwable $e) { notify('error',$e->getMessage());redirect('supervisors'); }
    $pdo=db();$temp=null;$targetId=0;$backup=null;
    try {
        $pdo->beginTransaction();
        if ($page==='staff119_create') {
            $name=trim((string)($_POST['name']??''));$email=strtolower(trim((string)($_POST['email']??'')));
            $kind=(string)($_POST['staff_role']??'');
            if (strlen($name)<2||strlen($name)>120||!filter_var($email,FILTER_VALIDATE_EMAIL)||!in_array($kind,['annotator','supervisor','hr'],true)) throw new DomainException('Enter a valid name, email and role.');
            $test=$pdo->prepare('SELECT id FROM supervisors WHERE email=?');$test->execute([$email]);
            if ($test->fetchColumn()) throw new DomainException('An account with this email already exists. Change its role instead.');
            $temp=staff119_temp_password();
            $hash=password_hash($temp,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
            $s=$pdo->prepare("INSERT INTO supervisors(display_name,email,password_hash,role,active) VALUES(?,?,?,'supervisor',1)");$s->execute([$name,$email,$hash]);
            $targetId=(int)$pdo->lastInsertId();
            $s=$pdo->prepare('INSERT INTO staff119_roles(user_id,staff_role,assigned_by) VALUES(?,?,?)');$s->execute([$targetId,$kind,(int)$user['id']]);
            $s=$pdo->prepare('INSERT INTO staff119_password_required(user_id,reset_by) VALUES(?,?)');$s->execute([$targetId,(int)$user['id']]);
            if($kind==='hr')$backup=staff119_set_hr($targetId,true);
            staff119_audit((int)$user['id'],'staff119_account_created',$targetId,'role='.$kind.'; temporary password issued; force-change');
        } elseif ($page==='staff119_role') {
            $targetId=(int)($_POST['user_id']??0);$kind=(string)($_POST['staff_role']??'');
            if(!in_array($kind,['annotator','supervisor','hr'],true))throw new DomainException('Invalid role selection.');
            $target=staff119_lookup($targetId);
            if ($target['role']==='admin') throw new DomainException('Administrator roles cannot be modified here.');
            $s=$pdo->prepare('INSERT INTO staff119_roles(user_id,staff_role,assigned_by) VALUES(?,?,?) ON DUPLICATE KEY UPDATE staff_role=VALUES(staff_role), assigned_by=VALUES(assigned_by)');
            $s->execute([$targetId,$kind,(int)$user['id']]);
            $backup=staff119_set_hr($targetId,$kind==='hr');
            staff119_audit((int)$user['id'],'staff119_role_set',$targetId,'role='.$kind.'; existing assignments unchanged');
        } elseif ($page==='staff119_reset') {
            $targetId=(int)($_POST['user_id']??0);
            $target=staff119_lookup($targetId);
            if($targetId===(int)$user['id'])throw new DomainException('Change your own password through Profile & security.');
            $temp=staff119_temp_password();
            $hash=password_hash($temp,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_DEFAULT);
            if (!is_string($hash)||!password_verify($temp,$hash)) throw new RuntimeException('Password hash verification failed.');
            $s=$pdo->prepare('UPDATE supervisors SET password_hash=? WHERE id=?');$s->execute([$hash,$targetId]);
            $s=$pdo->prepare('INSERT INTO staff119_password_required(user_id,reset_by) VALUES(?,?) ON DUPLICATE KEY UPDATE reset_by=VALUES(reset_by),created_at=CURRENT_TIMESTAMP');
            $s->execute([$targetId,(int)$user['id']]);
            staff119_audit((int)$user['id'],'staff119_password_reset',$targetId,'temporary password issued; old sessions invalidated; must change on next login');
        } else throw new DomainException('Unknown staff action.');
        $pdo->commit();
        if($temp!==null){
            // Password displayed exactly once, only in this TLS response; NEVER written to flash, disk or logs.
            header('Cache-Control: no-store, private');
            $target=staff119_fetch_public($targetId);
            app_layout('supervisors','Temporary password',staff119_one_time_password($target,$temp),$user);
            exit;
        }
        notify('success','Staff account updated. Existing recordings, QC and annotation assignments were retained.');redirect('supervisors');
    } catch(Throwable $e) {
        if($pdo->inTransaction())$pdo->rollBack();
        if($backup!==null && is_file($backup)) { @copy($backup,staff119_config_path());@chmod(staff119_config_path(),0600); }
        error_log('V119 staff action failed: '.get_class($e));
        notify('error',$e instanceof DomainException?$e->getMessage():'Account operation failed and was not confirmed.');redirect('supervisors');
    }
}
function staff119_fetch_public(int $id):array { $s=db()->prepare('SELECT id,display_name,email,role,active,last_login_at FROM supervisors WHERE id=?');$s->execute([$id]);return $s->fetch(PDO::FETCH_ASSOC)?:[]; }
function staff119_style():string {return '<style>
.st119{max-width:1450px;margin:0 auto}.st119-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:12px 0 24px}.st119 p{color:#64748b}.st119 h1,.st119 h2{color:inherit}.st119-card{background:var(--card-bg,#fff);border:1px solid #e2e8f0;border-radius:16px;padding:20px;margin:16px 0}.st119-cols{display:grid;grid-template-columns:repeat(4,minmax(150px,1fr));gap:12px}.st119-metric{border:1px solid #e5e7eb;border-radius:12px;padding:15px}.st119-metric strong{font-size:28px;display:block}.st119-form{display:flex;flex-wrap:wrap;gap:12px;align-items:end}.st119-field{display:flex;flex-direction:column;gap:5px;flex:1;min-width:160px}.st119 input,.st119 select{border:1px solid #cbd5e1;border-radius:9px;padding:11px;width:100%;background:var(--surface,#fff);color:inherit}.st119 button,.st119 a.st119-btn{background:#694be5;border:0;border-radius:9px;padding:10px 15px;color:#fff;text-decoration:none;font-weight:600;cursor:pointer;display:inline-block}.st119 button.secondary,.st119 a.secondary{background:#edf2f7;color:#263144}.st122-head-actions{display:flex;align-items:center;gap:10px;flex-wrap:wrap}.st122-supervisor-help{margin:16px 0}.st122-supervisor-help summary{cursor:pointer;font-weight:700;color:inherit}.st122-supervisor-help p{margin:12px 0}.st122-dialog{box-sizing:border-box;border:1px solid #dbe3ed;border-radius:18px;box-shadow:0 26px 85px rgba(10,25,45,.25);background:var(--card-bg,#fff);color:inherit;padding:0;width:min(560px,calc(100vw - 24px));max-height:min(88vh,850px);overflow:auto;position:fixed;inset:0;margin:auto;z-index:1500}.st122-dialog::backdrop{background:rgba(12,23,47,.65);backdrop-filter:blur(3px)}.st122-dialog:not([open]){display:none}.st122-modal-body{padding:24px}.st122-modal-title{display:flex;justify-content:space-between;gap:12px;align-items:start;border-bottom:1px solid #e2e8f0;padding-bottom:15px;margin-bottom:15px}.st122-modal-title h2{margin:0 0 5px;font-size:21px}.st122-modal-title p{font-size:13px;margin:0}.st122-dialog .st119-field{width:100%;margin:12px 0}.st122-dialog .st119-field input,.st122-dialog .st119-field select{width:100%;min-height:42px;box-sizing:border-box}.st122-modal-actions{display:flex;gap:10px;justify-content:flex-end;padding-top:12px;border-top:1px solid #e2e8f0;flex-wrap:wrap}.st119 button.st122-icon-btn{background:transparent;color:inherit;font-size:24px;line-height:1;padding:2px 10px}.st122-open-focus{font-weight:700}.st119 .st122-dialog .st119-card{margin:0}.st122-below{margin:0 0 10px}@media(max-width:700px){.st122-head-actions{width:100%}.st122-head-actions .st119-btn{flex:1;text-align:center}.st122-modal-body{padding:18px}.st119-cols{grid-template-columns:repeat(2,minmax(0,1fr))}}
.st119-table{width:100%;border-collapse:collapse;min-width:1050px}.st119-table th,.st119-table td{text-align:left;padding:12px;border-bottom:1px solid #e2e8f0;vertical-align:middle;font-size:13px}.st119-table th{background:#f8fafc;color:#475569}.st119-scroller{overflow-x:auto}.st119-pill{display:inline-block;padding:5px 10px;border-radius:20px;background:#eef2ff;color:#4036a3;font-size:12px;font-weight:700}.st119-warn{background:#fff9e6;border:1px solid #fde68a;padding:12px;border-radius:10px;color:#7c5900}.st119-secret{font:700 22px ui-monospace,monospace;background:#f1f5f9;padding:18px;border-radius:9px;overflow-wrap:anywhere;color:#14233b}.st119-actions{display:flex;align-items:center;gap:6px}.st119-actions a{font-weight:600}.st120-assignment-link{white-space:nowrap;max-width:220px}.st120-assignment-info h2{margin-top:0}.st120-assignment-info p{max-width:900px}.st119 small{color:#64748b}@media(max-width:780px){.st119-cols{grid-template-columns:repeat(2,minmax(0,1fr))}.st119-card{padding:13px}}
</style>';}
function staff119_one_time_password(array $t,string $temp):string {
    return staff119_style().'<section class="st119"><h1>Temporary password issued</h1><div class="st119-card"><p><strong>'.staff119_escape($t['display_name']??'').'</strong> — '.staff119_escape($t['email']??'').'</p><div class="st119-warn">This password is shown once. Copy it now and deliver it securely to the account holder. It is NOT emailed automatically. Previous sessions are invalidated, and the user must create their own password after login.</div><p><strong>Temporary password</strong></p><div class="st119-secret">'.staff119_escape($temp).'</div><p>Do not send this password through group chats or take screenshots of it.</p><a class="st119-btn secondary" href="'.staff119_escape(linkto('supervisors')).'">Return to team directory</a></div></section>';
}
function staff119_change_page():string {
    return staff119_style().'<div class="st119"><h1>Set your permanent password</h1><p>An administrator issued you a temporary login password. Change it before using your account or Workforce.</p><div class="st119-card" style="max-width:640px"><form method="post" action="'.staff119_escape(linkto('staff119_change_password')).'">'.csrf_input().'<label class="st119-field">Temporary password<input type="password" name="old_password" required autocomplete="current-password"></label><label class="st119-field">New password (at least 14 characters)<input type="password" name="new_password" minlength="14" maxlength="128" autocomplete="new-password" required></label><label class="st119-field">Confirm new password<input type="password" name="confirm_password" minlength="14" maxlength="128" autocomplete="new-password" required></label><p><button type="submit">Save new password</button></p></form></div></div>';
}
function staff119_reset_page(array $admin):string {
    require_admin();
    $id=(int)($_GET['user']??0);
    $t=staff119_fetch_public($id);
    if(!$t || $id===(int)$admin['id'])return staff119_style().'<p>Account unavailable. Use Profile & security to change your own password.</p>';
    return staff119_style().'<div class="st119"><h1>Reset account password</h1><div class="st119-card" style="max-width:710px"><p><strong>'.staff119_escape($t['display_name']).'</strong> — '.staff119_escape($t['email']).'</p><div class="st119-warn">This will invalidate the person’s existing logged-in sessions. A random temporary password will be shown only once and must be changed on the next login. The action is logged.</div><form method="post" action="'.staff119_escape(linkto('staff119_reset')).'">'.csrf_input().'<input type="hidden" name="user_id" value="'.$id.'"><label class="st119-field">Confirm your administrator password<input type="password" name="admin_password" required autocomplete="current-password"></label><p><button type="submit">Generate one-time temporary password</button> <a class="st119-btn secondary" href="'.staff119_escape(linkto('supervisors')).'">Cancel</a></p></form></div></div>';
}
/** V120: read-only display from the original supervisor assignment table. */
function staff120_assignment_counts(): array {
    try {
        $result = db()->query('SELECT supervisor_id, COUNT(*) AS assignment_count FROM supervisor_assignments GROUP BY supervisor_id');
        $counts = [];
        while ($row = $result->fetch(PDO::FETCH_ASSOC)) {
            $counts[(int)$row['supervisor_id']] = (int)$row['assignment_count'];
        }
        return $counts;
    } catch (Throwable $e) {
        // Missing counters may not prevent team management or mutate assignments.
        error_log('V120 assignment count lookup unavailable: '.get_class($e));
        return [];
    }
}
function staff119_main_page(array $admin): string {
    require_admin();
    $search=trim((string)($_GET['q']??''));
    $filter=(string)($_GET['staff_role']??'all');
    if(strlen($search)>100) $search=substr($search,0,100);
    if(!in_array($filter,['all','admin','supervisor','annotator','hr'],true)) $filter='all';
    $q=db()->query('SELECT id,display_name,email,role,active,last_login_at FROM supervisors ORDER BY display_name,id');
    $all=$q->fetchAll(PDO::FETCH_ASSOC);
    $rows=[]; $counts=['admin'=>0,'annotator'=>0,'supervisor'=>0,'hr'=>0];
    $assignmentCounts=staff120_assignment_counts();
    foreach($all as $entry) {
        $role=staff119_role($entry); $counts[$role]++;
        if($filter!=='all' && $filter!==$role) continue;
        if($search!=='' && stripos($entry['display_name'].' '.$entry['email'].' '.$entry['id'],$search)===false) continue;
        $entry['effective_role']=$role;
        $entry['explicit']=staff119_role_override((int)$entry['id'])!==null;
        $rows[]=$entry;
    }
    $out=staff119_style().'<section class="st119">';
    $out.='<div class="st119-head"><div><h1>Team accounts &amp; roles</h1><p>Manage administrators, annotators, supervisors and Workforce HR in one directory.</p></div>';
    $out.='<div class="st122-head-actions"><a class="st119-btn secondary" href="/workforce/">Workforce &amp; payroll</a>';
    $out.='<a class="st119-btn st122-add-trigger" href="'.staff119_escape(linkto('supervisors',['add_user'=>'1'])).'" data-add-user="open" role="button" aria-haspopup="dialog" aria-controls="st122-add-user-dialog">+ Add user</a></div></div>';
    $out.='<div class="st119-cols">';
    foreach(['admin'=>'Administrators','annotator'=>'Annotators','supervisor'=>'Supervisors','hr'=>'HR'] as $key=>$label)
        $out.='<div class="st119-metric"><span>'.staff119_escape($label).'</span><strong>'.(int)$counts[$key].'</strong></div>';
    $out.='</div>';
    $out.='<details class="st119-card st122-supervisor-help"><summary>Supervisor assignments and annotation allocations</summary>';
    $out.='<p>Use <strong>Manage assignments</strong> beside a Supervisor to open the existing contributor allocation screen, including bulk add and remove.</p>';
    $out.='<p>Picture, Sentence and Conversation Starter annotation assignments remain in their own workspaces. No work is reallocated by a role change.</p>';
    $out.='<p><a class="st119-btn secondary" href="'.staff119_escape(linkto('supervisors',['staff_role'=>'supervisor'])).'#staff120-directory">Show supervisors</a></p></details>';
    $out.='<div id="staff120-directory" class="st119-card">';
    $out.='<div class="st119-head"><div><h2>Accounts &amp; permissions</h2><p>Click Add user to register staff. Existing accounts can be edited below.</p></div>';
    $out.='<form class="st119-form" method="get" action="index.php"><input type="hidden" name="page" value="supervisors">';
    $out.='<label class="st119-field">Search<input type="search" name="q" placeholder="Name, email or account ID" value="'.staff119_escape($search).'"></label>';
    $out.='<label class="st119-field">Role<select name="staff_role">';
    foreach(['all'=>'All roles','admin'=>'Admin','annotator'=>'Annotator','supervisor'=>'Supervisor','hr'=>'HR'] as $k=>$lab)
        $out.='<option value="'.$k.'"'.($filter===$k?' selected':'').'>'.$lab.'</option>';
    $out.='</select></label><button type="submit">Filter</button></form></div>';
    $out.='<p>'.count($rows).' matching account(s). Existing Picture, Sentence and Conversation Starter task permissions remain separate and unchanged.</p>';
    $out.='<div class="st119-scroller"><table class="st119-table"><thead><tr><th>ID</th><th>Name / email</th><th>Role</th><th>Status</th><th>Last login</th><th>Change role</th><th>Contributor assignments</th><th>Password</th></tr></thead><tbody>';
    foreach($rows as $t) {
        $id=(int)$t['id']; $role=$t['effective_role'];
        $out.='<tr><td>#'.$id.'</td><td><strong>'.staff119_escape($t['display_name']).'</strong><br><small>'.staff119_escape($t['email']).'</small></td>';
        $out.='<td><span class="st119-pill">'.staff119_escape(ucfirst($role)).'</span><br><small>'.($t['explicit']?'Assigned':'Current permissions / default').'</small></td>';
        $out.='<td>'.((int)$t['active']===1?'Active':'Inactive').'</td><td>'.staff119_escape($t['last_login_at']?:'Never').'</td><td>';
        if($role==='admin') $out.='<small>Protected administrator</small>';
        else {
            $out.='<form class="st119-actions" method="post" action="'.staff119_escape(linkto('staff119_role')).'">'.csrf_input().'<input type="hidden" name="user_id" value="'.$id.'"><select name="staff_role" aria-label="Role for '.staff119_escape($t['display_name']).'">';
            foreach(['annotator'=>'Annotator','supervisor'=>'Supervisor','hr'=>'HR'] as $k=>$lab) $out.='<option value="'.$k.'"'.($role===$k?' selected':'').'>'.$lab.'</option>';
            $out.='</select><input type="password" name="admin_password" placeholder="Admin password" aria-label="Administrator password" autocomplete="current-password" required style="max-width:140px"><button type="submit" class="secondary">Save</button></form>';
        }
        $out.='</td><td>';
        $legacyCount=$assignmentCounts[$id]??0;
        if($role==='supervisor' && ($t['role']??'')==='supervisor') {
            $out.='<a class="st119-btn secondary st120-assignment-link" href="'.staff119_escape(linkto('assignments',['user'=>$id])).'">Manage assignments</a>';
            $out.='<br><small>'.(int)$legacyCount.' contributor'.($legacyCount===1?'':'s').' assigned</small>';
            if((int)$t['active']!==1) $out.='<br><small>Account inactive — enable before assigning</small>';
        } elseif($legacyCount>0) {
            $out.='<small>'.(int)$legacyCount.' historical assignment'.($legacyCount===1?'':'s').'<br>Not reassigned by role change</small>';
        } else $out.='<small>Not applicable</small>';
        $out.='</td><td>'.($id===(int)$admin['id']?'<small>Use Profile</small>':'<a href="'.staff119_escape(linkto('staff119_reset',['user'=>$id])).'">Reset password</a>').'</td></tr>';
    }
    $out.='</tbody></table></div>';
    $out.='<p class="st119-warn">A role change does not delete past work. Annotators retain their existing annotation permissions; Supervisors can manage assigned contributors; HR can use Workforce and their account profile. Assign annotation tasks in the Picture, Sentences and Conversation Starter workspaces.</p>';
    $out.='</div>';

    // Add-user form is a proper dialog, not a permanent left-hand creation panel.
    // The href fallback permits keyboard/browser use even if JavaScript is unavailable.
    $openModal=(string)($_GET['add_user']??'')==='1';
    $out.='<dialog id="st122-add-user-dialog" class="st122-dialog" aria-labelledby="st122-add-user-title"'.($openModal?' open':'').'>';
    $out.='<div class="st122-modal-body"><div class="st122-modal-title"><div><h2 id="st122-add-user-title">Add user</h2><p>Create an account for an annotator, supervisor or HR member. A secure temporary password will be generated.</p></div>';
    $out.='<button class="st122-icon-btn" type="button" data-add-user-close aria-label="Close add user form">&times;</button></div>';
    $out.='<form method="post" action="'.staff119_escape(linkto('staff119_create')).'" id="st122-create-user-form">'.csrf_input();
    $out.='<label class="st119-field">Full name<input name="name" required maxlength="120" autocomplete="name" placeholder="Full name"></label>';
    $out.='<label class="st119-field">Email address<input type="email" name="email" required maxlength="254" autocomplete="off" placeholder="name@example.com"></label>';
    $out.='<label class="st119-field">Staff role<select name="staff_role"><option value="annotator">Annotator</option><option value="supervisor">Supervisor</option><option value="hr">HR</option></select></label>';
    $out.='<label class="st119-field">Confirm your administrator password<input type="password" name="admin_password" required autocomplete="current-password"></label>';
    $out.='<p class="st122-below"><small>The server displays the temporary password once. The new user must change it at first sign-in. Existing accounts will not be overwritten.</small></p>';
    $out.='<div class="st122-modal-actions"><a class="st119-btn secondary" data-add-user-fallback-close href="'.staff119_escape(linkto('supervisors')).'">Cancel</a><button type="submit">Create user</button></div>';
    $out.='</form></div></dialog>';
    $out.='<script>(function(){"use strict";var dlg=document.getElementById("st122-add-user-dialog");if(!dlg||typeof dlg.showModal!=="function")return;var trigger=document.querySelector("[data-add-user=\"open\"]");var close=dlg.querySelector("[data-add-user-close]");var cancel=dlg.querySelector("[data-add-user-fallback-close]");function dismiss(){dlg.close();if(trigger)trigger.focus();}if(trigger)trigger.addEventListener("click",function(e){e.preventDefault();if(!dlg.open)dlg.showModal();});if(close)close.addEventListener("click",dismiss);if(cancel)cancel.addEventListener("click",function(e){e.preventDefault();dismiss();});dlg.addEventListener("click",function(e){if(e.target===dlg)dismiss();});if(dlg.hasAttribute("open")){dlg.removeAttribute("open");dlg.showModal();}})();</script>';
    $out.='</section>';
    return $out;
}
