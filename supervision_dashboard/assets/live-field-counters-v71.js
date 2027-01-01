/* Masakhane V71 — source-scoped word and character counters.
 * Prevents unrelated form fields from claiming the nearby #tr-count.
 * Rules come from an individual field's attributes or its own label only.
 * Never changes user-entered text or backend annotation decisions.
 */
(() => {
 'use strict';
 const KEY='__sqmLiveCountersV71';
 if(window[KEY]?.ready)return;
 const health={version:'71',ready:false,attached:0,updated:0,last:null};
 window[KEY]=health;
 const mounted=new Map();
 const numeric=value=>{const n=Number(value);return Number.isInteger(n)&&n>0&&n<=100000?n:0;};
 const words=value=>{const v=String(value??'').trim();return v?v.split(/\s+/u).length:0;};
 const chars=value=>String(value??'').length; // Matches native HTML maxlength (UTF-16 units).
 function eligible(el){
   if(!(el instanceof HTMLTextAreaElement||el instanceof HTMLInputElement)||!el.isConnected||el.disabled)return false;
   if(el.matches('[readonly],[data-no-counter],[data-sqm-no-count]')||el.closest('template,[hidden]'))return false;
   if(el instanceof HTMLInputElement){
     if(!['text','tel','url','search'].includes(el.type))return false;
     if(el.closest('.sqm-auth-card,.sqm-reset-code'))return false;
   }
   return true;
 }
 function closeEvidence(el){
   // Only an unambiguous single-field label/group can provide a declared limit.
   // V70 scanned three ancestor levels, sometimes finding another textarea's
   // `0 / 50 words` and then overwriting that other textarea's counter.
   const label=el.closest('label');
   let region=label||el.parentElement;
   if(!region)return '';
   if(region.querySelectorAll('input:not([type=hidden]):not([type=radio]):not([type=checkbox]),textarea').length!==1)return '';
   let parts=[];
   for(const child of region.querySelectorAll('small,p,[data-word-limit],[data-char-limit],.hint,.help')){
      if(child.matches('[data-sqm-counter-v71],.sqm-live-message-v71')||child.contains(el))continue;
      const text=child.textContent?.trim()||'';
      if(text.length<=200)parts.push(text);
   }
   return parts.join(' ').slice(0,800);
 }
 function parseWords(s){
   let m=s.match(/\b(?:allowed|permitted|between|range)\s*:?\s*(\d+)\s*[-–—]\s*(\d+)\s*words?\b/i);
   if(m)return{unit:'words',min:Number(m[1]),max:numeric(m[2])};
   m=s.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than|at most)\s*:?\s*(\d+)\s*words?\b/i);
   if(m)return{unit:'words',min:0,max:numeric(m[1])};
   m=s.match(/\b\d+\s*\/\s*(\d+)\s*words?\b/i);
   return m?{unit:'words',min:0,max:numeric(m[1])}:null;
 }
 function parseChars(s){
   let m=s.match(/\b(?:allowed|permitted|between|range)\s*:?\s*(\d+)\s*[-–—]\s*(\d+)\s*characters?\b/i);
   if(m)return{unit:'characters',min:Number(m[1]),max:numeric(m[2])};
   m=s.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than|at most)\s*:?\s*(\d+)\s*characters?\b/i);
   if(m)return{unit:'characters',min:0,max:numeric(m[1])};
   m=s.match(/\b\d+\s*\/\s*(\d+)\s*characters?\b/i);
   return m?{unit:'characters',min:0,max:numeric(m[1])}:null;
 }
 function rule(el){
   const d=el.dataset;
   let max=numeric(d.maxWords||d.wordMax||d.wordLimit||d.wordsMax||d.wordCountMax);
   if(max)return{unit:'words',min:numeric(d.minWords||d.wordMin),max};
   // Native maxlength MUST take priority: it belongs to this precise field,
   // even if there is a nearby (unrelated) word count.
   max=numeric(d.maxChars||d.charLimit||el.getAttribute('maxlength'));
   if(max)return{unit:'characters',min:numeric(el.getAttribute('minlength')),max};
   const e=closeEvidence(el);
   return parseWords(e)||parseChars(e);
 }
 function findOwnExisting(el,r){
   // Counter must be in the SAME single-field label as its textarea.
   const label=el.closest('label');
   const container=label||el.parentElement;
   if(!container || container.querySelectorAll('textarea,input:not([type=hidden]):not([type=radio]):not([type=checkbox])').length!==1)return null;
   for(const candidate of container.querySelectorAll('small,output,[data-counter],[data-word-count]')){
     if(candidate.closest('label')!==el.closest('label'))continue;
     if(candidate.matches('[data-sqm-counter-v71]'))continue;
     if(candidate.querySelector('textarea,input'))continue;
     const m=(candidate.textContent||'').match(/^\s*\d+\s*\/\s*(\d+)\s*(words?|characters?)\s*$/i);
     if(m&&Number(m[1])===r.max && (r.unit==='words'?/^words?$/i:/^characters?$/i).test(m[2]))return candidate;
   }
   return null;
 }
 function mount(el){
   if(!eligible(el)||mounted.has(el))return;
   const r=rule(el);
   if(!r?.max)return;
   let display=findOwnExisting(el,r);
   if(!display){display=document.createElement('output');el.insertAdjacentElement('afterend',display);}
   display.classList.add('sqm-live-counter-v71');
   display.dataset.sqmCounterV71=r.unit;
   display.setAttribute('aria-live','off');
   const msg=document.createElement('span');
   msg.className='sqm-live-message-v71';
   msg.setAttribute('role','status');
   msg.setAttribute('aria-live','polite');
   display.insertAdjacentElement('afterend',msg);
   mounted.set(el,{el,r,display,msg,lastValidity:''});
   health.attached++;
   sync(mounted.get(el));
 }
 function sync(x){
   if(!x.el.isConnected||!x.display.isConnected)return;
   const count=x.r.unit==='words'?words(x.el.value):chars(x.el.value);
   const text=`${count} / ${x.r.max} ${x.r.unit}`;
   if(x.display.textContent!==text){x.display.textContent=text;health.updated++;}
   const over=count>x.r.max,at=count===x.r.max;
   x.display.classList.toggle('sqm-counter-over-v71',over);
   x.display.classList.toggle('sqm-counter-at-v71',at);
   x.el.classList.toggle('sqm-field-over-v71',over);
   const plural=count-x.r.max===1?x.r.unit.slice(0,-1):x.r.unit;
   const message=over?`Over the limit by ${count-x.r.max} ${plural}. Please shorten your text.`:at?`Maximum ${x.r.unit} reached.`:'';
   if(x.msg.textContent!==message)x.msg.textContent=message;
   x.msg.classList.toggle('sqm-message-over-v71',over);
   // Only native fields without maxlength and explicit word limits need an
   // additional HTML validity error. Existing backend checks are unchanged.
   if(typeof x.el.setCustomValidity==='function'){
     if(over&&(x.r.unit==='words'||!x.el.hasAttribute('maxlength'))){
       if(!x.lastValidity||x.el.validationMessage===x.lastValidity){x.el.setCustomValidity(message);x.lastValidity=message;}
     }else if(x.lastValidity&&x.el.validationMessage===x.lastValidity){x.el.setCustomValidity('');x.lastValidity='';}
   }
   health.last={unit:x.r.unit,count,max:x.r.max};
 }
 function scan(root=document){
   if(!root?.querySelectorAll)return;
   if(root.matches?.('textarea,input'))mount(root);
   root.querySelectorAll('textarea,input').forEach(mount);
   for(const [el,x]of mounted){if(!el.isConnected||!x.display.isConnected)mounted.delete(el);}
 }
 function updateOne(el){if(!mounted.has(el))mount(el);const x=mounted.get(el);if(x)sync(x);}
 function boot(){
   if(health.ready)return;
   health.ready=true;scan();
   for(const name of ['input','change','keyup','compositionend','focusin']){
     document.addEventListener(name,event=>{
       const el=event.target;
       if(el instanceof HTMLTextAreaElement||el instanceof HTMLInputElement)updateOne(el);
     },true);
   }
   const observer=new MutationObserver(records=>{
     for(const r of records)for(const node of r.addedNodes)if(node.nodeType===1)scan(node);
   });
   observer.observe(document.documentElement,{childList:true,subtree:true});
   window.setInterval(()=>{scan();for(const x of mounted.values())sync(x);},300);
   window.addEventListener('pageshow',()=>{scan();for(const x of mounted.values())sync(x);});
 }
 if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});else boot();
})();
