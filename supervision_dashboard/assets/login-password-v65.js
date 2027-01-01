/* Masakhane V65 login-only password visibility controller.
 * Password is never read, transmitted or logged by this controller.
 */
(function () {
  'use strict';
  var password = document.getElementById('sqm-login-password');
  var toggle = document.getElementById('sqm-login-password-toggle');
  if (!password || !toggle) return;
  var showIcon = toggle.querySelector('[data-password-icon="show"]');
  var hideIcon = toggle.querySelector('[data-password-icon="hide"]');
  function setVisible(visible) {
    password.type = visible ? 'text' : 'password';
    toggle.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
    toggle.setAttribute('aria-pressed', visible ? 'true' : 'false');
    toggle.title = visible ? 'Hide password' : 'Show password';
    if (showIcon) { showIcon.hidden = visible; showIcon.style.display = visible ? 'none' : ''; }
    if (hideIcon) { hideIcon.hidden = !visible; hideIcon.style.display = visible ? '' : 'none'; }
  }
  setVisible(false);
  toggle.addEventListener('click', function () {
    setVisible(password.type === 'password');
    // Preserve focus for keyboard and screen-reader users after toggling.
    password.focus({preventScroll: true});
  });
  var form = password.closest('form');
  if (form) form.addEventListener('submit', function () { setVisible(false); });
}());
