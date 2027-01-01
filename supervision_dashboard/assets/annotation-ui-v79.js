/* V79 task deadlines: precise Malawi-offset timestamps, no external requests. */
(() => {
  'use strict';
  const widget = document.querySelector('[data-sqm79-countdown]');
  if (!widget) return;
  const items = Array.from(widget.querySelectorAll('[data-sqm79-task]'));
  const main = widget.querySelector('[data-sqm79-main]');
  const title = widget.querySelector('[data-sqm79-title]');
  const base = Number(widget.getAttribute('data-sqm79-server-ms'));
  const tickZero = performance.now();
  const localNow = () => Number.isFinite(base) && base > 0 ? base + performance.now() - tickZero : Date.now();
  const format = (ms) => {
    const negative = ms < 0;
    const total = Math.floor(Math.abs(ms) / 1000);
    const days = Math.floor(total / 86400);
    const hours = Math.floor((total % 86400) / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const seconds = total % 60;
    const units = days ? `${days}d ${String(hours).padStart(2,'0')}h ${String(minutes).padStart(2,'0')}m`
       : `${hours}h ${String(minutes).padStart(2,'0')}m ${String(seconds).padStart(2,'0')}s`;
    return negative ? `Overdue ${units}` : units;
  };
  const closeOnOutside = event => { if (!widget.contains(event.target)) widget.open = false; };
  document.addEventListener('click', closeOnOutside);
  document.addEventListener('keydown', event => { if (event.key === 'Escape') widget.open = false; });
  function repaint() {
    const now = localNow();
    const ranked = [];
    for (const item of items) {
      const raw = item.dataset.sqm79Until || '';
      const when = raw ? Date.parse(raw) : NaN;
      const clock = item.querySelector('[data-sqm79-clock]');
      const valid = Number.isFinite(when);
      const delta = when - now;
      item.classList.toggle('sqm79-overdue', valid && delta < 0);
      if (clock) clock.textContent = valid ? format(delta) : 'Not scheduled';
      if (valid) ranked.push({label:item.querySelector('span')?.textContent || 'Task', delta});
    }
    ranked.sort((a,b) => {
      // Next upcoming due date first, then closest expired date.
      if ((a.delta >= 0) !== (b.delta >= 0)) return a.delta >= 0 ? -1 : 1;
      return a.delta >= 0 ? a.delta - b.delta : b.delta - a.delta;
    });
    const next = ranked[0];
    widget.classList.toggle('sqm79-overdue', Boolean(next && next.delta < 0));
    if (title) title.textContent = next ? `${next.label} deadline` : 'Task deadline';
    if (main) main.textContent = next ? format(next.delta) : 'Not scheduled';
  }
  repaint();
  const interval = setInterval(() => { if (!document.hidden) repaint(); }, 1000);
  window.addEventListener('pageshow', repaint);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) repaint(); });
  window.addEventListener('pagehide', () => clearInterval(interval), {once:true});
})();
