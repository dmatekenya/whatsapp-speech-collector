/* Masakhane V68 — reset form enhancement only. No secrets, no network requests. */
(function () {
  'use strict';
  var form = document.getElementById('sqm-reset-form');
  if (!form) return;
  var password = document.getElementById('sqm-reset-password');
  var confirmation = document.getElementById('sqm-reset-confirm');
  var feedback = document.getElementById('sqm-reset-feedback');
  if (!password || !confirmation || !feedback) return;

  Array.prototype.forEach.call(form.querySelectorAll('.sqm-reset-toggle'), function (button) {
    var target = document.getElementById(button.getAttribute('aria-controls'));
    if (!target) return;
    button.addEventListener('click', function () {
      var visible = target.type === 'password';
      target.type = visible ? 'text' : 'password';
      button.setAttribute('aria-pressed', visible ? 'true' : 'false');
      var label = (visible ? 'Hide ' : 'Show ') + button.getAttribute('data-label');
      button.setAttribute('aria-label', label);
      button.setAttribute('title', label);
      Array.prototype.forEach.call(button.querySelectorAll('[data-sqm-eye]'), function (svg) {
        svg.hidden = svg.getAttribute('data-sqm-eye') === (visible ? 'show' : 'hide');
      });
    });
  });
  form.classList.add('sqm-reset-ready');

  function characters(value) { return Array.from(value).length; }
  function setFeedback(message) {
    feedback.textContent = message;
    feedback.classList.toggle('sqm-reset-feedback-error', !!message);
  }
  function validate(showAll) {
    var length = characters(password.value);
    if (showAll && (length < 8 || length > 128)) {
      setFeedback('Use a password of 8–128 characters.');
      return false;
    }
    if (confirmation.value && password.value !== confirmation.value) {
      setFeedback('Passwords do not match.');
      return false;
    }
    if (showAll && password.value !== confirmation.value) {
      setFeedback('Enter matching passwords.');
      return false;
    }
    setFeedback('');
    return true;
  }
  password.addEventListener('input', function () { validate(false); });
  confirmation.addEventListener('input', function () { validate(false); });
  form.addEventListener('submit', function (event) {
    if (!validate(true)) {
      event.preventDefault();
      if (characters(password.value) < 8 || characters(password.value) > 128) password.focus();
      else confirmation.focus();
    }
  });
}());
