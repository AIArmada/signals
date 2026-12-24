export function createSignalsTransport(options) {
  var queue = [];
  var timer = null;
  var controller = null;
  var running = null;
  var inFlight = 0;
  var closed = false;
  var selected = [];
  var itemBytes = new WeakMap();
  var encoder = typeof TextEncoder === 'function' ? new TextEncoder() : null;
  var writeKeyJson = JSON.stringify(options.writeKey);
  var cachedToken = undefined;
  var cachedTokenOverhead = 0;
  var rawFlushInterval = Number(options.flushIntervalMs);
  var flushIntervalMs = Number.isFinite(rawFlushInterval) ? Math.max(500, Math.min(30000, Math.floor(rawFlushInterval))) : 5000;
  var rawMaxBatchSize = Number(options.maxBatchSize);
  var maxBatchSize = Number.isFinite(rawMaxBatchSize) ? Math.max(1, Math.min(100, Math.floor(rawMaxBatchSize))) : 50;
  var samplingRates = (function () {
    if (!Array.isArray(options.samplingRates)) return null;
    var entries = [];
    options.samplingRates.forEach(function (entry) {
      if (Array.isArray(entry) && typeof entry[0] === 'string' && entry[0] && Number.isFinite(Number(entry[1]))) {
        entries.push([entry[0], Math.max(0, Math.min(1, Number(entry[1])))]);
      }
    });
    entries.sort(function (a, b) { return b[0].length - a[0].length; });
    return entries.length ? entries : null;
  }());
  function fnv1a32(value) {
    var hash = 0x811c9dc5;
    for (var i = 0; i < value.length; i++) {
      hash ^= value.charCodeAt(i);
      hash = Math.imul(hash, 0x01000193);
    }
    return hash >>> 0;
  }
  function matchesSamplingPrefix(eventName, prefix) {
    return eventName === prefix || eventName.indexOf(prefix + '.') === 0;
  }
  function shouldSampleEvent(data) {
    if (!samplingRates || !data || typeof data.event_name !== 'string') return true;
    for (var i = 0; i < samplingRates.length; i++) {
      var prefix = samplingRates[i][0];
      var rate = samplingRates[i][1];
      if (!matchesSamplingPrefix(data.event_name, prefix)) continue;
      if (rate >= 1) return true;
      if (rate <= 0) return false;
      var identity = '';
      try {
        identity = typeof options.samplingIdentity === 'function' ? String(options.samplingIdentity() || '') : '';
      } catch (error) {
        identity = '';
      }
      return fnv1a32(identity + ':' + prefix) / 4294967296 < rate;
    }
    return true;
  }
  var terminal = new Set(['pending', 'processed', 'discarded', 'quarantined', 'rejected']);
  function byteLength(value) {
    if (encoder) return encoder.encode(value).length;
    return encodeURIComponent(value).replace(/%[A-Fa-f0-9]{2}/g, 'x').length;
  }
  function baseBytes() {
    return byteLength('{"write_key":' + writeKeyJson + ',"events":[]}');
  }
  function tokenOverhead(token) {
    if (!token) return 0;
    if (token === cachedToken) return cachedTokenOverhead;
    cachedToken = token;
    cachedTokenOverhead = byteLength(JSON.stringify({ consent_token: token })) - 1;
    return cachedTokenOverhead;
  }
  function currentToken() {
    return typeof options.consentToken === 'function' ? options.consentToken() : null;
  }
  function snapshotItem(item) {
    return { event: item.event, expiresAt: item.expiresAt, attempts: item.attempts };
  }
  function emitMutation(mutation) {
    if (typeof options.onQueueMutation === 'function') options.onQueueMutation(mutation);
  }
  function measureItem(item) {
    var bytes = itemBytes.get(item);
    if (bytes === undefined) {
      bytes = byteLength(JSON.stringify(item.event));
      itemBytes.set(item, bytes);
    }
    return bytes;
  }
  function itemKey(item) {
    return item.event.idempotency_key;
  }
  function notify() {
    if (typeof options.onQueueChanged === 'function') options.onQueueChanged(closed ? [] : JSON.parse(JSON.stringify(selected.concat(queue))));
  }
  if (Array.isArray(options.initialQueue)) {
    var initialNow = options.now();
    var expectedRevision = options.consentRevision || null;
    options.initialQueue.slice(0, 200).forEach(function (item) {
      var itemRevision = item && item.event && item.event.consent_revision !== undefined ? item.event.consent_revision : null;
      if (!item || !item.event || typeof item.event.event_name !== 'string' || typeof item.event.idempotency_key !== 'string' || item.event.idempotency_key.length > 255 || itemRevision !== expectedRevision || ('consent_token' in item.event) || ('write_key' in item.event) || !Number.isInteger(item.attempts) || item.attempts < 0 || item.attempts >= 6 || !Number.isFinite(item.expiresAt) || item.expiresAt <= initialNow || item.expiresAt > initialNow + 300000) return;
      var bytes;
      try {
        bytes = byteLength(JSON.stringify(item.event));
      } catch (error) {
        return;
      }
      if (bytes > 24000) return;
      var entry = { event: item.event, expiresAt: item.expiresAt, attempts: item.attempts };
      itemBytes.set(entry, bytes);
      queue.push(entry);
    });
  }

  function schedule(delay) {
    if (closed || timer !== null || running || !queue.length || (options.online && !options.online())) return;
    timer = options.schedule(function () {
      timer = null;
      flush();
    }, delay);
  }

  function envelope(items, token) {
    return JSON.stringify({
      write_key: options.writeKey,
      events: items.map(function (item) {
        return token ? Object.assign({}, item.event, { consent_token: token }) : item.event;
      })
    });
  }

  function pruneQueue() {
    var now = options.now();
    var removed = [];
    queue = queue.filter(function (item) {
      if (item.expiresAt > now && item.attempts < 6) return true;
      removed.push(itemKey(item));
      return false;
    });
    if (removed.length) emitMutation({ type: 'remove', keys: removed });
    return removed.length > 0;
  }

  function takeBatch(tokenBytes, base) {
    var batch = [];
    var bytes = base;
    while (queue.length && batch.length < maxBatchSize) {
      var candidate = queue[0];
      var size = measureItem(candidate);
      var addition = size + tokenBytes + (batch.length ? 1 : 0);
      if (bytes + addition > 60000) break;
      bytes += addition;
      batch.push(queue.shift());
    }
    return batch;
  }

  function enqueue(data) {
    if (closed || !data || typeof data.event_name !== 'string') return false;
    if (!shouldSampleEvent(data)) return false;
    var pruned = pruneQueue();
    if (queue.length + inFlight >= 200) {
      if (pruned) notify();
      return false;
    }
    var key = options.identifier();
    if (!key) {
      if (pruned) notify();
      return false;
    }
    try {
      var event = JSON.parse(JSON.stringify(data));
      delete event.write_key;
      delete event.consent_token;
      if (options.consentRevision) {
        event.consent_revision = options.consentRevision;
      } else {
        delete event.consent_revision;
      }
      event.idempotency_key = key;
      var bytes = byteLength(JSON.stringify(event));
      if (bytes > 24000) {
        if (pruned) notify();
        return false;
      }
      var item = { event: event, expiresAt: options.now() + 300000, attempts: 0 };
      itemBytes.set(item, bytes);
      queue.push(item);
      emitMutation({ type: 'add', item: snapshotItem(item) });
      notify();
      schedule(flushIntervalMs);
      return true;
    } catch (error) {
      if (pruned) notify();
      return false;
    }
  }

  function requeue(items) {
    if (closed) return;
    var now = options.now();
    var removed = new Set();
    var keep = items.filter(function (item) {
      if (item.expiresAt > now && item.attempts < 6) return true;
      removed.add(itemKey(item));
      return false;
    });
    if (removed.size) emitMutation({ type: 'remove', keys: Array.from(removed) });
    if (keep.length) queue = keep.concat(queue);
    notify();
    schedule(flushIntervalMs);
  }

  function drainUrgent() {
    var token = currentToken();
    var overhead = tokenOverhead(token);
    var base = baseBytes();
    var batches = [];
    while (queue.length) {
      var batch = takeBatch(overhead, base);
      if (!batch.length) {
        var dropped = queue.shift();
        if (dropped) emitMutation({ type: 'remove', keys: [itemKey(dropped)] });
        continue;
      }
      batch.forEach(function (item) { item.attempts++; });
      emitMutation({ type: 'update', items: batch.map(snapshotItem) });
      batches.push(batch);
    }
    if (!batches.length) {
      notify();
      return Promise.resolve();
    }
    notify();
    function acknowledge(batch, statuses) {
      var removed = new Set();
      var keep = [];
      batch.forEach(function (item, index) {
        if (statuses.has(index)) removed.add(itemKey(item));
        else keep.push(item);
      });
      if (removed.size) emitMutation({ type: 'remove', keys: Array.from(removed) });
      if (keep.length) requeue(keep);
    }
    var pending = batches.map(function (batch) {
      return Promise.resolve().then(function () {
        if (closed) return null;
        return options.fetch(options.endpoint, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: envelope(batch, token),
          credentials: 'same-origin',
          redirect: 'error',
          keepalive: true
        });
      }).then(function (response) {
        if (!response || closed) return;
        if (response.status === 401 || response.status === 403) {
          clear();
          if (typeof options.onConsentDenied === 'function') options.onConsentDenied();
          return;
        }
        if (!response.ok) {
          if (response.status >= 400 && response.status < 500 && response.status !== 429) {
            emitMutation({ type: 'remove', keys: batch.map(itemKey) });
            return;
          }
          requeue(batch);
          return;
        }
        return response.json().then(function (data) {
          if (!data || !Array.isArray(data.receipts)) {
            requeue(batch);
            return;
          }
          var statuses = new Map();
          data.receipts.forEach(function (receipt) {
            if (receipt && Number.isInteger(receipt.index) && receipt.index >= 0 && receipt.index < batch.length && terminal.has(receipt.status)) {
              statuses.set(receipt.index, receipt);
            }
          });
          if (Array.from(statuses.values()).some(function (receipt) { return receipt.code === 'consent_denied'; })) {
            clear();
            if (typeof options.onConsentDenied === 'function') options.onConsentDenied();
            return;
          }
          acknowledge(batch, statuses);
        });
      }).catch(function () {
        requeue(batch);
      });
    });
    return Promise.all(pending).then(function () {});
  }

  function flush(urgent) {
    if (timer !== null) {
      options.cancel(timer);
      timer = null;
    }
    if (closed || (options.online && !options.online())) return running || Promise.resolve();
    if (urgent === true) {
      pruneQueue();
      return drainUrgent();
    }
    if (running) return running;
    pruneQueue();
    if (!queue.length) {
      notify();
      return Promise.resolve();
    }
    var token = currentToken();
    var overhead = tokenOverhead(token);
    var base = baseBytes();
    selected = takeBatch(overhead, base);
    if (!selected.length) {
      var dropped = queue.shift();
      if (dropped) emitMutation({ type: 'remove', keys: [itemKey(dropped)] });
      notify();
      schedule(flushIntervalMs);
      return Promise.resolve();
    }
    selected.forEach(function (item) { item.attempts++; });
    emitMutation({ type: 'update', items: selected.map(snapshotItem) });
    inFlight = selected.length;
    notify();
    controller = new AbortController();
    var retry = selected;
    running = Promise.resolve().then(function () {
      if (closed) return null;
      return options.fetch(options.endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: envelope(selected, token),
        credentials: 'same-origin',
        redirect: 'error',
        keepalive: true,
        signal: controller.signal
      });
    }).then(function (response) {
      if (!response || closed) return;
      if (response.status === 401 || response.status === 403) {
        clear();
        if (typeof options.onConsentDenied === 'function') options.onConsentDenied();
        return;
      }
      if (!response.ok) {
        if (response.status >= 400 && response.status < 500 && response.status !== 429) retry = [];
        return;
      }
      return response.json().then(function (data) {
        if (!data || !Array.isArray(data.receipts)) return;
        var statuses = new Map();
        data.receipts.forEach(function (receipt) {
          if (receipt && Number.isInteger(receipt.index) && receipt.index >= 0 && receipt.index < selected.length && terminal.has(receipt.status)) {
            statuses.set(receipt.index, receipt);
          }
        });
        if (Array.from(statuses.values()).some(function (receipt) { return receipt.code === 'consent_denied'; })) {
          clear();
          if (typeof options.onConsentDenied === 'function') options.onConsentDenied();
          retry = [];
          return;
        }
        retry = selected.filter(function (item, index) { return !statuses.has(index); });
      });
    }).catch(function () {}).finally(function () {
      inFlight = 0;
      var settled = selected;
      selected = [];
      controller = null;
      running = null;
      if (closed) return;
      var now = options.now();
      var removed = new Set();
      retry = retry.filter(function (item) {
        if (item.expiresAt > now && item.attempts < 6) return true;
        removed.add(itemKey(item));
        return false;
      });
      settled.forEach(function (item) {
        if (retry.indexOf(item) === -1) removed.add(itemKey(item));
      });
      if (removed.size) emitMutation({ type: 'remove', keys: Array.from(removed) });
      queue = retry.concat(queue);
      notify();
      var delay = retry.length ? Math.min(30000, 1000 * Math.pow(2, retry[0].attempts - 1)) : flushIntervalMs;
      schedule(delay);
    });
    return running;
  }

  function clear() {
    closed = true;
    queue = [];
    if (timer !== null) {
      options.cancel(timer);
      timer = null;
    }
    if (controller) controller.abort();
    emitMutation({ type: 'clear' });
    notify();
  }

  notify();
  schedule(flushIntervalMs);
  return Object.freeze({ enqueue: enqueue, flush: flush, clear: clear });
}
