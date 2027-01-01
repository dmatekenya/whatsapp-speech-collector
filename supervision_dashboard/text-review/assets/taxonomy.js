/* Masakhane V75 — complete responsive domain-scoped topic controller.
 * IMPORTANT: Android native select menus receive ONLY the topics belonging to
 * the chosen domain; no hidden optgroups, cross-domain options or fake filters.
 * The PHP server independently validates every submitted domain/topic pair.
 */
(()=>{'use strict';
  const VERSION='75-mobile-domain';
  const OWNER='__masakhaneV466Taxonomy'; // Keep compatibility with V59 text.js.
  if(window[OWNER]?.version===VERSION){window[OWNER].refresh?.();return;}
  try{window[OWNER]?.dispose?.();}catch(_e){}
  const known=new WeakMap();
  let stopped=false;
  let observer=null;
  const own='[data-tr-taxonomy="1"]';
  const isDict=v=>v!==null && typeof v==='object' && !Array.isArray(v);
  function parsed(root){
    try { const data=JSON.parse(root.getAttribute('data-approved-topic-map')||'{}'); return isDict(data)?data:{}; }
    catch(_e){return {};}
  }
  function within(root){
    return {
      domain:root.querySelector('select[name="domain"]'),
      topic:root.querySelector('select[name="subdomain"]'),
      area:root.querySelector('#tr-topic-area'),
      help:root.querySelector('#tr-topic-guidance'),
    };
  }
  function refreshOne(root,reset=false){
    if(stopped || !root?.isConnected)return;
    const {domain,topic,area,help}=within(root);
    if(!domain || !topic)return;
    const d=domain.value||'';
    const prev=known.get(root);
    // Leave selected topics alone on repeated page refreshes; only rebuild when
    // selected domain changes, initialising a new rendered form, or asked reset.
    if(!reset && prev?.domain===d && prev.topic===topic)return;
    const catalog=parsed(root);
    const choices=isDict(catalog[d])?catalog[d]:null;
    const existing=(prev && prev.domain!==d) ? '' : (topic.value||topic.dataset.initial||'');
    const list=[new Option('Choose a topic','')];
    if(choices){
      for(const [key,label] of Object.entries(choices)){
        if(typeof key==='string' && typeof label==='string' && key && label.trim()){
          list.push(new Option(label,key));
        }
      }
    }
    topic.replaceChildren(...list);
    const valid=!reset && list.some(option=>option.value===existing && existing!=='');
    topic.value=valid?existing:'';
    topic.dataset.initial='';
    const ready=Boolean(d && choices && list.length>1);
    topic.disabled=!ready;
    if(area)area.hidden=!d;
    if(help){
      help.textContent=!d?'Select a main domain to see its topics.':
        (ready?`${list.length-1} topic${list.length===2?'':'s'} in the selected main domain.`:
          'No approved topics are configured for this main domain. Contact an administrator.');
    }
    known.set(root,{domain:d,topic});
    // Do not synthesize a topic change event here: some V59 controllers call
    // refresh() from their change handler and would otherwise loop.
  }
  function refresh(){
    if(stopped)return;
    for(const root of document.querySelectorAll(own))refreshOne(root);
  }
  function onChange(ev){
    const target=ev.target;
    if(!(target instanceof HTMLSelectElement) || target.name!=='domain')return;
    const root=target.closest(own);
    if(!root)return;
    refreshOne(root,true);
  }
  function onSubmit(ev){
    const form=ev.target;
    if(!(form instanceof HTMLFormElement))return;
    const root=form.querySelector(own);
    if(!root)return;
    const {domain,topic}=within(root);
    if(!domain||!topic)return;
    const verdict=form.querySelector('input[name="usability"]:checked')?.value||'';
    // "Not usable" follows separate rejection validation: no taxonomy needed.
    if(verdict==='not_usable')return;
    const d=domain.value;
    const map=parsed(root);
    if(!d || !topic.value || !isDict(map[d]) || !Object.prototype.hasOwnProperty.call(map[d],topic.value)){
      ev.preventDefault();ev.stopImmediatePropagation();
      if(!d)domain.focus();else if(!topic.disabled)topic.focus();else domain.focus();
      if(!topic.disabled)topic.setCustomValidity('Choose a topic belonging to the selected main domain.');
      topic.reportValidity?.();
    }
  }
  function onTopicChange(ev){
    const t=ev.target;
    if(t instanceof HTMLSelectElement && t.name==='subdomain' && t.closest(own))t.setCustomValidity('');
  }
  document.addEventListener('change',onChange,true);
  document.addEventListener('change',onTopicChange,true);
  document.addEventListener('submit',onSubmit,true);
  function boot(){
    refresh();
    if(observer || !document.documentElement)return;
    observer=new MutationObserver(records=>{
      // Observe late-inserted review forms; no repeated rebuild for stable roots.
      if(records.some(r=>r.addedNodes.length))refresh();
    });
    observer.observe(document.documentElement,{childList:true,subtree:true});
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot,{once:true});
  else boot();
  window[OWNER]={version:VERSION,refresh,dispose(){
    stopped=true;
    document.removeEventListener('change',onChange,true);
    document.removeEventListener('change',onTopicChange,true);
    document.removeEventListener('submit',onSubmit,true);
    observer?.disconnect();
  }};
})();
