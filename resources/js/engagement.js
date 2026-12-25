export function createSignalsEngagement(options) {
  var forms = new Map();
  var seen = new WeakSet();
  var observed = new WeakSet();
  var media = new WeakMap();
  var clickStates = new WeakMap();
  var observer = null;
  var mutations = null;
  var scanTimer = null;
  var pending = new Set();
  var pendingNodes = new Set();
  var fullScanPending = false;
  var revision = 0;
  var stopped = false;
  var observedCount = 0;
  var rawMaxTracked = Number(options.maxTrackedElements);
  var MAX_TRACKED = Number.isFinite(rawMaxTracked) ? Math.max(1, Math.min(1000, Math.floor(rawMaxTracked))) : 100;
  var impressionsEnabled = options.impressions !== false;
  var formsEnabled = options.forms !== false;
  var mediaEnabled = options.media !== false;
  var outboundAndDownloadsEnabled = options.outboundAndDownloads !== false;
  var frictionEnabled = options.friction !== false;
  var NON_FIELD_INPUT_TYPES = ['button', 'hidden', 'image', 'reset', 'submit'];
  var FORM_FIELD_ROLES = ['checkbox', 'combobox', 'listbox', 'option', 'radio', 'searchbox', 'slider', 'spinbutton', 'switch', 'textbox'];

  function active() { return !stopped && options.enabled(); }
  function privateElement(element) {
    return !element || !element.closest || !!element.closest('[data-signal-private],[contenteditable],input[type="password"]');
  }
  function marker(element, attribute) {
    var value = element && element.getAttribute(attribute);
    return typeof value === 'string' && /^[A-Za-z0-9._-]{1,64}$/.test(value) ? value : null;
  }
  function emit(name, properties, context) {
    if (active()) options.emit('custom.engagement.' + name, properties, context);
  }
  function pruneForms() {
    var stale = [];
    forms.forEach(function (record, form) {
      if (!form.isConnected) stale.push(form);
    });
    stale.forEach(function (form) { forms.delete(form); });
  }
  function start(form) {
    if (!formsEnabled) return;
    var key = marker(form, 'data-signal-form');
    if (!active() || privateElement(form) || !key || forms.has(form) || forms.size >= MAX_TRACKED) return;
    var context = options.context();
    forms.set(form, { key: key, context: context });
    emit('form_start', { interaction_key: key }, context);
  }
  function abandon() {
    pruneForms();
    forms.forEach(function (record) {
      emit('form_abandon', { interaction_key: record.key }, record.context);
    });
    forms.clear();
  }
  function submitted(event) {
    var form = event.target;
    if (!formsEnabled || !active() || !(form instanceof HTMLFormElement) || privateElement(form)) return;
    var key = marker(form, 'data-signal-form');
    if (!key) return;
    start(form);
    emit('form_submit', { interaction_key: key });
    forms.delete(form);
  }
  function formCompleted(key) {
    if (!formsEnabled || !active() || typeof key !== 'string' || !/^[A-Za-z0-9._-]{1,64}$/.test(key)) return false;
    forms.forEach(function (record, form) { if (record.key === key) forms.delete(form); });
    emit('form_complete', { interaction_key: key });
    return true;
  }
  function search(count) {
    if (!active() || !Number.isInteger(count) || count < 0 || count > 1000000) return false;
    emit('search', { result_count: count });
    if (count === 0) emit('search_empty', { result_count: 0 });
    return true;
  }
  function trackElement(element) {
    if (!active() || !observer || observedCount >= MAX_TRACKED) return;
    if (!element || element.nodeType !== 1 || observed.has(element) || seen.has(element)) return;
    if (privateElement(element) || !marker(element, 'data-signal-impression')) return;
    observed.add(element);
    observedCount++;
    observer.observe(element);
  }
  function inspectRoot(root) {
    if (!active() || !observer || !root) return;
    if (root.nodeType === 1) {
      if (root.matches && root.matches('[data-signal-impression]')) trackElement(root);
      if (observedCount >= MAX_TRACKED || !root.querySelectorAll) return;
      var elements = root.querySelectorAll('[data-signal-impression]');
      for (var i = 0; i < elements.length && observedCount < MAX_TRACKED; i++) trackElement(elements[i]);
    }
  }
  function scan() {
    if (!active() || !observer) return;
    var elements = document.querySelectorAll('[data-signal-impression]');
    for (var i = 0; i < elements.length && observedCount < MAX_TRACKED; i++) trackElement(elements[i]);
  }
  function scanPending() {
    if (!active() || !observer) return;
    var nodes = Array.from(pendingNodes);
    pendingNodes.clear();
    for (var i = 0; i < nodes.length && observedCount < MAX_TRACKED; i++) inspectRoot(nodes[i]);
  }
  function scheduleScan(full) {
    if (full === true) fullScanPending = true;
    if (scanTimer !== null || !active()) return;
    scanTimer = setTimeout(function () {
      scanTimer = null;
      var runFull = fullScanPending;
      fullScanPending = false;
      if (runFull) scan();
      else scanPending();
    }, 100);
  }
  function progress(event) {
    var element = event.target;
    if (!mediaEnabled || !element || media.get(element) === 100) return;
    if (!active() || !(element instanceof HTMLMediaElement) || privateElement(element)) return;
    var key = marker(element, 'data-signal-media');
    if (!key || !Number.isFinite(element.duration) || element.duration <= 0) return;
    var percent = Math.min(100, Math.floor(element.currentTime / element.duration * 100));
    var previous = media.get(element) || 0;
    [25, 50, 75, 100].forEach(function (threshold) {
      if (threshold > previous && percent >= threshold) {
        media.set(element, threshold);
        emit('media_progress', { interaction_key: key, depth_percent: threshold });
      }
    });
  }
  function click(event) {
    if (!active() || !event.isTrusted || event.button !== 0 || privateElement(event.target)) return;
    if (outboundAndDownloadsEnabled) {
      var anchor = event.target.closest('a[href]');
      if (anchor && !privateElement(anchor)) {
        try {
          var target = new URL(anchor.href, location.href);
          if (target.protocol === 'https:' || target.protocol === 'http:') {
            if (anchor.hasAttribute('download') || /\.(pdf|zip|csv|xlsx?|docx?|pptx?|mp[34]|wav)$/i.test(target.pathname)) emit('download', {});
            else if (target.origin !== location.origin && !(anchor.closest && anchor.closest('[data-signal-ignore-outbound]')) && !(typeof options.shouldSuppressOutbound === 'function' && options.shouldSuppressOutbound(event.target, anchor))) emit('outbound', {});
          }
        } catch (error) {}
      }
    }
    if (!frictionEnabled) return;
    var element = event.target.closest('[data-signal-friction]');
    var key = marker(element, 'data-signal-friction');
    if (!key || privateElement(element) || element.closest('form,input,textarea,select,button,a,[role="button"],[aria-disabled="true"],[disabled]')) return;
    var now = performance.now();
    var state = clickStates.get(element) || { times: [], lastRage: -Infinity };
    state.times = state.times.filter(function (time) { return now - time <= 1000; });
    state.times.push(now);
    if (state.times.length >= 3 && now - state.lastRage > 1000) {
      state.lastRage = now;
      emit('rage_click', { interaction_key: key });
    }
    clickStates.set(element, state);
    if (pending.size >= MAX_TRACKED) return;
    var generation = revision;
    var href = location.pathname;
    var context = options.context();
    var timer = setTimeout(function () {
      pending.delete(timer);
      if (generation === revision && href === location.pathname && element.isConnected && !privateElement(element)) emit('dead_click', { interaction_key: key }, context);
    }, 500);
    pending.add(timer);
  }
  function pageChanged() {
    abandon();
    revision++;
    pending.forEach(clearTimeout);
    pending.clear();
    pendingNodes.clear();
    fullScanPending = false;
    seen = new WeakSet();
    observed = new WeakSet();
    observedCount = 0;
    media = new WeakMap();
    clickStates = new WeakMap();
    if (observer) observer.disconnect();
    scheduleScan(true);
  }
  function stop() {
    stopped = true;
    forms.clear();
    pending.forEach(clearTimeout);
    pending.clear();
    pendingNodes.clear();
    if (scanTimer !== null) clearTimeout(scanTimer);
    if (observer) observer.disconnect();
    if (mutations) mutations.disconnect();
    if (formsEnabled) {
      document.removeEventListener('focusin', focus, true);
      document.removeEventListener('submit', submitted, true);
    }
    if (outboundAndDownloadsEnabled || frictionEnabled) {
      document.removeEventListener('click', click, true);
    }
    if (mediaEnabled) {
      document.removeEventListener('timeupdate', progress, true);
      document.removeEventListener('ended', progress, true);
    }
  }
  function disabledElement(element) {
    return !!(
      element.disabled === true ||
      (element.hasAttribute && element.hasAttribute('disabled')) ||
      (element.getAttribute && element.getAttribute('aria-disabled') === 'true') ||
      (element.closest && element.closest('[aria-disabled="true"]')) ||
      (element.matches && element.matches(':disabled'))
    );
  }
  function formField(element) {
    if (!element || element.nodeType !== 1 || !element.tagName || disabledElement(element)) return null;
    var tag = String(element.tagName).toLowerCase();
    if (tag === 'input') {
      var type = String((element.getAttribute ? element.getAttribute('type') : '') || 'text').trim().toLowerCase();
      return NON_FIELD_INPUT_TYPES.indexOf(type) === -1 ? element : null;
    }
    if (tag === 'select' || tag === 'textarea') return element;
    if (tag === 'option') {
      var select = element.closest && element.closest('select');
      return select && !disabledElement(select) ? select : null;
    }
    var role = String((element.getAttribute ? element.getAttribute('role') : '') || '').trim().toLowerCase();
    if (!role) return null;
    var roles = role.split(/\s+/);
    for (var i = 0; i < roles.length; i++) {
      if (FORM_FIELD_ROLES.indexOf(roles[i]) !== -1) return element;
    }
    return null;
  }
  function formForField(field) {
    if (typeof HTMLFormElement === 'function' && field.form instanceof HTMLFormElement) {
      return marker(field.form, 'data-signal-form') ? field.form : null;
    }
    if (field.hasAttribute && field.hasAttribute('form')) return null;
    return field.closest ? field.closest('form[data-signal-form]') : null;
  }
  function focus(event) {
    if (!formsEnabled || !active() || privateElement(event.target)) return;
    var field = formField(event.target);
    if (!field) return;
    var form = formForField(field);
    if (form) start(form);
  }
  if (impressionsEnabled && typeof IntersectionObserver === 'function') {
    observer = new IntersectionObserver(function (entries) {
      entries.forEach(function (entry) {
        var element = entry.target;
        var key = marker(element, 'data-signal-impression');
        if (!active() || !entry.isIntersecting || entry.intersectionRatio < 0.5 || seen.has(element) || privateElement(element) || !key) return;
        seen.add(element);
        observer.unobserve(element);
        emit('impression', { interaction_key: key });
      });
    }, { threshold: 0.5 });
  }
  if ((impressionsEnabled || formsEnabled || frictionEnabled) && typeof MutationObserver === 'function') {
    mutations = new MutationObserver(function (records) {
      revision++;
      var queued = false;
      for (var i = 0; i < records.length; i++) {
        var record = records[i];
        if (record.type === 'childList') {
          if (formsEnabled && record.removedNodes && record.removedNodes.length > 0) pruneForms();
          if (impressionsEnabled && record.addedNodes && record.addedNodes.length > 0) {
            for (var j = 0; j < record.addedNodes.length; j++) {
              var added = record.addedNodes[j];
              if (added && added.nodeType === 1 && pendingNodes.size < MAX_TRACKED) {
                pendingNodes.add(added);
                queued = true;
              }
            }
          }
        } else if (impressionsEnabled && record.type === 'attributes') {
          var target = record.target;
          if (target && target.nodeType === 1 && pendingNodes.size < MAX_TRACKED) {
            pendingNodes.add(target);
            queued = true;
          }
        }
      }
      if (queued) scheduleScan(false);
    });
    mutations.observe(document.documentElement, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-signal-impression', 'data-signal-private', 'aria-expanded', 'hidden'] });
  }
  if (formsEnabled) {
    document.addEventListener('focusin', focus, true);
    document.addEventListener('submit', submitted, true);
  }
  if (outboundAndDownloadsEnabled || frictionEnabled) {
    document.addEventListener('click', click, true);
  }
  if (mediaEnabled) {
    document.addEventListener('timeupdate', progress, true);
    document.addEventListener('ended', progress, true);
  }
  if (impressionsEnabled) scan();
  return Object.freeze({ pageChanged: pageChanged, abandon: abandon, stop: stop, formCompleted: formCompleted, search: search });
}
