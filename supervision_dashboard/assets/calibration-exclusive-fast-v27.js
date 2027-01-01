/* Masakhane QC Calibration Trial V27 — complete exclusive-playback manager.
 * Deliberately uses native HTML <audio> controls and existing secure endpoints.
 * No click interception; no reload on Play; no client-side audio copies.
 */
(function () {
  'use strict';
  if (window.__masakhaneCalibrationExclusiveFastV27) return;
  window.__masakhaneCalibrationExclusiveFastV27 = true;

  var active = null;
  var warmed = typeof WeakSet === 'function' ? new WeakSet() : null;
  var warmCount = 0;
  var MAX_BACKGROUND_WARMUPS = 4;

  function isTrialAudio(element) {
    return !!(element && element.nodeType === 1 &&
      typeof element.matches === 'function' &&
      element.matches('audio[src^="calibration-study.php?audio="]'));
  }

  function fromTarget(target) {
    if (isTrialAudio(target)) return target;
    var row = target && typeof target.closest === 'function'
      ? target.closest('tr') : null;
    return row && typeof row.querySelector === 'function'
      ? row.querySelector('audio[src^="calibration-study.php?audio="]') : null;
  }

  function pauseAllExcept(selected) {
    // If the previous row was replaced by filters, it may be detached from DOM.
    if (active && active !== selected && !active.paused) active.pause();
    var audios = document.querySelectorAll('audio');
    for (var i = 0; i < audios.length; i += 1) {
      var other = audios[i];
      if (other !== selected && !other.paused) other.pause();
    }
    active = selected;
  }

  // The native 'play' event fires when Play is requested, before buffering is
  // complete. It doesn't bubble, so capture at document level is essential.
  document.addEventListener('play', function (event) {
    if (isTrialAudio(event.target)) pauseAllExcept(event.target);
  }, true);

  // A previously loading clip must not resume late, after a newer one starts.
  document.addEventListener('playing', function (event) {
    var audio = event.target;
    if (!isTrialAudio(audio)) return;
    if (active && active !== audio) {
      audio.pause();
    } else {
      active = audio;
    }
  }, true);

  document.addEventListener('pause', function (event) {
    if (event.target === active) active = null;
  }, true);

  function warmHover(audio) {
    if (!isTrialAudio(audio) || !audio.paused || audio.currentTime > 0 ||
        audio.readyState >= 3 || warmCount >= MAX_BACKGROUND_WARMUPS ||
        (warmed && warmed.has(audio))) return;
    warmCount += 1;
    if (warmed) warmed.add(audio);
    // Only intentional hover or keyboard focus may initiate background loading.
    // Do not call load() in any Play/click/touch handler: doing so can reset the
    // browser's native play promise and caused the previous V26 regressions.
    audio.preload = 'auto';
    if (audio.networkState === 0 && typeof audio.load === 'function') {
      audio.load();
    }
  }

  // First 2 controls are already preload=auto in the server-rendered HTML.
  // These optional warmups are limited and never scan/queue all 20 clips.
  document.addEventListener('pointerover', function (event) {
    if (event.pointerType === 'touch') return;
    warmHover(fromTarget(event.target));
  }, true);
  document.addEventListener('focusin', function (event) {
    warmHover(fromTarget(event.target));
  }, true);
})();
