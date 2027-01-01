/* Masakhane V70 — full live counter replacement.
   Reads existing declared limits; never modifies a text field's value.
   Reconciles programmatic field population that does not emit input events. */
(() => {
  'use strict';
  if (window.__sqmLiveCountersV70) return;
  window.__sqmLiveCountersV70 = { version: '70', attached: 0, updated: 0 };
  const stats = window.__sqmLiveCountersV70;
  const MAX_LIMIT = 100000;
  const active = new Map();
  const number = s => { const n = Number(s); return Number.isSafeInteger(n) && n > 0 && n < MAX_LIMIT ? n : 0; };
  const wordCount = value => { const s = String(value ?? '').trim(); return s ? s.split(/\s+/u).length : 0; };
  // JavaScript's length and HTML maxlength use UTF-16 code units consistently.
  const characterCount = value => String(value ?? '').length;
  const wordsLimit = text => {
    const s = String(text || '').replace(/\s+/gu, ' ').slice(0, 2500);
    let m = s.match(/\b(?:allowed|permitted|between|range)\s*:?\s*(\d+)\s*[-–—]\s*(\d+)\s*words?\b/i);
    if (m) return { min: number(m[1]), max: number(m[2]) };
    m = s.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than|at most)\s*:?\s*(\d+)\s*words?\b/i);
    if (m) return { min: 0, max: number(m[1]) };
    m = s.match(/\b\d+\s*\/\s*(\d+)\s*words?\b/i);
    if (m) return { min: 0, max: number(m[1]) };
    return null;
  };
  const charsLimit = text => {
    const s = String(text || '').replace(/\s+/gu, ' ').slice(0, 2500);
    let m = s.match(/\b(?:allowed|permitted|between|range)\s*:?\s*(\d+)\s*[-–—]\s*(\d+)\s*characters?\b/i);
    if (m) return { min: number(m[1]), max: number(m[2]) };
    m = s.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than|at most)\s*:?\s*(\d+)\s*characters?\b/i);
    if (m) return { min: 0, max: number(m[1]) };
    m = s.match(/\b(\d+)\s*[-–—]\s*(\d+)\s*characters?\b/i);
    if (m) return { min: number(m[1]), max: number(m[2]) };
    m = s.match(/\b\d+\s*\/\s*(\d+)\s*characters?\b/i);
    if (m) return { min: 0, max: number(m[1]) };
    return null;
  };
  const eligible = field => {
    if (!(field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement) || !field.isConnected || field.disabled || field.matches('[readonly],[data-no-counter],[data-sqm-no-count]') || field.closest('template,[hidden]')) return false;
    if (field instanceof HTMLInputElement) {
      if (!['text', 'tel', 'url'].includes(field.type)) return false;
      if (field.closest('.sqm-auth-card,.sqm-reset-code')) return false;
    }
    return true;
  };
  function evidence(field) {
    const found = [];
    let p = field.parentElement;
    for (let level = 0; level < 4 && p && p !== document.body; level++, p = p.parentElement) {
      if (p.querySelectorAll('textarea').length > 2) break;
      for (const item of p.querySelectorAll('small,.muted,.hint,.help,.word-count,[data-word-count],[data-counter],output,p,label')) {
        if (item === field || item.contains(field) || item.matches('[data-sqm-counter-v70],.sqm-live-message-v70')) continue;
        const text = item.textContent || '';
        if (text.length <= 220 && /\bwords?\b|\bcharacters?\b/i.test(text)) found.push(text);
      }
      if (found.some(t => wordsLimit(t)?.max || charsLimit(t)?.max)) break;
    }
    return found.join(' ');
  }
  function infer(field) {
    const d = field.dataset;
    const w = number(d.maxWords || d.wordMax || d.wordLimit || d.wordsMax || d.wordCountMax);
    if (w) return { unit: 'words', max: w, min: number(d.minWords || d.wordMin) };
    if (field instanceof HTMLTextAreaElement) {
      const found = wordsLimit(evidence(field));
      if (found?.max) return { unit: 'words', ...found };
      // Only for the established sentence edit screen. No new task-type limits.
      const q = new URL(location.href).searchParams;
      const sentence = q.get('page') === 'text_review' && q.get('type') === 'sentence';
      const label = [field.name, field.id, field.getAttribute('aria-label'), field.closest('label')?.textContent].filter(Boolean).join(' ').toLowerCase();
      if (sentence && /revis|edit|sentence/.test(label) && !/reason|note|comment|search/.test(label)) return { unit: 'words', min: 3, max: 50 };
    }
    const max = number(d.maxChars || d.charLimit || field.getAttribute('maxlength'));
    if (max) return { unit: 'characters', max, min: number(field.getAttribute('minlength')) };
    const char = charsLimit(evidence(field));
    if (char?.max) return { unit: 'characters', ...char };
    if (location.search.includes('page=voice') && field.name === 'notes') return { unit: 'characters', max: 500, min: 0 };
    return null;
  }
  function existingCounter(field, max) {
    let p = field.parentElement;
    for (let i = 0; i < 3 && p && p !== document.body; i++, p = p.parentElement) {
      for (const e of p.querySelectorAll('small,span,div,p,output,[data-word-count]')) {
        if (e.querySelector('textarea,input') || (e.textContent || '').length > 65) continue;
        const m = (e.textContent || '').match(/^\s*\d+\s*\/\s*(\d+)\s*words?\s*$/i);
        if (m && number(m[1]) === max) return e;
      }
    }
    return null;
  }
  function mount(field) {
    if (!eligible(field) || active.has(field)) return;
    const rule = infer(field);
    if (!rule?.max) return;
    let display = rule.unit === 'words' ? existingCounter(field, rule.max) : null;
    if (!display) {
      display = document.createElement('output');
      field.insertAdjacentElement('afterend', display);
    }
    display.classList.add('sqm-live-counter-v70');
    display.dataset.sqmCounterV70 = rule.unit;
    display.setAttribute('aria-live', 'off');
    const alert = document.createElement('span');
    alert.className = 'sqm-live-message-v70';
    alert.setAttribute('role', 'status');
    alert.setAttribute('aria-live', 'polite');
    display.insertAdjacentElement('afterend', alert);
    active.set(field, { field, rule, display, alert, lastCount: -1, lastText: null, lastAlert: null, lastValue: null, lastValidity: '' });
    stats.attached++;
    sync(field, true);
  }
  function sync(field, force = false) {
    const x = active.get(field);
    if (!x || !field.isConnected || !x.display.isConnected) return;
    const value = field.value ?? '';
    const count = x.rule.unit === 'words' ? wordCount(value) : characterCount(value);
    const label = x.rule.unit === 'words' ? 'words' : 'characters';
    const text = `${count} / ${x.rule.max} ${label}`;
    const over = count > x.rule.max;
    const at = count === x.rule.max;
    const under = x.rule.min > 0 && count > 0 && count < x.rule.min;
    // Check the display's actual text each time: legacy app code can overwrite it.
    if (force || x.display.textContent !== text) x.display.textContent = text;
    x.display.classList.toggle('sqm-counter-over-v70', over);
    x.display.classList.toggle('sqm-counter-at-v70', at);
    x.display.classList.toggle('sqm-counter-min-v70', under);
    field.classList.toggle('sqm-field-over-v70', over);
    const message = over ? `Over the limit by ${count - x.rule.max} ${count - x.rule.max === 1 ? label.slice(0,-1) : label}. Please shorten your text.`
      : at ? `Maximum ${label} reached.`
      : under && value.trim() ? `Minimum ${x.rule.min} ${label} required.` : '';
    if (force || x.alert.textContent !== message) x.alert.textContent = message;
    x.alert.classList.toggle('sqm-message-over-v70', over);
    // Only set/clear validation errors owned by V70, not pre-existing errors.
    if (typeof field.setCustomValidity === 'function') {
      if (over && (x.rule.unit === 'words' || !field.hasAttribute('maxlength'))) {
        if (!x.lastValidity || field.validationMessage === x.lastValidity) {
          field.setCustomValidity(message);
          x.lastValidity = message;
        }
      } else if (x.lastValidity && field.validationMessage === x.lastValidity) {
        field.setCustomValidity('');
        x.lastValidity = '';
      }
    }
    x.lastValue = value;
    x.lastCount = count;
    stats.updated++;
  }
  function scan(root) {
    if (!root || !root.querySelectorAll) return;
    if (root.matches?.('textarea,input')) mount(root);
    root.querySelectorAll('textarea,input').forEach(mount);
  }
  let raf = 0;
  const queueSync = field => {
    if (!active.has(field)) mount(field);
    sync(field);
    if (!raf) raf = requestAnimationFrame(() => { raf = 0; sync(field, true); });
  };
  function start() {
    scan(document);
    // Delegated listeners also handle fields replaced after navigation/re-render.
    for (const eventName of ['input','change','keyup','compositionend']) {
      document.addEventListener(eventName, event => {
        const field = event.target;
        if (field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement) queueSync(field);
      }, true);
    }
    document.addEventListener('focusin', event => {
      const field = event.target;
      if (field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement) queueSync(field);
    }, true);
    document.addEventListener('paste', event => {
      const field = event.target;
      if (field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement) {
        requestAnimationFrame(() => queueSync(field));
      }
    }, true);
    const observer = new MutationObserver(mutations => {
      for (const mutation of mutations) {
        for (const node of mutation.addedNodes) if (node.nodeType === 1) scan(node);
      }
    });
    observer.observe(document.body, { childList: true, subtree: true });
    // Crucial: dynamic annotation code often calls `textarea.value = data.text`
    // without dispatching `input`. DOM mutation observers do not detect that.
    // Reconcile visible counters and their current field values every 300 ms.
    // No field is modified; only small counter text nodes are updated.
    window.setInterval(() => {
      for (const [field, x] of active) {
        if (!field.isConnected || !x.display.isConnected) { active.delete(field); continue; }
        if (field.closest('[hidden],template')) continue;
        sync(field);
      }
      // Discover fields whose limits/help text were injected after initial scan.
      scan(document);
    }, 300);
    // Handle BFCache restoration and browser autofill.
    window.addEventListener('pageshow', () => { scan(document); for (const field of active.keys()) sync(field, true); });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
  else start();
})();
