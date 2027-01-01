<?php
declare(strict_types=1);
/**
 * V145.5: private, exact-ID contact view on an already-authorized audio page.
 * Phone and name display is administrator-only, matching V109 private directory policy.
 * Supplemental CSV is server-private, read-only and never used on conflicting source IDs.
 */
function msk1455_verified_contacts_path(): string {
    if (PHP_SAPI === 'cli' && getenv('MSK1455_TEST_CONTACTS_FILE')) return (string)getenv('MSK1455_TEST_CONTACTS_FILE');
    return '/home/u739872438/masakhane_private/contributor_contacts_v1455_verified.csv';
}
function msk1455_verified_contact(string $pid): ?array {
    if (!preg_match('/^P[0-9]{4,8}$/D', $pid)) return null;
    $path=msk1455_verified_contacts_path();
    if (!is_file($path) || is_link($path) || !is_readable($path)) return null;
    $st=@stat($path);
    if (!$st || ($st['mode'] & 0077)!==0 || $st['size']>100000) return null;
    $fh=@fopen($path,'rb');
    if (!$fh) return null;
    try {
        $header=fgetcsv($fh,0,',','"','');
        if ($header!==['participant_id','name','phone_number']) return null;
        $found=null;
        while (($r=fgetcsv($fh,0,',','"',''))!==false) {
            if (count($r)!==3 || $r[0]!==$pid) continue;
            if ($found!==null) return null; // Duplicate IDs are ambiguous.
            $name=trim($r[1]); $phone=trim($r[2]);
            if ($name==='' || !preg_match('/^[+0-9 ()\-]{6,40}$/D',$phone) || strlen($name)>180) return null;
            $found=['name'=>$name,'phone'=>$phone];
        }
        return $found;
    } finally {fclose($fh);}
}
function msk1455_primary_csv_has_id(string $pid): bool {
    if (!function_exists('ch109_contacts_path')) return true; // Fail closed when provenance unknown.
    $path=ch109_contacts_path();
    if (!is_file($path) || is_link($path) || !is_readable($path)) return false;
    $fh=@fopen($path,'rb');
    if (!$fh) return true;
    try {
        $cols=fgetcsv($fh,0,',','"','');
        if (!is_array($cols)) return true;
        $cols=array_map(static fn($v)=>strtolower(trim((string)$v)),$cols);
        $idx=array_search('participant_id',$cols,true);
        if ($idx===false) return true;
        $n=0;
        while (($r=fgetcsv($fh,0,',','"',''))!==false && ++$n<=20000) {
            if (strtoupper(trim((string)($r[$idx]??'')))===$pid) return true;
        }
        return false;
    } finally {fclose($fh);}
}
function msk1455_contact_card(array $u,string $pid): string {
    // Existing contributor page/voice page has already enforced allowed_record();
    // never expose private phone information to any non-administrator role.
    $html='<div class="metric-card msk1455-contact-card" role="group" aria-label="Contributor contact"><div class="metric-label">Contributor contact</div>';
    if (($u['role']??'')!=='admin') {
        return $html.'<p class="msk1455-private-note">Contact information is restricted to administrators.</p></div>';
    }
    $name='Not linked';$phone='Not linked';$state='';
    if (preg_match('/^P[0-9]{4,8}$/D',$pid) && function_exists('ch109_contacts')) {
        $contacts=ch109_contacts();
        $primary=($contacts['map']??[])[$pid]??null;
        if (is_array($primary)) {
            $name=trim((string)($primary['name']??''));
            $phone=trim((string)($primary['phone']??''));
            $name=$name!==''?$name:'Not linked';$phone=$phone!==''?$phone:'Not linked';
        } else {
            // A contact ID that already occurs in the primary CSV might have been
            // excluded due to a conflict: never silently resolve it from a fallback.
            $primaryExists=msk1455_primary_csv_has_id($pid);
            if (!$primaryExists) {
                $verified=msk1455_verified_contact($pid);
                if ($verified!==null) {
                    $name=$verified['name'];$phone=$verified['phone'];
                    $state='Verified DigitalOcean contributor register';
                }
            } else {
                $state='Primary contact record requires verification';
            }
        }
    }
    $html.='<div class="msk1455-contact-lines">'
        .'<div><span>Name</span><strong>'.h($name).'</strong></div>'
        .'<div><span>Phone number</span><strong>'.h($phone).'</strong></div>'
        .'</div>';
    if ($state!=='') $html.='<p class="msk1455-contact-source">'.h($state).'</p>';
    if ($name==='Not linked' || $phone==='Not linked') {
        $html.='<a class="msk1455-contact-directory" href="'.h(linkto('contributors',['view'=>'directory','search'=>$pid])).'">Check private contributor directory</a>';
    }
    return $html.'</div>';
}
