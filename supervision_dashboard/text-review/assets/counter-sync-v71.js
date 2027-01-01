/* Masakhane V71 — authoritative sentence/conversation text-review counter.
 * Source-matched to app/text_review.php. The existing V59 text controller
 * remains responsible for validation and submission. This module reads only
 * the live textarea value and updates only counter and warning presentation.
 * V70 sitewide instrumentation is intentionally excluded for #tr-editor by
 * data-sqm-no-count, preventing two independent scripts from owning #tr-count.
 */
(() => {
  'use strict';
  const KEY = '__sqmTextCounterV71';
  if (window[KEY]?.ready) return;
  const info = {version: '71', ready: false, attached: 0, checks: 0, updated: 0, lastCount: null, lastLimit: null};
  window[KEY] = info;
  const active = new Map();
  const countWords = value => {
    const t = String(value ?? '').trim();
    return t === '' ? 0 : t.split(/\s+/u).length;
  };
  function getCounter(field) {
    if (!field?.isConnected) return null;
    const form = field.closest('form');
    if (!form) return null;
    const counter = form.querySelector('#tr-count');
    const warning = form.querySelector('#tr-v59-word-error');
    const max = Number(field.dataset.maxWords);
    if (!counter || !Number.isInteger(max) || max < 1 || max > 100000) return null;
    return {field, form, counter, warning, max, min: Number(field.dataset.minWords) || 0};
  }
  function scan() {
    for (const field of document.querySelectorAll('textarea[data-max-words]')) {
      if (active.has(field)) continue;
      const bind = getCounter(field);
      if (!bind) continue;
      active.set(field, bind);
      info.attached++;
      sync(bind, true);
    }
    for (const [field, bind] of active) {
      if (!field.isConnected || !bind.counter.isConnected) active.delete(field);
    }
  }
  function sync(bind, force = false) {
    if (!bind.field.isConnected || !bind.counter.isConnected) return;
    const n = countWords(bind.field.value);
    const expected = `${n} / ${bind.max} words`;
    const over = n > bind.max;
    const minimumError = n < bind.min &&
      Boolean(bind.warning?.textContent?.startsWith(`At least ${bind.min} words`));
    if (force || bind.counter.textContent !== expected) {
      bind.counter.textContent = expected;
      info.updated++;
    }
    const state = over || minimumError ? 'error' : 'ok';
    if (bind.counter.dataset.state !== state) bind.counter.dataset.state = state;
    const atLimit = n === bind.max ? 'true' : 'false';
    if (bind.counter.dataset.atLimit !== atLimit) bind.counter.dataset.atLimit = atLimit;
    if (bind.warning) {
      const shouldWarn = over
        ? `Too many words. Remove ${n - bind.max} word${n - bind.max === 1 ? '' : 's'} before submitting.`
        : minimumError ? bind.warning.textContent : '';
      if (bind.warning.textContent !== shouldWarn) bind.warning.textContent = shouldWarn;
    }
    info.lastCount = n;
    info.lastLimit = bind.max;
    info.checks++;
  }
  function check() {
    scan();
    for (const bind of active.values()) sync(bind);
  }
  function onEvent(event) {
    const field = event.target;
    if (!(field instanceof HTMLTextAreaElement) || !field.matches('[data-max-words]')) return;
    if (!active.has(field)) scan();
    const bind = active.get(field);
    if (bind) sync(bind, true);
  }
  function boot() {
    if (info.ready) return;
    info.ready = true;
    check();
    // Delegated listeners handle typed, pasted, autofilled and replaced forms.
    for (const eventType of ['input', 'change', 'keyup', 'compositionend', 'focusin']) {
      document.addEventListener(eventType, onEvent, true);
    }
    const observer = new MutationObserver(records => {
      if (records.some(r => Array.from(r.addedNodes).some(n =>
        n.nodeType === 1 && (n.matches?.('textarea[data-max-words],form[data-tr-decision-form]') || n.querySelector?.('textarea[data-max-words]'))))) {
        check();
      }
    });
    observer.observe(document.documentElement, {childList: true, subtree: true});
    // Assignment to textarea.value does not emit an input event and is not
    // observable through MutationObserver. Re-read the actual value every 200ms.
    // Also corrects any stale count written later by the V59 controller.
    window.setInterval(check, 200);
    window.addEventListener('pageshow', check);
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) check();
    });
    window.addEventListener('focus', check);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, {once: true});
  else boot();
})();
