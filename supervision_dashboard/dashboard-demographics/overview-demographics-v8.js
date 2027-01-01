/* Masakhane V1514: full replacement; do not inject unfiltered totals.
 * The legacy dashboard-demographics API contains project-wide aggregates.
 * It cannot serve the selected Pilot / Cohort selection. No API request here.
 * Existing cohort-scoped Speaker characteristics remain server-rendered.
 */
(() => {
  'use strict';
  function removeLegacyOverviewCard() {
    const p = new URLSearchParams(window.location.search).get('page');
    if (p !== null && p !== 'overview') return;
    const prior = document.getElementById('masakhane-dashboard-demographics');
    if (prior) prior.remove();
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', removeLegacyOverviewCard, {once:true});
  } else {
    removeLegacyOverviewCard();
  }
})();
