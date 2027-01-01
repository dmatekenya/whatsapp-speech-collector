/* Masakhane V80 — last-good domain charts, silent refresh and redraw recovery. */
(()=>{'use strict';
let root=null, cards=[],status=null,refreshButton=null,lastComplete=0,running=null;
const states=new WeakMap();
const CACHE_VERSION=80, MAX_CACHE_AGE=12*60*60*1000;
const palette=['#6055d7','#19a8ab','#eea14d','#568ce8','#a579dd','#e87c8b','#58b88a','#e3c252','#5897ad','#d67dca','#7a8c54','#eb7d55'];
const names={family_relationships_and_community_life:'Family, relationships and community life',food_cooking_and_nutrition:'Food, cooking and nutrition',health_hygiene_and_wellbeing:'Health, hygiene and wellbeing',agriculture_livestock_and_fishing:'Agriculture, livestock and fishing',work_trade_and_personal_finance:'Work, trade and personal finance',education_and_learning:'Education and learning',transport_and_travel:'Transport and travel',sport_recreation_and_entertainment:'Sport, recreation and entertainment',nature_weather_and_environment:'Nature, weather and environment',technology_and_communication:'Technology and communication',culture_traditions_and_celebrations:'Culture, traditions and celebrations',public_services_and_civic_life:'Public services and civic life'};
const nf=new Intl.NumberFormat('en-GB');
const label=k=>names[k]||String(k).replace(/[_-]+/g,' ').replace(/\b\w/g,x=>x.toUpperCase());
const el=(tag,klass,text)=>{const e=document.createElement(tag);if(klass)e.className=klass;if(text!==undefined)e.textContent=text;return e;};
const svgEl=tag=>document.createElementNS('http://www.w3.org/2000/svg',tag);
const safeNumber=v=>Number.isSafeInteger(v)&&v>=0?v:0;
const pct=(n,den)=>den>0?(n*100/den).toFixed(1)+'%':'0%';
const localClock=new Intl.DateTimeFormat('en-GB',{timeZone:'Africa/Blantyre',hour:'2-digit',minute:'2-digit',hour12:false});
function setStatus(message,kind){if(status&&status.textContent!==message)status.textContent=message;if(status)status.dataset.paStatus=kind;}
function safeKey(card){const scope=root?.dataset.paCacheScope||'';const kind=card?.dataset.paKind||'';return /^[a-f0-9]{64}$/.test(scope)&&/^(picture|sentence|conversation_starter)$/.test(kind)?'sqm:pa:v80:'+scope+':'+kind:null;}
function valid(data){
 if(!data||typeof data!=='object'||!Array.isArray(data.domains)||data.domains.length>100)return false;
 for(const field of ['annotated','classified','unclassified'])if(!Number.isSafeInteger(data[field])||data[field]<0)return false;
 for(const field of ['revised','unusable'])if(data[field]!==undefined&&(!Number.isSafeInteger(data[field])||data[field]<0))return false;
 let sum=0;
 for(const entry of data.domains){if(!entry||typeof entry.domain!=='string'||entry.domain.length>150||!Number.isSafeInteger(entry.count)||entry.count<1)return false;sum+=entry.count;}
 return sum===data.classified;
}
function cacheRead(card){
 const key=safeKey(card);if(!key)return null;
 try{const entry=JSON.parse(sessionStorage.getItem(key)||'null');
  if(entry?.version!==CACHE_VERSION||!Number.isFinite(entry.at)||Date.now()-entry.at>MAX_CACHE_AGE||entry.at>Date.now()+60000||!valid(entry.data))return null;
  return entry;
 }catch{return null;}
}
function cacheWrite(card,data){const key=safeKey(card);if(!key)return;try{sessionStorage.setItem(key,JSON.stringify({version:CACHE_VERSION,at:Date.now(),data}));}catch{}}
function display(card,data){
  const domains=Array.isArray(data.domains)?data.domains.filter(x=>x&&typeof x.domain==='string'&&Number.isSafeInteger(x.count)&&x.count>0):[];
  const total=domains.reduce((s,x)=>s+x.count,0),reported=safeNumber(data.classified);
  if(total!==reported)throw Error('Totals do not match');
  card.querySelectorAll('[data-pa-stat]').forEach(node=>node.textContent=nf.format(safeNumber(data[node.dataset.paStat])));
  const chart=card.querySelector('[data-pa-chart]');chart.replaceChildren();
  const list=card.querySelector('[data-pa-table]');list.replaceChildren();
  const selection=card.querySelector('[data-pa-selection]');selection.replaceChildren();
  const foot=card.querySelector('[data-pa-footnote]');
  foot.textContent=(data.scope==='mine'?'Your eligible records':'All accessible records')+' · '+nf.format(safeNumber(data.unclassified))+' unclassified · Domain shares exclude items without approved classification.';
  if(!total){chart.append(el('div','pa-spinner','No cleared domain-classified records yet.'));selection.textContent='No domain percentages available until items are cleared.';return;}
  const svg=svgEl('svg');svg.setAttribute('viewBox','0 0 220 220');svg.setAttribute('role','img');svg.setAttribute('aria-label','Interactive chart showing domain percentages');
  const bg=svgEl('circle');for(const [a,b] of Object.entries({cx:'110',cy:'110',r:'74',fill:'none',stroke:'#e8eaf2','stroke-width':'29'}))bg.setAttribute(a,b);svg.append(bg);
  const circumference=2*Math.PI*74;let offset=0;const paths=[],buttons=[];
  const formatCenter=el('div');
  domains.forEach((r,i)=>{
    const length=circumference*r.count/total;const part=svgEl('circle');
    for(const [a,b] of Object.entries({cx:'110',cy:'110',r:'74',fill:'none',stroke:palette[i%palette.length],
      'stroke-width':'29','stroke-dasharray':`${Math.max(0,length-0.6)} ${circumference}`,
      'stroke-dashoffset':String(-offset),transform:'rotate(-90 110 110)',tabindex:'0',role:'button',
      'aria-label':`${label(r.domain)}: ${nf.format(r.count)} items, ${pct(r.count,total)}`}))part.setAttribute(a,b);
    part.classList.add('pa-segment');
    const title=svgEl('title');title.textContent=label(r.domain)+' · '+nf.format(r.count)+' · '+pct(r.count,total);part.append(title);
    part.addEventListener('click',()=>choose(i));part.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();choose(i);}});
    svg.append(part);paths.push(part);offset+=length;
    const btn=el('button','pa-domain');btn.type='button';btn.dataset.paDomain=r.domain;btn.setAttribute('aria-label',`Show ${label(r.domain)} share`);
    const swatch=el('span','pa-swatch');swatch.style.backgroundColor=palette[i%palette.length];btn.append(swatch);
    btn.append(el('span','pa-domain-name',label(r.domain)),el('span','pa-domain-count',nf.format(r.count)),el('span','pa-domain-share',pct(r.count,total)));
    btn.addEventListener('click',()=>choose(i));list.append(btn);buttons.push(btn);
  });
  const ringNumber=svgEl('text');ringNumber.setAttribute('x','110');ringNumber.setAttribute('y','105');ringNumber.setAttribute('text-anchor','middle');ringNumber.setAttribute('font-size','28');ringNumber.setAttribute('font-weight','780');ringNumber.setAttribute('fill','currentColor');ringNumber.textContent=nf.format(total);svg.append(ringNumber);
  const subtitle=svgEl('text');subtitle.setAttribute('x','110');subtitle.setAttribute('y','128');subtitle.setAttribute('text-anchor','middle');subtitle.setAttribute('font-size','11');subtitle.setAttribute('fill','currentColor');subtitle.textContent='classified';svg.append(subtitle);chart.append(svg);
  function choose(i){const r=domains[i];states.get(card).selectedDomain=r.domain;paths.forEach((n,j)=>n.dataset.selected=String(i===j));buttons.forEach((n,j)=>n.dataset.selected=String(i===j));selection.replaceChildren();const strong=el('strong',null,label(r.domain));selection.append(strong,document.createTextNode(' · '+nf.format(r.count)+' / '+nf.format(total)+' ('+pct(r.count,total)+')'));
  if(safeNumber(r.revised)>0)selection.append(el('div',null,nf.format(r.revised)+' accepted with revisions in this domain.'));}
  const chosen=states.get(card)?.selectedDomain;
  const previousIndex=domains.findIndex(x=>x.domain===chosen);
  choose(previousIndex>=0?previousIndex:0);
}

