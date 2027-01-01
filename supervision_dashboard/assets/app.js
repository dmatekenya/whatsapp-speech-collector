(()=>{'use strict';const root=document.documentElement;
const theme=localStorage.getItem('masakhane_theme');if(theme==='dark')root.dataset.theme='dark';
const sidebar=document.getElementById('sidebar');const scrim=document.querySelector('[data-scrim]');
document.querySelector('[data-sidebar-toggle]')?.addEventListener('click',()=>{if(window.matchMedia('(max-width:850px)').matches){sidebar?.classList.toggle('opened');scrim?.classList.toggle('visible');}else{root.classList.toggle('sidebar-mini');localStorage.setItem('masakhane_sidebar',root.classList.contains('sidebar-mini')?'mini':'full');}});
scrim?.addEventListener('click',()=>{sidebar?.classList.remove('opened');scrim?.classList.remove('visible');});
if(localStorage.getItem('masakhane_sidebar')==='mini')root.classList.add('sidebar-mini');
const darkToggle=document.querySelector('[data-dark-toggle]');darkToggle?.addEventListener('click',()=>{root.dataset.theme=root.dataset.theme==='dark'?'light':'dark';localStorage.setItem('masakhane_theme',root.dataset.theme);});
const refreshStatus=()=>{fetch('index.php?page=api_status',{credentials:'same-origin',cache:'no-store'}).then(r=>r.ok?r.json():null).then(data=>{if(!data)return;document.querySelectorAll('.badge-count,.unread-pill').forEach(el=>{el.hidden=!data.unread;el.textContent=data.unread>99?'99+':String(data.unread);});}).catch(()=>{});};
// Notification state is now updated by the authenticated five-second live loop below.
document.querySelectorAll('a.disabled').forEach(a=>a.addEventListener('click',e=>e.preventDefault()));

// Profile menu: keyboard accessible, closes on outside click and Escape.
const accountToggle=document.querySelector('[data-account-toggle]');
const accountMenu=document.getElementById('account-menu');
function closeAccount(){if(!accountMenu||!accountToggle)return;accountMenu.hidden=true;accountToggle.setAttribute('aria-expanded','false');}
accountToggle?.addEventListener('click',()=>{if(!accountMenu)return;const open=accountMenu.hidden;accountMenu.hidden=!open;accountToggle.setAttribute('aria-expanded',String(open));});
document.addEventListener('click',e=>{if(!e.target.closest('.account-dropdown'))closeAccount();});
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeAccount();});
document.querySelectorAll('[data-password-toggle]').forEach(btn=>btn.addEventListener('click',()=>{const field=document.getElementById(btn.dataset.passwordToggle);if(!field)return;const show=field.type==='password';field.type=show?'text':'password';btn.textContent=show?'Hide':'Show';btn.setAttribute('aria-label',`${show?'Hide':'Show'} password`);}));
// Private, accessible crop dialog. FileReader data: previews comply with the
// dashboard's existing img-src 'self' data: Content Security Policy. Never use blob: image URLs here: they are intentionally disallowed by CSP.
const profileForm=document.getElementById('profile-photo-form');
if(profileForm){
 const fileInput=document.getElementById('profile-photo-input');
 const modal=document.getElementById('photo-crop-modal');
 const dialog=modal?.querySelector('.photo-modal-dialog');
 const canvas=document.getElementById('profile-crop-canvas');
 const ctx=canvas?.getContext('2d');
 const avatarCanvas=document.getElementById('photo-avatar-preview');
 const avatarCtx=avatarCanvas?.getContext('2d');
 const slider=document.getElementById('photo-zoom');
 const zoomValue=document.getElementById('photo-zoom-value');
 const saveButton=document.getElementById('photo-save-crop');
 const feedback=document.getElementById('photo-feedback');
 const modalFeedback=document.getElementById('photo-modal-feedback');
 let photo=null,offX=0,offY=0,zoom=1,drag=null,ready=false,uploading=false;
 let lastFocus=null,requestSerial=0;
 const message=(text,inDialog=false)=>{
  const node=inDialog?modalFeedback:feedback;
  if(node)node.textContent=text;
 };
 const resetCrop=()=>{ready=false;photo=null;drag=null;offX=offY=0;zoom=1;
  if(fileInput)fileInput.value='';if(ctx)ctx.clearRect(0,0,canvas.width,canvas.height);
  if(avatarCtx)avatarCtx.clearRect(0,0,avatarCanvas.width,avatarCanvas.height);
 };
 function renderCrop(){
  if(!ctx||!photo||!ready)return;
  const w=canvas.width,h=canvas.height;
  const scale=Math.max(w/photo.naturalWidth,h/photo.naturalHeight)*zoom;
  const dw=photo.naturalWidth*scale,dh=photo.naturalHeight*scale;
  const mx=Math.max(0,(dw-w)/2),my=Math.max(0,(dh-h)/2);
  offX=Math.max(-mx,Math.min(mx,offX));offY=Math.max(-my,Math.min(my,offY));
  ctx.fillStyle='#fff';ctx.fillRect(0,0,w,h);
  ctx.drawImage(photo,(w-dw)/2+offX,(h-dh)/2+offY,dw,dh);
  if(avatarCtx){avatarCtx.clearRect(0,0,avatarCanvas.width,avatarCanvas.height);
   avatarCtx.drawImage(canvas,0,0,avatarCanvas.width,avatarCanvas.height);}
  if(zoomValue)zoomValue.value=`${Math.round(zoom*100)}%`;
 }
 function openEditor(){
  if(!ready||!modal||!dialog||uploading)return;
  lastFocus=document.activeElement;
  modal.hidden=false;document.body.classList.add('photo-modal-open');
  message('');message('',true);renderCrop();dialog.focus();
 }
 function closeEditor(discard=false){
  if(uploading||!modal)return;
  modal.hidden=true;document.body.classList.remove('photo-modal-open');
  if(discard){resetCrop();message('Photo selection cancelled.');}
  else message('Photo selected. You can open the crop editor again.');
  if(lastFocus instanceof HTMLElement && lastFocus.isConnected)lastFocus.focus();
 }
 function loadSelectedFile(){
  const serial=++requestSerial;ready=false;photo=null;message('');
  const file=fileInput?.files?.[0];if(!file)return;
  const goodType=['image/jpeg','image/png','image/webp'].includes(file.type)||(!file.type&&/\.(jpe?g|png|webp)$/i.test(file.name));
  if(!goodType||file.size<100||file.size>2097152){
   message('Choose a JPG, PNG or WebP image smaller than 2 MB.');fileInput.value='';return;
  }
  message('Opening the photo editor...');
  const reader=new FileReader();
  reader.onerror=()=>{if(serial!==requestSerial)return;resetCrop();message('Could not read that photo. Select a different image.');};
  reader.onload=()=>{
   if(serial!==requestSerial)return;
   const img=new Image();
   img.onerror=()=>{if(serial!==requestSerial)return;resetCrop();message('This image could not be decoded. Try a standard JPG or PNG file.');};
   img.onload=()=>{
    if(serial!==requestSerial)return;
    if(img.naturalWidth<120||img.naturalHeight<120||img.naturalWidth*img.naturalHeight>20000000){
     resetCrop();message('Choose a valid photo at least 120 pixels wide and tall, with no more than 20 million pixels.');return;
    }
    photo=img;offX=offY=0;zoom=1;if(slider)slider.value='100';
    ready=true;
    try{openEditor();}
    catch{resetCrop();message('Could not open the crop editor. Try a smaller JPG photo.');}
   };
   // data: is allowed by the existing CSP; object URLs (blob:) are not.
   img.src=String(reader.result||'');
  };
  reader.readAsDataURL(file);
 }
 fileInput?.addEventListener('change',loadSelectedFile);
 profileForm.addEventListener('submit',event=>{
  event.preventDefault();
  if(uploading)return;
  if(!ready){message('Select a photo first, then crop it in the editor.');fileInput?.focus();return;}
  openEditor();
 });
 modal?.querySelectorAll('[data-photo-close]').forEach(button=>button.addEventListener('click',()=>closeEditor(true)));
 document.addEventListener('keydown',event=>{
  if(modal?.hidden!==false)return;
  if(event.key==='Escape'){event.preventDefault();closeEditor(true);return;}
  if(event.key!=='Tab')return;
  const focusables=Array.from(modal.querySelectorAll('button:not([disabled]),input:not([disabled]),canvas[tabindex="0"]'));
  if(!focusables.length)return;
  const first=focusables[0],last=focusables[focusables.length-1];
  if(event.shiftKey&&document.activeElement===first){event.preventDefault();last.focus();}
  else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first.focus();}
 });
 slider?.addEventListener('input',()=>{zoom=Number(slider.value)/100;renderCrop();});
 canvas?.addEventListener('pointerdown',event=>{
  if(!ready||uploading)return;
  drag={x:event.clientX,y:event.clientY,id:event.pointerId};
  canvas.setPointerCapture?.(event.pointerId);event.preventDefault();
 });
 canvas?.addEventListener('pointermove',event=>{
  if(!drag||!ready||drag.id!==event.pointerId)return;
  const rect=canvas.getBoundingClientRect();
  if(!rect.width||!rect.height)return;
  offX+=(event.clientX-drag.x)*(canvas.width/rect.width);
  offY+=(event.clientY-drag.y)*(canvas.height/rect.height);
  drag.x=event.clientX;drag.y=event.clientY;renderCrop();event.preventDefault();
 });
 const stopDrag=()=>{drag=null;};
 canvas?.addEventListener('pointerup',stopDrag);
 canvas?.addEventListener('pointercancel',stopDrag);
 canvas?.addEventListener('lostpointercapture',stopDrag);
 canvas?.addEventListener('keydown',event=>{
  if(!ready||!['ArrowUp','ArrowDown','ArrowLeft','ArrowRight'].includes(event.key))return;
  const step=event.shiftKey?20:5;
  if(event.key==='ArrowUp')offY-=step;
  if(event.key==='ArrowDown')offY+=step;
  if(event.key==='ArrowLeft')offX-=step;
  if(event.key==='ArrowRight')offX+=step;
  renderCrop();event.preventDefault();
 });
 saveButton?.addEventListener('click',()=>{
  if(uploading||!ready||!canvas||!canvas.toBlob)return;
  uploading=true;saveButton.disabled=true;message('Saving your cropped photo...',true);
  canvas.toBlob(async blob=>{
   if(!blob){uploading=false;saveButton.disabled=false;message('Could not prepare the crop. Please try again.',true);return;}
   const payload=new FormData(profileForm);
   payload.set('profile_photo',blob,'profile-photo.jpg');
   try{
    const response=await fetch(profileForm.action,{
     method:'POST',body:payload,credentials:'same-origin',cache:'no-store',redirect:'follow'
    });
    if(response.ok){
     const finalPage=new URL(response.url,location.href).searchParams.get('page');
     if(finalPage==='login'){location.assign('index.php?page=login');return;}
     location.assign('index.php?page=profile');return;
    }
    message(response.status===419?'Your session expired. Reload the page and sign in again.':'The photo could not be saved. Check your connection and try again.',true);
   }catch{message('Network connection failed. Please try saving again.',true);}
   finally{uploading=false;saveButton.disabled=false;}
  },'image/jpeg',0.90);
 });
}

