/* Masakhane admin Overview, contributor demographics v8.3.0. Display-only. */
(() => {
  'use strict';
  if (window.__masakhaneAdminDemographicsV8) return;
  window.__masakhaneAdminDemographicsV8 = true;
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
      root = el('section','mdemo-v8'); root.id = ROOT_ID;
    }
    // Recover a hidden container left by an earlier incomplete installer.
    root.hidden = false;
    root.removeAttribute('hidden');
    root.className = 'mdemo-v8';
    root.setAttribute('aria-label','Contributor demographics');
    if (!root.querySelector('.mdemo-v8-grid')) {
      root.replaceChildren();
      const header = el('div','mdemo-v8-header');
      header.append(el('p','mdemo-v8-kicker','CONTRIBUTOR DEMOGRAPHICS'),
        el('h2','mdemo-v8-title','Recorded voices by contributor characteristics'),
        el('p','mdemo-v8-subtitle','Recorded hours by gender, district, age group and first language. Select Other (small groups) for the detailed administrator breakdown.'));
      const grid = el('div','mdemo-v8-grid');
      grid.append(el('p','mdemo-v8-info','Loading contributor breakdowns…'));
      root.append(header,grid);
    }
    // The PHP Overview may contain an older subtitle from a previous deployment.
    // Refresh it even when the chart container already existed in server HTML.
    const summary = root.querySelector('.mdemo-v8-subtitle');
    if (summary) summary.textContent = 'Recorded hours by gender, district, age group and first language. Select Other (small groups) for an administrator-only breakdown.';
    // The real Overview is assembled in app/pages.php. Place this entire section after
    // its displayed .prompt-panel; do not modify the PHP template or QC controls.
    if (root.parentElement !== anchor.parentElement || root.previousElementSibling !== anchor) {
      anchor.insertAdjacentElement('afterend',root);
    }
    return root;
  }
  function card(label, rows, total) {
    const card = el('article','mdemo-v8-card');
    card.appendChild(el('h3','mdemo-v8-card-title',label));
    const items = (Array.isArray(rows)?rows:[]).filter(x => Number(x.duration_ms)>0);
    if (!items.length) { card.appendChild(el('p','mdemo-v8-info','No recordings available.')); return card; }
    const donut = el('div','mdemo-v8-donut');
    const mid = el('div','mdemo-v8-middle');
    mid.append(el('strong','',`${h(total)}h`),el('small','','recorded hours'));
    donut.appendChild(mid);
    const legend = el('div','mdemo-v8-legend');
    const seg = []; let angle=0;
    items.forEach((item,i)=>{
      let end = Math.min(100, angle + pct(item.duration_ms,total));
      const neutral = /unverified|unknown|not provided/i.test(String(item.name));
      const color = neutral ? '#afb9c6' : COLORS[i % COLORS.length];
      seg.push(`${color} ${angle.toFixed(4)}% ${end.toFixed(4)}%`);
      angle=end;
      const line = el('div','mdemo-v8-line');
      const swatch=el('i','mdemo-v8-swatch'); swatch.style.backgroundColor=color;
      line.append(swatch, el('span','mdemo-v8-name',`${item.name} (${pct(item.duration_ms,total).toFixed(1)}%)`),
        el('b','mdemo-v8-number',`${h(item.duration_ms)}h`));
      if (String(item.name) === 'Other (small groups)' && ['Age group','First language','Gender','District'].includes(label)) {
        line.classList.add('mdemo-v8-clickable');
        line.setAttribute('role','button'); line.tabIndex=0;
        line.setAttribute('aria-label', `View individual categories combined under Other for ${label}`);
        const field = ({'First language':'first_language','Age group':'age_group','Gender':'gender','District':'district'})[label];
        const open = () => void showSubgroups(field,label,item.duration_ms,total);
        line.addEventListener('click',open);
        line.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();open();}});
      }
      legend.appendChild(line);
    });
    if (angle<100) seg.push(`#e6e9f1 ${angle.toFixed(4)}% 100%`);
    donut.style.background=`conic-gradient(${seg.join(',')})`;
    donut.setAttribute('role','img'); donut.setAttribute('aria-label',`${label}, ${h(total)} recorded hours`);
    card.append(donut,legend);
    if (label === 'District' && items.some(item => item.name === 'Other (small groups)')) {
      const districtButton=el('button','mdemo-v8-breakdown-btn','View small-district breakdown');
      districtButton.type='button';
      districtButton.addEventListener('click',()=>void showSubgroups('district','District',0,total));
      card.appendChild(districtButton);
    }
    return card;
  }
  const DETAIL_URL='/dashboard-demographics/small-groups.php';
  let activeDialog=null;
  const fm=(ms)=>(Math.max(0, Number(ms)||0)/60000).toLocaleString('en-GB',{minimumFractionDigits:1,maximumFractionDigits:1});
  async function showSubgroups(field,label,expectedMs,total) {
    if(activeDialog){activeDialog.close();activeDialog.remove();activeDialog=null;}
    const dialog=el('dialog','mdemo-v8-modal');
    const head=el('div','mdemo-v8-modal-head');
    head.appendChild(el('h2','',`Other: ${label}`));
    const close=el('button','mdemo-v8-modal-close','×');close.type='button';close.setAttribute('aria-label','Close breakdown');
    close.addEventListener('click',()=>dialog.close());head.appendChild(close);
    const body=el('div','mdemo-v8-modal-body');body.appendChild(el('p','','Loading protected category totals…'));
    dialog.append(head,body);document.body.appendChild(dialog);activeDialog=dialog;
    dialog.addEventListener('close',()=>{dialog.remove();if(activeDialog===dialog)activeDialog=null;});
    dialog.addEventListener('click',e=>{if(e.target===dialog)dialog.close();});
    dialog.showModal();
    try {
      const response=await fetch(`${DETAIL_URL}?dimension=${encodeURIComponent(field)}&_=${Date.now()}`,
        {credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});
      if(!response.ok)throw new Error(`Report unavailable (HTTP ${response.status}).`);
      const d=await response.json();
      if(d.status!=='live'||!Array.isArray(d.subgroups))throw new Error('Protected report not yet published.');
      if(!dialog.isConnected)return;
      body.replaceChildren();
      const summary=el('p','mdemo-v8-modal-summary',`${d.subgroups.length} categories · ${h(d.other_ms)} h (${fm(d.other_ms)} min) · ${pct(d.other_ms,d.total_ms).toFixed(1)}% of recorded hours`);
      body.appendChild(summary);
      if(expectedMs && Math.abs(d.other_ms-expectedMs)>Math.max(60000, d.total_ms*0.03)) {
        body.appendChild(el('p','mdemo-v8-modal-warning','The latest protected breakdown and the Overview chart were published at different times. Refresh the dashboard for matching totals.'));
      }
      const table=el('table','mdemo-v8-modal-table');
      const header=el('tr');['Category','Share of Other','Recorded time','Contributors'].forEach(t=>header.appendChild(el('th','',t)));
      const thead=el('thead');thead.appendChild(header);table.appendChild(thead);
      const tbody=el('tbody');
      d.subgroups.forEach(r=>{
        const tr=el('tr');tr.append(el('th','',r.name),el('td','',`${pct(r.duration_ms,d.other_ms).toFixed(1)}%`),
          el('td','',`${h(r.duration_ms)} h / ${fm(r.duration_ms)} min`),el('td','',String(r.contributors)));
        tbody.appendChild(tr);
      });
      table.appendChild(tbody);body.appendChild(table);
      body.appendChild(el('p','mdemo-v8-modal-private','Administrator-only category aggregates. Do not redistribute small-group figures publicly.'));
    } catch(err) {
      if(dialog.isConnected)body.replaceChildren(el('p','mdemo-v8-modal-warning',err.message||'Cannot load breakdown.'));
    }
  }
  function paint(data) {
    const root = ensure(); if (!root) return;
    const total = Math.max(0, Number(data.total_ms) || 0);
    const frag=document.createDocumentFragment();
    [['Gender','gender'],['District','district'],['Age group','age_group'],['First language','first_language']]
      .forEach(([name,key]) => frag.appendChild(card(name,data.dimensions?.[key],total)));
    root.querySelector('.mdemo-v8-grid').replaceChildren(frag);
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
      const fp=JSON.stringify([data.total_ms,data.dimensions]);
      if (fp!==lastContent || !root.querySelector('.mdemo-v8-card')) {lastContent=fp;paint(data);}
    } catch (_) {
      if (!lastContent) root.querySelector('.mdemo-v8-grid').replaceChildren(el('p','mdemo-v8-info','Demographic data is temporarily unavailable; existing QC results are unaffected.'));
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
