/* Masakhane V15 study-shell controls: no production auto-sync or page replacement.
 * Purely presentational interactions plus read-only notification status refresh. */
(()=>{'use strict';
 const root=document.documentElement;
 const safeStorage={get(key){try{return window.localStorage.getItem(key);}catch(_){return null;}},set(key,value){try{window.localStorage.setItem(key,value);}catch(_){}}};
 if(safeStorage.get('masakhane_theme')==='dark')root.dataset.theme='dark';
 const sidebar=document.getElementById('sidebar'),scrim=document.querySelector('[data-scrim]');
 const toggle=document.querySelector('[data-sidebar-toggle]');
 if(safeStorage.get('masakhane_sidebar')==='mini')root.classList.add('sidebar-mini');
 const mobile=()=>window.matchMedia('(max-width:850px)').matches;
 const closeSidebar=()=>{sidebar?.classList.remove('opened');scrim?.classList.remove('visible');toggle?.setAttribute('aria-expanded','false');};
 toggle?.addEventListener('click',()=>{if(mobile()){const open=!sidebar?.classList.contains('opened');sidebar?.classList.toggle('opened',open);scrim?.classList.toggle('visible',open);toggle.setAttribute('aria-expanded',String(open));}else{root.classList.toggle('sidebar-mini');safeStorage.set('masakhane_sidebar',root.classList.contains('sidebar-mini')?'mini':'full');}});
 scrim?.addEventListener('click',closeSidebar);
 document.querySelector('[data-dark-toggle]')?.addEventListener('click',()=>{root.dataset.theme=root.dataset.theme==='dark'?'light':'dark';safeStorage.set('masakhane_theme',root.dataset.theme);});
 const menu=document.getElementById('account-menu'),userToggle=document.querySelector('[data-account-toggle]');
 const closeMenu=()=>{if(menu&&userToggle){menu.hidden=true;userToggle.setAttribute('aria-expanded','false');}};
 userToggle?.addEventListener('click',()=>{if(!menu)return;const open=menu.hidden;menu.hidden=!open;userToggle.setAttribute('aria-expanded',String(open));});
 document.addEventListener('click',event=>{if(!event.target.closest('.account-dropdown'))closeMenu();});
 document.addEventListener('keydown',event=>{if(event.key==='Escape'){closeMenu();closeSidebar();}});
 const clock=document.querySelector('[data-current-time]');
 if(clock){const start=performance.now(),baseline=Number(clock.dataset.serverEpochMs),formatter=new Intl.DateTimeFormat('en-GB',{timeZone:'Africa/Blantyre',day:'2-digit',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'});
  const paint=()=>{const stamp=Number.isFinite(baseline)&&baseline>0?baseline+performance.now()-start:Date.now();const b=Object.fromEntries(formatter.formatToParts(new Date(stamp)).map(x=>[x.type,x.value]));clock.textContent=`Current Time: ${b.day} ${b.month} ${b.year}, ${b.hour}:${b.minute}:${b.second}`;};paint();window.setInterval(paint,1000);}
 // Read-only metadata refresh of the production notification badge; NO live_refresh POST.
 const refreshBadge=async()=>{if(document.hidden)return;try{const r=await fetch('index.php?page=api_status',{credentials:'same-origin',cache:'no-store'});if(!r.ok)return;const data=await r.json();if(!Number.isFinite(Number(data.unread)))return;const n=Math.max(0,Math.trunc(Number(data.unread)));document.querySelectorAll('.badge-count,.unread-pill').forEach(el=>{el.hidden=n===0;el.textContent=n>99?'99+':String(n);});}catch(_){}};
 window.setInterval(refreshBadge,30000);
})();
