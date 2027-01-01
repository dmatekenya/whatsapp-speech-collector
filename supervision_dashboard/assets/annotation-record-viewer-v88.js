/* V88 read-only record drill-down. No background polling, data mutation or invented records. */
(()=>{'use strict';
const panel=document.getElementById('pa-review-records');
if(!panel||!document.getElementById('pa-overview'))return;
const $=id=>document.getElementById(id);
const title=$('pa-record-title'),status=$('pa-record-status'),list=$('pa-record-list');
const domain=$('pa-record-domain'),topic=$('pa-record-topic');
const close=$('pa-record-close'),prev=$('pa-record-prev'),next=$('pa-record-next');
let active=null,page=1,request=0,abort=null,lastTopics={};
const kindNames={picture:'Pictures',sentence:'Sentences',conversation_starter:'Conversation starters'};
const metricNames={annotated:'Completed annotations',classified:'Classified by domain',revised:'Revised and approved',unusable:'Not usable'};
const intl=new Intl.NumberFormat('en-GB');
function node(tag,text,cls){const x=document.createElement(tag);if(cls)x.className=cls;if(text!==undefined)x.textContent=String(text);return x;}
function options(el,items,current=''){
 el.replaceChildren();for(const [value,label] of items){const o=new Option(label,value);el.add(o);}if([...el.options].some(x=>x.value===current))el.value=current;
}
function domainOptions(card){const data=[['','All domains']];const seen=new Set();
 for(const btn of card.querySelectorAll('.pa-domain')){
  const caption=btn.querySelector('.pa-domain-name')?.textContent?.trim()||'';
  const key=btn.dataset.paDomain||'';
  if(key&&!seen.has(key)){data.push([key,caption||key.replace(/[-_]/g,' ')]);seen.add(key);}
 }
 return data;
}
function matchCardKind(kind){return document.querySelector('#pa-overview [data-pa-kind="'+kind+'"]');}
function ensureTopics(topics,preserve=''){
 if(!topics||typeof topics!=='object')return;
 lastTopics=topics;
 const entries=Array.isArray(topics)?topics.map(t=>[t,t]):Object.entries(topics);
 const allowed=entries.filter(x=>x.length===2&&typeof x[0]==='string'&&typeof x[1]==='string');
 options(topic,[['','All topics'],...allowed],preserve);
}
function render(items,isPicture){
 list.replaceChildren();
 if(!items.length){list.append(node('p','No completed records match these filters.','pa-record-empty'));return;}
 const table=node('table',undefined,'pa-record-table');
 const h=node('thead'),row=node('tr');
 for(const name of [isPicture?'Picture':'Reviewed text','Main domain','Topic','Decision','Reviewed by','Reviewed on']){
  const cell=node('th',name);cell.scope='col';row.append(cell);
 }
 h.append(row);table.append(h);const body=node('tbody');
 for(const item of items){const tr=node('tr');
  const first=node('td');
  if(isPicture){
   first.append(node('strong',item.filename||item.id||'Picture'));
   if(/^[a-zA-Z0-9][a-zA-Z0-9-]{7,79}$/.test(item.id||'')){
    const preview=node('button','Preview image','pa-record-preview');preview.type='button';
    const pic=document.createElement('img');pic.loading='lazy';pic.decoding='async';pic.alt='Saved picture preview';
    pic.src='index.php?page=prompt_review&r1_api=media&id='+encodeURIComponent(item.id);
    preview.append(pic);preview.addEventListener('click',()=>showPreview(pic.src,item.filename||'Saved picture'));
    first.append(preview);
   }
   const a=node('a','View saved labels','pa-record-link');a.href='index.php?page=prompt_review&r1_tab=history';first.append(a);
  }else{
   const txt=node('p',item.text||'No reviewed text','pa-record-text');first.append(txt);
   if(item.revised)first.append(node('span','Revised','pa-record-tag'));
  }
  tr.append(first);
  const values=[item.domain||'Unclassified',(item.topic_other?'Other: '+item.topic_other:item.topic)||'—',item.status||'—',item.reviewer||'Not available',formatDate(item.reviewed_at)];
  for(const value of values)tr.append(node('td',value));
  body.append(tr);
 }
 table.append(body);const wrap=node('div',undefined,'pa-record-scroll');wrap.append(table);list.append(wrap);
}
function showPreview(src,title){
 const overlay=node('div',undefined,'pa-picture-overlay');overlay.setAttribute('role','dialog');
 overlay.setAttribute('aria-modal','true');overlay.setAttribute('aria-label',title);
 const closer=node('button','Close image','pa-picture-close');closer.type='button';
 const image=document.createElement('img');image.src=src;image.alt=title;
 overlay.append(closer,image);document.body.append(overlay);closer.focus();
 const dismiss=e=>{if(!e||e.type==='click'||e.key==='Escape'){overlay.remove();document.removeEventListener('keydown',dismiss);}};
 closer.addEventListener('click',dismiss);overlay.addEventListener('click',e=>{if(e.target===overlay)dismiss(e);});
 document.addEventListener('keydown',dismiss);
}
function formatDate(value){if(!value)return '—';const d=new Date(value);if(!Number.isFinite(d.getTime()))return String(value).slice(0,32);
 return new Intl.DateTimeFormat('en-GB',{timeZone:'Africa/Blantyre',dateStyle:'medium',timeStyle:'short'}).format(d);}
async function load({keepTopic=false}={}){
 if(!active||panel.hidden)return;
 if(abort)abort.abort();const mySeq=++request;const ctrl=new AbortController();abort=ctrl;
 const started=Date.now();status.textContent='Loading approved records…';status.dataset.state='loading';
 if(!list.children.length)list.append(node('p','Loading details…','pa-record-empty'));
 const u=new URL('index.php',location.href);u.searchParams.set('page','prompt_annotations');u.searchParams.set('records',active.kind);
 u.searchParams.set('metric',active.metric);u.searchParams.set('p',String(page));
 if(domain.value)u.searchParams.set('domain',domain.value);
 if(topic.value)u.searchParams.set('topic',topic.value);
 try{
  const r=await fetch(u,{headers:{Accept:'application/json'},credentials:'same-origin',cache:'no-store',signal:ctrl.signal,redirect:'manual'});
  const json=await r.json();if(!r.ok||!json||!Array.isArray(json.items))throw Error(json?.error||'Records temporarily unavailable');
  if(mySeq!==request||panel.hidden)return;
  if(keepTopic)ensureTopics(json.topics||{},topic.value);else ensureTopics(json.topics||{},topic.value);
  render(json.items,active.kind==='picture');
  const total=Number(json.total)||0,per=Number(json.per_page)||24;
  const pages=Math.max(1,Math.ceil(total/per));
  prev.disabled=page<=1;next.disabled=page>=pages;
  $('pa-record-page').textContent='Page '+page+' of '+pages;
  status.textContent=intl.format(total)+' matching saved records · Read-only';status.dataset.state='success';
 }catch(e){if(mySeq!==request||e.name==='AbortError')return;
  status.textContent=String(e.message||'Records unavailable');status.dataset.state='error';
  // Keep last successful list visible if an upstream refresh fails.
 }finally{if(abort===ctrl)abort=null;}
}
function open(kind,metric){
 const card=matchCardKind(kind);if(!card||!metricNames[metric])return;
 active={kind,metric};page=1;panel.hidden=false;
 domain.hidden=metric==='unusable';domain.closest('label').hidden=metric==='unusable';
 topic.closest('label').hidden=metric==='unusable';
 options(domain,domainOptions(card));ensureTopics({});
 title.textContent=kindNames[kind]+' — '+metricNames[metric];
 list.replaceChildren();status.textContent='';$('pa-record-page').textContent='';
 panel.scrollIntoView({behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth',block:'start'});
 void load();
}
document.addEventListener('click',e=>{
 const button=e.target instanceof Element?e.target.closest('[data-pa-drill]'):null;
 if(button){const card=button.closest('[data-pa-kind]');if(card)open(card.dataset.paKind,button.dataset.paDrill);}
});
$('pa-record-filter').addEventListener('submit',e=>{e.preventDefault();page=1;void load();});
domain.addEventListener('change',()=>{page=1;topic.value='';ensureTopics({});void load();});
topic.addEventListener('change',()=>{page=1;void load();});
prev.addEventListener('click',()=>{if(page>1){page--;void load();}});
next.addEventListener('click',()=>{page++;void load();});
close.addEventListener('click',()=>{panel.hidden=true;active=null;if(abort)abort.abort();request++;});
})();
