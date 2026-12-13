export function createSignalsTransport(options) {
  var queue = [];
  var timer = null;
  var controller = null;
  var running = null;
  var inFlight = 0;
  var closed = false;
  var selected = [];
  function byteLength(value) { return encodeURIComponent(value).replace(/%[A-Fa-f0-9]{2}/g, 'x').length; }
  function notify() {
    if (typeof options.onQueueChanged === 'function') options.onQueueChanged(closed ? [] : JSON.parse(JSON.stringify(selected.concat(queue))));
  }
  if (Array.isArray(options.initialQueue)) {
    queue = options.initialQueue.slice(0, 200).filter(function (item) {
      return item && item.event && typeof item.event.event_name === 'string' && typeof item.event.idempotency_key === 'string' && item.event.idempotency_key.length <= 255 && item.event.consent_revision === options.consentRevision && !('consent_token' in item.event) && !('write_key' in item.event) && Number.isInteger(item.attempts) && item.attempts >= 0 && item.attempts < 6 && Number.isFinite(item.expiresAt) && item.expiresAt > options.now() && item.expiresAt <= options.now() + 300000 && byteLength(JSON.stringify(item.event)) <= 24000;
    });
  }
  var terminal = new Set(['pending', 'processed', 'discarded', 'quarantined', 'rejected']);

  function schedule(delay) {
    if (closed || timer !== null || running || !queue.length || (options.online && !options.online())) return;
    timer = options.schedule(function () {
      timer = null;
      flush();
    }, delay);
  }

  function envelope(items) {
    var token = typeof options.consentToken === 'function' ? options.consentToken() : null;
    return JSON.stringify({ write_key: options.writeKey, events: items.map(function (item) { return token ? Object.assign({}, item.event, { consent_token: token }) : item.event; }) });
  }

  function enqueue(data) {
    if (closed || !data || typeof data.event_name !== 'string') return false;
    var before = queue.length;
    queue = queue.filter(function (item) { return item.expiresAt > options.now() && item.attempts < 6; });
    if (before !== queue.length) notify();
    if (queue.length + inFlight >= 200) return false;
    var key = options.identifier();
    if (!key) return false;
    try {
      var event = JSON.parse(JSON.stringify(data));
      delete event.write_key;
      delete event.consent_token;
      event.consent_revision = options.consentRevision;
      event.idempotency_key = key;
      if (byteLength(JSON.stringify(event)) > 24000) return false;
      queue.push({ event: event, expiresAt: options.now() + 300000, attempts: 0 });
      notify();
      schedule(500);
      return true;
    } catch (error) {
      return false;
    }
  }

  function flush() {
    if (timer !== null) { options.cancel(timer); timer = null; }
    if (closed || running || (options.online && !options.online())) return running || Promise.resolve();
    queue = queue.filter(function (item) { return item.expiresAt > options.now() && item.attempts < 6; });
    if (!queue.length) { notify(); return Promise.resolve(); }
    selected = [];
    notify();
    while (queue.length && selected.length < 20) {
      if (byteLength(envelope(selected.concat(queue[0]))) > 60000) break;
      selected.push(queue.shift());
    }
    if (!selected.length) { queue.shift(); notify(); schedule(500); return Promise.resolve(); }
    selected.forEach(function (item) { item.attempts++; });
    inFlight = selected.length;
    notify();
    controller = new AbortController();
    var retry = selected;
    running = Promise.resolve().then(function () {
      if (closed) return null;
      return options.fetch(options.endpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: envelope(selected),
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
      selected = [];
      controller = null;
      running = null;
      if (closed) return;
      retry = retry.filter(function (item) { return item.expiresAt > options.now() && item.attempts < 6; });
      queue = retry.concat(queue);
      notify();
      var delay = retry.length ? Math.min(30000, 1000 * Math.pow(2, retry[0].attempts - 1)) : 500;
      schedule(delay);
    });
    return running;
  }

  function clear() {
    closed = true;
    queue = [];
    if (timer !== null) { options.cancel(timer); timer = null; }
    if (controller) controller.abort();
    notify();
  }

  notify();
  schedule(500);
  return Object.freeze({ enqueue: enqueue, flush: flush, clear: clear });
}