// Browser-driven, authenticated checks. The gateway is probed at most every
// five seconds globally; changed source revisions trigger a cache update.
// In legacy mode, bounded periodic snapshot refresh provides a safety net.
const refreshMs=Math.max(5000,Math.min(60000,Number(document.querySelector('meta[name="poll-interval"]')?.content||5)*1000));
const liveToken=document.querySelector('meta[name="csrf-token"]')?.content;
const currentPage=document.querySelector('meta[name="current-page"]')?.content||'';
const syncState=document.querySelector('[data-sync-state]');
const syncLabel=document.querySelector('[data-sync-time]');
// Independent, second-by-second Malawi clock. Use the Hostinger server's UTC
// epoch as the reference so it can be compared directly with server sync time.
// The clock has no dependency on live_refresh requests or network availability.
const currentTimeLabel=document.querySelector('[data-current-time]');
if(currentTimeLabel){
 const initialServerTime=Number(currentTimeLabel.getAttribute('data-server-epoch-ms'));
 const startTick=performance.now();
 const serverTimeValid=Number.isFinite(initialServerTime)&&initialServerTime>0;
 const clockFormatter=new Intl.DateTimeFormat('en-GB',{
  timeZone:'Africa/Blantyre',day:'2-digit',month:'short',year:'numeric',
  hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'
 });
 const paintCurrentTime=()=>{
  const now=serverTimeValid?new Date(initialServerTime+performance.now()-startTick):new Date();
  const bits=Object.fromEntries(clockFormatter.formatToParts(now).map(p=>[p.type,p.value]));
  currentTimeLabel.textContent=`Current Time: ${bits.day} ${bits.month} ${bits.year}, ${bits.hour}:${bits.minute}:${bits.second}`;
 };
 paintCurrentTime();
 setInterval(paintCurrentTime,1000);
 window.addEventListener('pageshow',paintCurrentTime);
}

