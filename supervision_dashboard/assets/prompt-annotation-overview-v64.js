/* V64: durable, independently refreshed domain charts. Global snapshot refresh excludes this page. */
(()=>{'use strict';
const root=document.querySelector('#pa-overview');if(!root)return;
const palette=['#6055d7','#19a8ab','#eea14d','#568ce8','#a579dd','#e87c8b','#58b88a','#e3c252','#5897ad','#d67dca','#7a8c54','#eb7d55'];
const names={family_relationships_and_community_life:'Family, relationships and community life',food_cooking_and_nutrition:'Food, cooking and nutrition',health_hygiene_and_wellbeing:'Health, hygiene and wellbeing',agriculture_livestock_and_fishing:'Agriculture, livestock and fishing',work_trade_and_personal_finance:'Work, trade and personal finance',education_and_learning:'Education and learning',transport_and_travel:'Transport and travel',sport_recreation_and_entertainment:'Sport, recreation and entertainment',nature_weather_and_environment:'Nature, weather and environment',technology_and_communication:'Technology and communication',culture_traditions_and_celebrations:'Culture, traditions and celebrations',public_services_and_civic_life:'Public services and civic life'};
const nf=new Intl.NumberFormat('en-GB');
const label=k=>names[k]||String(k).replace(/[_-]+/g,' ').replace(/\b\w/g,x=>x.toUpperCase());
const el=(tag,klass,text)=>{const e=document.createElement(tag);if(klass)e.className=klass;if(text!==undefined)e.textContent=text;return e;};
const svgEl=tag=>document.createElementNS('http://www.w3.org/2000/svg',tag);
const safeNumber=v=>Number.isSafeInteger(v)&&v>=0?v:0;
const pct=(n,den)=>den>0?(n*100/den).toFixed(1)+'%':'0%';
const cards=Array.from(root.querySelectorAll('[data-pa-kind]'));
const states=new WeakMap();
for(const card of cards)states.set(card,{loaded:false,signature:'',selectedDomain:null,controller:null,sequence:0});
const status=root.querySelector('[data-pa-refresh-state]');
const refreshButton=root.querySelector('#pa-refresh');
const localClock=new Intl.DateTimeFormat('en-GB',{timeZone:'Africa/Blantyre',hour:'2-digit',minute:'2-digit',hour12:false});
let currentRequest=0,lastComplete=0;
function setStatus(message,kind){if(status){status.textContent=message;status.dataset.paStatus=kind;}}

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
    const btn=el('button','pa-domain');btn.type='button';btn.setAttribute('aria-label',`Show ${label(r.domain)} share`);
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
// Requests never clear already rendered charts. Errors retain the last verified numbers.
// A request sequence prevents an older response from overwriting a newer one.
async function load(card){
  const state=states.get(card);
  const kind=card.dataset.paKind;
  if(!state||!card.isConnected)return false;
  if(state.controller)state.controller.abort();
  const controller=new AbortController();
  state.controller=controller;
  const sequence=++state.sequence;
  const timeout=setTimeout(()=>controller.abort(),18000);
  try{
    const url=new URL(window.location.href);
    url.searchParams.set('page','prompt_annotations');
    url.searchParams.set('data',kind);
    url.searchParams.delete('type');url.searchParams.delete('tab');
    const response=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json'}});
    if(!response.ok||response.redirected)throw Error('HTTP '+response.status);
    const data=await response.json();
    if(!data||typeof data!=='object'||!Array.isArray(data.domains))throw Error('Invalid statistics response');
    if(sequence!==state.sequence||!card.isConnected)return false;
    const signature=JSON.stringify(data);
    if(!state.loaded||signature!==state.signature){
      display(card,data);
      state.signature=signature;
    }
    state.loaded=true;
    card.dataset.paStale='false';
    return true;
  }catch(error){
    if(sequence!==state.sequence||!card.isConnected)return false;
    card.dataset.paStale='true';
    if(!state.loaded){
      card.querySelector('[data-pa-chart]').replaceChildren(el('div','pa-spinner','Statistics currently unavailable. Select Refresh statistics to retry.'));
    }
    // Do not erase counts, chart segments, domain selection, or the saved percentages.
    return false;
  }finally{
    clearTimeout(timeout);
    if(state.controller===controller)state.controller=null;
  }
}
async function loadAll(){
  const requestId=++currentRequest;
  if(!cards.length)return;
  setStatus(lastComplete?'Checking for updated statistics…':'Loading saved statistics…','loading');
  if(refreshButton){refreshButton.disabled=true;refreshButton.setAttribute('aria-busy','true');}
  const outcomes=await Promise.all(cards.map(load));
  if(requestId!==currentRequest)return;
  if(refreshButton){refreshButton.disabled=false;refreshButton.removeAttribute('aria-busy');}
  const ok=outcomes.filter(Boolean).length;
  if(ok===cards.length){
    lastComplete=Date.now();
    setStatus('Updated '+localClock.format(new Date(lastComplete))+' · Malawi time','success');
  }else if(cards.some(card=>states.get(card).loaded)){
    setStatus('Update delayed · displaying last successfully loaded figures','error');
  }else{
    setStatus('Statistics unavailable · select Refresh statistics to retry','error');
  }
}
refreshButton?.addEventListener('click',loadAll);
loadAll();
// Charts update independently every 90 seconds. The shared five-second
// dashboard loop must never replace their DOM (app.js protectedPages).
setInterval(()=>{if(!document.hidden)loadAll();},90000);
document.addEventListener('visibilitychange',()=>{
  if(!document.hidden&&Date.now()-lastComplete>60000)loadAll();
});
window.addEventListener('online',()=>{if(!document.hidden&&Date.now()-lastComplete>30000)loadAll();});
})();
