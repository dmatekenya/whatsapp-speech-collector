/* Masakhane V95.9: truthful, device-scoped lease status and recovery.
 * The server owns all reservations. Do not log/store reviewed text or secrets.
 */
(() => {
  'use strict';
  const form = document.querySelector('#tr-v95-heartbeat');
  if (!form) return;
  const status = document.querySelector('#tr-v957-lease-status');
  const resume = document.querySelector('#tr-v957-resume');
  const formAction = form.getAttribute('action') || window.location.href;
  const endpoint = new URL(formAction, document.baseURI);
  if (endpoint.origin !== window.location.origin) return;
  let stopped = false;
  let busy = false;
  const warning = document.createElement('div');
  warning.id = 'tr-v957-lease-warning';
  warning.setAttribute('role', 'status');
  warning.className = 'tr-alert tr-error';
  warning.hidden = true;
  form.insertAdjacentElement('afterend', warning);

  const visible = (node, show) => {
    if (!node) return;
    node.hidden = !show;
    // text.css sets .tr-alert {display:block}, overriding the UA [hidden]
    // style. An explicit important override is required in all themes.
    node.style.setProperty('display', show ? 'block' : 'none', 'important');
  };
  visible(warning, false);
  visible(resume, false);
  const setStatus = message => { if (status) status.textContent = message; };
  let retryFailures = 0;
  const showFailure = (_message, resumable) => {
    // Keep the interface calm: real conflicts get a clear status and Resume,
    // but never a technical red HTTP banner. Saving remains server-guarded.
    visible(warning, false);
    visible(resume, !!resumable);
    setStatus(resumable
      ? 'Question no longer assigned to this device. Copy unsaved edits before selecting Resume.'
      : 'Checking review availability…');
  };
  if (resume) resume.addEventListener('submit', event => {
    if (!window.confirm('Copy any unsaved edits before resuming. If another device took this question, a different item may open. Continue?')) {
      event.preventDefault();
    }
  });
  async function refresh() {
    if (stopped || busy || document.hidden) return;
    busy = true;
    try {
      const response = await fetch(endpoint.href, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' },
        body: new FormData(form),
        cache: 'no-store',
        redirect: 'error'
      });
      if (response.status === 409) {
        showFailure('This question is no longer assigned to this device. Copy any unsaved edits, then select Resume review.', true);
        return;
      }
      if (!response.ok) {
        // Never display a technical HTTP warning for a transient failure.
        // The server still verifies ownership atomically on Save.
        retryFailures += 1;
        if (retryFailures >= 3) setStatus('Reconnecting to the review service…');
        return;
      }
      const result = await response.json();
      if (result?.active !== true) {
        showFailure('This session does not currently hold an active reservation. Copy unsaved edits before resuming.', true);
        return;
      }
      retryFailures = 0;
      visible(warning, false);
      visible(resume, false);
      setStatus('Question reserved for this device');
    } catch (err) {
      // Automatic retry; avoid alarming the reviewer with gateway status codes.
      retryFailures += 1;
      if (retryFailures >= 3) setStatus('Reconnecting to the review service…');
    } finally {
      busy = false;
    }
  }
  const timer = window.setInterval(refresh, 60000);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
  window.addEventListener('pagehide', () => { stopped = true; window.clearInterval(timer); });
  refresh();
})();