function ensureActive(card, state){return card.isConnected && root && card.closest('#pa-overview')===root && states.get(card)===state;}
async function load(card){
 const state=states.get(card),kind=card.dataset.paKind;
 if(!state||!ensureActive(card,state))return false;
 if(state.controller)state.controller.abort();
 const controller=new AbortController();state.controller=controller;
 const sequence=++state.sequence;
 const timeout=setTimeout(()=>controller.abort(),18000);
 try{
  const url=new URL(window.location.href);
  url.searchParams.set('page','prompt_annotations');url.searchParams.set('data',kind);
  url.searchParams.delete('type');url.searchParams.delete('tab');
  const response=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json'}});
  if(!response.ok||response.redirected)throw Error('HTTP '+response.status);
  const data=await response.json();
  if(!valid(data))throw Error('Statistics response failed validation');
  if(sequence!==state.sequence||!ensureActive(card,state))return false;
  const signature=JSON.stringify(data);
  if(!state.loaded||signature!==state.signature){display(card,data);state.signature=signature;}
  state.loaded=true;card.dataset.paStale='false';root.dataset.paHasSnapshot='true';
  cacheWrite(card,data);
  return true;
 }catch(error){
  if(sequence!==state.sequence||!ensureActive(card,state))return false;
  card.dataset.paStale='true';
  if(!state.loaded){
   const chart=card.querySelector('[data-pa-chart]');
   if(chart)chart.replaceChildren(el('div','pa-spinner','Statistics unavailable. Choose Refresh statistics to retry.'));
  }
  // Never clear last-good counters, chart slices, labels, or the selected domain.
  return false;
 }finally{clearTimeout(timeout);if(state.controller===controller)state.controller=null;}
}
async function loadAll(manual=false){
 if(!root||!root.isConnected||!cards.length)return;
 if(running)return running;
 const thisRoot=root;const thisCards=cards.slice();const button=refreshButton;
 if(manual&&button){button.setAttribute('aria-busy','true');}
 if(!thisCards.some(c=>states.get(c)?.loaded))setStatus('Loading saved statistics…','loading');
 const promise=(async()=>{
  const results=await Promise.all(thisCards.map(load));
  if(thisRoot!==root||!root.isConnected)return;
  const ok=results.filter(Boolean).length;
  if(ok===thisCards.length){
   lastComplete=Date.now();setStatus('Updated '+localClock.format(new Date(lastComplete))+' · Malawi time','success');
  }else if(thisCards.some(c=>states.get(c)?.loaded)){
   setStatus('Update delayed · showing last received figures','error');
  }else setStatus('Statistics unavailable · choose Refresh statistics','error');
 })();
 running=promise;
 try{await promise;}finally{if(running===promise)running=null;if(button)button.removeAttribute('aria-busy');}
}
function connect(newRoot){
 if(newRoot===root)return;
 // No orphan requests can modify a replaced chart. The new card restores its
 // last successful data synchronously from this login session before repaint.
 const selections=new Map(cards.map(card=>[card.dataset.paKind,states.get(card)?.selectedDomain]));
 root=newRoot;
 cards=newRoot?Array.from(newRoot.querySelectorAll('[data-pa-kind]')):[];
 status=newRoot?.querySelector('[data-pa-refresh-state]')||null;
 refreshButton=newRoot?.querySelector('#pa-refresh')||null;
 running=null;lastComplete=0;
 if(!newRoot)return;
 let latestAt=0,restored=0;
 for(const card of cards){
  const state={loaded:false,signature:'',selectedDomain:selections.get(card.dataset.paKind)||null,controller:null,sequence:0};states.set(card,state);
  const entry=cacheRead(card);
  if(entry){
   try{display(card,entry.data);state.loaded=true;state.signature=JSON.stringify(entry.data);card.dataset.paStale='true';restored++;latestAt=Math.max(latestAt,entry.at);}catch{/* Unreadable cache must not block live statistics. */}
  }
 }
 if(restored){
  root.dataset.paHasSnapshot='true';lastComplete=latestAt;
  setStatus('Last received '+localClock.format(new Date(latestAt))+' · checking quietly','success');
 }
 void loadAll();
}
// Event delegation survives a full #main-content replacement by another
// dashboard widget and does not register duplicate click handlers.
document.addEventListener('click',event=>{
 if(event.target instanceof Element && event.target.closest('#pa-refresh')){
  const current=document.querySelector('#pa-overview');if(current!==root)connect(current);
  void loadAll(true);
 }
});
connect(document.querySelector('#pa-overview'));
// This is a defensive fallback for legacy scripts that replace dashboard
// markup. An authenticated page redraw is hydrated before the next frame.
const observer=new MutationObserver(()=>{
 const current=document.querySelector('#pa-overview');
 if(current!==root)connect(current);
 else if(current){
  // Also recover when a legacy renderer resets only the contents of a card.
  for(const card of cards){
   const state=states.get(card);
   if(!state?.loaded||!card.isConnected)continue;
   const first=card.querySelector('[data-pa-stat]');
   const chart=card.querySelector('[data-pa-chart]');
   if(first?.textContent.trim()==='—'||chart?.textContent.includes('Loading domain statistics')){
    const entry=cacheRead(card);
    if(entry){try{display(card,entry.data);state.signature=JSON.stringify(entry.data);card.dataset.paStale='true';}catch{}}
   }
  }
  if(cards.some(c=>states.get(c)?.loaded)&&status?.textContent.includes('Loading saved'))
   setStatus('Last received '+localClock.format(new Date(lastComplete||Date.now()))+' · Malawi time','success');
 }
});
const mount=document.getElementById('main-content')||document.body;
observer.observe(mount,{childList:true,subtree:true});
setInterval(()=>{if(!document.hidden)void loadAll();},90000);
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&Date.now()-lastComplete>60000)void loadAll();});
window.addEventListener('online',()=>{if(!document.hidden&&Date.now()-lastComplete>30000)void loadAll();});
})();
