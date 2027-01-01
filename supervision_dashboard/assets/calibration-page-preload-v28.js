/* Masakhane QC Calibration Trial V28 — full client-side audio manager.
 * One active clip, bounded in-memory prefetch for each 12-clip page.
 * No localStorage, disk audio cache, production QC requests, or cookies in JS.
 * Audio bytes are retrieved only through the existing authenticated same-origin
 * calibration-study.php?audio= endpoint; access checks stay on the server.
 */
(function () {
  'use strict';
  if (window.__masakhaneCalibrationPagePreloadV28) return;
  window.__masakhaneCalibrationPagePreloadV28 = true;

  var SELECTOR = 'audio[data-calibration-review-audio="v28"]';
  var MAX_CONCURRENT = 3;
  var MAX_PER_CLIP_BYTES = 12 * 1024 * 1024;
  var MAX_TOTAL_BYTES = 96 * 1024 * 1024;
  var audios = Array.prototype.slice.call(document.querySelectorAll(SELECTOR));
  var entries = [];
  var queueIndex = 0;
  var inFlight = 0;
  var totalBytes = 0;
  var active = null;
  var closing = false;

  function isTrialAudio(el) {
    return !!(el && el.nodeType === 1 && typeof el.matches === 'function' && el.matches(SELECTOR));
  }

  function status(entry, value) {
    var node = entry.audio.parentNode && entry.audio.parentNode.querySelector('[data-calibration-preload-state]');
    if (node) node.textContent = value;
  }

  function stopOtherPlayers(selected) {
    // Keep the previous active element, including after a filter replaces its row.
    if (active && active !== selected && !active.paused) active.pause();
    var all = document.querySelectorAll('audio');
    for (var i = 0; i < all.length; i++) {
      if (all[i] !== selected && !all[i].paused) all[i].pause();
    }
    active = selected;
  }

  function entryFor(audio) {
    for (var i = 0; i < entries.length; i++) {
      if (entries[i].audio === audio) return entries[i];
    }
    return null;
  }

  // 'play' occurs when the native Play button is pressed, *before* any buffering.
  // Never intercept the click, call load() here, or reset playback position.
  document.addEventListener('play', function (event) {
    if (!isTrialAudio(event.target)) return;
    stopOtherPlayers(event.target);
    var entry = entryFor(event.target);
    if (entry && entry.state === 'fetching' && entry.controller) {
      // Native playback takes priority over speculative fetch. The native
      // audio src is untouched; abort only the redundant prefetch request.
      entry.state = 'streaming';
      entry.controller.abort();
      status(entry, 'Playing from secure stream');
    }
  }, true);
  document.addEventListener('playing', function (event) {
    if (!isTrialAudio(event.target)) return;
    if (active && active !== event.target) event.target.pause();
    else active = event.target;
  }, true);
  document.addEventListener('pause', function (event) {
    if (event.target === active) active = null;
  }, true);

  document.addEventListener('error', function (event) {
    if (!isTrialAudio(event.target)) return;
    var entry = entryFor(event.target);
    if (!entry || !entry.blobUrl) return;
    // For example, an additional host-level CSP can block blob: media.
    // Restore the original authenticated streaming URL rather than break play.
    window.URL.revokeObjectURL(entry.blobUrl);
    totalBytes -= entry.size;
    entry.blobUrl = null;
    entry.size = 0;
    entry.state = 'streaming';
    event.target.preload = 'none';
    event.target.src = entry.url;
    status(entry, 'Stream on demand');
  }, true);

  function canPrefetch() {
    return typeof window.fetch === 'function' &&
      typeof window.AbortController === 'function' &&
      window.URL && typeof window.URL.createObjectURL === 'function' &&
      typeof window.URL.revokeObjectURL === 'function' &&
      typeof window.Blob === 'function';
  }

  function looksLikeWav(blob) {
    // WAV is the established authenticated study streaming format.
    return blob.type === 'audio/wav' || blob.type === 'audio/x-wav';
  }

  function finish() {
    inFlight -= 1;
    // The queue advances even if a single download fails/was cancelled.
    pump();
  }

  function prefetch(entry) {
    var audio = entry.audio;
    entry.state = 'fetching';
    entry.controller = new window.AbortController();
    status(entry, 'Preparing audio');
    inFlight += 1;
    window.fetch(entry.url, {
      credentials: 'same-origin',
      cache: 'no-store',
      redirect: 'error',
      signal: entry.controller.signal
    }).then(function (response) {
      var mime = ((response.headers && response.headers.get('content-type')) || '').split(';')[0].trim().toLowerCase();
      var len = Number(response.headers && response.headers.get('content-length'));
      if (response.status !== 200 || !response.ok ||
          (mime !== 'audio/wav' && mime !== 'audio/x-wav') ||
          (len > 0 && len > MAX_PER_CLIP_BYTES)) throw new Error('Not a small complete WAV response');
      return response.blob();
    }).then(function (blob) {
      if (closing || entry.state !== 'fetching') return;
      if (!looksLikeWav(blob) || blob.size < 44 || blob.size > MAX_PER_CLIP_BYTES ||
          totalBytes + blob.size > MAX_TOTAL_BYTES ||
          !audio.paused || audio.currentTime > 0 || !audio.isConnected) {
        entry.state = 'streaming';
        status(entry, 'Stream on demand');
        return;
      }
      var blobUrl = window.URL.createObjectURL(blob);
      entry.blobUrl = blobUrl;
      entry.size = blob.size;
      totalBytes += blob.size;
      // Assign the completely fetched WAV to the native player while idle.
      // Future Play is immediate from memory and still uses native controls.
      audio.preload = 'auto';
      audio.src = blobUrl;
      entry.state = 'ready';
      status(entry, 'Audio ready');
    }).catch(function () {
      if (entry.state === 'fetching') {
        entry.state = 'streaming';
        status(entry, 'Stream on demand');
      }
    }).then(finish, finish);
  }

  function pump() {
    if (closing) return;
    while (inFlight < MAX_CONCURRENT && queueIndex < entries.length) {
      var entry = entries[queueIndex++];
      if (entry.state !== 'queued') continue;
      if (totalBytes >= MAX_TOTAL_BYTES) {
        entry.state = 'streaming';
        status(entry, 'Stream on demand');
      } else {
        prefetch(entry);
      }
    }
  }

  for (var i = 0; i < audios.length; i++) {
    var audio = audios[i];
    var url = audio.getAttribute('src');
    if (!url || !/^calibration-study\.php\?audio=[1-9][0-9]*$/.test(url)) continue;
    entries.push({ audio: audio, url: url, state: 'queued', controller: null, blobUrl: null, size: 0 });
  }
  if (canPrefetch()) pump();
  else {
    for (var j = 0; j < entries.length; j++) status(entries[j], 'Stream on demand');
  }

  window.addEventListener('pagehide', function (event) {
    if (event.persisted) return;  // Keep cached audio for back/forward page cache.
    closing = true;
    entries.forEach(function (entry) {
      if (entry.controller && entry.state === 'fetching') entry.controller.abort();
      if (entry.blobUrl) window.URL.revokeObjectURL(entry.blobUrl);
    });
  });
})();
