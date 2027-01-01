<?php
declare(strict_types=1);
function svg_icon(string $icon): string {
 $paths=[
 'grid'=>'<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>',
 'list'=>'<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
 'users'=>'<circle cx="9" cy="8" r="3.5"/><path d="M2 20a7 7 0 0 1 14 0M17 5a3.5 3.5 0 0 1 0 7M17 16a5 5 0 0 1 5 4"/>',
 'chart'=>'<rect x="4" y="4" width="16" height="16" rx="2"/><path d="M8 16v-4m4 4V8m4 8v-6"/>',
 'shield'=>'<path d="M12 2 20 5v7c0 4-3 7-8 10-5-3-8-6-8-10V5z"/><path d="m9 12 2 2 4-4"/>',
 'bell'=>'<path d="M18 8a6 6 0 0 0-12 0c0 7-3 8-3 9h18c0-1-3-2-3-9ZM10 21h4"/>',
 'follow'=>'<path d="m3 18 7-7 4 4 7-8m-6 0h6v6"/>',
 'history'=>'<path d="M3 11a9 9 0 1 1 3 7M3 5v6h6M12 7v5l3 2"/>',
 'message'=>'<rect x="3" y="4" width="18" height="16" rx="3"/><path d="m4 7 8 6 8-6"/>',
 'menu'=>'<path d="M4 6h16M4 12h16M4 18h16"/>',
 'moon'=>'<path d="M20 16A9 9 0 0 1 8 4 9 9 0 1 0 20 16Z"/>',
 'sync'=>'<path d="M20 7v5h-5M4 17v-5h5"/><path d="M5 9a8 8 0 0 1 14-2l1 5M4 12l1 5a8 8 0 0 0 14-2"/>',
 'logout'=>'<path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5m6-4 5-4-5-4m5 4H9"/>',
 'search'=>'<circle cx="10" cy="10" r="7"/><path d="m16 16 5 5"/>',
 ];return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" aria-hidden="true">'.($paths[$icon]??$paths['grid']).'</svg>';
}
function nav_item(string $page,string $label,string $icon,string $current): string {return '<a href="'.h(linkto($page)).'" class="menu-link '.($current===$page?'active':'').'">'.svg_icon($icon).'<span>'.h($label).'</span>'.($page==='notifications'?'<b class="unread-pill" data-unread hidden>0</b>':'').'</a>';}
/** V58: Three independent Prompt Annotation menu entries, no mixed text screen.
 * Use only explicit per-task assignments; generic Supervisor login is not a grant.
 * The independent QC role gives access to QA views of both text prompt kinds.
 */
