/* Masakhane V85 - complete annotation-only Profile & Security controller.
 * Preserves exactly the existing dashboard's profile and photo-editor controls.
 * Deliberately contains NO background poll/live_refresh: that endpoint is
 * not allowed by the Picture-only access guard and previously forced redirects.
 */
(()=>{'use strict';const root=document.documentElement;
const readSetting=(key)=>{try{return localStorage.getItem(key)}catch(_e){return null}};const writeSetting=(key,value)=>{try{localStorage.setItem(key,value)}catch(_e){}};const theme=readSetting('masakhane_theme');if(theme==='dark')root.dataset.theme='dark';
const sidebar=document.getElementById('sidebar');const scrim=document.querySelector('[data-scrim]');
document.querySelector('[data-sidebar-toggle]')?.addEventListener('click',()=>{if(window.matchMedia('(max-width:850px)').matches){sidebar?.classList.toggle('opened');scrim?.classList.toggle('visible');}else{root.classList.toggle('sidebar-mini');writeSetting('masakhane_sidebar',root.classList.contains('sidebar-mini')?'mini':'full');}});
scrim?.addEventListener('click',()=>{sidebar?.classList.remove('opened');scrim?.classList.remove('visible');});
if(readSetting('masakhane_sidebar')==='mini')root.classList.add('sidebar-mini');
const darkToggle=document.querySelector('[data-dark-toggle]');darkToggle?.addEventListener('click',()=>{root.dataset.theme=root.dataset.theme==='dark'?'light':'dark';writeSetting('masakhane_theme',root.dataset.theme);});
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
})();
