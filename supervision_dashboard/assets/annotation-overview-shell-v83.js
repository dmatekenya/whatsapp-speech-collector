/* Masakhane V83 — annotation-only Domain overview shell.
 * This code does not fetch metadata, replace page HTML, or navigate on a timer.
 * It is intentionally separate from the production-supervision app.js loop.
 */
(()=>{'use strict';
 const root=document.documentElement;
 if(document.querySelector('meta[name="current-page"]')?.content!=='prompt_annotations' || root.dataset.sqmAnnotationOnly!=='true')return;
 const sidebar=document.getElementById('sidebar');
 const scrim=document.querySelector('[data-scrim]');
 const toggle=document.querySelector('[data-sidebar-toggle]');
 function read(k){try{return localStorage.getItem(k)}catch{return null}}
 function write(k,v){try{localStorage.setItem(k,v)}catch{}}
 if(read('masakhane_theme')==='dark')root.dataset.theme='dark';
 if(read('masakhane_sidebar')==='mini')root.classList.add('sidebar-mini');
 function closeMobile(){sidebar?.classList.remove('opened');scrim?.classList.remove('visible')}
 toggle?.addEventListener('click',()=>{
  if(window.matchMedia('(max-width:850px)').matches){sidebar?.classList.toggle('opened');scrim?.classList.toggle('visible')}
  else{root.classList.toggle('sidebar-mini');write('masakhane_sidebar',root.classList.contains('sidebar-mini')?'mini':'full')}
 });
 scrim?.addEventListener('click',closeMobile);
 document.querySelector('[data-dark-toggle]')?.addEventListener('click',()=>{
  root.dataset.theme=root.dataset.theme==='dark'?'light':'dark';write('masakhane_theme',root.dataset.theme);
 });
 const accountToggle=document.querySelector('[data-account-toggle]');
 const accountMenu=document.getElementById('account-menu');
 function closeAccount(){if(accountMenu)accountMenu.hidden=true;accountToggle?.setAttribute('aria-expanded','false')}
 accountToggle?.addEventListener('click',()=>{
  if(!accountMenu)return;const open=accountMenu.hidden;accountMenu.hidden=!open;
  accountToggle.setAttribute('aria-expanded',String(open));
 });
 document.addEventListener('click',e=>{if(e.target instanceof Element&&!e.target.closest('.account-dropdown'))closeAccount()});
 document.addEventListener('keydown',e=>{if(e.key==='Escape'){closeAccount();closeMobile()}});
 // Read-only navigation diagnostics; only page-load time, type and count.
 // Neither the user's identifier nor their annotation work is collected.
 const key='sqm_v83_overview_navigation',now=Date.now();
 try{
  const prior=JSON.parse(sessionStorage.getItem(key)||'[]');
  const list=(Array.isArray(prior)?prior:[]).filter(x=>x&&Number.isFinite(x.time)&&now-x.time<60000).slice(-19);
  const entry=performance.getEntriesByType('navigation')[0];
  list.push({time:now,type:entry?.type||'unknown'});
  sessionStorage.setItem(key,JSON.stringify(list));
  if(list.length>=3)console.warn('Masakhane V83: repeated full document loads detected. Check Network > Doc request Initiator/Response Headers. This page has no timed navigation.',{lastMinuteLoads:list.length,navigationTypes:list.map(x=>x.type)});
 }catch{/* session storage is optional */}
 // No timed functions, HTML replacement, or navigation calls are used here.
})();