const mainContent=document.getElementById('main-content');
let observedRevision=document.querySelector('meta[name="live-revision"]')?.content||'';
let observedSync=document.querySelector('meta[name="last-synced"]')?.content||'';
let pendingMarkup=false,liveErrorCount=0,liveRunning=false,updatingMarkup=false,syncTimer=null;
let dirtyContent=false;
const protectedPages=new Set(['profile','supervisors','assignments','settings','prompt_review','text_review','prompt_annotations']);
mainContent?.addEventListener('input',event=>{if(!event.target.closest('[data-contributor-filter]')&&event.target.closest('input:not([type="hidden"]),textarea,select,[contenteditable]'))dirtyContent=true;});
mainContent?.addEventListener('change',event=>{if(!event.target.closest('[data-contributor-filter]')&&event.target.closest('input:not([type="hidden"]),textarea,select'))dirtyContent=true;});
function safeToUpdate(){
 if(protectedPages.has(currentPage)||dirtyContent||document.hidden)return false;
 if(mainContent?.contains(document.activeElement)&&document.activeElement?.matches('input,textarea,select,[contenteditable="true"]'))return false;
 for(const audio of document.querySelectorAll('audio'))if(!audio.paused)return false;
 return true;
}
function scheduleLive(delay=refreshMs){if(currentPage==='prompt_annotations')return;clearTimeout(syncTimer);syncTimer=setTimeout(runLive,delay);}
// V1505: background polling must never navigate away from unsaved work.
// These warnings are informational. Server-side authentication, CSRF and roles
// remain authoritative; failed submissions still require a valid session.
function msk1505ShowSessionWarning(){
 let banner=document.getElementById('msk1505-session-warning');
 if(!banner){
  banner=document.createElement('div');
  banner.id='msk1505-session-warning';
  banner.setAttribute('role','alert');
  banner.style.cssText='position:fixed;z-index:2147483000;bottom:16px;right:16px;left:auto;max-width:min(480px,calc(100vw - 32px));box-sizing:border-box;padding:12px 14px;background:#fff7e7;color:#5b390b;border:1px solid #d8ae5a;border-radius:10px;box-shadow:0 8px 28px #0003;font:14px/1.45 system-ui,sans-serif;';
  const text=document.createElement('div');
  text.textContent='Automatic update could not verify your sign-in. Your current page and unsaved form entries were not redirected. If submitting does not work, open sign-in in another tab and return here.';
  banner.appendChild(text);
  const link=document.createElement('a');
  link.href='index.php?page=login';
  link.target='_blank';
  link.rel='noopener noreferrer';
  link.textContent='Open sign-in in new tab';
  link.style.cssText='display:inline-block;margin-top:7px;color:#5c3900;text-decoration:underline;font-weight:650;';
  banner.appendChild(link);
  document.body.appendChild(banner);
 }
 if(syncState){syncState.classList.add('offline');syncState.title='Background authorization check could not complete; the page was kept open to protect unsaved work.';}
}
function msk1505ClearSessionWarning(){
 const banner=document.getElementById('msk1505-session-warning');
 if(banner)banner.remove();
}
async function quietlyRefreshContent(){
 if(updatingMarkup||!safeToUpdate())return false;
 updatingMarkup=true;
 try{
  const response=await fetch(location.href,{credentials:'same-origin',cache:'no-store',headers:{Accept:'text/html'}});
  if(response.status===401||response.status===419||response.redirected){msk1505ShowSessionWarning();return false;}
  if(!response.ok)throw Error('Content refresh returned '+response.status);
  const parsed=new DOMParser().parseFromString(await response.text(),'text/html');
  const next=parsed.querySelector('#main-content');
  if(!next||!mainContent)throw Error('Expected dashboard content missing');
  const before=window.scrollY;
  if(currentPage==='voice'){
   // Keep playback, the reviewer form and any unsent notes intact.
   const existingCards=mainContent.querySelector('.metrics');
   const updatedCards=next.querySelector('.metrics');
   if(existingCards&&updatedCards)existingCards.replaceWith(document.importNode(updatedCards,true));
  }else{
   // Preserve filter URL, scroll position and navigation; don't reload page.
   mainContent.replaceChildren(...Array.from(next.childNodes).map(n=>document.importNode(n,true)));
   window.scrollTo({top:before,behavior:'instant'});
  }
  return true;
 }catch(error){return false;}finally{updatingMarkup=false;}
}
function displayLiveStatus(data){
 if(!syncState)return;
 if(data.last_sync_ml&&syncLabel)syncLabel.textContent='Synced '+data.last_sync_ml;
 syncState.classList.remove('offline');
 syncState.title=(data.last_sync_ml?'Last metadata synchronization: '+data.last_sync_ml+'. ':'')+
    (data.last_checked_ml?'Last verified source check: '+data.last_checked_ml+'. ':'')+
    (data.sync_mode==='snapshot'?'Legacy gateway: snapshot fallback every ~30 seconds.':'Changes are checked every ~5 seconds while the tab is visible.');
}
async function runLive(){
 if(!liveToken||liveRunning||document.hidden||!navigator.onLine){scheduleLive(refreshMs);return;}
 liveRunning=true;
 try{
  const controller=new AbortController();const timeout=setTimeout(()=>controller.abort(),35000);
  let response;
  try{response=await fetch('index.php?page=live_refresh',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded','Accept':'application/json'},body:new URLSearchParams({csrf:liveToken}),credentials:'same-origin',cache:'no-store',signal:controller.signal});}finally{clearTimeout(timeout);}
  if(response.status===401||response.status===419||response.redirected){msk1505ShowSessionWarning();throw Error('Background authentication refresh was not accepted');}
  if(!response.ok)throw Error('Update endpoint HTTP '+response.status);
  const data=await response.json();
  if(data.error)throw Error(data.error);
  msk1505ClearSessionWarning();
  document.querySelectorAll('.badge-count,.unread-pill').forEach(el=>{el.hidden=!data.unread;el.textContent=data.unread>99?'99+':String(data.unread||0);});
  liveErrorCount=0;
  displayLiveStatus(data);
  const rev=String(data.revision||'');const stamp=String(data.last_sync||'');
  if(data.changed||(rev&&rev!==observedRevision)||(stamp&&stamp!==observedSync))pendingMarkup=true;
  if(pendingMarkup&&await quietlyRefreshContent()){
   observedRevision=rev;observedSync=stamp;pendingMarkup=false;
  }
 }catch(error){
  liveErrorCount++;
  if(syncState&&liveErrorCount>=2){
   syncState.classList.add('offline');
   syncState.title='Automatic update checks are delayed; last synchronized data is retained. See Hostinger PHP error logs or use the CLI diagnostic.';
  }
 }finally{
  liveRunning=false;
  scheduleLive(liveErrorCount?Math.min(60000,refreshMs*2**Math.min(3,liveErrorCount)):refreshMs);
 }
}
if(liveToken&&document.querySelector('.topbar')&&root.dataset.sqmAnnotationOnly!=='true')scheduleLive(900);
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&liveToken)scheduleLive(400);});
window.addEventListener('online',()=>{if(liveToken)scheduleLive(400);});
window.addEventListener('pageshow',event=>{if(event.persisted&&liveToken)scheduleLive(400);});

