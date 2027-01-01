/* Masakhane QC Calibration Trial V29 — priority playback and bounded page warming.
 * 12 clips per page. Only the current authenticated page is warmed to memory.
 * Playing a clip preempts all competing downloads before it requests more data.
 * Native <audio> controls, authenticated secure streaming and one-at-a-time
 * playback are preserved. No localStorage, service worker or disk audio cache.
 */
(function () {
  'use strict';
  if (window.__masakhaneCalibrationPriorityAudioV29) return;
  window.__masakhaneCalibrationPriorityAudioV29 = true;

  var SELECTOR = 'audio[data-calibration-review-audio="v29"]';
  var MAX_PARALLEL = 3;
  var MAX_WHILE_PLAYING = 1;
  var MAX_CLIP_BYTES = 12 * 1024 * 1024;
  var MAX_PAGE_BYTES = 96 * 1024 * 1024;
  var PREFETCH_TIMEOUT_MS = 16000;
  var RESUME_DELAY_MS = 1400;
  var list = Array.prototype.slice.call(document.querySelectorAll(SELECTOR));
  var entries = [];
  var active = null;
  var blocked = false;
  var closed = false;
  var inFlight = 0;
  var memoryBytes = 0;
  var scheduled = 0;
  var nextPriority = 100;
  var pointerResetTimer = 0;

  function selectEntry(audio) {
    for (var i = 0; i < entries.length; i++) if (entries[i].audio === audio) return entries[i];
    return null;
  }
  function isStudyAudio(node) {
    return !!(node && node.nodeType === 1 && typeof node.matches === 'function' && node.matches(SELECTOR));
  }
  function fromTarget(node) {
    if (isStudyAudio(node)) return node;
    var tr = node && typeof node.closest === 'function' ? node.closest('tr') : null;
    return tr && typeof tr.querySelector === 'function' ? tr.querySelector(SELECTOR) : null;
  }
  function status(entry, message) {
    var parent = entry.audio.parentNode;
    var label = parent && parent.querySelector('[data-calibration-preload-state]');
    if (label) label.textContent = message;
  }
  function supportsPrefetch() {
    return typeof window.fetch === 'function' && typeof window.AbortController === 'function' &&
      !!(window.URL && window.URL.createObjectURL && window.URL.revokeObjectURL) &&
      typeof window.Blob === 'function';
  }
  function goodWav(blob) {
    var mime = String(blob.type || '').toLowerCase();
    return (mime === 'audio/wav' || mime === 'audio/x-wav' || mime === 'audio/wave') &&
      blob.size >= 44 && blob.size <= MAX_CLIP_BYTES;
  }
  function stopTimer() {
    if (scheduled) { window.clearTimeout(scheduled); scheduled = 0; }
  }
  function maxConcurrent() {
    if (blocked || closed) return 0;
    if (document.hidden) return 1;
    return active && !active.paused ? MAX_WHILE_PLAYING : MAX_PARALLEL;
  }
  function nextQueued() {
    var best = null;
    for (var i = 0; i < entries.length; i++) {
      var e = entries[i];
      if (e.state !== 'queued') continue;
      if (!best || e.priority > best.priority ||
          (e.priority === best.priority && e.position < best.position)) best = e;
    }
    return best;
  }
  function pump() {
    if (closed || !supportsPrefetch()) return;
    var limit = maxConcurrent();
    while (inFlight < limit) {
      var entry = nextQueued();
      if (!entry) return;
      if (memoryBytes >= MAX_PAGE_BYTES) {
        entry.state = 'stream'; status(entry, 'Play using secure stream');
        continue;
      }
      startFetch(entry);
    }
  }
  function schedulePump(delay) {
    stopTimer();
    scheduled = window.setTimeout(function () { scheduled = 0; pump(); }, delay);
  }
  function cancelDownload(entry, state, label) {
    if (entry.state !== 'fetching' || !entry.controller) return;
    entry.state = state;
    status(entry, label);
    entry.controller.abort();
  }
  function pauseSpeculative(selected) {
    blocked = true;
    stopTimer();
    for (var i = 0; i < entries.length; i++) {
      var entry = entries[i];
      if (entry === selected && entry.state === 'queued') {
        entry.state = 'stream';
        status(entry, 'Connecting to audio');
      } else if (entry.state === 'fetching') {
        // Cancel *all* competing requests, not only the clip being clicked.
        // Otherwise background fetches can saturate the very same WAV proxy.
        cancelDownload(entry, entry === selected ? 'stream' : 'queued',
          entry === selected ? 'Connecting to audio' : 'Preparing when available');
      }
    }
  }
  function startFetch(entry) {
    entry.state = 'fetching';
    entry.controller = new window.AbortController();
    var signal = entry.controller.signal;
    var ticket = ++entry.ticket;
    var timeout = window.setTimeout(function () {
      if (entry.state === 'fetching' && entry.ticket === ticket) {
        cancelDownload(entry, 'stream', 'Play using secure stream');
      }
    }, PREFETCH_TIMEOUT_MS);
    inFlight += 1;
    status(entry, 'Preparing audio');
    window.fetch(entry.url, {
      credentials: 'same-origin', cache: 'no-store', redirect: 'error',
      priority: 'low', signal: signal
    }).then(function (response) {
      var mime = String(response.headers && response.headers.get('content-type') || '')
        .split(';')[0].trim().toLowerCase();
      var n = Number(response.headers && response.headers.get('content-length'));
      if (response.status !== 200 || !response.ok ||
          (mime !== 'audio/wav' && mime !== 'audio/x-wav' && mime !== 'audio/wave') ||
          (n > MAX_CLIP_BYTES) || (n < 0)) throw new Error('Not a complete small WAV');
      return response.blob();
    }).then(function (blob) {
      if (closed || entry.ticket !== ticket || entry.state !== 'fetching') return;
      if (!goodWav(blob) || memoryBytes + blob.size > MAX_PAGE_BYTES ||
          !entry.audio.paused || entry.audio.currentTime > 0 || !entry.audio.isConnected) {
        entry.state = 'stream'; status(entry, 'Play using secure stream');
        return;
      }
      var local = window.URL.createObjectURL(blob);
      entry.blobUrl = local;
      entry.size = blob.size;
      memoryBytes += blob.size;
      entry.audio.preload = 'auto';
      entry.audio.src = local;
      entry.state = 'ready';
      status(entry, 'Audio ready');
    }).catch(function () {
      if (entry.state === 'fetching' && entry.ticket === ticket) {
        entry.state = 'stream'; status(entry, 'Play using secure stream');
      }
    }).then(function () {
      window.clearTimeout(timeout);
      entry.controller = null;
      inFlight = Math.max(0, inFlight - 1);
      pump();
    }, function () {
      window.clearTimeout(timeout);
      entry.controller = null;
      inFlight = Math.max(0, inFlight - 1);
      pump();
    });
  }
  function pauseOthers(selected) {
    if (active && active !== selected && !active.paused) active.pause();
    var all = document.querySelectorAll('audio');
    for (var i = 0; i < all.length; i++) {
      if (all[i] !== selected && !all[i].paused) all[i].pause();
    }
    active = selected;
  }
  function prioritize(node) {
    var audio = fromTarget(node);
    var entry = audio && selectEntry(audio);
    if (!entry || entry.state !== 'queued') return;
    entry.priority = nextPriority++;
    pump();
  }
  function onPlayRequest(audio) {
    if (pointerResetTimer) { window.clearTimeout(pointerResetTimer); pointerResetTimer = 0; }
    var entry = selectEntry(audio);
    if (!entry) return;
    pauseOthers(audio);
    pauseSpeculative(entry);
    if (entry.state === 'stream') status(entry, 'Connecting to audio');
  }

  // Pointerdown happens before the browser's native audio Play action and
  // releases competing network requests before audio buffering begins.
  document.addEventListener('pointerdown', function (event) {
    if (event.button != null && event.button !== 0) return;
    // Do not interrupt downloads when the user clicks a row's Save or Note.
    // Native audio shadow controls retarget their pointer events to <audio>.
    var audio = isStudyAudio(event.target) ? event.target : null;
    if (!audio) return;
    pauseSpeculative(selectEntry(audio));
    if (pointerResetTimer) window.clearTimeout(pointerResetTimer);
    // Volume/seek interactions do not necessarily emit 'play'. Do not leave
    // prefetch permanently blocked if the user did not actually press Play.
    pointerResetTimer = window.setTimeout(function () {
      pointerResetTimer = 0;
      if (!active || active.paused) { blocked = false; pump(); }
    }, 1200);
  }, true);
  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter' && event.key !== ' ') return;
    if (isStudyAudio(event.target)) {
      pauseSpeculative(selectEntry(event.target));
      if (pointerResetTimer) window.clearTimeout(pointerResetTimer);
      pointerResetTimer = window.setTimeout(function () {
        pointerResetTimer = 0;
        if (!active || active.paused) { blocked = false; pump(); }
      }, 1200);
    }
  }, true);
  document.addEventListener('pointerover', function (event) {
    if (event.pointerType === 'touch') return;
    prioritize(event.target);
  }, true);
  document.addEventListener('focusin', function (event) { prioritize(event.target); }, true);

  document.addEventListener('play', function (event) {
    if (isStudyAudio(event.target)) onPlayRequest(event.target);
  }, true);
  document.addEventListener('playing', function (event) {
    if (!isStudyAudio(event.target)) return;
    if (active && active !== event.target) { event.target.pause(); return; }
    active = event.target;
    var entry = selectEntry(event.target);
    if (entry && entry.state === 'stream') status(entry, 'Playing from secure stream');
    blocked = false;
    schedulePump(RESUME_DELAY_MS);
  }, true);
  document.addEventListener('pause', function (event) {
    if (event.target !== active) return;
    var entry = selectEntry(event.target);
    if (entry && entry.state === 'stream') status(entry, 'Ready to resume');
    active = null;
    blocked = false;
    schedulePump(180);
  }, true);
  document.addEventListener('ended', function (event) {
    if (event.target !== active) return;
    active = null;
    blocked = false;
    schedulePump(180);
  }, true);
  document.addEventListener('waiting', function (event) {
    var entry = selectEntry(event.target);
    if (entry && entry.state === 'stream') status(entry, 'Waiting for audio server');
  }, true);
  document.addEventListener('canplay', function (event) {
    var entry = selectEntry(event.target);
    if (entry && entry.state === 'stream' && !event.target.paused) status(entry, 'Ready to play');
  }, true);
  document.addEventListener('error', function (event) {
    var entry = selectEntry(event.target);
    if (!entry) return;
    if (entry.blobUrl) {
      window.URL.revokeObjectURL(entry.blobUrl);
      memoryBytes = Math.max(0, memoryBytes - entry.size);
      entry.blobUrl = null; entry.size = 0;
      entry.audio.src = entry.url;
      entry.audio.preload = 'none';
      entry.state = 'stream';
      status(entry, 'Play using secure stream');
    } else if (entry.state === 'stream') {
      status(entry, 'Audio unavailable — retry Play');
    }
    if (event.target === active) {
      active = null; blocked = false; schedulePump(180);
    }
  }, true);

  for (var i = 0; i < list.length; i++) {
    var audio = list[i];
    var url = audio.getAttribute('src');
    if (!url || !/^calibration-study\.php\?audio=[1-9][0-9]*$/.test(url)) continue;
    entries.push({audio:audio, url:url, position:i, priority:0, ticket:0,
      state:'queued', controller:null, blobUrl:null, size:0});
  }
  if (supportsPrefetch()) pump();
  else entries.forEach(function (entry) {
    entry.state='stream'; status(entry, 'Play using secure stream');
  });
  window.addEventListener('pagehide', function (event) {
    if (event.persisted) return;
    closed = true;
    stopTimer();
    if (pointerResetTimer) window.clearTimeout(pointerResetTimer);
    entries.forEach(function (entry) {
      if (entry.state === 'fetching' && entry.controller) entry.controller.abort();
      if (entry.blobUrl) window.URL.revokeObjectURL(entry.blobUrl);
    });
  });
})();
