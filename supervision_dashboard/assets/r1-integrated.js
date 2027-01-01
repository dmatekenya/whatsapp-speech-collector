(()=>{'use strict';
// V44.2: one durable controller per browser document. A dashboard background
// refresh can recreate #main-content; its new inline scripts will NOT run.
// Reattach the annotation controller to any replaced root without reloading.
const runtimeKey='__masakhanePictureR1V82';
if(window[runtimeKey]?.ensure){window[runtimeKey].ensure();return;}
function start(root){
 if(!root || root.dataset.r1V442Boot==='yes')return;
 root.dataset.r1V442Boot='yes';
const $=id=>root.querySelector('[id="'+id+'"]');
const boot={role:root.dataset.r1Role,csrf:root.dataset.r1Csrf,batch:root.dataset.r1Batch,
  hostWrites:root.dataset.r1HostWrites==='yes',reviewers:[]};
try {const value=JSON.parse(root.dataset.r1Reviewers||'[]');if(Array.isArray(value))boot.reviewers=value;}catch(_e){}
const isAdmin=boot.role==='coordinator';
const isAnnotator=boot.role==='annotator';
const isSupervisor=boot.role==='supervisor';
const permittedTabs=new Set(isAdmin?['review','register','history','slots','qc']:(isAnnotator?['review','history']:['review','qc']));
const state={config:null,current:null,usable:'',tab:'review',page:1,view:'details',historyPage:1,
  historyView:'details',historyTotal:0,slotsPage:1,slotsTotal:0,qc:null,requests:{},loaded:false};
const help={
 usable:'Use a clear, everyday-life image suitable for a 15–30 second description. Reject readable text, poor clarity, or sensitive content; flag political campaigns and borderline examples.',
 domain:'Choose the central activity visible in the picture. Do not infer a category from source search terms. Use No domain fits when necessary.',
 topic:'Choose the closest topic within the selected domain. Other requires a short written description.',
 flag:'Flag ambiguous, sensitive or disputed content for independent checking. Include a short reason.'
};
function operationId(){if(globalThis.crypto?.randomUUID)return crypto.randomUUID();const b=new Uint8Array(16);crypto.getRandomValues(b);b[6]=(b[6]&15)|64;b[8]=(b[8]&63)|128;const h=Array.from(b,x=>x.toString(16).padStart(2,'0')).join('');return [h.slice(0,8),h.slice(8,12),h.slice(12,16),h.slice(16,20),h.slice(20)].join('-')}
function show(id,on){const node=$(id);if(node)node.classList.toggle('hidden',!on)}
function notice(message,type='info'){const node=$('notice');node.textContent=String(message);node.className='notice '+type;}
function clearNotice(){const node=$('notice');node.textContent='';node.className='notice hidden';}
function r1Url(api,params={}){const u=new URL(location.pathname,location.href);u.searchParams.set('page','prompt_review');u.searchParams.set('r1_api',api);for(const [k,v] of Object.entries(params)){if(v!==''&&v!=null)u.searchParams.set(k,String(v));}return u;}
async function call(api,payload=null,params={}){
 const u=r1Url(api,params),headers={Accept:'application/json'},options={credentials:'same-origin',cache:'no-store',headers};
 if(payload!==null){options.method='POST';headers['Content-Type']='application/json';headers['X-CSRF-Token']=boot.csrf;options.body=JSON.stringify(payload)}
 let response;try{response=await fetch(u,options)}catch(_e){throw new Error('Unable to reach the Picture Annotation service. Check your connection and retry.');}
 const contentType=(response.headers.get('content-type')||'').toLowerCase();
 if(response.redirected){throw new Error('The Picture service redirected this request. Your review page has been preserved; reload and retry or contact the administrator.');}
 if(!contentType.includes('application/json')){
  if(response.redirected||response.url.includes('page=login'))throw new Error('Your dashboard session expired. Sign in again.');
  throw new Error('Unexpected server response (HTTP '+response.status+').');
 }
 let body;try{body=await response.json()}catch(_e){throw new Error('Invalid JSON response from annotation service.');}
 if(!body||typeof body!=='object'||Array.isArray(body))throw new Error('Unexpected Picture Annotation response.');
 if(!response.ok)throw new Error(typeof body.detail==='string'?body.detail:'Request failed (HTTP '+response.status+').');
 return body;
}
function options(select,arr){select.replaceChildren();for(const [value,label] of arr)select.add(new Option(label,value));}
function domainTitle(v){if(!v)return '—';if(v==='none-fits')return 'No domain fits';return state.config?.domains?.find(d=>d.key===v)?.label||v;}
function topicTitle(domain,topic,other=""){if(!topic)return 'Not applicable';const info=state.config?.domains?.find(d=>d.key===domain)?.topics?.find(t=>t[0]===topic);return topic==='other'&&other?'Other: '+other:(info?.[1]|| (topic==='other'?'Other (describe)':topic));}
function reviewerTitle(actor){if(!actor)return 'Unassigned';const found=boot.reviewers.find(x=>x.actor===actor);return found?.name||(isAnnotator?'You':'Reviewer '+String(actor).slice(2,10));}
function statusTitle(value){return value==='yes'?'Usable':value==='no'?'Not usable':'Pending';}
function dateTitle(value){if(!value)return '—';const d=new Date(value);return Number.isNaN(d.getTime())?String(value):new Intl.DateTimeFormat('en-GB',{timeZone:'Africa/Blantyre',dateStyle:'medium',timeStyle:'short'}).format(d);}
function td(row,value){const cell=document.createElement('td');cell.textContent=String(value??'—');row.append(cell);return cell;}
function table(cols,rows){const wrap=document.createElement('div');wrap.className='r1-table-scroll';const t=document.createElement('table');t.className='table r1-records';const h=document.createElement('thead');const hr=document.createElement('tr');for(const x of cols){const th=document.createElement('th');th.textContent=x;hr.append(th);}h.append(hr);t.append(h);const body=document.createElement('tbody');for(const values of rows){const tr=document.createElement('tr');values.forEach(v=>td(tr,v));body.append(tr);}t.append(body);wrap.append(t);return wrap;}
function textState(message){const el=document.createElement('div');el.className='r1-empty';el.textContent=message;return el;}
function nav(tab,persist=true){
 if(!permittedTabs.has(tab))return;
 state.tab=tab;
 for(const key of ['review','register','history','slots','qc']){
   show(key+'-section',key===tab);
   const b=$('nav-'+key);if(b){b.classList.toggle('active',key===tab);b.setAttribute('aria-current',key===tab?'page':'false');}
 }
 if(persist){const u=new URL(location.href);u.searchParams.set('r1_tab',tab);u.searchParams.delete('r1_api');history.replaceState({},'',u.toString());}
 if(!state.loaded)return;
 if(tab==='register')loadRegister();
 if(tab==='history')loadHistory();
 if(tab==='slots')loadSlots();
 if(tab==='qc')loadQC();
}
function initTabs(){
 for(const key of ['review','register','history','slots','qc']){
  const button=$('nav-'+key);show('nav-'+key,permittedTabs.has(key));
  if(button)button.onclick=()=>nav(key);
 }
 const tab=new URL(location.href).searchParams.get('r1_tab');
 nav(permittedTabs.has(tab)?tab:(isAdmin?'register':isSupervisor?'qc':'review'),false);
}
function domains(select){options(select,[['','Choose domain'],...(state.config?.domains||[]).map(d=>[d.key,d.label]),['none-fits','No domain fits']]);}
function topics(domainSelect,topicSelect,preferred=''){
 const key=domainSelect.value;
 const d=state.config?.domains?.find(x=>x.key===key);
 const raw=Array.isArray(d?.topics)?d.topics:[];
 // Backend approved taxonomy is the only source for domain/topic combinations.
 const approved=raw.filter(x=>Array.isArray(x)&&x.length>=2&&typeof x[0]==='string'&&typeof x[1]==='string');
 // The DO service explicitly accepts the final Other (describe) choice under a valid domain.
 const items=approved.length>0&&key!=='none-fits'?[...approved,...(approved.some(x=>x[0]==='other')?[]:[['other','Other (describe)']])]:[];
 const selected=items.some(x=>x[0]===preferred)?preferred:'';
 options(topicSelect,[['',key?'Choose a topic':'Choose a main domain first'],...items]);
 topicSelect.value=selected;
 topicSelect.disabled=!key||key==='none-fits'||items.length===0;
 topicSelect.required=!topicSelect.disabled;
 const isQc=topicSelect.id==='qc-topic';
 const guidance=$(isQc?'qc-topic-guidance':'topic-guidance');
 if(guidance)guidance.textContent=key&&key!=='none-fits'?(approved.length?approved.length+' approved topics in this main domain, plus Other.':'No approved topics for this main domain. Contact an administrator.') : '';
 if(isQc){const visible=Boolean(key&&key!=='none-fits'&&$('qc-usable').value==='yes');show('qc-topic-area',visible);show('qc-topic-other',visible&&topicSelect.value==='other');}
}
function renderSteps(){
 const usable=state.usable==='yes';
 const domain=$('domain').value;
 show('reject-area',state.usable==='no');
 show('reason-note',state.usable==='no'&&$('reason').value==='other');
 show('domain-area',usable);
 const available=usable&&domain&&domain!=='none-fits';
 show('topic-area',Boolean(available));
 $('topic').disabled=!available||$('topic').options.length<=1;
 $('topic').required=Boolean(available)&&!$('topic').disabled;
 show('topic-other',available&&$('topic').value==='other');
 show('flag-note',$('flag').checked);
 for(const k of ['yes','no'])$('usable-'+k).classList.toggle('chosen',state.usable===k);
}
function resetForm(){state.usable='';$('reason').value='';$('reason-note').value='';$('domain').value='';topics($('domain'),$('topic'));$('topic-other').value='';$('flag').checked=false;$('flag-note').value='';show('hint',false);renderSteps();}
function formValues(prefix=''){
 if(prefix==='qc-'){
  const usable=$('qc-usable').value;const domain=usable==='yes'?$('qc-domain').value:'';
  return {usable,reject_reason:usable==='no'?$('qc-reason').value:'',reject_note:usable==='no'?$('qc-reason-note').value:'',domain,
   topic:usable==='yes'&&domain!=='none-fits'?$('qc-topic').value:'',topic_other_text:usable==='yes'&&$('qc-topic').value==='other'?$('qc-topic-other').value:'',
   flagged:$('qc-flag').checked,flag_note:$('qc-flag').checked?$('qc-flag-note').value:''};
 }
 return {usable:state.usable,reject_reason:state.usable==='no'?$('reason').value:'',reject_note:state.usable==='no'&&$('reason').value==='other'?$('reason-note').value:'',
  domain:state.usable==='yes'?$('domain').value:'',topic:state.usable==='yes'&&$('domain').value!=='none-fits'?$('topic').value:'',
  topic_other_text:state.usable==='yes'&&$('topic').value==='other'?$('topic-other').value:'',flagged:$('flag').checked,flag_note:$('flag').checked?$('flag-note').value:''};
}
function checkLabel(v){if(!['yes','no'].includes(v.usable))throw new Error('Choose whether the image is usable');
 if(v.usable==='no'&&(!v.reject_reason||(v.reject_reason==='other'&&!v.reject_note.trim())))throw new Error('Choose a rejection reason and describe Other');
 if(v.usable==='yes'&&(!v.domain||(v.domain!=='none-fits'&&!v.topic)))throw new Error('Choose domain and topic');
 if(v.usable==='yes'&&v.domain!=='none-fits'&&v.topic!=='other'&&!(state.config?.domains?.find(d=>d.key===v.domain)?.topics||[]).some(t=>t[0]===v.topic))throw new Error('Choose an approved topic under the selected main domain');
 if(v.topic==='other'&&!v.topic_other_text.trim())throw new Error('Describe the other topic');
 if(v.flagged&&!v.flag_note.trim())throw new Error('Provide a flag note');}
function media(id){return r1Url('media',{id}).toString();}
function renderClaim(a,resumed){
 state.current=a;
 $('ref').textContent=a.candidate_id+' · Slot '+a.slot;
 $('source').textContent=a.source_category;
 $('licence').textContent=a.licence||'Licence not specified';
 resetForm();show('workspace',true);show('review-empty',false);
 const photo=$('photo');
 const target=$('workspace')?.querySelector('.panel')||$('workspace');
 // The original release left the browser at the top of the workload cards.
 // Explicitly reveal the assigned image on mobile and desktop.
 let scrolled=false;
 const reveal=()=>{
  if(scrolled||state.current!==a||!root.isConnected||!target)return;
  scrolled=true;
  target.setAttribute('tabindex','-1');
  try{target.scrollIntoView({block:'start',behavior:'auto'});target.focus({preventScroll:true});}
  catch(_e){target.scrollIntoView();}
 };
 photo.onload=()=>{reveal();};
 photo.onerror=()=>{notice('Assignment resumed, but the image could not load. Refresh the Picture workspace; do not submit a label until the image is visible.','warning');reveal();};
 photo.src=media(a.candidate_id);
 notice(resumed?'Resumed your current assignment.':'Picture assigned. Save a label before starting another.','success');
 // Do not depend on image load finishing to reveal the workspace.
 requestAnimationFrame(()=>requestAnimationFrame(reveal));
}
async function claim(){if(!isAnnotator)return notice('Only annotators may claim pictures.','warning');
 if(!state.config?.writes_enabled||!boot.hostWrites)return notice('Picture annotations are currently read-only.','warning');
 $('claim').disabled=true;notice('Opening your assigned picture…','info');try{const r=await call('claim',{batch_id:boot.batch});
  if(!r.assignment||typeof r.assignment!=='object'||typeof r.assignment.candidate_id!=='string'||!r.assignment.candidate_id||r.assignment.slot==null){throw new Error('Picture service did not return a valid assigned image. No review was changed.');}
  renderClaim(r.assignment,r.resumed);
 }catch(e){notice('Could not open the assigned picture: '+e.message,'warning');}finally{$('claim').disabled=false;}}
async function save(){if(!state.config?.writes_enabled||!boot.hostWrites)return notice('Picture labels are currently disabled.','warning');
 if(!state.current)return notice('Claim a picture first.','warning');
 try{const values=formValues();checkLabel(values);$('submit').disabled=true;const a=state.current;
  await call('label',{...values,candidate_id:a.candidate_id,slot:a.slot,claim_version:a.claim_version,operation_id:operationId()});
  state.current=null;show('workspace',false);show('review-empty',true);notice('Label saved. Opening the next assigned picture…','success');
  await summary();if(state.tab==='history')await loadHistory();await claim();
 }catch(e){notice(e.message,'warning');}finally{$('submit').disabled=false;}}
function renderAllocation(s){
 if(isSupervisor)return;
 show('allocation-section',isAdmin||isAnnotator);
 const dest=$('allocation-summary');if(!dest)return;
 dest.replaceChildren();
 if(isAnnotator){
  // The annotator's three server-scoped counters are now displayed in the
  // three prominent KPI cards, not repeated in a table below them.
  show('allocation-section',false);
  return;
 }
 const rows=(s.allocation_rows||[]).slice().sort((a,b)=>reviewerTitle(a.actor_id).localeCompare(reviewerTitle(b.actor_id))).map(r=>[reviewerTitle(r.actor_id),Number(r.allocated||0).toLocaleString('en-GB'),Number(r.completed||0).toLocaleString('en-GB'),Number(r.remaining||0).toLocaleString('en-GB'),Number(r.in_progress||0).toLocaleString('en-GB')]);
 $('allocation-heading').textContent='Automatic picture allocations';
 $('allocation-description').textContent='Each picture has one primary review; 300 selected pictures receive a blind second review by a different annotator. Saved and started work is preserved.';
 dest.append(rows.length?table(['Annotator','Allocated','Completed','Remaining','Started'],rows):textState('No reviewers allocated. Assign picture annotator roles, then synchronize.'));
 const pending=document.createElement('p');pending.className='r1-result-count';pending.textContent=Number(s.unassigned_slots||0).toLocaleString('en-GB')+' unassigned slots';dest.append(pending);
}
async function syncAllocations(){if(!isAdmin)return;
 const button=$('sync-allocations');if(button)button.disabled=true;
 try{const result=await call('allocation_sync',{});if(result.unassigned_slots>0)notice(result.unassigned_slots+' slots await a second eligible annotator.','warning');await summary();}
 catch(e){notice('Picture allocation sync failed: '+e.message,'warning');}
 finally{if(button)button.disabled=false;}
}
function safeCount(value){
 const n=Number(value);
 return Number.isSafeInteger(n)&&n>=0?n:null;
}
function showPictureWorkload(s){
 // The service scopes my_* fields to the authenticated annotator. The
 // coordinator instead sees the sum of server-reported reviewer allocations.
 // Never use global candidate count or blind-overlap slots as personal workload.
 let allocated=null,completed=null,remaining=null;
 if(isAnnotator){
  allocated=safeCount(s.my_allocated);
  completed=safeCount(s.my_completed);
  remaining=safeCount(s.my_remaining);
 }else if(isAdmin&&Array.isArray(s.allocation_rows)){
  const rows=s.allocation_rows;
  const numbers=rows.map(r=>[safeCount(r.allocated),safeCount(r.completed),safeCount(r.remaining)]);
  if(numbers.every(row=>row.every(x=>x!==null))){
   allocated=numbers.reduce((v,row)=>v+row[0],0);
   completed=numbers.reduce((v,row)=>v+row[1],0);
   remaining=numbers.reduce((v,row)=>v+row[2],0);
  }
 }
 // Complete + remaining = total allocated. If inconsistent, report unavailable
 // rather than displaying misleading counts on a live production dashboard.
 if(allocated!==null&&completed!==null&&remaining!==null&&allocated!==completed+remaining){
  allocated=completed=remaining=null;
 }
 for(const [id,value] of [['metric-allocated',allocated],['metric-completed',completed],['metric-remaining',remaining]]){
  const el=$(id);if(el)el.textContent=value===null?'—':value.toLocaleString('en-GB');
 }
}
async function summary(){
 try{
  const s=await call('summary');
  showPictureWorkload(s);
  renderAllocation(s);
 }catch(e){
  notice('Picture workload could not refresh: '+e.message+'. Existing figures remain visible.','warning');
 }
}
function historyFilters(){return {reviewer:isAdmin?$('filter-reviewer').value:'',usable:$('filter-usable').value,
 domain:$('filter-domain').value,topic:$('filter-topic').value,from_date:$('filter-from').value,to_date:$('filter-to').value};}
function configureHistoryFilters(){
 show('history-filters',isAdmin||isAnnotator);show('history-exports',isAdmin);
 $('history-heading').textContent=isAnnotator?'My saved labels':'Saved picture labels';
 $('history-subtitle').textContent=isAnnotator?'Only the pictures you personally reviewed are shown.':'Review every annotator’s submitted picture labels, corrections, taxonomy and dates.';
 show('history-reviewer-wrap',isAdmin);
 if(isAdmin)options($('filter-reviewer'),[['','All annotators'],...boot.reviewers.map(x=>[x.actor,x.name])]);
 options($('filter-domain'),[['','All domains'],...(state.config?.domains||[]).map(d=>[d.key,d.label]),['none-fits','No domain fits']]);
 function fillTopics(){const d=state.config?.domains?.find(x=>x.key===$('filter-domain').value);
 const raw=d?[...d.topics,['other','Other (describe)']]:(state.config?.domains||[]).flatMap(x=>x.topics);
 const distinct=new Map(raw.map(v=>[v[0],v[1]]));
 options($('filter-topic'),[['','All topics'],...distinct.entries()]);}
 fillTopics();
 $('filter-domain').addEventListener('change',()=>{fillTopics();state.historyPage=1;loadHistory();});
 $('filter-topic').addEventListener('change',()=>{state.historyPage=1;loadHistory();});
 $('history-filters').addEventListener('submit',e=>{e.preventDefault();state.historyPage=1;loadHistory();});
 $('filter-clear').onclick=()=>{$('history-filters').reset();fillTopics();state.historyPage=1;loadHistory();};
 $('history-sort')?.addEventListener('change',()=>loadHistory());
}
function openSavedPreview(item){
 const image=$('modal-img');if(!image)return;
 image.alt='Saved annotated picture '+(item.file_name||item.candidate_id);
 image.src=media(item.candidate_id);
 show('modal',true);
 $('close-modal')?.focus();
}
function displayHistory(items,view){const box=$('history-list');box.replaceChildren();
 if(!items.length){box.append(textState('No saved labels match this view.'));return;}
 if(view==='details'||view==='list'){
  const columns=['File name','Preview','Status','Main domain','Topic','Reviewed on',...(isAdmin?['Annotator']:[]),...(view==='details'?['Source','QC correction']:[])];
  const data=items.map(x=>[x.file_name||x.candidate_id+'.jpg','Preview image',statusTitle(x.usable),domainTitle(x.domain),topicTitle(x.domain,x.topic,x.topic_other_text),dateTitle(x.labelled_at),
      ...(isAdmin?[reviewerTitle(x.actor_id)]:[]),...(view==='details'?[x.source_category,x.corrected?'Corrected':'Original label']:[])]);
  const built=table(columns,data);const rows=built.querySelectorAll('tbody tr');
  rows.forEach((row,i)=>{
   const cell=row.cells[1];cell.replaceChildren();
   const btn=document.createElement('button');btn.type='button';btn.className='btn secondary r1-picture-preview';btn.textContent='Preview';
   btn.setAttribute('aria-label','Preview '+(items[i].file_name||'saved picture'));
   btn.addEventListener('click',()=>openSavedPreview(items[i]));cell.append(btn);
  });box.append(built);return;
 }
 const grid=document.createElement('div');grid.className='picture-grid '+view;
 for(const x of items){const card=document.createElement('article');card.className='image-card r1-history-card';
  const img=document.createElement('img');img.loading='lazy';img.decoding='async';img.src=media(x.candidate_id);img.alt='Previously labelled picture '+x.candidate_id;
  const info=document.createElement('div');const file=document.createElement('strong');file.textContent=x.file_name||x.candidate_id+'.jpg';
  const body=document.createElement('p');body.textContent=statusTitle(x.usable)+' · '+domainTitle(x.domain)+' · '+topicTitle(x.domain,x.topic,x.topic_other_text);
  const tail=document.createElement('small');tail.textContent=dateTitle(x.labelled_at)+(isAdmin?' · '+reviewerTitle(x.actor_id):'');
  const preview=document.createElement('button');preview.className='btn secondary r1-picture-preview';preview.type='button';preview.textContent='Expand picture';
  preview.addEventListener('click',()=>openSavedPreview(x));
  info.append(file,body,tail,preview);card.append(img,info);grid.append(card);
 }box.append(grid);
}
async function loadHistory(){if(!permittedTabs.has('history'))return;const seq=(state.requests.history||0)+1;state.requests.history=seq;
 const list=$('history-list');if(!list.children.length)list.replaceChildren(textState('Loading saved annotations…')); $('history-count').textContent='Updating saved labels…';
 try{const res=await call('history',null,{page_number:state.historyPage,...historyFilters()});
  if(state.requests.history!==seq||state.tab!=='history')return;
  state.historyTotal=res.total;
  const visible=(res.items||[]).slice();const sort=$('history-sort')?.value||'recent';
  if(sort==='domain')visible.sort((a,b)=>domainTitle(a.domain).localeCompare(domainTitle(b.domain))||topicTitle(a.domain,a.topic).localeCompare(topicTitle(b.domain,b.topic)));
  if(sort==='topic')visible.sort((a,b)=>topicTitle(a.domain,a.topic).localeCompare(topicTitle(b.domain,b.topic))||domainTitle(a.domain).localeCompare(domainTitle(b.domain)));
  displayHistory(visible,state.historyView);
  $('history-count').textContent=res.total.toLocaleString('en-GB')+' saved labels · '+res.usable+' usable · '+res.unusable+' not usable · '+res.flagged+' flagged';
  $('history-page').textContent='Page '+state.historyPage+' of '+Math.max(1,Math.ceil(res.total/25));
  $('history-prev').disabled=state.historyPage<=1;$('history-next').disabled=state.historyPage*25>=res.total;
 }catch(e){if(state.requests.history!==seq)return;list.replaceChildren(textState('Unable to load annotation history: '+e.message));}}
async function loadRegister(){if(!isAdmin)return;const seq=(state.requests.register||0)+1;state.requests.register=seq;
 const list=$('registry');list.replaceChildren(textState('Loading pictures…'));
 try{const res=await call('registry',null,{page_number:state.page});if(state.requests.register!==seq||state.tab!=='register')return;
  list.replaceChildren();
  if(state.view==='details'||state.view==='list'){
   const fields=['File name','Status','Main domain','Topic','Reviewed on',...(state.view==='details'?['Source','Annotations','Overlap','QC']:[])];
   const data=res.items.map(x=>[x.file_name||x.candidate_id+'.jpg',statusTitle(x.usable),domainTitle(x.domain),topicTitle(x.domain,x.topic,x.topic_other_text),dateTitle(x.labelled_at),
     ...(state.view==='details'?[x.source_category,x.labels_count,x.is_overlap?'Yes':'No',x.qc_count]:[])]);
   list.append(table(fields,data));
  }else{
   const grid=document.createElement('div');grid.className='picture-grid '+state.view;
   for(const x of res.items){const card=document.createElement('article');card.className='image-card';const img=document.createElement('img');img.loading='lazy';img.decoding='async';img.src=media(x.candidate_id);img.alt='Candidate '+x.candidate_id;
    const info=document.createElement('div');const name=document.createElement('strong');name.textContent=x.file_name||x.candidate_id+'.jpg';const detail=document.createElement('p');detail.textContent=statusTitle(x.usable)+' · '+domainTitle(x.domain)+' · '+topicTitle(x.domain,x.topic,x.topic_other_text);
    info.append(name,detail);card.append(img,info);grid.append(card);}list.append(grid);
  }
  $('page-display').textContent='Page '+state.page;$('prev-page').disabled=state.page===1;$('next-page').disabled=(res.items||[]).length<25;
 }catch(e){if(state.requests.register!==seq)return;list.replaceChildren(textState('Unable to load picture register: '+e.message));}}
async function loadSlots(){if(!isAdmin)return;const seq=(state.requests.slots||0)+1;state.requests.slots=seq;
 const list=$('slots-list');list.replaceChildren(textState('Loading assignment details…'));
 try{const res=await call('slots',null,{page_number:state.slotsPage,overlap:$('slots-overlap').value,status:$('slots-status').value});
  if(state.requests.slots!==seq||state.tab!=='slots')return;state.slotsTotal=res.total;
  list.replaceChildren();list.append(res.items.length?table(['File name','Slot','Assignment status','Reviewer','Claimed on','Completed on','Overlap'],res.items.map(x=>[
    x.file_name||x.candidate_id+'.jpg',x.slot_no,x.status,reviewerTitle(x.actor_id),dateTitle(x.claimed_at),dateTitle(x.completed_at),x.is_overlap?'Yes':'No'])):textState('No assignment slots match these filters.'));
  $('slots-count').textContent=res.total.toLocaleString('en-GB')+' assignment slots'+($('slots-overlap').value==='yes'?' within the 300-picture blind-overlap sample':'');
  $('slots-page').textContent='Page '+state.slotsPage+' of '+Math.max(1,Math.ceil(res.total/25));
  $('slots-prev').disabled=state.slotsPage<=1;$('slots-next').disabled=state.slotsPage*25>=res.total;
 }catch(e){if(state.requests.slots!==seq)return;list.replaceChildren(textState('Unable to load assignment slots: '+e.message));}}
async function loadQC(){if(!isAdmin&&!isSupervisor)return;const seq=(state.requests.qc||0)+1;state.requests.qc=seq;
 const list=$('qc-list');list.replaceChildren(textState('Loading independent checks…'));show('qc-editor',false);
 try{const result=await call('qc');if(state.requests.qc!==seq||state.tab!=='qc')return;list.replaceChildren();
  if(!result.items?.length){list.append(textState('No QC items awaiting review. This is normal until a picture is flagged, blind reviewers disagree, or scheduled calibration samples become due.'));return;}
  for(const x of result.items){const button=document.createElement('button');button.type='button';button.className='qc-item';button.textContent=x.candidate_id+' · '+x.reason+' · '+x.count+' label(s)';button.onclick=()=>openQC(x);list.append(button);}
 }catch(e){if(state.requests.qc!==seq)return;list.replaceChildren(textState('Independent checks could not load: '+e.message));}}
function displayQCPhoto(candidate){
 const img=$('qc-photo');
 let status=$('qc-photo-status');
 if(!status){status=document.createElement('div');status.id='qc-photo-status';status.setAttribute('role','status');status.className='r1-result-count';img.insertAdjacentElement('afterend',status);}
 function load(){
  status.textContent='Loading protected picture…';img.style.display='';
  img.onload=()=>{status.textContent='';img.style.display='';};
  img.onerror=()=>{
   img.style.display='none';status.replaceChildren();
   const message=document.createElement('span');message.textContent='Picture unavailable. Verify the media route or original file before reviewing. ';
   const retry=document.createElement('button');retry.type='button';retry.className='btn secondary';retry.textContent='Retry picture';retry.onclick=load;
   status.append(message,retry);
  };
  img.src=r1Url('media',{id:candidate,attempt:Date.now()}).toString();
 }
 load();
}
async function openQC(item){try{const detail=await call('qc_detail',null,{id:item.candidate_id});if(state.tab!=='qc')return;state.qc={item,detail};
 $('qc-title').textContent='Review '+item.candidate_id;displayQCPhoto(item.candidate_id);
 const labels=$('qc-labels');labels.replaceChildren();for(const r of detail.labels){const el=document.createElement('div');el.className='qc-label';el.textContent=`${reviewerTitle(r.actor_id)} · Usable ${r.usable} · ${domainTitle(r.domain)} · ${topicTitle(r.domain,r.topic)} · Flag ${r.flagged?'Yes':'No'}`;labels.append(el);}
 options($('qc-result'),item.reason==='spotcheck'?[['confirmed','Confirm spot-check'],['corrected','Correct label']]:[['corrected','Record final adjudication']]);
 $('qc-result').value=item.reason==='spotcheck'?'confirmed':'corrected';const first=detail.labels[0]||{};
 $('qc-usable').value=first.usable||'yes';$('qc-reason').value=first.reject_reason||'';$('qc-reason-note').value=first.reject_note||'';
 $('qc-domain').value=first.domain||'';topics($('qc-domain'),$('qc-topic'),first.topic||'');$('qc-topic-other').value=first.topic_other_text||'';$('qc-flag').checked=false;$('qc-flag-note').value='';
 show('qc-editor',true);show('qc-correction',$('qc-result').value==='corrected');$('qc-editor').scrollIntoView({behavior:'smooth'});
 }catch(e){notice(e.message,'warning');}}
async function saveQC(){if(!state.config?.writes_enabled||!boot.hostWrites)return notice('Independent checking is read-only.','warning');
 if(!state.qc)return;
 const picture=$('qc-photo');
 if(!picture.complete||picture.naturalWidth===0)return notice('The picture has not loaded. Retry it before recording an independent check.','warning');
 const {item}=state.qc;const corrected=$('qc-result').value==='corrected';const input={candidate_id:item.candidate_id,operation_id:operationId()};
 try{$('save-qc').disabled=true;
  if(item.reason==='spotcheck'){input.result=corrected?'corrected':'confirmed';input.label_operation_id=item.label_operation_id;if(corrected){Object.assign(input,formValues('qc-'));checkLabel(input);}await call('spotcheck',input);}
  else{Object.assign(input,formValues('qc-'));checkLabel(input);await call('adjudication',input);}
  notice('Supervisor decision saved.','success');await loadQC();await summary();
 }catch(e){notice(e.message,'warning');}finally{$('save-qc').disabled=false;}}
async function exportCSV(){try{const result=await call('export',{batch_id:boot.batch,operation_id:operationId()});const a=document.createElement('a');a.href=r1Url('export_file',{id:result.export_id}).toString();a.textContent='Download '+result.file+' ('+result.rows+' rows)';a.rel='noopener';$('export-result').replaceChildren(a);notice('Snapshot created. No pictures were published.','success');}catch(e){notice(e.message,'warning');}}
function historyExport(mode){if(!isAdmin)return;const url=r1Url('history_export',{...historyFilters(),mode});
 const a=document.createElement('a');a.href=url.toString();a.download='masakhane-picture-r1-'+mode+'.csv';document.body.append(a);a.click();a.remove();}
function setup(){
 initTabs();show('picture-stats',isAdmin||isAnnotator);
 show('admin-actions',isAdmin);show('claim',isAnnotator);show('sync-allocations',isAdmin);show('allocation-section',isAdmin);if(!isAnnotator)$('claim').disabled=true;
 if(isAdmin)$('sync-allocations').onclick=syncAllocations;
 for(const [id,tab] of [['go-allocated',isAdmin?'slots':'review'],
                         ['go-completed','history'],
                         ['go-remaining',isAdmin?'slots':'review']]){
  const b=$(id);if(!b)continue;
  b.disabled=false;b.classList.remove('no-link');b.setAttribute('aria-disabled','false');
  b.onclick=()=>{if(isAdmin&&tab==='slots'){$('slots-overlap').value='';state.slotsPage=1;}nav(tab);};
 }
 $('claim').addEventListener('click',event=>{event.preventDefault();event.stopPropagation();void claim();},{capture:true});
 $('submit').onclick=save;$('clear').onclick=resetForm;
 $('refresh').onclick=()=>{clearNotice();if(isAdmin)syncAllocations();else summary();if(state.tab==='history')loadHistory();if(state.tab==='register')loadRegister();if(state.tab==='slots')loadSlots();if(state.tab==='qc')loadQC();};
 for(const button of root.querySelectorAll('[data-help]'))button.onclick=()=>{$('hint').textContent=help[button.dataset.help]||'';show('hint',true);};
 for(const k of ['yes','no'])$('usable-'+k).onclick=()=>{state.usable=k;renderSteps();};
 for(const k of ['reason','domain','topic','flag'])$(k).addEventListener('change',()=>{if(k==='domain')topics($('domain'),$('topic'));renderSteps();});
 $('domain').addEventListener('input',()=>{topics($('domain'),$('topic'));renderSteps();});
 $('qc-domain').addEventListener('input',()=>topics($('qc-domain'),$('qc-topic')));
 for(const button of root.querySelectorAll('[data-view]'))button.onclick=()=>{state.view=button.dataset.view;for(const x of root.querySelectorAll('[data-view]'))x.classList.toggle('active',x===button);loadRegister();};
 $('prev-page').onclick=()=>{state.page=Math.max(1,state.page-1);loadRegister();};$('next-page').onclick=()=>{state.page++;loadRegister();};
 for(const b of root.querySelectorAll('[data-history-view]'))b.onclick=()=>{state.historyView=b.dataset.historyView;for(const x of root.querySelectorAll('[data-history-view]'))x.classList.toggle('active',x===b);loadHistory();};
 $('history-prev').onclick=()=>{state.historyPage=Math.max(1,state.historyPage-1);loadHistory();};$('history-next').onclick=()=>{state.historyPage++;loadHistory();};
 $('slots-prev').onclick=()=>{state.slotsPage=Math.max(1,state.slotsPage-1);loadSlots();};$('slots-next').onclick=()=>{state.slotsPage++;loadSlots();};
 $('slots-overlap').onchange=$('slots-status').onchange=()=>{state.slotsPage=1;loadSlots();};
 $('export-records').onclick=()=>historyExport('records');$('export-statistics').onclick=()=>historyExport('statistics');
 $('load-qc').onclick=loadQC;$('qc-result').onchange=()=>show('qc-correction',$('qc-result').value==='corrected');
 $('qc-domain').onchange=()=>topics($('qc-domain'),$('qc-topic'));
 $('save-qc').onclick=saveQC;$('register-batch').disabled=true;$('export-labels').onclick=exportCSV;
 $('zoom').onclick=()=>{$('modal-img').src=$('photo').src;show('modal',true);};$('close-modal').onclick=()=>show('modal',false);
 document.addEventListener('keydown',event=>{if(event.key==='Escape')show('modal',false);});
}
async function init(){setup();try{state.config=await call('config');domains($('domain'));domains($('qc-domain'));topics($('domain'),$('topic'));topics($('qc-domain'),$('qc-topic'));configureHistoryFilters();
 if(!state.config.taxonomy_approved)notice('Domain and topic taxonomy is unapproved. New labels remain disabled.','warning');
 else if(!state.config.writes_enabled||!boot.hostWrites){notice('Production picture R1 is read-only.','info');for(const id of ['claim','submit','save-qc','export-labels'])$(id).disabled=true;}
 state.loaded=true;
 const startup=$('r1-startup-state');
 if(startup)startup.textContent=isAnnotator&&state.config.writes_enabled&&boot.hostWrites?'Picture workspace ready. Select Start / resume review to open your assigned image.':(isAnnotator?'Picture review is currently unavailable.':'Picture review workspace loaded.');
 if(isAnnotator&&state.config.writes_enabled&&boot.hostWrites)$('claim').disabled=false;
 if(isAdmin){await syncAllocations();}else await summary();
 if(state.tab==='history')loadHistory();else if(state.tab==='register')loadRegister();else if(state.tab==='slots')loadSlots();else if(state.tab==='qc')loadQC();
}catch(e){
  const startup=$('r1-startup-state');if(startup)startup.textContent='Picture service unavailable. Retry by refreshing the page; no review was lost.';
  notice('R1 service unavailable: '+e.message,'warning');state.loaded=true;
 }}

 void init().catch(e=>{
  const n=root.querySelector('#notice');
  if(n){n.textContent='Picture workspace could not initialize: '+String(e?.message||e)+'. Reload the page; if it persists, contact the administrator.';
   n.className='notice warning';}
  const startup=root.querySelector('#r1-startup-state');if(startup)startup.textContent='Picture annotation initialization failed. Please reload.';
  root.dataset.r1V442Boot='';
  console.error('Masakhane Picture Annotation initialization failed',e);
 });
}
function ensure(){const root=document.getElementById('r1-root');if(root)start(root);}
window[runtimeKey]={ensure};
const observer=new MutationObserver(records=>{
 // In the expected path, app.js never refreshes Picture Annotation markup.
 // This is recovery for external fragments, extensions or older cached app.js.
 for(const rec of records){
  if([...rec.addedNodes].some(n=>n.nodeType===1 && (n.id==='r1-root' || n.querySelector?.('#r1-root')))){
   ensure();return;
  }
 }
});
observer.observe(document.documentElement,{subtree:true,childList:true});
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',ensure,{once:true});
else ensure();
window.addEventListener('pageshow',ensure);
})();
