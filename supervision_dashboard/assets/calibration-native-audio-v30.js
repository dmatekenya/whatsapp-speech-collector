/* Masakhane QC Calibration Trial V30 — immediate native audio and exclusive playback.
 * No background fetch/download queue, blob rewriting, timers, or synthetic play.
 * This is only loaded by the study recording-checks page.
 */
(function () {
  'use strict';
  if (window.__masakhaneCalibrationNativeAudioV30) return;
  window.__masakhaneCalibrationNativeAudioV30 = true;
  var selector = 'audio[data-calibration-review-audio="v30"]';
  var active = null;
  function isStudyAudio(node) {
    return Boolean(node && node.nodeType === 1 && typeof node.matches === 'function' && node.matches(selector));
  }
  function status(audio, message) {
    var parent = audio.parentNode;
    var label = parent && parent.querySelector('[data-calibration-preload-state]');
    if (label) label.textContent = message;
  }
  function keepOnly(audio) {
    if (active && active !== audio && !active.paused) active.pause();
    var players = document.querySelectorAll('audio');
    for (var i = 0; i < players.length; i++) {
      if (players[i] !== audio && !players[i].paused) players[i].pause();
    }
    active = audio;
  }
  // The native play event is emitted before playable audio is available. We
  // never delay, intercept, replace src, call load(), or re-invoke play().
  document.addEventListener('play', function (event) {
    if (!isStudyAudio(event.target)) return;
    keepOnly(event.target);
    status(event.target, 'Connecting to secure audio');
  }, true);
  // A slow previously-started media request cannot cause two clips to overlap.
  document.addEventListener('playing', function (event) {
    if (!isStudyAudio(event.target)) return;
    if (active && active !== event.target) { event.target.pause(); return; }
    active = event.target;
    status(event.target, 'Playing');
  }, true);
  document.addEventListener('waiting', function (event) {
    if (isStudyAudio(event.target)) status(event.target, 'Buffering audio');
  }, true);
  document.addEventListener('stalled', function (event) {
    if (isStudyAudio(event.target)) status(event.target, 'Stream stalled — check connection');
  }, true);
  document.addEventListener('error', function (event) {
    if (!isStudyAudio(event.target)) return;
    status(event.target, 'Audio request failed — retry');
    if (event.target === active) active = null;
  }, true);
  document.addEventListener('pause', function (event) {
    if (!isStudyAudio(event.target)) return;
    if (event.target === active) active = null;
    if (event.target.error == null) status(event.target, 'Paused · stream on demand');
  }, true);
  document.addEventListener('ended', function (event) {
    if (!isStudyAudio(event.target)) return;
    if (event.target === active) active = null;
    status(event.target, 'Finished · replay available');
  }, true);
})();