// Contributor list: delegated listeners survive background content replacement.
// Every response is generated by the contributor-scoped server-side GET endpoint.
(()=>{
 const container=document.getElementById('main-content');
 if(!container)return;
 let timer=0,seq=0,request=null;
 async function findContributors(){
  const form=container.querySelector('[data-contributor-filter]');
  if(!form)return;
  const results=container.querySelector('#contributor-results');
  const status=container.querySelector('#contributor-search-status');
  if(!results)return;
  const thisSeq=++seq;
  if(request)request.abort();request=new AbortController();
  const url=new URL(form.action||'index.php',location.href);
  url.search=new URLSearchParams(new FormData(form)).toString();
  if(status)status.textContent='Searching contributor IDs...';
  try{
   const response=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:request.signal,headers:{Accept:'text/html'}});
   if(!response.ok||response.redirected)throw Error('Search request returned '+response.status);
   const html=new DOMParser().parseFromString(await response.text(),'text/html');
   const newResults=html.querySelector('#contributor-results');
   if(!newResults)throw Error('Search results unavailable');
   if(thisSeq!==seq||!container.contains(results))return;
   results.replaceChildren(...Array.from(newResults.childNodes).map(n=>document.importNode(n,true)));
   history.replaceState(null,'',url.pathname+url.search);
   if(status)status.textContent='Search results updated';
  }catch(error){if(error.name==='AbortError')return;if(status)status.textContent='Search temporarily unavailable. Press Search contributors to retry.';}
 }
 const queueSearch=event=>{
  if(!event.target?.matches?.('[data-contributor-filter] input[name="search"],[data-contributor-filter] select[name="type"]'))return;
  clearTimeout(timer);
  timer=setTimeout(findContributors,350);
 };
 container.addEventListener('input',queueSearch);
 container.addEventListener('change',queueSearch);
})();

