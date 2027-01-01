/** V1496. Remove only the superseded project-wide demographic panel on the
 * Overview; unlike the new panel it is not linked to the selected cohort IDs.
 * No requests or data writes. Never touch QC Calibration pages.
 */
(function () {
  'use strict';
  function clean() {
    if (!new URLSearchParams(location.search).get('page')?.match(/^overview$/)) {
      // The default page is Overview when no `page` parameter exists.
      if (new URLSearchParams(location.search).has('page')) return;
    }
    const updated = document.getElementById('msk1496-demographics');
    if (!updated) return;
    const oldTitles = new Set([
      'recorded voices by contributor characteristics',
      'recorded voices by speaker characteristics'
    ]);
    for (const heading of document.querySelectorAll('h2, h3')) {
      if (!oldTitles.has((heading.textContent || '').trim().toLowerCase())) continue;
      if (updated.contains(heading)) continue;
      const legacy = heading.closest('section.panel') || heading.closest('section') || heading.closest('.panel');
      if (!legacy || legacy.contains(updated)) continue;
      legacy.remove();
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', clean, {once: true});
  else clean();
})();
;
/* Masakhane V1496.4 — Overview inline help, complete progressive enhancement.
   Source cohort and demographic records are never changed or inferred. */
(() => {
  'use strict';
  const MARKER = 'data-msk14964';
  const MESSAGES = [
    {type:'phase', re:/Cohort filters automatically follow the registered list/i},
    {type:'phase', re:/synchronized recording\(s\) have no verified main-collection cohort mapping/i},
    {type:'cohort', re:/The filter appears immediately\./i},
    {type:'demographics', re:/Demographic coverage:\s*Gender and age-group data may be incomplete/i}
  ];
  const STYLE = `
  [data-msk14964-hidden]{display:none!important}
  .msk14964-help-container{display:inline-flex;align-items:center;vertical-align:middle;position:relative;margin-inline-start:6px;z-index:4}
  .msk14964-help-container>summary{display:inline-flex!important;align-items:center;justify-content:center;list-style:none;box-sizing:border-box;width:20px;height:20px;border:1px solid var(--line,#aab5c6);border-radius:50%;font-size:12px;font-weight:750;cursor:pointer;color:inherit;user-select:none;background:var(--panel,#fff)}
  .msk14964-help-container>summary::-webkit-details-marker{display:none}
  .msk14964-help-container>summary:focus-visible{outline:2px solid #7154e9;outline-offset:2px}
  .msk14964-popover{position:absolute;z-index:9999;inset-inline-start:0;top:calc(100% + 8px);width:min(420px,calc(100vw - 36px));max-height:min(45vh,360px);overflow:auto;box-sizing:border-box;padding:13px 14px;background:var(--panel,#fff);color:var(--text,#182941);border:1px solid var(--line,#ccd2dd);border-radius:11px;box-shadow:0 12px 36px rgba(0,0,0,.18);font-size:12px;line-height:1.55;font-weight:400;text-align:start}
  .msk14964-popover[hidden]{display:none!important}
  .msk14964-popover p{margin:0 0 9px;color:inherit;opacity:1;font-size:12px;line-height:1.55}
  .msk14964-popover p:last-child{margin-bottom:0}
  .msk14964-help-container:not([open])>.msk14964-popover{display:none}
  .msk14964-help-container[open]>.msk14964-popover{display:block}
  @media (max-width:650px){.msk14964-popover{width:min(335px,calc(100vw - 32px));max-height:54vh}}
  `;
  const injectedId = 'msk14964-inline-help-style';
  function injectStyle() {
    if(document.getElementById(injectedId)) return;
    const style=document.createElement('style');style.id=injectedId;style.textContent=STYLE;
    document.head.appendChild(style);
  }
  function allDescendantTextCandidates(root,re) {
    const els=Array.from(root.querySelectorAll('p,small,span,div,aside,section'));
    return els.filter(el => {
      if(el.closest('[data-msk14964]') || el.closest('script,style,template') || el.matches('form') || el.querySelector('form,button,input,textarea,select'))return false;
      const t=(el.textContent||'').trim();
      if(!re.test(t) || t.length>1250) return false;
      return !Array.from(el.children).some(ch=>re.test(ch.textContent||''));
    });
  }
  function getTrigger(which) {
    if(which==='phase') {
      const parent=document.querySelector('.msk1490-filter .msk1490-filter-head strong') || Array.from(document.querySelectorAll('strong,b,label,h2,h3,h4'))
        .find(el=>/Show recordings/i.test(el.textContent||'') && (el.textContent||'').length<950);
      if(!parent)return null;
      // Reuse the '?' already alongside 'Show recordings'.
      const existing=parent.querySelector('details');
      if(existing)return {host:existing,reused:true};
      return {host:parent,reused:false};
    }
    if(which==='cohort'){
      const btn=Array.from(document.querySelectorAll('button,input[type="submit"]')).find(el=>
        /^(Add cohort|Register cohort)$/i.test((el.textContent||el.value||'').trim()));
      if(btn)return {host:btn,reused:false,after:true};
      const lab=Array.from(document.querySelectorAll('label,strong,b,h3,h4')).find(el=>/Register next cohort/i.test(el.textContent||''));
      return lab?{host:lab,reused:false}:null;
    }
    const section=document.querySelector('#msk1496-demographics');
    if(!section)return null;
    const head=Array.from(section.querySelectorAll('h2,h3,.panel-head,strong'))
      .find(el=>/^(Speaker characteristics|Recorded voices by contributor characteristics)$/i.test((el.textContent||'').trim()));
    return head?{host:head,reused:false}:null;
  }
  function createHelp(which,anchor) {
    const title=which==='phase'?'Recording cohort notes':which==='cohort'?'Cohort registration notes':'Demographic coverage notes';
    const holder=anchor.reused?anchor.host:document.createElement('details');
    if(!anchor.reused){
      holder.className='msk14964-help-container';
      const summary=document.createElement('summary');summary.textContent='?';summary.setAttribute('aria-label',title);
      holder.appendChild(summary);
      if(anchor.after)anchor.host.insertAdjacentElement('afterend',holder);
      else anchor.host.appendChild(holder);
    }else{
      holder.classList.add('msk14964-help-container');
      const summary=holder.querySelector('summary');
      if(summary){summary.setAttribute('aria-label',title);summary.textContent='?';}
    }
    holder.setAttribute(MARKER,which);
    let pane=holder.querySelector('.msk14964-popover');
    if(!pane){pane=holder.querySelector('.msk1490-help');if(pane)pane.classList.add('msk14964-popover');}
    if(!pane){pane=document.createElement('div');pane.className='msk14964-popover';holder.appendChild(pane);}
    pane.setAttribute('role','note');pane.setAttribute('aria-label',title);
    // Existing inline help remains in the reused control.
    let pinned=false;
    holder.addEventListener('pointerenter',()=>{if(!holder.open){holder.open=true;pinned=false;}});
    holder.addEventListener('pointerleave',()=>{if(!pinned)holder.open=false;});
    const summary=holder.querySelector('summary');
    if(summary){summary.addEventListener('click',e=>{
      e.preventDefault();pinned=!(holder.open&&pinned);
      holder.open=pinned;
    });}
    document.addEventListener('pointerdown',e=>{if(!holder.contains(e.target)){holder.open=false;pinned=false;}});
    holder.addEventListener('keydown',e=>{if(e.key==='Escape'){holder.open=false;pinned=false;summary?.focus();}});
    // Tooltip should always remain in viewport horizontally, including the last card.
    const place=()=>{const r=holder.getBoundingClientRect();const width=Math.min(420,window.innerWidth-36);
      const shift=Math.min(0,window.innerWidth-16-r.left-width);
      pane.style.left=(shift||0)+'px';pane.style.right='auto';};
    holder.addEventListener('pointerenter',place);
    summary?.addEventListener('focus',place);
    return pane;
  }
  function apply() {
    const root=document.querySelector('.msk1495-overview') || document.querySelector('main') || document.body;
    if(!root || root.querySelector('[data-msk14964="phase"]'))return;
    const groups=new Map();const removal=new Set();
    for(const m of MESSAGES) {
      const targets=allDescendantTextCandidates(root,m.re);
      for(const target of targets) {
        if(removal.has(target))continue;
        const text=(target.textContent||'').trim();
        if(!text || target.closest('form'))continue;
        if(!groups.has(m.type))groups.set(m.type,[]);
        groups.get(m.type).push({element:target,text});removal.add(target);
      }
    }
    for(const [which,items] of groups){
      const anchor=getTrigger(which);if(!anchor)continue; // No text hidden without a working help control.
      injectStyle();const pane=createHelp(which,anchor);
      for(const item of items){
        const p=document.createElement('p');p.textContent=item.text;pane.appendChild(p);
        item.element.hidden=true;item.element.setAttribute('data-msk14964-hidden','');
      }
    }
    // Keep concise visible evidence for the missing gender source; move long explanation into its existing ?.
    const demographics=document.querySelector('#msk1496-demographics');
    if(demographics){
      const gender=Array.from(demographics.querySelectorAll('.msk1490-card'))
        .find(card=>/Gender/i.test(card.querySelector('h3')?.textContent||''));
      if(gender && /Awaiting verified gender data/i.test(gender.textContent||'')) {
        const p=Array.from(gender.querySelectorAll('p,div,small')).find(el=>
          /The older project-wide demographic chart cannot be used/i.test(el.textContent||'') &&
          (el.textContent||'').length<500 && !Array.from(el.children).some(c=>/The older project-wide demographic chart cannot be used/i.test(c.textContent||'')));
        if(p){let help=gender.querySelector('[data-msk14964="gender"]');
          if(!help){const anchor=gender.querySelector('h3')||gender;const details=createHelp('demographics',{host:anchor,reused:false});
            help=details.parentElement;help.setAttribute('data-msk14964','gender');}
          const pane=help.querySelector('.msk14964-popover');if(pane){const note=document.createElement('p');note.textContent=p.textContent.trim();pane.appendChild(note);p.hidden=true;}
        }
      }
    }
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',apply,{once:true});
  else apply();
})();

