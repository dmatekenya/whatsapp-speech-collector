/* Masakhane V82 — isolated Picture workspace shell.
   Loads only on page=prompt_review; suppresses unrelated live content refresh and
   contributor search logic without changing the rest of the dashboard. */
(()=>{'use strict';
const root=document.documentElement;
const sidebar=document.getElementById('sidebar');
const scrim=document.querySelector('[data-scrim]');
const toggle=document.querySelector('[data-sidebar-toggle]');
function stored(key){try{return localStorage.getItem(key);}catch(_e){return null;}}
function save(key,value){try{localStorage.setItem(key,value);}catch(_e){}}
if(stored('masakhane_theme')==='dark')root.dataset.theme='dark';
if(stored('masakhane_sidebar')==='mini')root.classList.add('sidebar-mini');
toggle?.addEventListener('click',()=>{
 if(window.matchMedia('(max-width:850px)').matches){
  sidebar?.classList.toggle('opened');scrim?.classList.toggle('visible');
 }else{root.classList.toggle('sidebar-mini');save('masakhane_sidebar',root.classList.contains('sidebar-mini')?'mini':'full');}
});
scrim?.addEventListener('click',()=>{sidebar?.classList.remove('opened');scrim?.classList.remove('visible');});
document.querySelector('[data-dark-toggle]')?.addEventListener('click',()=>{
 root.dataset.theme=root.dataset.theme==='dark'?'light':'dark';save('masakhane_theme',root.dataset.theme);
});
const accountToggle=document.querySelector('[data-account-toggle]');
const accountMenu=document.getElementById('account-menu');
function closeAccount(){if(!accountMenu||!accountToggle)return;accountMenu.hidden=true;accountToggle.setAttribute('aria-expanded','false');}
accountToggle?.addEventListener('click',()=>{if(!accountMenu)return;const open=accountMenu.hidden;accountMenu.hidden=!open;accountToggle.setAttribute('aria-expanded',String(open));});
document.addEventListener('click',e=>{if(!e.target.closest('.account-dropdown'))closeAccount();});
document.addEventListener('keydown',e=>{if(e.key==='Escape')closeAccount();});
// Route diagnostic: metadata only, no candidate names, tokens, media URLs or personal data.
// Allows a future report to distinguish an intentional link from background navigation.
let lastUserNavigation='none';
document.addEventListener('click',e=>{
 const target=e.target instanceof Element?e.target:null;
 const anchor=target?.closest('a[href]');
 if(anchor&&anchor.origin===location.origin){
  const dest=new URL(anchor.href);lastUserNavigation='link:'+String(dest.searchParams.get('page')||'index');
 }
},true);
document.addEventListener('submit',e=>{lastUserNavigation='form:'+String(e.target?.getAttribute('action')||'');},true);
window.addEventListener('pagehide',()=>{
 try{sessionStorage.setItem('sqm_picture_v82_last_exit',JSON.stringify({at:Date.now(),source:'prompt_review',action:lastUserNavigation}));}
 catch(_e){}
});
})();
