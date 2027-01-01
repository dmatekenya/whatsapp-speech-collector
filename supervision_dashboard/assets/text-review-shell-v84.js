/* Masakhane V84 — annotation-only Text Review shell.
 * This code does not fetch metadata, replace page HTML, or navigate on a timer.
 * It is intentionally separate from the production-supervision app.js loop.
 */
(()=>{'use strict';
 const root=document.documentElement;
 if(document.querySelector('meta[name="current-page"]')?.content!=='text_review' || root.dataset.sqmAnnotationOnly!=='true')return;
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
 // Text review remains stable until the reviewer actively navigates or submits.
})();
