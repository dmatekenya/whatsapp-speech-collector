/* Masakhane V72 — unified, authoritative live limits.
 * The annotation textarea is updated by the SAME asset that powers sitewide
 * counters. Dedicated v71 counter-sync is no longer a dependency.
 * Never modifies text, server-side validation, review submissions, or data.
 */
(() => {
  'use strict';
  const KEY = '__sqmLiveCountersV72';
  if (window[KEY]?.ready) return;
  const status = {version: '72', ready: false, attached: 0,
    sentenceAttached: 0, sentenceUpdates: 0, sentenceCount: null,
    sentenceLimit: null, sentenceDisplay: null, updated: 0, errors: []};
  window[KEY] = status;
  const mounted = new Map();
  const sentenceFields = new Map();
  const words = text => {
    const s = String(text ?? '').trim();
    return s ? s.split(/\s+/u).length : 0;
  };
  const chars = text => String(text ?? '').length;
  const positive = value => {
    const n = Number(value);
    return Number.isInteger(n) && n > 0 && n <= 100000 ? n : 0;
  };
  function isSentence(field) {
    return field instanceof HTMLTextAreaElement &&
      field.id === 'tr-editor' && !!positive(field.dataset.maxWords) &&
      field.closest('form')?.querySelector('#tr-count') !== null;
  }
  function sentencePair(field) {
    const form = field.closest('form');
    const counter = form?.querySelector('#tr-count');
    if (!counter || !counter.isConnected) return null;
    const max = positive(field.dataset.maxWords);
    if (!max) return null;
    return {field, form, counter,
      warning: form.querySelector('#tr-v59-word-error'), max, previousOver: false};
  }
  function bindSentence(field) {
    if (sentenceFields.has(field)) return;
    const pair = sentencePair(field);
    if (!pair) return;
    sentenceFields.set(field, pair);
    status.sentenceAttached++;
    syncSentence(pair);
  }
  function syncSentence(pair) {
    const {field, counter, warning, max} = pair;
    if (!field.isConnected || !counter.isConnected) return;
    const n = words(field.value);
    const label = `${n} / ${max} words`;
    if (counter.textContent !== label) {
      counter.textContent = label;
      status.sentenceUpdates++;
    }
    const over = n > max;
    counter.dataset.state = over ? 'error' : 'ok';
    counter.dataset.atLimit = String(n === max);
    counter.classList.toggle('sqm-review-over-v72', over);
    counter.classList.toggle('sqm-review-at-v72', n === max);
    field.classList.toggle('sqm-review-field-over-v72', over);
    if (warning) {
      const existing = warning.textContent || '';
      const owned = existing.startsWith('Too many words. Remove ');
      if (over) {
        const excess = n - max;
        const msg = `Too many words. Remove ${excess} word${excess === 1 ? '' : 's'} before submitting.`;
        if (existing !== msg) warning.textContent = msg;
      } else if (owned) warning.textContent = '';
    }
    status.sentenceCount = n;
    status.sentenceLimit = max;
    status.sentenceDisplay = label;
    pair.previousOver = over;
  }
  function eligible(field) {
    if (!(field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement)) return false;
    if (!field.isConnected || field.disabled || field.matches('[readonly],[data-no-counter],[data-sqm-no-count]')) return false;
    if (isSentence(field) || field.closest('[hidden],template')) return false;
    // Navigation search is not a text-composition workflow: avoid cluttering
    // the header with a permanent counter as reported in the V71 screenshot.
    if (field.closest('.topbar,.top-search,.sidebar,.auth-page')) return false;
    if (field instanceof HTMLInputElement) {
      if (!['text','tel','url'].includes(field.type) || field.name === 'search') return false;
    }
    return true;
  }
  function evidence(field) {
    const region = field.closest('label') || field.parentElement;
    if (!region || region.querySelectorAll('textarea,input:not([type=hidden]):not([type=radio]):not([type=checkbox])').length !== 1) return '';
    const parts = [];
    for (const hint of region.querySelectorAll('small,p,.hint,.help,[data-word-limit],[data-char-limit]')) {
      if (hint.matches('[data-sqm-counter-v72],.sqm-live-message-v72') || hint.contains(field)) continue;
      const val = hint.textContent?.trim() || '';
      if (val.length <= 200) parts.push(val);
    }
    return parts.join(' ').slice(0,800);
  }
  function declaredRule(field) {
    const d = field.dataset;
    const explicitWords = positive(d.maxWords || d.wordMax || d.wordLimit || d.wordsMax || d.wordCountMax);
    if (explicitWords) return {unit:'words',max:explicitWords};
    const explicitChars = positive(d.maxChars || d.charLimit || field.getAttribute('maxlength'));
    if (explicitChars) return {unit:'characters',max:explicitChars};
    const hint = evidence(field);
    const wordRange = hint.match(/\b(?:allowed|permitted|between|range)\s*:?\s*\d+\s*[-–—]\s*(\d+)\s*words?\b/i);
    const wordMax = hint.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than|at most)\s*:?\s*(\d+)\s*words?\b/i);
    const charRange = hint.match(/\b(?:allowed|permitted|between|range)\s*:?\s*\d+\s*[-–—]\s*(\d+)\s*characters?\b/i);
    const charMax = hint.match(/\b(?:maximum|limit|max(?:imum)?(?: of)?|up to|no more than|at most)\s*:?\s*(\d+)\s*characters?\b/i);
    if (positive(wordRange?.[1] || wordMax?.[1])) return {unit:'words',max:positive(wordRange?.[1] || wordMax?.[1])};
    if (positive(charRange?.[1] || charMax?.[1])) return {unit:'characters',max:positive(charRange?.[1] || charMax?.[1])};
    return null;
  }
  function ownDisplay(field, rule) {
    const region = field.closest('label') || field.parentElement;
    if (!region || region.querySelectorAll('textarea,input:not([type=hidden]):not([type=radio]):not([type=checkbox])').length !== 1) return null;
    for (const candidate of region.querySelectorAll('small,output,[data-counter],[data-word-count]')) {
      if (candidate.querySelector('textarea,input') || candidate.matches('[data-sqm-counter-v72]')) continue;
      const match = (candidate.textContent || '').match(/^\s*\d+\s*\/\s*(\d+)\s*(words?|characters?)\s*$/i);
      if (match && Number(match[1]) === rule.max && (rule.unit === 'words' ? /^words?$/i : /^characters?$/i).test(match[2])) return candidate;
    }
    return null;
  }
  function bindGeneral(field) {
    if (mounted.has(field) || !eligible(field)) return;
    const rule = declaredRule(field);
    if (!rule?.max) return;
    const display = ownDisplay(field,rule) || document.createElement('output');
    if (!display.isConnected) field.insertAdjacentElement('afterend',display);
    display.classList.add('sqm-live-counter-v72');
    display.dataset.sqmCounterV72 = rule.unit;
    display.setAttribute('aria-live','off');
    const msg = document.createElement('span');
    msg.className='sqm-live-message-v72';
    msg.setAttribute('role','status');
    msg.setAttribute('aria-live','polite');
    display.insertAdjacentElement('afterend',msg);
    mounted.set(field,{field,rule,display,msg,ownValidity:''});
    status.attached++;
    syncGeneral(mounted.get(field));
  }
  function syncGeneral(record) {
    if (!record.field.isConnected || !record.display.isConnected) return;
    const n = record.rule.unit === 'words' ? words(record.field.value) : chars(record.field.value);
    const text = `${n} / ${record.rule.max} ${record.rule.unit}`;
    if (record.display.textContent !== text) {record.display.textContent=text;status.updated++;}
    const over = n > record.rule.max;
    const at = n === record.rule.max;
    record.display.classList.toggle('sqm-counter-over-v72',over);
    record.display.classList.toggle('sqm-counter-at-v72',at);
    record.field.classList.toggle('sqm-field-over-v72',over);
    const excess = n-record.rule.max;
    const noun = excess === 1 ? record.rule.unit.slice(0,-1) : record.rule.unit;
    const textWarning = over ? `Over the limit by ${excess} ${noun}. Please shorten your text.` : at ? `Maximum ${record.rule.unit} reached.` : '';
    if (record.msg.textContent !== textWarning) record.msg.textContent=textWarning;
    record.msg.classList.toggle('sqm-message-over-v72',over);
    if (typeof record.field.setCustomValidity === 'function') {
      if (over && (record.rule.unit === 'words' || !record.field.hasAttribute('maxlength'))) {
        if (!record.ownValidity || record.field.validationMessage === record.ownValidity) {
          record.field.setCustomValidity(textWarning);
          record.ownValidity = textWarning;
        }
      } else if (record.ownValidity && record.field.validationMessage === record.ownValidity) {
        record.field.setCustomValidity('');record.ownValidity='';
      }
    }
  }
  function scan() {
    document.querySelectorAll('textarea,input').forEach(field => {
      if (isSentence(field)) bindSentence(field);
      else bindGeneral(field);
    });
    for (const [field,pair] of sentenceFields) {
      if (!field.isConnected || !pair.counter.isConnected) sentenceFields.delete(field);
    }
    for (const [field,record] of mounted) {
      if (!field.isConnected || !record.display.isConnected) mounted.delete(field);
    }
  }
  function refresh() {
    scan();
    for (const pair of sentenceFields.values()) syncSentence(pair);
    for (const record of mounted.values()) syncGeneral(record);
  }
  function onInput(event) {
    const field = event.target;
    if (!(field instanceof HTMLTextAreaElement || field instanceof HTMLInputElement)) return;
    if (isSentence(field)) {
      bindSentence(field);
      const pair = sentenceFields.get(field);
      if (pair) syncSentence(pair);
    } else {
      bindGeneral(field);
      const record = mounted.get(field);
      if (record) syncGeneral(record);
    }
  }
  function boot() {
    if (status.ready) return;
    status.ready = true;
    refresh();
    for (const name of ['input','change','keyup','compositionend','focusin']) {
      document.addEventListener(name,onInput,true);
    }
    const observer = new MutationObserver(records => {
      if (records.some(record => Array.from(record.addedNodes).some(node => node.nodeType === 1 &&
        (node.matches?.('textarea,input,form') || node.querySelector?.('textarea,input'))))) refresh();
    });
    observer.observe(document.documentElement,{subtree:true,childList:true});
    window.setInterval(refresh,200);
    window.addEventListener('pageshow',refresh);
    window.addEventListener('focus',refresh);
    document.addEventListener('visibilitychange',() => {if(!document.hidden)refresh();});
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',boot,{once:true});
  else boot();
})();