// MSK1501_MEDIA_PLAYER: Attempt the original authorized audio route directly.
// The optional /audio/{id}/status upstream route must NOT block the actual
// stream when the upstream gateway only supports /audio/{id}.
// The PHP audio endpoint still performs the original access checks.
const player=document.querySelector('[data-production-audio]');
if(player){
 const message=document.querySelector('[data-audio-message]');
 const retry=document.querySelector('[data-audio-retry]');
 const audioSrc=player.getAttribute('data-audio-src')||player.getAttribute('src')||'';
 const setMessage=(text,problem=false)=>{if(message){message.textContent=text;message.classList.toggle('audio-error',problem);}};
 let epoch=0;
 const id=(()=>{try{return new URL(audioSrc,location.href).searchParams.get('id')||'';}catch(_){return '';}})();
 const safeUrl=(()=>{try{const url=new URL(audioSrc,location.href);return url.origin===location.origin&&url.pathname.endsWith('/index.php')&&url.searchParams.get('page')==='audio'&&url.searchParams.get('id')===id;}catch(_){return false;}})();
 async function diagnose(stamp){
  if(stamp!==epoch)return;
  if(!safeUrl){setMessage('The private audio link is invalid. Contact the administrator.',true);return;}
  try{
   const response=await fetch(audioSrc,{credentials:'same-origin',cache:'no-store',redirect:'manual',headers:{'Range':'bytes=0-0','Accept':'audio/*'}});
   if(stamp!==epoch)return;
   if(response.body&&typeof response.body.cancel==='function')response.body.cancel().catch(()=>{});
   if(response.type==='opaqueredirect'||response.status===401){setMessage('Audio session expired. Sign in again, then retry without leaving this page.',true);return;}
   if(response.status===403||response.status===404){setMessage('This recording is not accessible to your account or was not found.',true);return;}
   if(response.status===503||response.status===502||response.status===500){setMessage('Production audio gateway unavailable. Ask IT to verify the DigitalOcean audio endpoint.',true);return;}
   const mime=(response.headers.get('content-type')||'').toLowerCase();
   if(!response.ok||!mime.startsWith('audio/')){setMessage('The audio endpoint returned an invalid media response (HTTP '+response.status+').',true);return;}
   setMessage('Audio was delivered, but the browser could not decode it. Check the source audio format.',true);
  }catch(_){if(stamp===epoch)setMessage('Audio connection failed. Retry or contact the administrator. You remain signed in.',true);}
 }
 function load(){
  const stamp=++epoch;
  if(!/^[1-9][0-9]*$/.test(id)||!safeUrl){setMessage('Invalid private recording URL.',true);return;}
  player.pause();
  player.removeAttribute('src');
  player.load();
  player.preload='metadata';
  player.src=audioSrc;
  player.load();
  setMessage('Connecting to private audio…');
 }
 player.addEventListener('loadedmetadata',()=>setMessage('Audio ready. Press Play to listen.'));
 player.addEventListener('playing',()=>setMessage('Playing recording.'));
 player.addEventListener('error',()=>{const stamp=epoch;setMessage('Checking audio delivery error…',true);diagnose(stamp);});
 retry?.addEventListener('click',load);
 load();
}
})();

