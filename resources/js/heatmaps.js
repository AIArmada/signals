export function createSignalsHeatmaps(options) {
  var POINT_EVENT = 'custom.engagement.heatmap.point';
  var REACH_EVENT = 'custom.engagement.heatmap.reach';
  var SAMPLING_PREFIX = 'custom.engagement.heatmap';
  var EXCLUDED_SELECTOR = 'form,input,textarea,select,option,[contenteditable],[data-signal-private],[data-signal-block],iframe,canvas,video,audio,dialog';
  var VERSION_PATTERN = /^[A-Za-z0-9._-]{1,64}$/;
  var KEY_PATTERN = /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/;
  var PATH_PATTERN = /^\/[A-Za-z0-9._~!$&'()+,;=:@\/-]*$/;
  var DEAD_DELAY_MS = 500;
  var RAGE_WINDOW_MS = 1000;
  var RAGE_RADIUS_PX = 30;
  var RAGE_COOLDOWN_MS = 1000;
  var MAX_POINTS = 100;
  var MAX_REACH = 12;
  var MAX_PENDING = 16;
  var MAX_DOCUMENT_WIDTH = 16384;
  var MAX_DOCUMENT_HEIGHT = 65535;

  var config = normalizeConfig(options.config);
  var stopped = false;
  var active = false;
  var generation = 0;
  var pageRoot = null;
  var pageVersion = null;
  var pagePath = null;
  var viewId = null;
  var sampled = false;
  var maxSentBp = -1;
  var maxObservedBp = -1;
  var maxObserved = null;
  var reachCount = 0;
  var pointCount = 0;
  var pending = new Set();
  var rageStates = new WeakMap();
  var pendingListenersAttached = false;
  var mutationObserver = null;

  function normalizeOrigin(raw) {
    if (typeof raw !== 'string') return null;
    var value = raw.trim().replace(/\/+$/, '');
    if (!value) return null;
    var scheme = null;
    var rest = value;
    var separator = value.indexOf('://');
    if (separator !== -1) {
      scheme = value.slice(0, separator).toLowerCase();
      rest = value.slice(separator + 3);
      if (scheme !== 'http' && scheme !== 'https') return null;
    } else if (value.indexOf('//') === 0) {
      rest = value.slice(2);
    }
    rest = rest.replace(/\/+$/, '');
    if (!rest || /[\s/?#@\\%]/.test(rest)) return null;
    if (!/^[A-Za-z0-9.-]+(:\d{1,5})?$/.test(rest) && !/^\[[0-9A-Fa-f:]+\](:\d{1,5})?$/.test(rest)) return null;
    return { scheme: scheme, host: rest.toLowerCase() };
  }

  function currentOrigin() {
    var location = typeof window !== 'undefined' ? window.location : null;
    if (!location) return null;
    if (typeof location.origin === 'string' && location.origin && location.origin !== 'null') {
      var parsed = normalizeOrigin(location.origin);
      if (parsed) return parsed;
    }
    if (typeof location.protocol === 'string' && typeof location.host === 'string' && location.host) {
      return normalizeOrigin(location.protocol + '//' + location.host);
    }
    return null;
  }

  function originMatches(entryOrigin, current) {
    if (!entryOrigin || !current) return false;
    if (entryOrigin.host !== current.host) return false;
    if (entryOrigin.scheme && entryOrigin.scheme !== current.scheme) return false;
    return true;
  }

  function normalizeConfig(raw) {
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
    var percent = Number(raw.sampling_percent);
    if (!Number.isInteger(percent) || percent < 1 || percent > 100) return null;
    if (!Array.isArray(raw.pages)) return null;
    var pages = [];
    for (var i = 0; i < raw.pages.length; i++) {
      var entry = raw.pages[i];
      if (!entry || typeof entry !== 'object') continue;
      var path = typeof entry.path === 'string' ? entry.path : null;
      var version = typeof entry.page_version === 'string' ? entry.page_version : null;
      var origin = normalizeOrigin(entry.origin);
      if (!path || !PATH_PATTERN.test(path) || path.indexOf('%') !== -1 || path.indexOf('?') !== -1 || path.indexOf('#') !== -1) continue;
      if (!version || !VERSION_PATTERN.test(version)) continue;
      if (!origin) continue;
      pages.push({ path: path, page_version: version, origin: origin });
    }
    if (!pages.length) return null;
    return { sampling_percent: percent, pages: pages };
  }

  function enabled() {
    if (stopped || !options.enabled || !options.enabled()) return false;
    return !!(config && config.pages.length);
  }

  function now() {
    return typeof options.now === 'function' ? options.now() : performance.now();
  }

  function newViewId() {
    if (!window.crypto || typeof window.crypto.getRandomValues !== 'function') return null;
    var bytes = window.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    var hex = Array.from(bytes, function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
    return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
  }

  function sampleBucket(key) {
    var hash = 2166136261;
    var value = SAMPLING_PREFIX + ':' + key;
    for (var i = 0; i < value.length; i++) {
      hash ^= value.charCodeAt(i);
      hash = Math.imul(hash, 16777619);
    }
    return (hash >>> 0) % 100;
  }

  function isSampled(view, percent, path, version) {
    return sampleBucket(String(options.samplingKey || '') + ':' + path + ':' + version + ':' + view) < percent;
  }

  function bucketForWidth(width) {
    if (width >= 1 && width <= 599) return 'mobile';
    if (width >= 600 && width <= 1023) return 'tablet';
    if (width >= 1024 && width <= 1599) return 'desktop';
    if (width >= 1600 && width <= 8192) return 'wide';
    return null;
  }

  function resolvePage() {
    if (!enabled()) return null;
    if (!config) return null;
    var root = document.querySelector('[data-signals-heatmap-version]');
    if (!root || !root.isConnected) return null;
    if (root.closest && root.closest(EXCLUDED_SELECTOR)) return null;
    var version = root.getAttribute('data-signals-heatmap-version');
    if (!version || !VERSION_PATTERN.test(version)) return null;
    var path = window.location.pathname;
    if (typeof path !== 'string' || !PATH_PATTERN.test(path) || path.indexOf('//') !== -1 || path.split('/').some(function (segment) { return segment === '.' || segment === '..'; })) return null;
    var current = currentOrigin();
    if (!current) return null;
    var matched = false;
    for (var i = 0; i < config.pages.length; i++) {
      if (config.pages[i].path === path && config.pages[i].page_version === version && originMatches(config.pages[i].origin, current)) {
        matched = true;
        break;
      }
    }
    if (!matched) return null;
    if (path !== '/' && path.charAt(path.length - 1) === '/') return null;
    return { root: root, version: version, path: path, percent: config.sampling_percent };
  }

  function geometry() {
    var width = Math.round(window.innerWidth);
    var height = Math.round(window.innerHeight);
    if (!Number.isFinite(width) || !Number.isFinite(height) || width < 1 || width > 8192 || height < 1 || height > 8192) return null;
    var bucket = bucketForWidth(width);
    if (!bucket) return null;
    var documentElement = document.documentElement;
    var body = document.body;
    var documentWidth = Math.round(Math.max(Number(documentElement && documentElement.scrollWidth) || 0, body ? Number(body.scrollWidth) || 0 : 0, width));
    var documentHeight = Math.round(Math.max(Number(documentElement && documentElement.scrollHeight) || 0, body ? Number(body.scrollHeight) || 0 : 0, height));
    if (!Number.isFinite(documentWidth) || !Number.isFinite(documentHeight) || documentWidth < width || documentHeight < height || documentWidth > MAX_DOCUMENT_WIDTH || documentHeight > MAX_DOCUMENT_HEIGHT) return null;
    var rawScrollX = Math.max(0, Number(window.scrollX) || 0);
    var rawScrollY = Math.max(0, Number(window.scrollY) || 0);
    var scrollX = Math.min(Math.max(0, documentWidth - width), Math.round(rawScrollX));
    var scrollY = Math.min(Math.max(0, documentHeight - height), Math.round(rawScrollY));
    return {
      viewport_bucket: bucket,
      viewport_width: width,
      viewport_height: height,
      document_width: documentWidth,
      document_height: documentHeight,
      scroll_x: scrollX,
      scroll_y: scrollY
    };
  }

  function baseProperties(geo) {
    return {
      page_version: pageVersion,
      viewport_bucket: geo.viewport_bucket,
      viewport_width: geo.viewport_width,
      viewport_height: geo.viewport_height,
      document_width: geo.document_width,
      document_height: geo.document_height,
      scroll_x: geo.scroll_x,
      scroll_y: geo.scroll_y,
      view_id: viewId
    };
  }

  function clamp(value, minimum, maximum) {
    return Math.max(minimum, Math.min(maximum, value));
  }

  function observeReach() {
    if (!active || stopped || !sampled) return null;
    if (!pageRoot || !pageRoot.isConnected) return null;
    if (pageRoot.getAttribute('data-signals-heatmap-version') !== pageVersion) return null;
    if (window.location.pathname !== pagePath) return null;
    var geo = geometry();
    if (!geo) return null;
    var reachBp = Math.round(Math.min(geo.document_height, geo.scroll_y + geo.viewport_height) / geo.document_height * 10000);
    reachBp = clamp(reachBp, 0, 10000);
    if (reachBp > maxObservedBp) {
      maxObservedBp = reachBp;
      maxObserved = {
        reach_bp: reachBp,
        geo: Object.assign({}, geo),
        page_version: pageVersion,
        page_path: pagePath,
        view_id: viewId
      };
    }
    return maxObserved;
  }

  function emitStoredReach(force) {
    if (!active || stopped || !sampled || reachCount >= MAX_REACH) return;
    if (!enabled()) return;
    if (!maxObserved) return;
    var reachBp = maxObserved.reach_bp;
    var shouldEmit = maxSentBp < 0 || (force ? reachBp > maxSentBp : reachBp >= maxSentBp + 1000);
    if (!shouldEmit) return;
    reachCount++;
    if (reachBp > maxSentBp) maxSentBp = reachBp;
    var geo = maxObserved.geo;
    options.track(REACH_EVENT, {
      page_version: maxObserved.page_version,
      viewport_bucket: geo.viewport_bucket,
      viewport_width: geo.viewport_width,
      viewport_height: geo.viewport_height,
      document_width: geo.document_width,
      document_height: geo.document_height,
      scroll_x: geo.scroll_x,
      scroll_y: geo.scroll_y,
      view_id: maxObserved.view_id,
      reach_bp: reachBp
    }, maxObserved.page_path);
  }

  function emitReach(force) {
    observeReach();
    emitStoredReach(force);
  }

  function scheduleInitialReach(gen) {
    var raf = window.requestAnimationFrame ? window.requestAnimationFrame.bind(window) : function (callback) { return window.setTimeout(callback, 0); };
    raf(function () {
      raf(function () {
        if (gen === generation && !stopped && active) emitReach(true);
      });
    });
  }

  function startView(info) {
    var nextViewId = newViewId();
    if (!nextViewId) return false;
    if (!isSampled(nextViewId, info.percent, info.path, info.version)) return false;
    generation++;
    active = true;
    pageRoot = info.root;
    pageVersion = info.version;
    pagePath = info.path;
    viewId = nextViewId;
    sampled = true;
    maxSentBp = -1;
    maxObservedBp = -1;
    maxObserved = null;
    reachCount = 0;
    pointCount = 0;
    scheduleInitialReach(generation);
    return true;
  }

  function resetState() {
    active = false;
    pageRoot = null;
    pageVersion = null;
    pagePath = null;
    viewId = null;
    sampled = false;
    maxSentBp = -1;
    maxObservedBp = -1;
    maxObserved = null;
    reachCount = 0;
    pointCount = 0;
    rageStates = new WeakMap();
  }

  function pendingResponded() {
    pending.forEach(function (record) { record.responded = true; });
  }

  function armPendingListeners() {
    if (pendingListenersAttached) return;
    pendingListenersAttached = true;
    document.addEventListener('focusin', pendingResponded, true);
    document.addEventListener('focusout', pendingResponded, true);
    if (typeof MutationObserver === 'function') {
      mutationObserver = new MutationObserver(pendingResponded);
      mutationObserver.observe(document.documentElement, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['hidden', 'aria-expanded', 'aria-hidden', 'open', 'disabled', 'data-state', 'class', 'style']
      });
    }
  }

  function disarmPendingListeners() {
    if (!pendingListenersAttached) return;
    pendingListenersAttached = false;
    document.removeEventListener('focusin', pendingResponded, true);
    document.removeEventListener('focusout', pendingResponded, true);
    if (mutationObserver) {
      mutationObserver.disconnect();
      mutationObserver = null;
    }
  }

  function emitPoint(properties, path) {
    if (stopped || !enabled()) return;
    options.track(POINT_EVENT, properties, path);
  }

  function flushPending(dead) {
    if (!pending.size) {
      disarmPendingListeners();
      return;
    }
    var records = Array.from(pending);
    pending.clear();
    records.forEach(function (record) {
      if (record.timer !== null) window.clearTimeout(record.timer);
      if (record.generation !== generation) return;
      emitPoint(Object.assign({}, record.properties, { dead: !!dead }), record.path);
    });
    disarmPendingListeners();
  }

  function discardPending() {
    pending.forEach(function (record) {
      if (record.timer !== null) window.clearTimeout(record.timer);
    });
    pending.clear();
    disarmPendingListeners();
  }

  function completePending(record) {
    if (!pending.has(record)) return;
    pending.delete(record);
    record.timer = null;
    if (pending.size === 0) disarmPendingListeners();
    if (stopped || record.generation !== generation) return;
    var targetConnected = !record.target || record.target.isConnected !== false;
    var sameUrl = window.location.href === record.startHref;
    var sameLayout = !!(pageRoot && pageRoot.isConnected && pageRoot.getAttribute('data-signals-heatmap-version') === pageVersion);
    var responded = record.responded || !targetConnected || !sameUrl || !sameLayout;
    emitPoint(Object.assign({}, record.properties, { dead: !responded }), record.path);
  }

  function schedulePoint(properties, target) {
    if (stopped || pending.size >= MAX_PENDING) {
      emitPoint(Object.assign({}, properties, { dead: false }), pagePath);
      return;
    }
    var record = {
      properties: properties,
      target: target,
      responded: false,
      startHref: window.location.href,
      generation: generation,
      path: pagePath,
      timer: null
    };
    pending.add(record);
    armPendingListeners();
    record.timer = window.setTimeout(function () { completePending(record); }, DEAD_DELAY_MS);
  }

  function rageState(target, x, y, time) {
    var state = rageStates.get(target);
    if (!state) {
      state = { clicks: [], lastRage: -Infinity };
      rageStates.set(target, state);
    }
    state.clicks = state.clicks.filter(function (click) {
      return time - click.time <= RAGE_WINDOW_MS && Math.hypot(click.x - x, click.y - y) <= RAGE_RADIUS_PX;
    });
    state.clicks.push({ time: time, x: x, y: y });
    if (state.clicks.length >= 3 && time - state.lastRage > RAGE_COOLDOWN_MS) {
      state.lastRage = time;
      return true;
    }
    return false;
  }

  function handleClick(event) {
    if (!active || stopped || !enabled()) return;
    if (!event || !event.isTrusted || event.button !== 0 || !(event.target instanceof Element)) return;
    if (event.target.closest && event.target.closest(EXCLUDED_SELECTOR)) return;
    if (!pageRoot || !pageRoot.isConnected) { pageChanged(); return; }
    var currentVersion = pageRoot.getAttribute('data-signals-heatmap-version');
    if (currentVersion !== pageVersion || window.location.pathname !== pagePath) {
      pageChanged();
      if (!active) return;
    }
    if (!pageRoot.contains(event.target)) return;
    var geo = geometry();
    if (!geo) return;
    if (pointCount >= MAX_POINTS) return;
    var marked = event.target.closest('[data-signal-heatmap-id]');
    var elementProperties = null;
    if (marked && pageRoot.contains(marked) && !(marked.closest && marked.closest(EXCLUDED_SELECTOR))) {
      var key = marked.getAttribute('data-signal-heatmap-id');
      if (key && KEY_PATTERN.test(key)) {
        var rect = marked.getBoundingClientRect();
        if (rect && rect.width > 0 && rect.height > 0) {
          var relativeX = (event.clientX - rect.left) / rect.width;
          var relativeY = (event.clientY - rect.top) / rect.height;
          if (Number.isFinite(relativeX) && Number.isFinite(relativeY)) {
            elementProperties = {
              element_key: key,
              element_x_bp: clamp(Math.round(relativeX * 10000), 0, 10000),
              element_y_bp: clamp(Math.round(relativeY * 10000), 0, 10000)
            };
          }
        }
      }
    }
    var documentX = clamp(event.clientX + geo.scroll_x, 0, geo.document_width);
    var documentY = clamp(event.clientY + geo.scroll_y, 0, geo.document_height);
    var properties = Object.assign(baseProperties(geo), {
      x_bp: clamp(Math.round(documentX / geo.document_width * 10000), 0, 10000),
      y_bp: clamp(Math.round(documentY / geo.document_height * 10000), 0, 10000),
      rage: rageState(marked || event.target, event.clientX, event.clientY, now()),
      dead: false
    }, elementProperties || {});
    pointCount++;
    schedulePoint(properties, event.target);
  }

  function onScroll() {
    if (!active || stopped || !enabled()) return;
    if (!pageRoot || !pageRoot.isConnected) { pageChanged(); return; }
    if (pageRoot.getAttribute('data-signals-heatmap-version') !== pageVersion || window.location.pathname !== pagePath) {
      pageChanged();
      return;
    }
    emitReach(false);
  }

  function onHidden() {
    if (!active || stopped) return;
    emitReach(true);
  }

  function onPageHide() {
    if (!active || stopped) return;
    flushPending(false);
    emitReach(true);
  }

  function pageChanged() {
    if (stopped) return false;
    emitStoredReach(true);
    flushPending(false);
    generation++;
    discardPending();
    resetState();
    if (!enabled()) return false;
    var info = resolvePage();
    if (!info) return false;
    return startView(info);
  }

  function stop() {
    stopped = true;
    generation++;
    discardPending();
    resetState();
  }

  function isActive() {
    return active && !stopped;
  }

  if (!stopped) {
    pageChanged();
  }

  return Object.freeze({
    handleClick: handleClick,
    onScroll: onScroll,
    onHidden: onHidden,
    onPageHide: onPageHide,
    pageChanged: pageChanged,
    stop: stop,
    isActive: isActive
  });
}
