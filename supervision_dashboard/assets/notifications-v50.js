/* Masakhane notification dropdown V50. Isolated from production QC and trial audio. */
(()=>{
 'use strict';
 const wrap=document.querySelector('[data-notification-dropdown]');
 if(!wrap)return;
 const toggle=wrap.querySelector('[data-notification-toggle]');
 const menu=wrap.querySelector('#notification-menu');
 const closeButton=wrap.querySelector('[data-notification-close]');
 const list=wrap.querySelector('[data-notification-list]');
 const count=wrap.querySelector('[data-notification-count]');
 const markForm=wrap.querySelector('[data-notification-mark-all]');
 if(!toggle||!menu||!list||!count)return;
 let open=false,request=null,refreshTimer=null,serial=0;
 const setBadge=n=>{
  const value=Number.isFinite(n)?Math.max(0,Math.trunc(n)):0;
  document.querySelectorAll('.badge-count,.unread-pill').forEach(el=>{
    el.hidden=value===0;
    el.textContent=value>99?'99+':String(value);
  });
  toggle.setAttribute('aria-label',`Notifications: ${value} unseen production recordings`);
  count.textContent=value.toLocaleString('en-GB');
  const button=markForm?.querySelector('button[type="submit"]');
  if(button)button.disabled=value===0;
 };
 const clearList=()=>{list.replaceChildren();};
 const message=(value,cls='notification-empty')=>{
  clearList();const p=document.createElement('p');p.className=cls;p.textContent=value;list.append(p);
 };
 const load=async()=>{
  if(!open||document.hidden)return;
  const seq=++serial;
  request?.abort();request=new AbortController();
  if(!list.childElementCount)message('Loading your notifications…');
  try{
   const response=await fetch('index.php?page=notifications_feed',{
    credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json'},signal:request.signal
   });
   if(response.redirected){throw new Error('Session unavailable');}
   if(!response.ok)throw new Error('Feed request failed');
   const data=await response.json();
   if(!data||data.ok!==true||!Array.isArray(data.items)||!Number.isFinite(Number(data.unread)))throw new Error('Invalid feed');
   if(seq!==serial||!open)return;
   setBadge(Number(data.unread));clearList();
   if(data.items.length===0){message('No unseen production recordings. Open New recordings to browse history.');return;}
   for(const item of data.items){
    const id=Number(item.id);
    if(!Number.isSafeInteger(id)||id<1)continue;
    // Build links from the numeric ID; never trust an arbitrary URL in API data.
    const a=document.createElement('a');a.className='notification-item';
    a.href='index.php?page=voice&id='+encodeURIComponent(String(id));
    const title=document.createElement('strong');title.textContent='Recording #'+id;
    const subtitle=document.createElement('span');
    subtitle.textContent=(String(item.contributor||'')+' · '+String(item.prompt_type||'Recording')).slice(0,180);
    const received=document.createElement('small');received.textContent=String(item.received_ml||'').slice(0,50)+' (Malawi)';
    a.append(title,subtitle,received);list.append(a);
   }
   if(!list.childElementCount)message('No unseen production recordings.');
  }catch(error){
   if(error.name==='AbortError'||seq!==serial||!open)return;
   message('Notifications could not be loaded. Use View all recordings or try the bell again.','notification-error');
  }
 };
 const stop=()=>{clearInterval(refreshTimer);refreshTimer=null;request?.abort();request=null;serial++;};
 const close=(restoreFocus=false)=>{
  if(!open)return;open=false;stop();menu.hidden=true;toggle.setAttribute('aria-expanded','false');
  if(restoreFocus)toggle.focus();
 };
 const show=()=>{
  if(open)return;open=true;menu.hidden=false;toggle.setAttribute('aria-expanded','true');
  const account=document.querySelector('#account-menu');const accountToggle=document.querySelector('[data-account-toggle]');
  if(account){account.hidden=true;accountToggle?.setAttribute('aria-expanded','false');}
  clearList();message('Loading your notifications…');load();
  refreshTimer=setInterval(load,15000);
 };
 toggle.addEventListener('click',()=>open?close():show());
 closeButton?.addEventListener('click',()=>close(true));
 document.addEventListener('click',e=>{if(open&&!wrap.contains(e.target))close();});
 document.addEventListener('keydown',e=>{if(open&&e.key==='Escape'){e.preventDefault();close(true);}});
 document.addEventListener('visibilitychange',()=>{if(document.hidden){stop();}else if(open){load();refreshTimer=setInterval(load,15000);}});
 document.querySelector('[data-account-toggle]')?.addEventListener('click',()=>{if(open)close();});
 // The existing app.js refreshes the badge every 5 seconds; fetch the list
 // only on open and while visible. No extra busy polling when closed.
})();
