/* Masakhane V145.3 — always-visible What you hear controls; server still validates all fields. */
(() => {
  'use strict';
  const noiseKinds = new Set(['noisy_accept', 'noise_reject']);
  function init(form) {
    const kindInput = form.querySelector('[data-v145-kind]');
    const buttons = Array.from(form.querySelectorAll('[data-v145-choice]'));
    const tags = Array.from(form.querySelectorAll('[data-v145-tag]'));
    const noisePanel = form.querySelector('[data-v145-noise]');
    const noiseDetailWrap = form.querySelector('[data-v145-noise-detail-wrap]');
    const detail = form.querySelector('[data-v145-noise-detail]');
    const preview = form.querySelector('[data-v145-preview]');
    const count = form.querySelector('[data-v145-count]');
    const reasonWrap = form.querySelector('[data-v145-other-reason]');
    const reason = form.querySelector('[data-v145-reason]');
    const noteWrap = form.querySelector('[data-v145-note-wrap]');
    const noteLabel = form.querySelector('[data-v145-note-label]');
    const note = form.querySelector('[data-v145-note]');
    const submit = form.querySelector('[data-v145-submit]');
    const status = form.querySelector('[data-v158-submit-status]');
    const reviewLink = form.querySelector('[data-v158-review-link]');
    let submitting = false;
    if (!kindInput || !buttons.length || !submit) return;

    function selectedTags() { return tags.filter(tag => tag.checked).map(tag => tag.value); }
    function update() {
      let kind = kindInput.value;
      const selected = selectedTags();
      // A clear acceptance cannot discard identified noise. Promote to noisy acceptance.
      if (kind === 'clear_accept' && selected.length && buttons.some(b => b.dataset.v145Choice === 'noisy_accept')) {
        kind = 'noisy_accept';
        kindInput.value = kind;
      }
      const other = kind === 'other_reject';
      const hasNote = kind === 'flag' || other;
      buttons.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.v145Choice === kind)));
      // Always visible, even before the reviewer chooses a decision.
      if (noisePanel) noisePanel.hidden = false;
      tags.forEach(tag => {
        tag.disabled = false;
        const chip = tag.closest('.msk145-tag');
        if (chip) chip.classList.toggle('is-selected', tag.checked);
      });
      if (count) count.textContent = selected.length ? selected.length + ' sound type' + (selected.length === 1 ? '' : 's') + ' selected' : 'No sound types selected';
      if (noiseDetailWrap) noiseDetailWrap.hidden = !selected.length;
      if (detail) detail.disabled = !selected.length;
      if (reasonWrap) reasonWrap.hidden = !other;
      if (reason) { reason.disabled = !other; reason.required = other; }
      if (noteWrap) noteWrap.hidden = !hasNote;
      if (note) {
        note.disabled = !hasNote;
        note.required = kind === 'flag' || (other && reason && reason.value === 'other');
        note.minLength = note.required ? 5 : 0;
      }
      if (noteLabel) noteLabel.textContent = kind === 'flag' ? 'Why are you unsure? (required)' : 'Rejection comment (required for Other)';
      if (preview) {
        const tagText = selected.length ? 'NOISY: ' + selected.join(', ') + (detail && detail.value.trim() ? ' — ' + detail.value.trim() : '') : '';
        if (tagText) preview.textContent = tagText + (hasNote && note && note.value.trim() ? ' — ' + note.value.trim() : '');
        else if (hasNote && note && note.value.trim()) preview.textContent = note.value.trim();
        else if (noiseKinds.has(kind)) preview.textContent = 'Choose at least one sound type.';
        else preview.textContent = 'No noise comment selected.';
      }
      if (!submitting) {
        submit.disabled = !kind;
        submit.textContent = kind === 'flag' ? 'Save flag for administrator' : 'Submit Tier 3 decision';
      }
    }
    function choose(kind) {
      // Preserve the labels when the reviewer selects the clear button.
      if (kind === 'clear_accept' && selectedTags().length && buttons.some(b => b.dataset.v145Choice === 'noisy_accept')) kind = 'noisy_accept';
      kindInput.value = kind;
      update();
    }
    buttons.forEach(button => button.addEventListener('click', () => choose(button.dataset.v145Choice)));
    tags.forEach(tag => tag.addEventListener('change', update));
    if (detail) detail.addEventListener('input', update);
    if (reason) reason.addEventListener('change', update);
    if (note) note.addEventListener('input', update);
    form.addEventListener('submit', (event) => {
      // Capture repeated submit attempts, including Enter and double-click.
      if (submitting) { event.preventDefault(); return; }
      const kind = kindInput.value;
      const selected = selectedTags();
      if (!kind) { event.preventDefault(); buttons[0].focus(); return; }
      if (noiseKinds.has(kind) && !selected.length) {
        event.preventDefault();
        alert('Choose at least one sound type before submitting a noisy decision.');
        if (tags[0]) tags[0].focus();
        return;
      }
      if (kind === 'clear_accept' && selected.length) {
        event.preventDefault();
        alert('You selected noise labels. Use Accept noisy so the comments are not lost.');
        return;
      }
      if ((kind === 'flag' || (kind === 'other_reject' && reason && reason.value === 'other')) && (!note || note.value.trim().length < 5)) {
        event.preventDefault();
        alert('Add a short comment explaining your decision.');
        if (note) note.focus();
        return;
      }
      // The browser submits this ONE form normally (POST -> 303 -> next clip).
      // Do not re-enable automatically: an HTTP timeout could happen after DO
      // saved the decision. The server also deduplicates by submission_key.
      submitting = true;
      form.setAttribute('aria-busy', 'true');
      submit.disabled = true;
      submit.textContent = 'Submitting decision…';
      if (status) {
        status.hidden = false;
        status.textContent = 'Submitting securely. Please do not click again or refresh. The next assigned recording opens automatically after confirmation.';
      }
      if (reviewLink) reviewLink.hidden = false;
    });
    // R159: Chrome/Edge can restore a fully rendered HTML form from bfcache,
    // even with Cache-Control: no-store. The old guard only ran if the form
    // was submitting, missing Back after a successful POST -> 303 navigation.
    // Remove the old supervisor form before it can be re-shown and force a
    // fresh server-side authorization/completion check on EVERY bfcache return.
    // Administrator corrections/history are deliberately not affected.
    if (form.hasAttribute('data-r159-supervisor-review')) {
      window.addEventListener('pagehide', () => {
        form.hidden = true;
        submit.disabled = true;
      });
      window.addEventListener('pageshow', event => {
        if (event.persisted) {
          window.location.replace(window.location.href);
        }
      });
    }
    document.addEventListener('keydown', event => {
      if (event.altKey || event.ctrlKey || event.metaKey || event.repeat) return;
      const target = event.target;
      if (target && (target.isContentEditable || /INPUT|TEXTAREA|SELECT|BUTTON/.test(target.tagName))) return;
      const index = '12345'.indexOf(event.key);
      if (index >= 0 && buttons[index]) { event.preventDefault(); buttons[index].click(); }
      if (event.code === 'Space') {
        const audio = document.querySelector('.msk142-player-block audio[data-production-audio]');
        if (audio) { event.preventDefault(); if (audio.paused) audio.play().catch(() => {}); else audio.pause(); }
      }
    });
    update();
  }
  document.querySelectorAll('[data-v145-review]').forEach(init);
})();
