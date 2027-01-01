/* Masakhane V1513: desktop hover plus keyboard/tap-to-open help. Only Overview speaker cards. */
(() => {
  'use strict';
  const root = document.getElementById('msk1496-demographics');
  if (!root || root.dataset.msk1513Bound === '1') return;
  root.dataset.msk1513Bound = '1';
  const controls = () => [...root.querySelectorAll('.msk1513-chart-help')];
  function closeOthers(except) {
    for (const el of controls()) {
      if (el === except) continue;
      el.classList.remove('msk1513-open');
      const btn = el.querySelector('.msk1513-chart-help-trigger');
      if (btn) btn.setAttribute('aria-expanded', 'false');
    }
  }
  root.addEventListener('click', (event) => {
    const btn = event.target.closest?.('.msk1513-chart-help-trigger');
    if (!btn || !root.contains(btn)) {
      closeOthers(null);
      return;
    }
    const parent = btn.closest('.msk1513-chart-help');
    const willOpen = !parent.classList.contains('msk1513-open');
    closeOthers(parent);
    parent.classList.toggle('msk1513-open', willOpen);
    parent.classList.toggle('msk1513-suppress-hover', !willOpen);
    btn.setAttribute('aria-expanded', String(willOpen));
  });
  document.addEventListener('click', (event) => {
    if (!root.contains(event.target)) closeOthers(null);
  });
  root.addEventListener('pointerout', (event) => {
    const wrap = event.target.closest?.('.msk1513-chart-help');
    if (wrap && !wrap.contains(event.relatedTarget)) wrap.classList.remove('msk1513-suppress-hover');
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
      closeOthers(null);
      for (const wrap of controls()) wrap.classList.add('msk1513-suppress-hover');
    }
  });
})();
