/* Masakhane V92 — sequential independent QC and administrator resolutions.
 * All writes use existing authenticated Hostinger PHP POST forms and signed
 * DigitalOcean endpoints; never invoke backend APIs directly from the browser.
 * A normal POST/303 is the fully functional fallback when fetch is unavailable.
 */
(()=>{'use strict';
 if(document.querySelector('meta[name="current-page"]')?.content!=='text_review')return;
 const STAGE='[data-v92-stage]';
 let inFlight=false;
 const formError=(form,message)=>{
   const region=form?.querySelector('[data-v92-error]');
   if(region){region.textContent=message;region.hidden=false;region.setAttribute('role','alert');}
 };
 const clearError=(form)=>{
   const region=form?.querySelector('[data-v92-error]');
   if(region){region.textContent='';region.hidden=true;}
 };
 function activeTopic(form,domain){
   return [...form.querySelectorAll('select[data-tr-topic-for]')]
    .find(select=>select.dataset.trTopicFor===domain)||null;
 }
 function sync(form,changedDomain=false){
   if(!form)return;
   const mode=form.dataset.v92SaveNext;
   if(mode==='independent'){
     const decision=form.querySelector('[name="decision"]:checked')?.value||'';
     const domain=form.querySelector('select[name="domain"]');
     const taxonomy=form.querySelector('[data-v92-taxonomy]');
     const reject=form.querySelector('[data-v92-reason]');
     const flag=form.querySelector('[data-v92-note]');
     if(taxonomy)taxonomy.hidden=decision!=='approve';
     if(reject)reject.hidden=decision!=='reject';
     if(flag)flag.hidden=decision!=='flag';
     if(domain)domain.required=decision==='approve';
     if(changedDomain){
       form.querySelectorAll('select[data-tr-topic-for]').forEach(s=>s.value='');
     }
     const active=activeTopic(form,domain?.value||'');
     form.querySelectorAll('select[data-tr-topic-for]').forEach(s=>{
       s.required=decision==='approve'&&s===active;
     });
     const reason=form.querySelector('[name="reason"]');
     const note=form.querySelector('[name="note"]');
     if(reason)reason.required=decision==='reject';
     if(note)note.required=decision==='flag';
   }
   if(mode==='agreement'){
     const decision=form.querySelector('select[name="final_decision"]')?.value||'';
     const domain=form.querySelector('select[name="final_domain"]');
     if(domain)domain.required=decision==='approve';
   }
 }
 function validate(form){
   clearError(form);sync(form);
   if(form.dataset.v92SaveNext==='checks'){
     const selected=form.querySelector('[name="finding"]:checked')?.value||'';
     if(!selected){formError(form,'Choose Verify, Disagree / Return, Reject or Flag.');return false;}
     if(selected!=='pass'&&(form.querySelector('[name="note"]')?.value.trim()?.length||0)<5){formError(form,'Explain the finding (minimum five characters).');return false;}
   }else if(form.dataset.v92SaveNext==='independent'){
     const selected=form.querySelector('[name="decision"]:checked')?.value||'';
     if(!selected){formError(form,'Choose Approve, Reject, or Flag first.');return false;}
     if(selected==='approve'){
       const domain=form.querySelector('select[name="domain"]')?.value||'';
       const topic=activeTopic(form,domain);
       if(!domain||!topic?.value){
         formError(form,'Select an approved main domain and its associated topic.');
         (topic||form.querySelector('select[name="domain"]'))?.focus();
         return false;
       }
     }
     if(selected==='reject'&&!form.querySelector('[name="reason"]')?.value.trim()){
       formError(form,'Provide a rejection reason.');return false;
     }
     if(selected==='flag'&&!form.querySelector('[name="note"]')?.value.trim()){
       formError(form,'Explain why you flagged this item.');return false;
     }
   }else if(form.dataset.v92SaveNext==='agreement'){
     if(!form.querySelector('select[name="final_decision"]')?.value){formError(form,'Choose a final decision.');return false;}
     if(form.querySelector('select[name="final_decision"]').value==='approve'&&!form.querySelector('select[name="final_domain"]')?.value){
       formError(form,'Choose the final domain for an approved item.');return false;
     }
   }
   if(!form.checkValidity()){
     form.reportValidity?.();return false;
   }
   return true;
 }
 function init(stage=document){stage.querySelectorAll('form[data-v92-save-next]').forEach(f=>sync(f));}
 // Controls are progressively enhanced: the server still accepts a regular
 // form submission and performs a safe HTTP 303 redirect to the next task.
 document.addEventListener('change',e=>{
   if(!(e.target instanceof Element))return;
   const form=e.target.closest('form[data-v92-save-next]');
   if(form){sync(form,e.target.matches('select[name="domain"]'));clearError(form);}
 },true);
 document.addEventListener('input',e=>{
   const target=e.target;
   if(target instanceof Element){const form=target.closest('form[data-v92-save-next]');if(form)clearError(form);}
 });
 document.addEventListener('keydown',e=>{
   if(e.key!=='Enter'||!(e.ctrlKey||e.metaKey)||e.repeat)return;
   const target=e.target;
   if(!(target instanceof Element))return;
   const form=target.closest('form[data-v92-save-next]');
   if(!form||inFlight)return;
   e.preventDefault();form.requestSubmit();
 });
 document.addEventListener('submit',async e=>{
   const form=e.target;
   if(!(form instanceof HTMLFormElement)||!form.matches('form[data-v92-save-next]'))return;
   if(e.defaultPrevented)return;
   if(!validate(form)){e.preventDefault();return;}
   // When fetch/FormData are unsupported, the browser's native POST is safe.
   if(typeof window.fetch!=='function'||typeof window.FormData!=='function')return;
   e.preventDefault();
   if(inFlight)return;
   inFlight=true;
   const button=form.querySelector('button[type="submit"]');
   const buttonLabel=button?.textContent||'Save & next';
   if(button){button.disabled=true;button.setAttribute('aria-busy','true');button.textContent='Saving…';}
   try{
     const result=await fetch(form.action,{
       method:'POST',body:new FormData(form),credentials:'same-origin',
       redirect:'follow',cache:'no-store',headers:{'X-Requested-With':'Masakhane-V92'}
     });
     const html=await result.text();
     const doc=new DOMParser().parseFromString(html,'text/html');
     const src=doc.querySelector(`${STAGE}[data-v92-stage="${form.dataset.v92SaveNext}"]`);
     const target=form.closest(STAGE);
     // A successful PHP POST always ends with a 303 redirect. An error page
     // returns directly, and MUST NOT replace the original unsaved form.
     if(!result.ok||!result.redirected){
       const err=doc.querySelector('.tr-alert.tr-error')?.textContent?.trim();
       formError(form,err||'Save was not confirmed. Your answers remain on this screen. Check the connection before retrying.');
       return;
     }
     if(!src||!target){
       // An auth redirect or changed site template should not be parsed as
       // success. Navigate so authentication and error UI can be shown.
       if(new URL(result.url).origin===location.origin)location.assign(result.url);
       else formError(form,'The response could not be verified. Open the review page again before resubmitting.');
       return;
     }
     // Only the specific review panel changes, not the app shell or other
     // workflow tabs. Progress counters are supplied by the signed backend.
     const newStage=document.importNode(src,true);
     target.replaceWith(newStage);
     init(newStage);
     if(new URL(result.url).origin===location.origin)history.replaceState(null,'',result.url);
     newStage.scrollIntoView({block:'start',behavior:'auto'});
     const heading=newStage.querySelector('#tr-v92-current-title, h2, h3');
     if(heading){heading.setAttribute('tabindex','-1');heading.focus({preventScroll:true});}
     const live=document.getElementById('tr-v92-live');
     if(live)live.textContent=form.dataset.v92SaveNext==='agreement'?'Resolution saved. Next disagreement loaded.':form.dataset.v92SaveNext==='checks'?'Quality check saved. Next pending review loaded.':'Review saved. Next assigned item loaded.';
   }catch(error){
     formError(form,'Connection interrupted. Save was not confirmed. Your answers remain here; verify your queue before resubmitting.');
   }finally{
     inFlight=false;
     if(button?.isConnected){button.disabled=false;button.removeAttribute('aria-busy');button.textContent=buttonLabel;}
   }
 });
 function boot(){
   if(!document.getElementById('tr-v92-live')){
     const announcer=document.createElement('div');
     announcer.id='tr-v92-live';announcer.className='tr-v92-screenreader';announcer.setAttribute('aria-live','polite');
     document.body.append(announcer);
   }
   init();
 }
 if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});else boot();
})();
