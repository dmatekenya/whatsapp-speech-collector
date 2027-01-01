/* Masakhane admin Overview, contributor demographics v7.0.0. Display-only. */
(() => {
  'use strict';
  if (window.__masakhaneAdminDemographicsV7) return;
  window.__masakhaneAdminDemographicsV7 = true;
  const ROOT_ID = 'masakhane-dashboard-demographics';
  const ENDPOINT = '/dashboard-demographics/api.php';
  const COLORS = ['#6258f6', '#41bca7', '#6ba2f4', '#f0af4c', '#9d90d0', '#d9849a', '#8aa96e', '#6aadb1'];
  const INTERVAL = 3000;
  let busy = false, lastContent = '', timer = null, observer = null;
  let nextInspect = false;
  const h = ms => (Math.max(0, Number(ms) || 0) / 3600000).toLocaleString('en-GB', {minimumFractionDigits:3, maximumFractionDigits:3});
  const pct = (ms, total) => total > 0 ? Math.max(0, 100 * (Number(ms) || 0) / total) : 0;
  function el(tag, className, txt) {
    const x = document.createElement(tag); if (className) x.className = className;
    if (txt !== undefined) x.textContent = String(txt); return x;
  }
  function visible(element) { return element && element.getClientRects().length > 0; }
  function overviewLoaded() {
    const p = new URLSearchParams(location.search).get('page');
    if (p && p !== 'overview') return false;
    return Array.from(document.querySelectorAll('h1,h2,h3')).some(x => visible(x) && x.textContent.trim() === 'Overview') ||
           Array.from(document.querySelectorAll('h1,h2,h3')).some(x => visible(x) && /Recording progress by prompt type/i.test(x.textContent));
  }
  function findAnchor() {
    const panels = Array.from(document.querySelectorAll('.prompt-panel')).filter(visible);
    if (panels.length) return panels[0];
    const heading = Array.from(document.querySelectorAll('h1,h2,h3,h4')).find(x => visible(x) && /Recording progress by prompt type/i.test(x.textContent));
    if (!heading) return null;
    return heading.closest('section, article, .panel, .card') || heading.parentElement;
  }
  function ensure() {
    if (!overviewLoaded()) return null;
    const anchor = findAnchor();
    if (!anchor || !anchor.parentElement) return null;
    let root = document.getElementById(ROOT_ID);
    if (!root) {
      root = el('section','mdemo-v7'); root.id = ROOT_ID;
    }
    // Recover a hidden container left by an earlier incomplete installer.
    root.hidden = false;
    root.removeAttribute('hidden');
    root.className = 'mdemo-v7';
    root.setAttribute('aria-label','Contributor demographics');
    if (!root.querySelector('.mdemo-v7-grid')) {
      root.replaceChildren();
      const header = el('div','mdemo-v7-header');
      header.append(el('p','mdemo-v7-kicker','CONTRIBUTOR DEMOGRAPHICS'),
        el('h2','mdemo-v7-title','Recorded voices by contributor characteristics'),
        el('p','mdemo-v7-subtitle','Recorded hours grouped by gender, country, age group and first language.'));
      const grid = el('div','mdemo-v7-grid');
      grid.append(el('p','mdemo-v7-info','Loading contributor breakdowns…'));
      root.append(header,grid);
    }
    // The real Overview is assembled in app/pages.php. Place this entire section after
    // its displayed .prompt-panel; do not modify the PHP template or QC controls.
    if (root.parentElement !== anchor.parentElement || root.previousElementSibling !== anchor) {
      anchor.insertAdjacentElement('afterend',root);
    }
    return root;
  }
  function card(label, rows, total, extra) {
    const card = el('article','mdemo-v7-card');
    card.appendChild(el('h3','mdemo-v7-card-title',label));
    if (label === 'Country' && extra === 'derived_from_district') {
      card.appendChild(el('p','mdemo-v7-small','Country inferred from recorded districts; other countries remain unverified.'));
    }
    const items = (Array.isArray(rows)?rows:[]).filter(x => Number(x.duration_ms)>0);
    if (!items.length) { card.appendChild(el('p','mdemo-v7-info','No recordings available.')); return card; }
    const donut = el('div','mdemo-v7-donut');
    const mid = el('div','mdemo-v7-middle');
    mid.append(el('strong','',`${h(total)}h`),el('small','','recorded hours'));
    donut.appendChild(mid);
    const legend = el('div','mdemo-v7-legend');
    const seg = []; let angle=0;
    items.forEach((item,i)=>{
      let end = Math.min(100, angle + pct(item.duration_ms,total));
      const neutral = /unverified|unknown|not provided/i.test(String(item.name));
      const color = neutral ? '#afb9c6' : COLORS[i % COLORS.length];
      seg.push(`${color} ${angle.toFixed(4)}% ${end.toFixed(4)}%`);
      angle=end;
      const line = el('div','mdemo-v7-line');
      const swatch=el('i','mdemo-v7-swatch'); swatch.style.backgroundColor=color;
      line.append(swatch, el('span','mdemo-v7-name',`${item.name} (${pct(item.duration_ms,total).toFixed(1)}%)`),
        el('b','mdemo-v7-number',`${h(item.duration_ms)}h`));
      legend.appendChild(line);
    });
    if (angle<100) seg.push(`#e6e9f1 ${angle.toFixed(4)}% 100%`);
    donut.style.background=`conic-gradient(${seg.join(',')})`;
    donut.setAttribute('role','img'); donut.setAttribute('aria-label',`${label}, ${h(total)} recorded hours`);
    card.append(donut,legend);
    return card;
  }
  function paint(data) {
    const root = ensure(); if (!root) return;
    const total = Math.max(0, Number(data.total_ms) || 0);
    const frag=document.createDocumentFragment();
    [['Gender','gender'],['Country','country'],['Age group','age_group'],['First language','first_language']]
      .forEach(([name,key]) => frag.appendChild(card(name,data.dimensions?.[key],total,data.country_source)));
    root.querySelector('.mdemo-v7-grid').replaceChildren(frag);
  }
  async function refresh() {
    if (busy || document.hidden) return;
    const root = ensure(); if (!root) return;
    busy=true;
    const ctl = new AbortController(); const kill = setTimeout(()=>ctl.abort(),6000);
    try {
      const resp = await fetch(`${ENDPOINT}?_=${Date.now()}`, {credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Cache-Control':'no-cache'},signal:ctl.signal});
      if (!resp.ok) throw Error(`HTTP ${resp.status}`);
      const data=await resp.json();
      if (data.status!=='live' || !data.dimensions || !(Number(data.total_ms)>0)) throw Error('Awaiting demographic snapshot');
      const fp=JSON.stringify([data.total_ms,data.dimensions,data.country_source]);
      if (fp!==lastContent || !root.querySelector('.mdemo-v7-card')) {lastContent=fp;paint(data);}
    } catch (_) {
      if (!lastContent) root.querySelector('.mdemo-v7-grid').replaceChildren(el('p','mdemo-v7-info','Demographic data is temporarily unavailable; existing QC results are unaffected.'));
    } finally {clearTimeout(kill);busy=false;}
  }
  function inspectSoon() {
    if (nextInspect) return;
    nextInspect=true;
    requestAnimationFrame(()=>{nextInspect=false;if(ensure() && !timer){refresh();timer=setInterval(refresh,INTERVAL);}});
  }
  function start() {
    inspectSoon();
    observer = new MutationObserver(inspectSoon);
    observer.observe(document.body,{childList:true,subtree:true});
    window.addEventListener('focus',refresh);
    window.addEventListener('online',refresh);
    document.addEventListener('visibilitychange',()=>{if(!document.hidden) refresh();});
  }
  if(document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start,{once:true}); else start();
})();
