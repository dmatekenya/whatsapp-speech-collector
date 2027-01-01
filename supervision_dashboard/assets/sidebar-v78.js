/* Masakhane V78 — external controller, independent of inline script policies. */
(function () {
  'use strict';
  function ready() {
    var sidebar = document.getElementById('sidebar');
    if (!sidebar || sidebar.dataset.sqmV78Init === '1') return;
    sidebar.dataset.sqmV78Init = '1';
    var shell = sidebar.closest('.shell');
    var main = shell ? shell.querySelector('.main') : null;
    var compactWidth = 112;
    function update() {
      if (!sidebar.isConnected) return;
      var rect = sidebar.getBoundingClientRect();
      var width = rect.width;
      var rail = width > 0 && width <= compactWidth;
      /* Some legacy compact styles shrink the GRID COLUMN but leave the
         sidebar element with an oversized computed width. Use the actual
         next-column offset as a second signal on desktop only. */
      if (!rail && main && window.innerWidth >= 768) {
        var columnSpan = main.getBoundingClientRect().left - rect.left;
        if (columnSpan >= 48 && columnSpan <= compactWidth) rail = true;
      }
      sidebar.classList.toggle('sqm-v78-rail', rail);
      return rail;
    }
    function recheck() {
      update();
      window.requestAnimationFrame(update);
    }
    sidebar.querySelectorAll('nav > details.nav-group > summary').forEach(function (summary) {
      var label = summary.querySelector('.pa-nav-main') || summary.querySelector('span:not(.nav-chevron)');
      var name = label ? label.textContent.trim() : 'Open navigation group';
      if (name) {
        summary.setAttribute('title', name);
        summary.setAttribute('aria-label', name);
      }
      summary.addEventListener('click', function (event) {
        if (!sidebar.classList.contains('sqm-v78-rail')) return;
        event.preventDefault();
        event.stopPropagation();
        var toggle = document.querySelector('[data-sidebar-toggle]');
        if (toggle) toggle.click();
        summary.parentElement.open = true;
        recheck();
      }, true);
    });
    sidebar.querySelectorAll('nav > a.menu-link').forEach(function (link) {
      var label = link.querySelector('span');
      var name = label ? label.textContent.trim() : link.textContent.trim();
      if (name) { link.setAttribute('title', name); link.setAttribute('aria-label', name); }
    });
    document.querySelectorAll('[data-sidebar-toggle]').forEach(function (button) {
      button.addEventListener('click', recheck);
    });
    if ('ResizeObserver' in window) {
      var ro = new ResizeObserver(update);
      ro.observe(sidebar);
      if (main) ro.observe(main);
    }
    if ('MutationObserver' in window) {
      var mo = new MutationObserver(recheck);
      if (shell) mo.observe(shell, {attributes:true,attributeFilter:['class','style']});
      mo.observe(sidebar, {attributes:true,attributeFilter:['class','style']});
    }
    window.addEventListener('resize', recheck, {passive:true});
    window.addEventListener('pageshow', recheck);
    recheck();
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', ready, {once:true});
  } else {
    ready();
  }
})();
