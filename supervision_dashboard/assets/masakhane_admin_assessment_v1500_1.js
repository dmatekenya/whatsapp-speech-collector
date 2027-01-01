/* Masakhane V1500.1 — presentation only. The existing form fields, their names,
 * values, validation, submission handlers, and persisted data are untouched.
 * Intentionally runs only on the production recording-detail route. */
(() => {
  'use strict';
  try {
    const params = new URLSearchParams(window.location.search);
    if (params.get('page') !== 'voice') return;
  } catch (_) { return; }

  const normalized = text => (text || '').replace(/\s+/g, ' ').trim();
  const textOf = element => normalized(element && element.textContent);
  const ownText = element => normalized(element && Array.from(element.childNodes)
    .filter(node => node.nodeType === 3).map(node => node.nodeValue).join(' '));
  const contains = (element, term) => textOf(element).toLowerCase().includes(term.toLowerCase());
  const all = (root, sel) => Array.from(root.querySelectorAll(sel));

  function headingByText(root, exact) {
    const titles = all(root, 'h1,h2,h3,h4,h5,h6');
    return titles.find(h => textOf(h).toLowerCase() === exact.toLowerCase()) || null;
  }
  function labelFor(input, root) {
    const parentLabel = input.closest('label');
    if (parentLabel && root.contains(parentLabel)) return parentLabel;
    if (input.id) {
      return all(root, 'label[for]').find(label => label.getAttribute('for') === input.id) || null;
    }
    return null;
  }
  function sharedAncestor(elements, boundary) {
    if (!elements.length) return null;
    for (let candidate = elements[0].parentElement; candidate; candidate = candidate.parentElement) {
      if (elements.every(item => candidate.contains(item))) return candidate;
      if (candidate === boundary) break;
    }
    return null;
  }
  function findGroup(root, inputs, desiredLegend) {
    if (!inputs.length) return null;
    const fieldsets = all(root, 'fieldset');
    const fieldset = fieldsets.find(f => {
      const legend = f.querySelector('legend');
      return legend && contains(legend, desiredLegend) && inputs.every(input => f.contains(input));
    }) || null;
    let shared = sharedAncestor(inputs, fieldset || root);
    if (!shared || !root.contains(shared)) shared = fieldset;
    if (shared && shared.tagName === 'LABEL') shared = shared.parentElement;
    return { fieldset, grid: shared };
  }
  function findReviewRoot(heading) {
    // Pick the smallest ancestor containing the independent form controls.
    // Never style the whole page merely because the heading is present.
    for (let current = heading.parentElement, steps = 0;
         current && current !== document.body && steps < 10;
         current = current.parentElement, steps++) {
      const txt = textOf(current);
      if (txt.includes('My independent decision') &&
          txt.includes('What you hear') &&
          txt.includes('Save independent admin assessment') &&
          txt.length < 22000) return current;
    }
    return null;
  }
  function findNote(root) {
    const prefix = 'Independent administrative opinion only';
    const items = all(root, 'div,p,aside,small');
    const eligible = items.filter(item => {
      const t = textOf(item);
      return t.includes(prefix) && t.length < 480 && !item.classList.contains('msk-admin-review-info-popover');
    });
    eligible.sort((a,b) => textOf(a).length - textOf(b).length);
    return eligible[0] || null;
  }
  function buildInfo(heading, root) {
    const oldNote = findNote(root);
    const noteText = oldNote ? textOf(oldNote) :
      'Independent administrative opinion only. Saving here does not change official supervisor decisions, Gold/Silver classification, the 10% sample, reports, or recording data.';
    const header = document.createElement('div');
    header.className = 'msk-admin-review-heading';
    heading.parentElement.insertBefore(header, heading);
    header.appendChild(heading);
    const info = document.createElement('span');
    info.className = 'msk-admin-review-info';
    const button = document.createElement('button');
    button.className = 'msk-admin-review-info-button';
    button.type = 'button';
    button.textContent = '?';
    button.setAttribute('aria-label', 'About independent administrator decisions');
    button.setAttribute('aria-expanded', 'false');
    const pop = document.createElement('span');
    pop.className = 'msk-admin-review-info-popover';
    pop.setAttribute('role', 'note');
    pop.textContent = noteText;
    info.append(button, pop);
    header.appendChild(info);
    if (oldNote) oldNote.classList.add('msk-admin-review-original-note');
    const toggle = open => {
      info.classList.toggle('is-open', !!open);
      button.setAttribute('aria-expanded', String(!!open));
    };
    button.addEventListener('click', () => toggle(!info.classList.contains('is-open')));
    document.addEventListener('click', event => {
      if (!info.contains(event.target)) toggle(false);
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') toggle(false);
    });
  }
  function decorateInputs(root, inputs, className) {
    const labels = [];
    for (const input of inputs) {
      const label = labelFor(input, root) || input.parentElement;
      if (!label || !root.contains(label)) continue;
      label.classList.add(className);
      labels.push({ label, input });
    }
    const refresh = () => {
      for (const { label, input } of labels) {
        label.classList.toggle('is-selected', !!input.checked);
      }
    };
    for (const { input } of labels) input.addEventListener('change', refresh);
    refresh();
  }
  function enhance() {
    const heading = headingByText(document, 'Administrator independent assessment');
    if (!heading) return false;
    const root = findReviewRoot(heading);
    if (!root) return false;
    if (root.classList.contains('msk-admin-review-v1500-1')) return true;

    // An unrecognized form must remain functional and completely untouched.
    const radios = all(root, 'input[type="radio"]');
    const groups = new Map();
    for (const input of radios) {
      const key = input.name || '__no_name__';
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push(input);
    }
    const five = Array.from(groups.values()).find(group => group.length === 5);
    const decision = five && findGroup(root, five, 'My independent decision');
    if (!decision || !decision.grid || !five.every(input => root.contains(input))) return false;
    const checkboxes = all(root, 'input[type="checkbox"]');
    const conditionFieldset = all(root, 'fieldset').find(f => {
      const legend = f.querySelector('legend');
      return legend && contains(legend, 'What you hear');
    });
    // Never accidentally restyle checkboxes from another part of the page.
    const conditions = conditionFieldset ? all(conditionFieldset, 'input[type="checkbox"]') : [];
    const hearing = conditions.length >= 4 && findGroup(root, conditions, 'What you hear');
    const submit = all(root, 'button, input[type="submit"]').find(item => {
      const value = (item.value || item.textContent || '').trim();
      return value.includes('Save independent admin assessment');
    });
    if (!hearing || !hearing.grid || !submit) return false;

    root.classList.add('msk-admin-review-v1500-1');
    buildInfo(heading, root);
    if (decision.fieldset) decision.fieldset.classList.add('msk-admin-review-decision-set');
    if (hearing.fieldset) hearing.fieldset.classList.add('msk-admin-review-condition-set');
    decision.grid.classList.add('msk-admin-review-decision-grid');
    hearing.grid.classList.add('msk-admin-review-condition-grid');
    decorateInputs(root, five, 'msk-admin-review-decision-option');
    decorateInputs(root, conditions, 'msk-admin-review-condition-chip');
    const comment = root.querySelector('textarea');
    if (comment) comment.classList.add('msk-admin-review-comment');
    const listened = checkboxes.find(input =>
      contains(labelFor(input, root) || input.parentElement, 'I listened to the recording'));
    if (listened) {
      const listenedLabel = labelFor(listened, root) || listened.parentElement;
      listenedLabel.classList.add('msk-admin-review-listened');
    }
    submit.classList.add('msk-admin-review-submit');
    const history = headingByText(root, 'Independent assessment history') ||
      all(root, 'strong,h1,h2,h3,h4,h5,h6').find(el =>
        textOf(el).toLowerCase() === 'independent assessment history');
    if (history) history.classList.add('msk-admin-review-history-heading');
    return true;
  }
  function ready() {
    if (enhance()) return;
    // Supports a dynamically loaded recording view, without perpetual polling.
    const observer = new MutationObserver(() => {
      if (enhance()) observer.disconnect();
    });
    observer.observe(document.body, { childList: true, subtree: true });
    window.addEventListener('load', () => { if (enhance()) observer.disconnect(); }, { once: true });
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', ready, { once: true });
  } else ready();
})();
