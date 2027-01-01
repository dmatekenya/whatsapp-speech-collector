/* Masakhane V75.3: independent, self-initializing native domain/topic selector.
 * Not coupled to the shared review, usability, or word-counter scripts.
 * PHP's tr_with_subdomain continues to validate all submitted pairs.
 */
(()=>{'use strict';
 const OWNER='__masakhaneTopicV753',VERSION='75.3';
 if(window[OWNER]?.version===VERSION){window[OWNER].refresh();return;}
 window[OWNER]?.dispose?.();
 // In case a V75.1/V75.2 script survived a browser cache, retire its handlers.
 try{window.__masakhaneV466Taxonomy?.dispose?.();}catch(_e){}
 const ROOT='[data-tr-taxonomy="1"]';
 const previous=new WeakMap();
 let stopped=false,observer=null,tick=null;
 const own=o=>o && Object.getPrototypeOf(o)===Object.prototype;
 function mapFor(root){
  try {const parsed=JSON.parse(root.dataset.approvedTopicMap||'{}');return own(parsed)?parsed:{};}
  catch(e){console.error('Speech Quality: invalid approved topic catalog',e);return {};}
 }
 function controls(root){return {
  domain:root.querySelector('select[name="domain"]'),
  topic:root.querySelector('select[name="subdomain"]'),
  area:root.querySelector('[data-tr-topic-area]'),
  help:root.querySelector('[data-tr-topic-guidance]')
 };}
 function one(root,force=false){
  if(stopped||!root.isConnected)return;
  const {domain,topic,area,help}=controls(root);
  if(!domain||!topic)return;
  const key=String(domain.value||'');
  const all=mapFor(root);
  const entries=own(all[key])?Object.entries(all[key]).filter(([v,l])=>v!=='' && typeof l==='string' && l.trim()!==''):[];
  const prior=previous.get(root);
  const changed=!!prior && prior.key!==key;
  const needed=force||!prior||prior.topic!==topic||changed||topic.disabled||topic.dataset.trReady!=='1';
  if(needed){
   const oldValue=changed?'':String(topic.value||topic.dataset.initial||'');
   const list=[new Option('Choose a topic','')];
   entries.forEach(([v,l])=>list.push(new Option(l,v)));
   topic.replaceChildren(...list);
   if(!changed && oldValue && entries.some(([v])=>v===oldValue))topic.value=oldValue;
   else topic.value='';
   topic.dataset.initial='';
   topic.dataset.trReady='1';
   topic.setCustomValidity('');
  }
  const ready=key.length>0&&entries.length>0;
  topic.disabled=!ready;
  topic.setAttribute('aria-disabled',String(!ready));
  if(area){area.hidden=!key;area.style.removeProperty('display');}
  const reviewForm=root.closest('form');
  const choice=reviewForm?.querySelector('input[name="usability"]:checked')?.value||'';
  const requires=reviewForm?.hasAttribute('data-tr-usability-form')?
    (choice==='usable'||choice==='usable_with_edit'):topic.dataset.baseRequired==='1';
  topic.required=Boolean(ready&&requires);
  root.dataset.topicState=ready?'ready':(key?'missing':'waiting');
  if(help)help.textContent=!key?'Choose a main domain to see its approved topics.':
   ready?`${entries.length} approved topic${entries.length===1?'':'s'} for the selected main domain.`:
   'No approved topics are configured for this domain. Contact your administrator; do not submit this review.';
  previous.set(root,{key,topic});
 }
 function refresh(){if(stopped)return;document.querySelectorAll(ROOT).forEach(r=>one(r));}
 function changed(e){
  const el=e.target;
  if(!(el instanceof HTMLSelectElement))return;
  const root=el.closest(ROOT);
  if(!root)return;
  if(el.name==='domain')one(root,true);
  else if(el.name==='subdomain')el.setCustomValidity('');
 }
 function onSubmit(e){
  const form=e.target;
  if(!(form instanceof HTMLFormElement))return;
  const root=form.querySelector(ROOT);
  if(!root)return;
  const result=form.querySelector('input[name="usability"]:checked')?.value||'';
  if(result==='not_usable')return;
  one(root);
  const {domain,topic}=controls(root),map=mapFor(root);
  if(!domain||!topic||!own(map[domain.value])||!Object.hasOwn(map[domain.value],topic.value)||!topic.value){
   e.preventDefault();e.stopImmediatePropagation();
   const message=form.querySelector('.tr-v59-form-message');
   if(message){message.hidden=false;message.textContent='Select a topic that belongs to the chosen main domain.';}
   if(topic && !topic.disabled){topic.setCustomValidity('Choose a valid topic.');topic.reportValidity?.();topic.focus();}
   else domain?.focus();
  }
 }
 function onFocus(e){if(e.target?.matches?.('select[name="subdomain"]'))refresh();}
 document.addEventListener('change',changed,true);
 document.addEventListener('input',changed,true);
 document.addEventListener('submit',onSubmit,true);
 document.addEventListener('focusin',onFocus,true);
 function boot(){
  refresh();
  if(!observer&&document.documentElement&&typeof MutationObserver!=='undefined'){
   observer=new MutationObserver(records=>{
    if(records.some(r=>Array.from(r.addedNodes).some(n=>n.nodeType===1&&(n.matches?.(ROOT)||n.querySelector?.(ROOT)))))refresh();
   });
   observer.observe(document.documentElement,{childList:true,subtree:true});
  }
  if(!tick)tick=setInterval(refresh,1200);
 }
 if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});else boot();
 window.addEventListener('pageshow',refresh);
 window[OWNER]={version:VERSION,refresh,dispose(){
  stopped=true;
  document.removeEventListener('change',changed,true);
  document.removeEventListener('input',changed,true);
  document.removeEventListener('submit',onSubmit,true);
  document.removeEventListener('focusin',onFocus,true);
  window.removeEventListener('pageshow',refresh);
  observer?.disconnect();if(tick)clearInterval(tick);
 }};
})();
