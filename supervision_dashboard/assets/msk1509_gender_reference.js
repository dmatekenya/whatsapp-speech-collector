/* Masakhane V1509 — Project-wide reference ONLY when no cohort-linked gender exists.
 * Current cohort hours are not changed, apportioned or inferred from the public API.
 */
(() => {
  'use strict';
  const endpoint = '/dashboard-demographics/api.php';
  const root = document.getElementById('msk1496-demographics');
  if (!root) return;
  const cards = [...root.querySelectorAll('article.msk1490-card')];
  const card = cards.find(c => c.querySelector('h3')?.textContent.trim() === 'Gender');
  if (!card || card.dataset.msk1509Done === '1') return;
  const coverageText = card.querySelector('.msk1496-covers strong')?.textContent || '';
  if (!/^\s*0(?:\.0+)?%/.test(coverageText)) return; // Never replace known cohort gender.
  const format = n => (n / 3600000).toFixed(3);
  const create = (name, cls, text) => {
    const n = document.createElement(name);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
  };
  async function load() {
    let response;
    try { response = await fetch(endpoint, {credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}}); }
    catch { return; }
    if (!response.ok) return;
    let data;
    try { data = await response.json(); } catch { return; }
    if (data?.status !== 'live' || !Number.isInteger(data.total_ms) || data.total_ms <= 0) return;
    const raw = data?.dimensions?.gender;
    if (!Array.isArray(raw)) return;
    const rows = raw.filter(x => x && typeof x.name === 'string' && Number.isInteger(x.duration_ms) && x.duration_ms > 0);
    if (!rows.length || rows.length > 12) return;
    const total = data.total_ms;
    const sum = rows.reduce((s,r) => s+r.duration_ms,0);
    if (Math.abs(sum-total) > Math.max(120000,total*0.03)) return;
    // Never present these project totals as the cohort's selected 57.722 hours.
    if (card.querySelector('.msk1496-covers strong')?.textContent.trim() !== coverageText.trim()) return;
    card.dataset.msk1509Done = '1';
    [...card.querySelectorAll('.msk1490-donut-wrap,.msk1495-demo-legend,.msk1490-nodata,.msk1496-card-explainer')]
      .forEach(el => el.remove());
    const provenance = create('p','msk1496-covers','Project-wide reference (not cohort-filtered)');
    provenance.setAttribute('role','note');
    provenance.title='Gender proportions come from a separate published aggregate. The current cohort remains at 0% contributor-ID-linked gender coverage; its proportions cannot be determined from the aggregate.';
    const donutWrap = create('div','msk1490-donut-wrap');
    const donut = create('div','msk1495-donut');
    const donutInner = create('div','msk1495-donut-content');
    donutInner.append(create('strong','',format(total)+' h'),create('small','','project-wide audio'));
    donut.append(donutInner);
    const legend=create('div','msk1495-demo-legend');
    const palette=['#6755e8','#40b8a2','#aeb8c8','#efae4e','#a98fe2','#df7fa3'];
    const stops=[];let fraction=0;
    rows.forEach((r,i) => {
      const from=fraction, to=Math.min(100,from+100*r.duration_ms/total);fraction=to;
      const unknown=/^(not provided|not recorded|unknown|unverified|prefer not to say)$/i.test(r.name.trim());
      const color=unknown?'#b2bbc8':palette[i%palette.length];
      stops.push(`${color} ${from.toFixed(5)}% ${to.toFixed(5)}%`);
      const line=create('div','msk1495-demo-row');
      const dot=create('i','msk1495-dot');dot.style.background=color;dot.setAttribute('aria-hidden','true');
      line.append(dot,create('span','',r.name),create('b','',(100*r.duration_ms/total).toFixed(1)+'%'));
      line.title=format(r.duration_ms)+' hours (project-wide)';
      legend.append(line);
    });
    if(fraction<100)stops.push(`#b2bbc8 ${fraction.toFixed(5)}% 100%`);
    donut.style.background=`conic-gradient(${stops.join(',')})`;
    donut.setAttribute('role','img');
    donut.setAttribute('aria-label','Project-wide gender duration. Not filtered to the selected cohort.');
    donutWrap.append(donut);
    const scopeNote=create('p','msk1496-card-explainer','The chart above is a project-wide reference. This cohort still needs verified gender linked by contributor ID.');
    const oldCoverage=card.querySelector('.msk1496-covers');
    if(oldCoverage)oldCoverage.insertAdjacentElement('afterend',provenance);
    card.append(donutWrap,legend,scopeNote);
  }
  void load();
})();