// Contributor assignments are additive; shared access is always disclosed before save.
(()=>{
 const form=document.getElementById('bulk-assignment-form');if(!form)return;
 const cards=[...form.querySelectorAll('[data-assignment-card]')];
 const search=form.querySelector('[data-assignment-search]');
 const filter=form.querySelector('[data-assignment-filter]');
 const all=form.querySelector('[data-assignment-select-all]');
 const count=form.querySelector('[data-assignment-count]');
 const checks=[...form.querySelectorAll('[data-assignment-checkbox]')];
 const selected=()=>checks.filter(x=>x.checked&&!x.disabled);
 const update=()=>{
  const picked=selected();const already=picked.filter(x=>x.dataset.alreadyAssigned==='1').length;
  if(count)count.textContent=picked.length+' selected'+(already?' · '+already+' already assigned elsewhere':'');
  for(const box of checks)box.closest('.assignment-card')?.classList.toggle('chosen',box.checked);
  const visible=cards.filter(card=>!card.hidden).map(card=>card.querySelector('[data-assignment-checkbox]')).filter(x=>x&&!x.disabled);
  if(all){all.checked=visible.length>0&&visible.every(x=>x.checked);all.indeterminate=visible.some(x=>x.checked)&&!all.checked;}
 };
 const refresh=()=>{
  const q=(search?.value||'').trim().toLowerCase();const state=filter?.value||'all';
  for(const card of cards)card.hidden=!(card.dataset.search||'').includes(q)||(state!=='all'&&card.dataset.state!==state);
  update();
 };
 search?.addEventListener('input',refresh);
 filter?.addEventListener('change',refresh);
 all?.addEventListener('change',()=>{
  for(const card of cards){if(card.hidden)continue;const box=card.querySelector('[data-assignment-checkbox]');if(box&&!box.disabled)box.checked=all.checked;}
  update();
 });
 for(const box of checks)box.addEventListener('change',update);
 form.addEventListener('submit',event=>{
  const picked=selected();
  if(!picked.length){event.preventDefault();alert('Select at least one contributor who is not already assigned here.');return;}
  const shared=picked.filter(x=>x.dataset.alreadyAssigned==='1').length;
  const message='Grant this supervisor access to '+picked.length+' selected contributor(s)?'+
   (shared?'\n\n'+shared+' already have another supervisor. They will become shared assignments.':'')+
   '\n\nAll existing supervisor assignments will be preserved. No access is transferred or removed.';
  if(!confirm(message))event.preventDefault();
 });
 refresh();
})();

// Tier 3 rejection reason is required only for rejected recordings.
(()=>{
 const decision=document.querySelector('[data-tier3-decision]');
 const group=document.querySelector('[data-rejection-reason]');
 const reason=group?.querySelector('select');
 if(!decision||!group||!reason)return;
 const sync=()=>{const rejected=decision.value==='reject';group.hidden=!rejected;reason.required=rejected;if(!rejected)reason.value='';};
 decision.addEventListener('change',sync);sync();
})();
