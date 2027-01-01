/* Masakhane text-review V49 — additive, fail-open browser guidance.
 * Server-side preflight and upstream DigitalOcean validation remain authoritative.
 * Does not store, send, or rewrite user-entered text. */
(function () {
  'use strict';
  function validate(kind, decision, text) {
    if (decision !== 'approve') return '';
    var words = text.trim().split(/\s+/u).filter(Boolean);
    var max = 55;
    if (words.length < 3 || words.length > max) {
      return (kind === 'sentence' ? 'Sentences' : 'Conversation starters') + ' must contain 3–' + max + ' words. Current word count: ' + words.length + '.';
    }
    if (kind === 'sentence') {
      if (/\p{N}/u.test(text)) return 'Sentence revisions cannot contain digits. Write numbers as words.';
      if (/[()]/u.test(text)) return 'Parentheses ( ) are not permitted in sentence revisions. Remove brackets before approving; for example, write “Malawi Law Society MLS” rather than “Malawi Law Society (MLS)”.';
      if (/[^\p{L}\p{M}\s.,?!;:\-"“”'’‘ʼ]/u.test(text)) {
        return 'This sentence contains unsupported punctuation or symbols. Use letters, spaces and ordinary sentence punctuation.';
      }
    }
    return '';
  }
  function init() {
    var form = document.querySelector('form[data-tr-decision-form="1"]');
    if (!form) return;
    var editor = form.querySelector('[name="text"]');
    var decision = form.querySelector('[name="decision"]');
    var kind = form.querySelector('[name="prompt_type"]');
    var message = document.getElementById('tr-v49-validation-message');
    if (!editor || !decision || !kind || !message) return;
    function clear() {
      message.hidden = true;
      message.style.display = 'none';
      message.textContent = '';
      editor.removeAttribute('aria-invalid');
    }
    editor.addEventListener('input', clear);
    decision.addEventListener('change', clear);
    form.addEventListener('submit', function (event) {
      var problem = validate(kind.value, decision.value, editor.value);
      if (!problem) { clear(); return; }
      event.preventDefault();
      event.stopImmediatePropagation();
      message.textContent = problem + ' Your revision and feedback have not been submitted.';
      message.hidden = false;
      message.style.display = 'block';
      editor.setAttribute('aria-invalid', 'true');
      editor.focus();
    }, true);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
})();
