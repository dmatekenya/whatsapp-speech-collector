(()=>{
  const normalize=s=>String(s||'').trim().replace(/\s+/g,' ').toLowerCase();
  function findPanel(){
    const heading=[...document.querySelectorAll('h2,h3,h4')].find(el=>normalize(el.textContent).startsWith('my tier 3 reviews'));
    if(!heading)return null;
    return heading.closest('section.panel, .panel, section, article') || heading.parentElement?.parentElement;
  }
  function locateCard(panel,label){
    const labels=[...panel.querySelectorAll('small,.metric-label,.stat-label,span,strong,p,div')]
      .filter(el=>el.children.length===0 && normalize(el.textContent)===label);
    for(const item of labels){
      const card=item.closest('.metric-card,.metric,.stat-card,.stat,.summary-card,.review-stat,[class*="metric-card"],[class*="stat-card"],[class*="summary-card"]');
      if(card && card!==panel)return card;
      const candidate=item.parentElement?.parentElement;
      if(candidate && candidate!==panel && candidate.parentElement!==document.body && candidate.querySelector('strong,b,.metric-value'))return candidate;
    }
    return null;
  }
  function apply(){
    const panel=findPanel();if(!panel)return;
    const base=[...panel.querySelectorAll('a[href]')].find(a=>/view recordings in selected cohort/i.test(a.textContent||''));
    if(!base)return; // Fail closed: never lose the selected cohort filter.
    const url=new URL(base.getAttribute('href'),location.href);
    if(url.origin!==location.origin || !/\/index\.php$/i.test(url.pathname))return;
    for(const [label,state,description] of [
      ['assigned','all','Open all assigned Tier 3 recordings'],
      ['reviewed','reviewed','Open completed Tier 3 recordings'],
      ['remaining','open','Continue reviewing pending Tier 3 recordings'],
    ]){
      const card=locateCard(panel,label);if(!card)continue;
      const target=new URL(url.href);
      target.searchParams.set('page','review');
      target.searchParams.set('state',state);
      target.searchParams.delete('human');
      target.searchParams.delete('p');
      card.dataset.msk1506Url=target.pathname+target.search;
      if(card.matches('a[href]'))card.href=target.pathname+target.search;
      card.classList.add('msk1506-queue-card');
      card.setAttribute('role','link');card.setAttribute('tabindex','0');
      card.setAttribute('aria-label',description);
      card.title=description;
    }
  }
  document.addEventListener('click',e=>{
    const card=e.target.closest?.('.msk1506-queue-card[data-msk1506-url]');
    if(!card || e.target.closest('a,button,input,select,textarea'))return;
    location.assign(card.dataset.msk1506Url);
  });
  document.addEventListener('keydown',e=>{
    if(e.key!=='Enter'&&e.key!==' ')return;
    const card=e.target.closest?.('.msk1506-queue-card[data-msk1506-url]');
    if(!card)return;
    e.preventDefault();location.assign(card.dataset.msk1506Url);
  });
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',apply,{once:true});else apply();
  const main=document.querySelector('main');
  if(main)new MutationObserver(apply).observe(main,{childList:true,subtree:true});
})();
