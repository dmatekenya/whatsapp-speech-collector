/* Masakhane V69 — live word/character counters for declared limits.
   No server validations, form contents, or saved records are modified. */
(() => {
  'use strict';
  if (window.__sqmLiveCountersV69) return;
  window.__sqmLiveCountersV69 = true;
  const LIMIT = 100000;
  const seen = new WeakSet();
  const readNum = value => {
    const n = Number(value);
    return Number.isSafeInteger(n) && n > 0 && n < LIMIT ? n : 0;
  };
  const words = text => {
    const s = String(text || '').trim();
    return s ? s.split(/\s+/u).filter(Boolean).length : 0;
  };
  const lengthOf = text => String(text || '').length; // Matches HTML maxlength (UTF-16 units).
  const exactWordCount = /^\s*\d+\s*\/\s*(\d+)\s*words?\s*$/i;
  const maxWordsFromText = text => {
    const s = String(text || '').replace(/\s+/g, ' ').slice(0, 2500);
    let m = s.match(/\b(?:allowed|permitted|between|range)\s*:?\s*(\d+)\s*[-–—]\s*(\d+)\s*words?\b/i);
    if (m) return { min: readNum(m[1]), max: readNum(m[2]) };
    m = s.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than)\s*:?\s*(\d+)\s*words?\b/i);
    if (m) return { min: 0, max: readNum(m[1]) };
    m = s.match(/\b(?:\d+)\s*\/\s*(\d+)\s*words?\b/i);
    if (m) return { min: 0, max: readNum(m[1]) };
    return null;
  };
  const maxCharsFromText = text => {
    const s = String(text || '').replace(/\s+/g, ' ').slice(0, 2500);
    let m = s.match(/\b(?:allowed|permitted|between|range)\s*:?\s*(\d+)\s*[-–—]\s*(\d+)\s*characters?\b/i);
    if (m) return { min: readNum(m[1]), max: readNum(m[2]) };
    m = s.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than|at most)\s*:?\s*(\d+)\s*characters?\b/i);
    if (m) return { min: 0, max: readNum(m[1]) };
    m = s.match(/\b(\d+)\s*[-–—]\s*(\d+)\s*characters?\b/i);
    if (m) return { min: readNum(m[1]), max: readNum(m[2]) };
    m = s.match(/\b(?:\d+)\s*\/\s*(\d+)\s*characters?\b/i);
    if (m) return { min: 0, max: readNum(m[1]) };
    return null;
  };
  const visible = el => !!(el && el.isConnected && !el.disabled && !el.closest('[hidden], template'));
  const isEligible = el => {
    if (!el.matches('textarea,input')) return false;
    if (el.matches('input')) {
      if (!['text', 'tel', 'url'].includes((el.getAttribute('type') || 'text').toLowerCase())) return false;
      if (el.matches('[readonly]')) return false;
      if (el.closest('.sqm-auth-card, .sqm-reset-code')) return false;
    }
    return !el.matches('[data-no-counter], [data-sqm-no-count]') && visible(el);
  };
  function nearby(el) {
    const parts = [];
    let parent = el.parentElement;
    for (let i = 0; i < 4 && parent && parent !== document.body; i++, parent = parent.parentElement) {
      if (parent.querySelectorAll('textarea').length > 2) break;
      const nodes = parent.querySelectorAll('small, .muted, .hint, .help, .word-count, [data-word-count], [data-counter], output, p, label');
      for (const item of nodes) {
        if (item === el || item.contains(el)) continue;
        const t = item.textContent || '';
        if (t.length < 240 && /\bwords?\b|\bcharacters?\b/i.test(t)) parts.push(t);
      }
      if (parts.some(t => maxWordsFromText(t)?.max)) break;
    }
    return parts.join(' ');
  }
  function findExistingCounter(el, max) {
    let node = el.parentElement;
    for (let level = 0; level < 3 && node && node !== document.body; level++, node = node.parentElement) {
      const candidates = node.querySelectorAll('small,span,div,p,output,[data-word-count]');
      for (const candidate of candidates) {
        // Do not rewrite a large container holding the whole form.
        if ((candidate.textContent || '').length > 55 || candidate.querySelector('textarea,input')) continue;
        const match = (candidate.textContent || '').match(exactWordCount);
        if (match && readNum(match[1]) === max) return candidate;
      }
    }
    return null;
  }
  function infer(el) {
    const d = el.dataset;
    const explicitWords = readNum(d.maxWords || d.wordMax || d.wordLimit || d.wordsMax || d.wordCountMax);
    const minWords = readNum(d.minWords || d.wordMin);
    if (explicitWords) return { unit: 'words', max: explicitWords, min: minWords };
    if (el.matches('textarea')) {
      const evidence = maxWordsFromText(nearby(el));
      if (evidence?.max) return { unit: 'words', max: evidence.max, min: evidence.min };
      // V66 sentence editor known from its displayed annotation rule. This fallback
      // affects only the revised sentence field, never other prompt types.
      const url = new URL(window.location.href);
      const sentence = url.searchParams.get('page') === 'text_review' && url.searchParams.get('type') === 'sentence';
      const label = [el.name, el.id, el.getAttribute('aria-label'), el.closest('label')?.textContent].filter(Boolean).join(' ').toLowerCase();
      if (sentence && /revis|edit|sentence/.test(label) && !/reason|note|comment|search/.test(label)) {
        return { unit: 'words', max: 50, min: 3 };
      }
    }
    const charMax = readNum(el.dataset.maxChars || el.dataset.charLimit || el.getAttribute('maxlength'));
    if (charMax) return { unit: 'characters', max: charMax, min: readNum(el.getAttribute('minlength')) };
    const charsHint = maxCharsFromText(nearby(el));
    if (charsHint?.max) return { unit: 'characters', max: charsHint.max, min: charsHint.min };
    if (window.location.search.includes('page=voice') && el.name === 'notes') return { unit: 'characters', max: 500, min: 0 };
    return null; // No declared limit: do not manufacture one.
  }
  function attach(el) {
    if (seen.has(el) || !isEligible(el)) return;
    const limit = infer(el);
    if (!limit || !limit.max) return;
    seen.add(el);
    let display = limit.unit === 'words' ? findExistingCounter(el, limit.max) : null;
    const reused = !!display;
    if (!display) {
      display = document.createElement('output');
      display.className = 'sqm-live-counter-v69';
      display.setAttribute('aria-live', 'off');
      display.setAttribute('data-sqm-counter-v69', limit.unit);
      el.insertAdjacentElement('afterend', display);
    } else {
      display.classList.add('sqm-live-counter-v69', 'sqm-live-counter-v69-existing');
      display.setAttribute('data-sqm-counter-v69', limit.unit);
    }
    let message = document.createElement('span');
    message.className = 'sqm-live-message-v69';
    message.setAttribute('role', 'status');
    message.setAttribute('aria-live', 'polite');
    message.setAttribute('aria-atomic', 'true');
    display.insertAdjacentElement('afterend', message);
    let lastMessage = '';
    let lastValue = '';
    let frame = 0;
    const render = () => {
      frame = 0;
      if (!el.isConnected || !display.isConnected) return;
      const value = el.value || '';
      const count = limit.unit === 'words' ? words(value) : lengthOf(value);
      const excess = count > limit.max;
      const nearMax = count >= limit.max && !excess;
      const minimum = limit.min > 0 && count < limit.min;
      const label = limit.unit === 'words' ? 'words' : 'characters';
      const text = count + ' / ' + limit.max + ' ' + label;
      if (display.textContent !== text) display.textContent = text;
      display.classList.toggle('sqm-counter-over-v69', excess);
      display.classList.toggle('sqm-counter-at-v69', nearMax);
      display.classList.toggle('sqm-counter-min-v69', minimum && count > 0);
      el.classList.toggle('sqm-field-over-v69', excess);
      let warning = '';
      if (excess) warning = 'Over the limit by ' + (count - limit.max) + ' ' + (count - limit.max === 1 ? label.slice(0, -1) : label) + '. Please shorten your text.';
      else if (nearMax) warning = 'Maximum ' + label + ' reached.';
      else if (minimum && value.trim()) warning = 'Minimum ' + limit.min + ' ' + label + ' required.';
      if (warning !== lastMessage) {
        message.textContent = warning;
        message.classList.toggle('sqm-message-over-v69', excess);
        lastMessage = warning;
      }
      // Keep existing backend rules. Word-limit overages receive native browser
      // validity feedback; other validation is not changed.
      if (typeof el.setCustomValidity === 'function') {
        const custom = el.dataset.sqmV69Custom || '';
        if (excess && (limit.unit === 'words' || !el.hasAttribute('maxlength'))) {
          if (!custom || el.validationMessage === custom) {
            el.setCustomValidity(warning);
            el.dataset.sqmV69Custom = warning;
          }
        } else if (custom && el.validationMessage === custom) {
          el.setCustomValidity('');
          delete el.dataset.sqmV69Custom;
        }
      }
      lastValue = value;
    };
    const update = () => {
      render();
      if (!frame) frame = window.requestAnimationFrame(render);
    };
    el.addEventListener('input', update);
    el.addEventListener('change', update);
    el.addEventListener('keyup', update);
    el.addEventListener('paste', () => window.requestAnimationFrame(render));
    el.addEventListener('compositionend', update);
    render();
    // Existing app scripts may update the old count after input; refresh ours
    // after their listeners have completed as well.
    if (reused) el.addEventListener('blur', render);
  }
  function scan(root) {
    if (!root || !root.querySelectorAll) return;
    if (root.matches?.('textarea,input')) attach(root);
    root.querySelectorAll('textarea,input').forEach(attach);
  }
  function start() {
    scan(document);
    const observer = new MutationObserver(mutations => {
      for (const m of mutations) for (const node of m.addedNodes) if (node.nodeType === 1) scan(node);
    });
    observer.observe(document.body, { childList: true, subtree: true });
    // Some annotation editors replace input values programmatically without
    // dispatching input; refresh visible counters on focus changes.
    document.addEventListener('focusin', event => {
      const field = event.target;
      if (field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement) attach(field);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
  else start();
})();
