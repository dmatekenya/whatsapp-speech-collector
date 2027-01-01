/* Masakhane V59 — full text review controller (roles, counters, usability flow).
 * The signed DigitalOcean endpoint remains the authority for writes. */
(()=>{'use strict';
const KEY='__masakhaneV59TextController';
const OLD=['__masakhaneV48TextController','__masakhaneV464TextController','__masakhaneV465TextController','__masakhaneV466TextController'];
for(const k of OLD)window[k]?.dispose?.();
window[KEY]?.dispose?.();
const bound=new WeakSet();
const countWords=text=>{const v=text.trim();return v?v.split(/\s+/u).length:0;};
function counter(editor,validateNow=false){
 const form=editor.closest('form');
 const target=form?.querySelector('#tr-count');
 const warning=form?.querySelector('#tr-v59-word-error');
 if(!target)return true;
 const n=countWords(editor.value),max=Number(editor.dataset.maxWords)||55,min=Number(editor.dataset.minWords)||3;
 target.textContent=n+' / '+max+' words';
 const invalid=n>max||(validateNow&&n<min);
 target.dataset.state=invalid?'error':'ok';
 if(warning)warning.textContent=n>max?`Too many words. Remove ${n-max} word${n-max===1?'':'s'} before submitting.`:(validateNow&&n<min?`At least ${min} words are required.`:'');
 editor.setAttribute('aria-invalid',invalid?'true':'false');
 const message=form?.querySelector('#tr-v49-validation-message');
 if(message&&editor.getAttribute('aria-invalid')==='false'){message.hidden=true;message.style.display='none';message.textContent='';}
 return !invalid;
}
function syncLegacy(form){
 if(form.hasAttribute('data-tr-usability-form'))return;
 const decision=form.querySelector('select[name=decision]'),reason=form.querySelector('input[name=reason]'),row=form.querySelector('[data-tr-rejection-reason]');
 if(!decision||!reason||!row)return;
 const rejecting=decision.value==='reject';
 reason.required=rejecting;reason.disabled=false;row.hidden=false;row.style.removeProperty('display');
 row.setAttribute('aria-hidden',rejecting?'false':'true');
 decision.setAttribute('aria-expanded',rejecting?'true':'false');
}
/* V75.4: check only the visible, selected-domain topic control. */
function v754ActiveTopic(form){
 const domain=form.querySelector('select[name="domain"]')?.value||'';
 return Array.from(form.querySelectorAll('select[data-tr-topic-for]'))
  .find(s=>s.dataset.trTopicFor===domain)||null;
}
function syncUsability(form){
 const selected=form.querySelector('input[name="usability"]:checked')?.value||'';
 const edit=selected==='usable_with_edit',classify=selected==='usable'||edit,unusable=selected==='not_usable';
 const editor=form.querySelector('#tr-editor');
 const backend=form.querySelector('input[name="decision"]');
 const domain=form.querySelector('select[name="domain"]');
 const topic=v754ActiveTopic(form);
 const reason=form.querySelector('select[name="reason_choice"]');
 const other=form.querySelector('textarea[name="reason_other"]');
 if(backend)backend.value=unusable?'reject':'approve';
 if(editor){
   // An unedited approval must always transmit the submitted version.
   if(form.dataset.editWasActive==='1'&&!edit){editor.dataset.savedRevision=editor.value;editor.value=editor.dataset.original||'';}
   else if(edit&&form.dataset.editWasActive!=='1'&&editor.dataset.savedRevision!==undefined){editor.value=editor.dataset.savedRevision;}
   form.dataset.editWasActive=edit?'1':'0';
   editor.required=edit;
   counter(editor);
 }
 if(domain)domain.required=classify;
 if(topic)topic.required=classify&&!topic.disabled&&!!domain?.value;
 if(reason)reason.required=unusable;
 if(other)other.required=unusable&&reason?.value==='other';
 window.__masakhaneV466Taxonomy?.refresh?.();
}
function showError(form,text){
 const msg=form.querySelector('.tr-v59-form-message');
 if(msg){msg.textContent=text;msg.hidden=false;msg.scrollIntoView?.({block:'nearest',behavior:'auto'});}
}
function clearError(form){const msg=form?.querySelector('.tr-v59-form-message');if(msg){msg.textContent='';msg.hidden=true;}}
function checkUsability(form){
 syncUsability(form);
 const state=form.querySelector('input[name="usability"]:checked')?.value||'';
 if(!state){showError(form,'Choose whether the prompt is usable.');return false;}
 const editor=form.querySelector('#tr-editor');
 if(state==='usable_with_edit'){
   if(!editor || !counter(editor,true)){showError(form,'Correct the text length before submitting.');return false;}
   const normalize=s=>s.trim().replace(/\s+/gu,' ');
   if(normalize(editor.value)===normalize(editor.dataset.original||'')){
     showError(form,'Make a meaningful edit, or choose Usable if the original text needs no change.');return false;
   }
 }
 if(state!=='not_usable'){
   if(!form.querySelector('[name=domain]')?.value){showError(form,'Choose the main domain.');return false;}
   if(!v754ActiveTopic(form)?.value){showError(form,'Choose a topic under that main domain.');return false;}
 }else{
   const reason=form.querySelector('[name=reason_choice]')?.value||'';
   if(!reason){showError(form,'Select a reason for Not usable.');return false;}
   if(reason==='other'&&!form.querySelector('[name=reason_other]')?.value.trim()){
     showError(form,'Explain the Other reason.');return false;
   }
 }
 return true;
}
function onChange(event){
 const form=event.target?.closest?.('form[data-tr-decision-form]');
 if(form){
   if(form.hasAttribute('data-tr-usability-form')){
    if(event.target.matches('[name=domain]')){
      form.querySelectorAll('select[data-tr-topic-for]').forEach(s=>{s.value='';s.required=false;});
    }
    if(event.target.matches('[name=usability], [name=reason_choice], [name=domain], select[data-tr-topic-for]')){
      syncUsability(form);clearError(form);
    }
   }
   else syncLegacy(form);
 }
}
function onInput(event){
 const e=event.target;
 if(e?.matches?.('textarea[data-max-words]')){counter(e);clearError(e.closest('form'));}
}
function onSubmit(event){
 const form=event.target;
 if(!(form instanceof HTMLFormElement))return;
 const editor=form.querySelector('textarea[data-max-words]');
 if(form.hasAttribute('data-tr-usability-form')){
   if(!checkUsability(form)){event.preventDefault();event.stopImmediatePropagation();return;}
 }else if(editor && !counter(editor,true)){
   event.preventDefault();event.stopImmediatePropagation();return;
 }
}
document.addEventListener('change',onChange,true);
document.addEventListener('input',onInput,true);
document.addEventListener('submit',onSubmit,true);
function init(){
 const rolesForm=document.querySelector('.tr-role-manage');
 if(rolesForm&&!bound.has(rolesForm)){
  bound.add(rolesForm);
  const boxes=Array.from(rolesForm.querySelectorAll('input[type=checkbox][data-role-kind]'));
  const signature=()=>boxes.map(b=>b.checked?'1':'0').join('');
  const original=signature(),unsaved=rolesForm.querySelector('.tr-role-unsaved');
  function update(){
   for(const kind of ['sentence','starter','creator','supervisor']){
    const counter=document.querySelector('.tr-role-summary [data-role-count="'+kind+'"]');
    if(counter)counter.textContent=String(boxes.filter(b=>b.dataset.roleKind===kind&&b.checked).length);
   }
   for(const reviewer of rolesForm.querySelectorAll('article.tr-role-person')){
    const n=reviewer.querySelectorAll('input[type=checkbox]:checked').length;
    const badge=reviewer.querySelector('[data-role-badge]');
    if(badge)badge.textContent=n===0?'No roles':n+' '+(n===1?'role':'roles');
   }
   if(unsaved)unsaved.hidden=signature()===original;
  }
  rolesForm.addEventListener('change',update);update();
 }
 for(const editor of document.querySelectorAll('textarea[data-max-words]')){counter(editor);}
 for(const form of document.querySelectorAll('form[data-tr-decision-form]')){
   if(form.hasAttribute('data-tr-usability-form'))syncUsability(form);
   else syncLegacy(form);
   if(bound.has(form))continue;
   bound.add(form);
   form.addEventListener('submit',()=>{
     if(form.dataset.submitting==='1')return;
     form.dataset.submitting='1';
     const button=form.querySelector('button[type=submit]');
     if(button){button.disabled=true;button.setAttribute('aria-busy','true');button.textContent='Saving review…';}
   });
 }
}
function refresh(){init();}
window[KEY]={refresh,dispose(){
  document.removeEventListener('change',onChange,true);
  document.removeEventListener('input',onInput,true);
  document.removeEventListener('submit',onSubmit,true);
  window.removeEventListener('pageshow',refresh);
  observer?.disconnect();
}};
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',refresh,{once:true});else refresh();
window.addEventListener('pageshow',refresh);
let observer=null;
if(typeof MutationObserver==='function'){
 observer=new MutationObserver(records=>{
  if(records.some(r=>Array.from(r.addedNodes).some(n=>n.nodeType===1&&
   (n.matches?.('form[data-tr-decision-form],textarea[data-max-words],.tr-role-manage')||
    n.querySelector?.('form[data-tr-decision-form],textarea[data-max-words],.tr-role-manage')))))refresh();
 });
 observer.observe(document.documentElement,{childList:true,subtree:true});
}
})();