function tr_nav_permissions(array $user):array {
    $none=['sentence'=>false,'starter'=>false,'qc_only'=>false];
    if(($user['role']??'')==='admin')return ['sentence'=>true,'starter'=>true,'qc_only'=>false];
    if(($user['role']??'')!=='supervisor'||(int)($user['id']??0)<1)return $none;
    $base=dirname(__DIR__).'/private';
    $file=$base.'/text_review_config.php';
    if(!is_file($file)||is_link($file))return $none;
    try{
        $config=require $file;
        if(!is_array($config)||($config['enabled']??false)!==true)return $none;
        $creationEnabled=($config['starter_creation_enabled']??false)===true;
        $roles=is_array($config['roles']??null)?$config['roles']:[];
        $override=$base.'/text_review_roles.php';
        if(is_file($override)){
            if(is_link($override))return $none;
            $loaded=require $override;
            if(!is_array($loaded))return $none;
            $roles=$loaded;
        }
        $entry=$roles[(string)(int)$user['id']]??null;
        $sentence=false;$starter=false;$creator=false;$qc=false;
        if(is_array($entry)){
            $sentence=($entry['sentence']??false)===true;
            $starter=($entry['starter']??false)===true;
            $creator=($entry['creator']??false)===true;
            $qc=($entry['supervisor']??false)===true;
        }elseif(is_string($entry)){
            $sentence=$entry==='annotator';
            $creator=$entry==='annotator';
            $starter=$entry==='reviewer';
            $qc=$entry==='supervisor';
        }
        return ['sentence'=>$sentence||$qc,'starter'=>$starter||($creator&&$creationEnabled)||$qc,'qc_only'=>$qc&&!$sentence&&!$starter&&!($creator&&$creationEnabled)];
    }catch(Throwable $e){error_log('Prompt annotation navigation permission lookup failed: '.get_class($e));return $none;}
}
function tr_nav_items(array $user,string $page):string {
    $perms=tr_nav_permissions($user);
    $type=(string)($_GET['type']??'');
    if(in_array((string)($_GET['tab']??''),['create','mine'],true))$type='conversation_starter';
    if($type==='')$type=$perms['sentence']&&!$perms['starter']?'sentence':'conversation_starter';
    $out='';
    foreach(['sentence'=>['Sentences','list'],'starter'=>['Conversation starters','message']] as $key=>$meta){
        if(!$perms[$key])continue;
        $target=$key==='sentence'?'sentence':'conversation_starter';
        $active=$page==='text_review'&&$type===$target?' active':'';
        // A QC-only supervisor lands on independent checks; ordinary reviewers
        // land on their own type-specific review workspace.
        $url=linkto('text_review',['type'=>$target,'tab'=>!empty($perms['qc_only'])?'qa':'overview']);
        $out.='<a href="'.h($url).'" class="menu-link'.$active.'">'.svg_icon($meta[1]).'<span>'.h($meta[0]).'</span></a>';
    }
    return $out;
}
function page_top(string $title,string $subtitle='',string $kicker='PRODUCTION · SUPERVISION'): string {return '<div class="page-heading"><div><div class="eyebrow">'.h($kicker).'</div><h1>'.h($title).'</h1><p>'.h($subtitle).'</p></div></div>';}
function panel_start(string $title='',string $subtitle=''): string {return '<section class="panel"><div class="panel-head"><div><h2>'.h($title).'</h2>'.($subtitle!==''?'<p>'.h($subtitle).'</p>':'').'</div></div>';}
function box_metric(string $label,string $value,string $desc='',?string $page=null,array $params=[]): string {$tag=$page?'a':'div';$href=$page?' href="'.h(linkto($page,$params)).'"':'';return '<'.$tag.$href.' class="metric-card '.($page?'link-card':'').'"><div class="metric-label">'.h($label).'</div><div class="metric-value">'.h($value).'</div><div class="metric-desc">'.h($desc).'</div></'.$tag.'>';}
function pagination(int $page,int $total,int $perPage,array $params): string { $pages=max(1,(int)ceil($total/$perPage));if($pages<=1)return '<small class="muted">Page 1 of 1</small>'; $prev=max(1,$page-1);$next=min($pages,$page+1);return '<div class="pages"><span>Page '.h((string)$page).' of '.h((string)$pages).'</span><a class="btn outline'.($page<=1?' disabled':'').'" href="'.h(linkto($params['page']??'recordings',array_merge($params,['p'=>$prev]))).'">Previous</a><a class="btn outline'.($page>=$pages?' disabled':'').'" href="'.h(linkto($params['page']??'recordings',array_merge($params,['p'=>$next]))).'">Next</a></div>';}
function app_layout(string $page,string $title,string $content,array $user): void {
 $admin=$user['role']==='admin';$sqmV79AnnotationOnly=sqm_v79_annotation_only($user);$last=$sqmV79AnnotationOnly?null:sync_timestamp();$ready=$sqmV79AnnotationOnly?true:sync_ready();
 // V76: derive sidebar visibility from the SAME per-user task authorization
 // used by the existing Picture/Sentence/Starter navigation. Do not persist
 // a second independent role list or modify underlying route permissions.
 $sqmV76PictureNav=str_replace('<span>Picture annotation</span>','<span>Picture</span>',pr_nav($user,$page));
 $sqmV76TextNav=tr_nav_items($user,$page);
 $sqmV76TextPerms=tr_nav_permissions($user);
 $sqmV76HasAssignedTask=$sqmV76PictureNav!=='' || !empty($sqmV76TextPerms['sentence']) || !empty($sqmV76TextPerms['starter']);
 // Independent-QC-only supervisors need their existing QC workspace.
 $sqmV76PromptOnly=$sqmV79AnnotationOnly;
 $seen=$sqmV79AnnotationOnly?0:count_value('SELECT COUNT(*) FROM recordings r WHERE r.id > COALESCE((SELECT last_seen_recording_id FROM notification_state WHERE user_id=?),0)'.scope_sql($user)[0],array_merge([(int)$user['id']],scope_sql($user)[1]));
 ?><!doctype html><html lang="en" data-sqm-annotation-only="<?=($sqmV79AnnotationOnly?'true':'false')?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#f4f6fb"><meta name="csrf-token" content="<?=h(csrf())?>"><meta name="current-page" content="<?=h($page)?>"><meta name="poll-interval" content="<?=h(setting('refresh_seconds','5'))?>"><meta name="live-revision" content="<?=h(setting('live_revision_hash',''))?>"><meta name="last-synced" content="<?=h($last??'')?>"><title><?=h($title)?> · Zazo AI Supervision</title><link rel="stylesheet" href="assets/app.css?v=dark-v24-20261120"><link rel="stylesheet" href="assets/upgrade.css?v=speaker-stats-v012-20261112"><?php if($page==='prompt_review'):?><script defer src="assets/picture-shell-v82.js?v=82-20261123-a"></script><?php elseif($page==='prompt_annotations' && $sqmV79AnnotationOnly):?><script defer src="assets/annotation-overview-shell-v83.js?v=83-20261123-no-reload"></script><?php elseif($page==='text_review' && $sqmV79AnnotationOnly):?><script defer src="assets/text-review-shell-v84.js?v=84-20261123-silent"></script><?php elseif($page==='profile' && $sqmV79AnnotationOnly):?><script defer src="assets/annotation-profile-shell-v85.js?v=85-20261123-profile-stable"></script><?php else:?><script defer src="assets/app.js?v=r1-v44-2-20261118-pa-v64"></script><?php endif;?><?php if($page!=='prompt_review' && !($sqmV79AnnotationOnly && in_array($page,['prompt_annotations','text_review','profile'],true))):?><script defer src="assets/notifications-v50.js?v=20261121a"></script><?php endif;?><link rel="stylesheet" href="assets/context-help-v12.css?v=12"><?php if($page!=='prompt_review' && !($sqmV79AnnotationOnly && in_array($page,['prompt_annotations','text_review','profile'],true))):?><script defer src="assets/context-help-v12.js?v=12"></script><?php endif;?><link rel="stylesheet" href="assets/prompt-review.css?v=20261115r1b"><link rel="stylesheet" href="assets/prompt-review-readonly.css?v=20261116-12i"><?php if($page==='prompt_review'):?><link rel="stylesheet" href="assets/prompt-review-register.css?v=11"><?php endif;?><?php if($page==='text_review'):?><link rel="stylesheet" href="text-review/assets/text.css?v=v45-1-20261118"><?php endif;?><?php if($page==='prompt_annotations'):?><link rel="stylesheet" href="assets/prompt-annotation-overview-v80.css?v=80-20261123-a"><script defer src="assets/prompt-annotation-overview-v80.js?v=v88-domain-records-20261124"></script><link rel="stylesheet" href="assets/annotation-record-viewer-v88.css?v=88-20261124"><script defer src="assets/annotation-record-viewer-v88.js?v=88-20261124"></script><?php endif;?><link rel="stylesheet" href="assets/masakhane-dark-v24.css?v=dark-v24-20261120"><link rel="stylesheet" href="assets/notifications-v50.css?v=20261121a"><link rel="stylesheet" href="assets/sidebar-v78.css?v=20261123-v78"><script defer src="assets/sidebar-v78.js?v=20261123-v78"></script><link rel="stylesheet" href="assets/annotation-ui-v79.css?v=79-1"><script defer src="assets/annotation-ui-v79.js?v=79-1"></script><link rel="stylesheet" href="assets/zazo-unified-v123.css?v=123"><link rel="stylesheet" href="assets/masakhane-layout-v1460.css?v=1460"><link rel="stylesheet" href="assets/qc-sampling-v1470.css?v=1470"><script defer src="assets/masakhane-help-v1470.js?v=1470"></script></head><body><div class="shell"><aside class="sidebar" id="sidebar"><a class="brand" href="<?=h(linkto($sqmV76PromptOnly?'prompt_annotations':'overview'))?>"><img class="zazo-main-brand" src="assets/zazoai.webp" width="42" height="42" alt="Zazo AI"><span><strong>ZAZO AI</strong><small>SUPERVISION PORTAL</small></span></a><div class="sidebar-scroller"><p class="menu-caption"><?= $sqmV76PromptOnly ? 'YOUR ANNOTATION TASKS' : 'WORKSPACE' ?></p><nav aria-label="Main navigation">
 <?php if(!$sqmV76PromptOnly):?>
 <?=nav_item('overview','Overview','grid',$page)?>
 <?=nav_item('notifications','New recordings','bell',$page)?>
 <details class="nav-group" <?=in_array($page,['recordings','production','contributors','voices','admin_assessment'],true)?'open':''?>><summary><?=svg_icon('list')?><span>Production data</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
 <?=nav_item('recordings','Recording history','list',$page)?>
 <?=nav_item('production','Production snapshot','chart',$page)?>
 <?=nav_item('contributors','Contributors','users',$page)?>
 <?=nav_item('voices','Voice recordings','list',$page)?>
 <?php if($admin):?><?=nav_item('admin_assessment','Admin independent assessments','shield',$page)?><?php endif;?>
 <?php if($admin):?><?=nav_item('audio_library','Admin audio library','list',$page)?><?php endif;?>
 </div></details>
 <details class="nav-group" <?=in_array($page,['review','review_submissions','queue','followups'],true)?'open':''?>><summary><?=svg_icon('shield')?><span>Audio quality control</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
 <?=nav_item('review','Review workspace','shield',$page)?>
 <?=nav_item('review_submissions','Review submissions','history',$page)?>
 <?=nav_item('queue','Review queue','list',$page)?>
 <?=nav_item('followups','Follow-ups','follow',$page)?>
 </div></details>
 <?php endif; $pictureNav=$sqmV76PictureNav; $textNav=$sqmV76TextNav; if($pictureNav!==''||$textNav!==''):?>
 <details class="nav-group" <?=($sqmV76PromptOnly||in_array($page,['prompt_annotations','prompt_review','text_review'],true)||str_contains($pictureNav,'active'))?'open':''?>><summary><?=svg_icon('message')?><a class="pa-nav-main" style="color:inherit;text-decoration:none;flex:1;min-width:0" href="<?=h(linkto('prompt_annotations'))?>">Prompt annotation</a><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
 <?=nav_item('prompt_annotations','Domain overview','chart',$page)?>
 <?php if($admin):?><?=nav_item('annotation_deadlines','Task deadlines','history',$page)?><?php endif;?>
 <?=$pictureNav?>
 <?=$textNav?>
 </div></details><?php endif;?>
 <?php if(!$sqmV76PromptOnly):?><details class="nav-group" <?=in_array($page,['reports'],true)?'open':''?>><summary><?=svg_icon('chart')?><span>Reporting</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
 <?=nav_item('reports','Daily reports','chart',$page)?>
 </div></details>
 <?php endif;?></nav><?php if(!$sqmV76PromptOnly):?><p class="menu-caption">RESEARCH STUDIES</p><nav aria-label="Research studies">
 <details class="nav-group"><summary><?=svg_icon('shield')?><span>QC Calibration Trial</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
 <?php if($admin):?><a class="menu-link" href="calibration-study.php?mode=monitor"><?=svg_icon('chart')?><span>Contributor monitoring</span></a><?php endif;?>
 <a class="menu-link" href="calibration-study.php"><?=svg_icon('list')?><span>Recording checks</span></a>
 </div></details>
 </nav><?php if($admin):?><p class="menu-caption">ADMINISTRATION</p><nav aria-label="Administration">
 <details class="nav-group" <?=in_array($page,['supervisors','audit'],true)?'open':''?>><summary><?=svg_icon('users')?><span>Team & accountability</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
 <?=nav_item('supervisors','Team accounts & roles','users',$page)?>
 <?=nav_item('qc_sampling','Sampling & allocations','list',$page)?>
 <?=nav_item('audit','Action log','history',$page)?>
 </div></details>
 <details class="nav-group" <?=in_array($page,['reconciliation','feedback','integration','settings'],true)?'open':''?>><summary><?=svg_icon('sync')?><span>System operations</span><span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="m9 18 6-6-6-6"/></svg></span></summary><div class="nav-submenu">
 <?=nav_item('reconciliation','Reconciliation status','sync',$page)?>
 <?=nav_item('feedback','Feedback delivery','message',$page)?>
 <?=nav_item('integration','Integration status','sync',$page)?>
 <?=nav_item('settings','Settings','grid',$page)?>
 <a class="menu-link" href="<?=h(linkto('text_review',['type'=>'conversation_starter','tab'=>'setup']))?>"><?=svg_icon('message')?><span>Starter creation settings</span></a>
 </div></details>
 </nav><?php endif; endif;?><div class="zf-sidebar-switch"><a href="workforce/" title="Open Zazo AI Workforce"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M13 5h6v6M19 5l-9 9M19 13v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h5"/></svg><span>Workforce &amp; Payroll</span></a></div></div><a class="sidebar-account" href="<?=h(linkto('profile'))?>"><?=avatar_markup($user,'small')?><span><strong><?=h($user['display_name'])?></strong><small><?=h(ucfirst($user['role']))?> · Account</small></span></a></aside><div class="scrim" data-scrim></div><div class="main"><header class="topbar"><button class="icon-button" type="button" data-sidebar-toggle aria-label="Toggle navigation"><?=svg_icon('menu')?></button><span class="breadcrumbs">Speech Collector <span>/</span> <strong><?=h($title)?></strong></span><div class="top-spacer"></div><a class="zf-header-switch" href="workforce/" title="Open Workforce & Payroll"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M13 5h6v6M19 5l-9 9M19 13v5a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h5"/></svg><span class="zf-switch-label">Workforce &amp; Payroll</span></a><?php if(!$sqmV79AnnotationOnly):?><form class="top-search top-search-form" method="get" action="index.php" role="search"><input type="hidden" name="page" value="contributors"><?=svg_icon('search')?><input type="search" name="search" placeholder="Search contributors" aria-label="Search contributor ID" value="<?=h($page==='contributors'?get_str('search'):'')?>" autocomplete="off" maxlength="80"><button type="submit" aria-label="Search contributors"><?=svg_icon('search')?></button></form><?php if($admin):?><form method="post" action="<?=h(linkto('sync'))?>" class="sync-form"><?=csrf_input()?><button class="btn sync-button" type="submit"><?=svg_icon('sync')?> Sync now</button></form><?php endif;?><span data-sync-state class="sync-state <?=($last?'':'offline')?>" title="The synced timestamp shows the last metadata import; Current Time displays the Hostinger server clock in Africa/Blantyre"><span data-sync-time><?=($last?'Synced '.h(date_ml($last)):'Not yet synchronized')?></span><small data-current-time role="timer" aria-label="Current Malawi time" data-server-epoch-ms="<?=(int)round(microtime(true)*1000)?>">Current Time: <?=h((new DateTimeImmutable('now',new DateTimeZone(APP_TIMEZONE)))->format('d M Y, H:i:s'))?></small></span><?php else:?><?=sqm_v79_header_countdown($user)?><?php endif;?><button class="icon-button" type="button" data-dark-toggle title="Toggle dark mode" aria-label="Toggle dark mode"><?=svg_icon('moon')?></button><?php if(!$sqmV79AnnotationOnly):?><div class="notification-dropdown" data-notification-dropdown><button class="bell-button" type="button" data-notification-toggle aria-label="Notifications: <?=h((string)$seen)?> unseen production recordings" aria-expanded="false" aria-controls="notification-menu" aria-haspopup="dialog" title="Show notifications"><?=svg_icon('bell')?><b class="badge-count" <?=($seen===0?'hidden':'')?>><?=h((string)min(99,$seen)).($seen>99?'+':'')?></b></button><section class="notification-menu" id="notification-menu" role="dialog" aria-modal="false" aria-labelledby="notification-menu-title" hidden><div class="notification-menu-heading"><div><h2 id="notification-menu-title">New recordings</h2><p><strong data-notification-count><?=h(number_format($seen))?></strong> unseen recording(s)</p></div><button class="notification-close" type="button" data-notification-close aria-label="Close notifications">&times;</button></div><div class="notification-menu-body" data-notification-list aria-live="polite"><p class="notification-empty">Open the bell to load recent recordings.</p></div><div class="notification-menu-footer"><a href="<?=h(linkto('notifications'))?>">View all recordings</a><form method="post" action="<?=h(linkto('mark_seen'))?>" data-notification-mark-all><?=csrf_input()?><button type="submit" <?=($seen===0?'disabled':'')?>>Mark all as seen</button></form></div></section></div><?php endif;?><div class="account-dropdown"><button class="user-chip account-trigger" type="button" data-account-toggle aria-expanded="false" aria-haspopup="true" aria-controls="account-menu"><?=avatar_markup($user,'small')?><span><?=h($user['display_name'])?><small><?=h(ucfirst($user['role']))?></small></span><span class="chevron" aria-hidden="true"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg></span></button><div class="account-menu" id="account-menu" hidden><div class="account-menu-header"><?=avatar_markup($user,'small')?><span><strong><?=h($user['display_name'])?></strong><small><?=h($user['email'])?></small></span></div><a href="workforce/">Workforce &amp; Payroll</a><a href="<?=h(linkto('profile'))?>">Profile & security</a><a href="<?=h(linkto('profile'))?>#change-password">Change password</a><form method="post" action="<?=h(linkto('logout'))?>"><?=csrf_input()?><button type="submit">Sign out</button></form></div></div></header><main class="content" id="main-content"><?=flash_html()?><?php if(!$ready):?><div class="connection-note"><strong>Production connection unavailable.</strong> This online portal needs an authorized production connection to display current recordings. <?php if($admin):?><a href="<?=h(linkto('integration'))?>">Integration details</a><?php endif;?></div><?php endif;?><?=$content?></main><footer class="footer"><span>Zazo AI · Secure supervision workspace</span><span>Ver. <?=APP_VERSION?> · Africa/Blantyre</span></footer></div></div></body></html><?php
}
function auth_page(string $title,string $content): void { ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?=h($title)?> · Zazo AI Supervision</title><link rel="stylesheet" href="assets/app.css?v=dark-v24-20261120"><link rel="stylesheet" href="assets/masakhane-dark-v24.css?v=dark-v24-20261120"><link rel="stylesheet" href="assets/zazo-unified-v123.css?v=123"></head><body class="auth-page"><div class="auth-card"><img class="zazo-main-brand" src="assets/zazoai.webp" width="42" height="42" alt="Zazo AI"><h1><?=h($title)?></h1><p>Speech Quality · Secure supervision portal</p><?=flash_html()?><?=$content?><div class="tiny">Ver. <?=APP_VERSION?> · Masakhane</div></div></body></html><?php }
