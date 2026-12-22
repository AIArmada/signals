(function () {
  var script = document.currentScript;

  if (!script) {
    return;
  }

  var writeKey = script.dataset.writeKey;
  var consentRevision = script.dataset.consentRevision || null;
  var anonymousId = script.dataset.anonymousId || null;
  var sessionId = script.dataset.sessionId || null;
  var sessionStartedAt = script.dataset.sessionStartedAt || new Date().toISOString();

  if (!writeKey || !anonymousId || !sessionId) {
    console.warn('Signals tracker requires write key and identifiers.');
    return;
  }

  var batchEndpoint = script.dataset.batchEndpoint || null;
  var pageViewEvent = __SIGNALS_PAGE_VIEW_EVENT__;
  var transport = null;
  var activeContext = null;
  var activeSince = null;
  var scrollDepth = 0;
  var heatmapDepth = 0;
  var finalizePerformance = function () {};
  var engagement = null;
  var identifyEndpoint = script.dataset.identifyEndpoint || null;
  var geoEndpoint = script.dataset.geoEndpoint || null;
  var externalId = script.dataset.externalId || null;
  var enabled = true;
  var marketing = script.dataset.enableMarketing === 'true';
  var engagementEnabled = script.dataset.enableEngagement === 'true';
  var heatmapsEnabled = script.dataset.enableHeatmaps === 'true';
  var heartbeatTimer = null;
  var scrollListening = false;
  var scrollScheduled = false;
  var cachedHeatmapPage = null;
  var clickHandlers = [];
  var pageRegexes = new WeakMap();
  function stopHeartbeat() {
    if (heartbeatTimer !== null) {
      window.clearInterval(heartbeatTimer);
      heartbeatTimer = null;
    }
  }
  function startHeartbeat() {
    stopHeartbeat();
    if (!enabled || !engagementEnabled) return;
    heartbeatTimer = window.setInterval(function () {
      if (enabled && document.visibilityState === 'visible') flushActive();
    }, 15000);
  }
  window.addEventListener('signals:consent-withdrawn', function () {
    enabled = false;
    stopHeartbeat();
    detachScroll();
    if (transport) transport.clear();
    if (engagement) {
      engagement.stop();
      engagement = null;
    }
    activeContext = null;
    activeSince = null;
    consentRevision = null;
    externalId = null;
    anonymousId = null;
    sessionId = null;
    try {
      for (var i = sessionStorage.length - 1; i >= 0; i--) {
        var key = sessionStorage.key(i);
        if (key && key.indexOf('signals:') === 0) sessionStorage.removeItem(key);
      }
    } catch (error) {}
  });
  var enableGeolocation = script.dataset.enableGeolocation === 'true';
  var inlineTrackingEnabled = script.dataset.inlineTracking !== 'false';
  var interactionRules = (function () {
    if (!script.dataset.interactionRules) {
      return [];
    }

    try {
      var parsed = JSON.parse(script.dataset.interactionRules);

      return Array.isArray(parsed) ? parsed : [];
    } catch (error) {
      console.warn('Signals tracker could not parse data-interaction-rules.');
      return [];
    }
  }());
  var pageProperties = (function () {
    if (!script.dataset.pageProperties) {
      return null;
    }

    try {
      return JSON.parse(script.dataset.pageProperties);
    } catch (error) {
      console.warn('Signals tracker could not parse data-page-properties.');
      return null;
    }
  }());

  if (!batchEndpoint) {
    var batchUrl = new URL(script.src, window.location.href);
    batchUrl.pathname = batchUrl.pathname.replace(/__TRACKER_SCRIPT_PATTERN__$/, '/collect/browser-batch');
    batchUrl.search = '';
    batchUrl.hash = '';
    batchEndpoint = batchUrl.toString();
  }

  if (new URL(batchEndpoint, window.location.href).origin !== window.location.origin) {
    return;
  }

  __SIGNALS_TRANSPORT__
  __SIGNALS_PERFORMANCE__
  __SIGNALS_ENGAGEMENT__

  function createTransport() {
    return createSignalsTransport({
      writeKey: writeKey,
      consentRevision: consentRevision,
      endpoint: batchEndpoint,
      fetch: window.fetch.bind(window),
      now: Date.now,
      schedule: window.setTimeout.bind(window),
      cancel: window.clearTimeout.bind(window),
      onConsentDenied: function () { window.dispatchEvent(new Event('signals:consent-withdrawn')); },
      identifier: function () {
        if (!window.crypto || !window.crypto.getRandomValues) return null;
        var bytes = window.crypto.getRandomValues(new Uint8Array(16));
        return Array.from(bytes, function (byte) { return byte.toString(16).padStart(2, '0'); }).join('');
      }
    });
  }
  transport = createTransport();

  window.addEventListener('signals:consent-granted', function (event) {
    var detail = event && event.detail && typeof event.detail === 'object' ? event.detail : null;
    if (!detail) return;
    var nextRevision = typeof detail.consentRevision === 'string' && detail.consentRevision.length > 0 ? detail.consentRevision : null;
    var nextAnonymousId = detail.anonymousId === undefined ? anonymousId : detail.anonymousId;
    var nextSessionId = detail.sessionId === undefined ? sessionId : detail.sessionId;
    var nextSessionStartedAt = detail.sessionStartedAt === undefined ? sessionStartedAt : detail.sessionStartedAt;
    var nextExternalId = detail.externalId === undefined ? externalId : detail.externalId;
    if (!nextRevision || typeof nextAnonymousId !== 'string' || nextAnonymousId.length === 0 || typeof nextSessionId !== 'string' || nextSessionId.length === 0 || typeof nextSessionStartedAt !== 'string' || !Number.isFinite(Date.parse(nextSessionStartedAt)) || (nextExternalId !== null && typeof nextExternalId !== 'string')) return;
    if (typeof detail.enableMarketing === 'boolean') marketing = detail.enableMarketing;
    consentRevision = nextRevision;
    anonymousId = nextAnonymousId;
    sessionId = nextSessionId;
    sessionStartedAt = nextSessionStartedAt;
    externalId = nextExternalId;
    enabled = true;
    if (transport) transport.clear();
    transport = createTransport();
    if (engagement) {
      engagement.stop();
      engagement = null;
    }
    lastUrl = null;
    activeContext = null;
    activeSince = null;
    installEngagement();
    attachScroll();
    sendIdentify();
    sendPageView();
  });

  function track(data) {
    if (enabled) transport.enqueue(data);
  }

  if (!identifyEndpoint) {
    var u = new URL(script.src, window.location.href);
    u.pathname = u.pathname.replace(/__TRACKER_SCRIPT_PATTERN__$/, '/collect/identify');
    u.search = '';
    u.hash = '';
    identifyEndpoint = u.toString();
  }

  if (!geoEndpoint) {
    var geoUrl = new URL(script.src, window.location.href);
    geoUrl.pathname = geoUrl.pathname.replace(/__TRACKER_SCRIPT_PATTERN__$/, '/collect/geo');
    geoUrl.search = '';
    geoUrl.hash = '';
    geoEndpoint = geoUrl.toString();
  }

  var lastUrl = null;

  function payload() {
    var params = new URLSearchParams(window.location.search);
    var properties = pageProperties && typeof pageProperties === 'object'
      ? Object.assign({}, pageProperties)
      : {};

    return {
      write_key: writeKey,
      external_id: externalId,
      anonymous_id: anonymousId,
      session_identifier: sessionId,
      session_started_at: sessionStartedAt,
      occurred_at: new Date().toISOString(),
      path: window.location.pathname,
      url: window.location.origin + window.location.pathname,
      referrer: marketing && document.referrer ? new URL(document.referrer).origin : null,
      utm_source: marketing ? params.get('utm_source') : null,
      utm_medium: marketing ? params.get('utm_medium') : null,
      utm_campaign: marketing ? params.get('utm_campaign') : null,
      utm_content: marketing ? params.get('utm_content') : null,
      utm_term: marketing ? params.get('utm_term') : null,
      properties: Object.keys(properties).length > 0 ? properties : null
    };
  }

  function emit(endpointUrl, data) {
    if (!enabled || !endpointUrl || new URL(endpointUrl, window.location.href).origin !== window.location.origin) {
      return;
    }

    if (consentRevision) {
      data.consent_revision = consentRevision;
    } else {
      delete data.consent_revision;
    }
    var body = JSON.stringify(data);

    if (navigator.sendBeacon && navigator.sendBeacon(endpointUrl, new Blob([body], { type: 'application/json' }))) {
      return;
    }

    fetch(endpointUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json'
      },
      body: body,
      keepalive: true,
      credentials: 'same-origin'
    }).catch(function () {});
  }

  function sendIdentify() {
    if (!enabled || !identifyEndpoint || !externalId) {
      return;
    }

    var markerKey = 'signals:identified:' + writeKey + ':' + externalId;

    try {
      if (sessionStorage.getItem(markerKey) === anonymousId) return;
      sessionStorage.setItem(markerKey, anonymousId);
    } catch (error) {}

    emit(identifyEndpoint, {
      write_key: writeKey,
      external_id: externalId,
      anonymous_id: anonymousId,
      seen_at: new Date().toISOString(),
      url: window.location.origin + window.location.pathname
    });
  }

  function sendPageView() {
    if (!enabled || lastUrl === window.location.origin + window.location.pathname) {
      return;
    }

    flushActive();
    if (engagement) engagement.pageChanged();
    lastUrl = window.location.origin + window.location.pathname;
    resetScrollTracking();
    var event = payload();
    activeContext = currentTrackingContext();
    activeSince = document.visibilityState === 'visible' ? performance.now() : null;
    event.event_name = pageViewEvent;
    event.event_category = 'page_view';
    track(event);
  }

  function currentTrackingContext() {
    var params = new URLSearchParams(window.location.search);

    return {
      write_key: writeKey,
      external_id: externalId,
      anonymous_id: anonymousId,
      session_identifier: sessionId,
      session_started_at: sessionStartedAt,
      occurred_at: new Date().toISOString(),
      path: window.location.pathname,
      url: window.location.origin + window.location.pathname,
      referrer: marketing && document.referrer ? new URL(document.referrer).origin : null,
      utm_source: marketing ? params.get('utm_source') : null,
      utm_medium: marketing ? params.get('utm_medium') : null,
      utm_campaign: marketing ? params.get('utm_campaign') : null,
      utm_content: marketing ? params.get('utm_content') : null,
      utm_term: marketing ? params.get('utm_term') : null
    };
  }

  function normalizeText(value) {
    if (!value) {
      return null;
    }

    return String(value).replace(/\s+/g, ' ').trim() || null;
  }

  function eventProperties(rule, element, extraProperties) {
    var properties = pageProperties && typeof pageProperties === 'object'
      ? Object.assign({}, pageProperties)
      : {};

    properties.interaction_rule_id = rule.id || null;
    properties.interaction_rule_slug = rule.slug || null;
    properties.interaction_rule_name = rule.name || null;
    properties.interaction_trigger_type = rule.trigger_type || null;
    properties.interaction_selector = rule.selector || null;

    if (element && element.tagName) {
      properties.element_tag = String(element.tagName).toLowerCase();
      properties.element_id = element.id || null;
      properties.element_class = normalizeText(element.className);
      properties.element_href = element instanceof HTMLAnchorElement ? element.origin + element.pathname : null;
    }

    if (extraProperties && typeof extraProperties === 'object') {
      Object.keys(extraProperties).forEach(function (key) {
        properties[key] = extraProperties[key];
      });
    }

    return properties;
  }

  function compileRule(rule) {
    if (!rule || typeof rule !== 'object') {
      return;
    }

    var pattern = rule.page_pattern;

    if (!pattern) {
      pageRegexes.set(rule, null);
      return;
    }

    var escaped = String(pattern)
      .replace(/[.+^${}()|[\]\\]/g, '\\$&')
      .replace(/\*/g, '.*');

    try {
      pageRegexes.set(rule, new RegExp('^' + escaped + '$'));
    } catch (error) {
      pageRegexes.set(rule, false);
    }
  }

  function matchesPage(rule) {
    if (!rule || typeof rule !== 'object') {
      return false;
    }

    var regex = pageRegexes.get(rule);

    if (regex === undefined) {
      compileRule(rule);
      regex = pageRegexes.get(rule);
    }

    if (regex === null) {
      return true;
    }

    if (regex === false) {
      return false;
    }

    return regex.test(window.location.pathname);
  }

  function shouldTrackRule(rule) {
    return !!rule && !!rule.event_name && matchesPage(rule);
  }

  function shouldTrackOncePerSession(rule, marker) {
    var settings = rule.settings && typeof rule.settings === 'object' ? rule.settings : {};

    if (settings.once_per_session !== true) {
      return true;
    }

    var key = 'signals:rule:' + (rule.id || rule.slug || rule.event_name) + ':' + marker;

    try {
      if (sessionStorage.getItem(key) === '1') return false;
      sessionStorage.setItem(key, '1');
    } catch (error) {}

    return true;
  }

  function trackInteraction(rule, element, extraProperties) {
    if (!enabled || !shouldTrackRule(rule) || (element && element.closest && element.closest('[data-signal-private],[contenteditable],input[type="password"]'))) {
      return;
    }

    var marker = (extraProperties && extraProperties.action) || 'default';

    if (!shouldTrackOncePerSession(rule, marker)) {
      return;
    }

    var context = currentTrackingContext();

    track({
      write_key: context.write_key,
      event_name: rule.event_name,
      event_category: rule.event_category || 'engagement',
      external_id: context.external_id,
      anonymous_id: context.anonymous_id,
      session_identifier: context.session_identifier,
      session_started_at: context.session_started_at,
      occurred_at: context.occurred_at,
      path: context.path,
      url: context.url,
      referrer: context.referrer,
      utm_source: context.utm_source,
      utm_medium: context.utm_medium,
      utm_campaign: context.utm_campaign,
      utm_content: context.utm_content,
      utm_term: context.utm_term,
      properties: eventProperties(rule, element, extraProperties)
    });
  }

  function safeClosest(target, selector) {
    if (!target || !selector || typeof target.closest !== 'function') {
      return null;
    }

    try {
      return target.closest(selector);
    } catch (error) {
      return null;
    }
  }

  function addClickHandler(handler) {
    clickHandlers.push(handler);
  }

  function dispatchClick(event) {
    for (var i = 0; i < clickHandlers.length; i++) {
      clickHandlers[i](event);
    }
  }

  function installClickRules(rules) {
    if (!rules.length) {
      return;
    }

    addClickHandler(function (event) {
      if (!enabled) return;
      rules.forEach(function (rule) {
        if (!rule || !rule.event_name || !matchesPage(rule)) {
          return;
        }

        var matched = safeClosest(event.target, rule.selector || '');

        if (!matched) {
          return;
        }

        trackInteraction(rule, matched, {
          action: 'click'
        });
      });
    });
  }

  function expandedStateForAccordion(element) {
    if (!element) {
      return null;
    }

    var detailsHost = element.closest('details');

    if (detailsHost) {
      return detailsHost.open ? 'open' : 'closed';
    }

    var expanded = element.getAttribute('aria-expanded');

    if (expanded === 'true') {
      return 'open';
    }

    if (expanded === 'false') {
      return 'closed';
    }

    return null;
  }

  function installAccordionRules(rules) {
    if (!rules.length) {
      return;
    }

    addClickHandler(function (event) {
      if (!enabled) return;
      rules.forEach(function (rule) {
        if (!rule || !rule.event_name || !matchesPage(rule)) {
          return;
        }

        var matched = safeClosest(event.target, rule.selector || '');

        if (!matched) {
          return;
        }

        setTimeout(function () {
          trackInteraction(rule, matched, {
            action: 'accordion_toggle',
            accordion_state: expandedStateForAccordion(matched)
          });
        }, 0);
      });
    });
  }

  function installMediaRules(rules) {
    if (!rules.length) {
      return;
    }

    ['play', 'pause', 'ended'].forEach(function (eventName) {
      document.addEventListener(eventName, function (event) {
        rules.forEach(function (rule) {
          if (!rule || !rule.event_name || !matchesPage(rule)) {
            return;
          }

          var mediaElement = safeClosest(event.target, rule.selector || 'audio,video');

          if (!mediaElement) {
            return;
          }

          trackInteraction(rule, mediaElement, {
            action: eventName,
            media_current_time: typeof mediaElement.currentTime === 'number' ? mediaElement.currentTime : null,
            media_duration: typeof mediaElement.duration === 'number' && isFinite(mediaElement.duration) ? mediaElement.duration : null
          });
        });
      }, true);
    });
  }

  function installYoutubeRules(rules) {
    if (!rules.length) {
      return;
    }

    addClickHandler(function (event) {
      if (!enabled) return;
      rules.forEach(function (rule) {
        if (!rule || !rule.event_name || !matchesPage(rule)) {
          return;
        }

        var matched = safeClosest(event.target, rule.selector || '');

        if (!matched) {
          return;
        }

        trackInteraction(rule, matched, {
          action: 'youtube_click'
        });
      });
    });
  }

  function installInteractionTracking() {
    if (!Array.isArray(interactionRules) || !interactionRules.length || !batchEndpoint) {
      return;
    }

    interactionRules.forEach(compileRule);
    var clickRules = interactionRules.filter(function (rule) {
      return rule.trigger_type === 'click' && !!rule.selector;
    });
    var accordionRules = interactionRules.filter(function (rule) {
      return rule.trigger_type === 'accordion' && !!rule.selector;
    });
    var mediaRules = interactionRules.filter(function (rule) {
      return rule.trigger_type === 'media';
    });
    var youtubeRules = interactionRules.filter(function (rule) {
      return rule.trigger_type === 'youtube' && !!rule.selector;
    });

    installClickRules(clickRules);
    installAccordionRules(accordionRules);
    installMediaRules(mediaRules);
    installYoutubeRules(youtubeRules);
  }

  function handleNavigation() {
    setTimeout(function () {
      resetScrollTracking();
      sendPageView();
    }, 0);
  }

  var originalPushState = history.pushState;
  history.pushState = function () {
    originalPushState.apply(history, arguments);
    handleNavigation();
  };

  var originalReplaceState = history.replaceState;
  history.replaceState = function () {
    originalReplaceState.apply(history, arguments);
    handleNavigation();
  };

  window.addEventListener('popstate', handleNavigation);
  document.addEventListener('livewire:navigated', handleNavigation);

  function captureGeolocation() {
    if (!enabled || !enableGeolocation) {
      return;
    }

    if (!navigator.geolocation) {
      return;
    }

    var geoKey = 'signals:geo-captured:' + writeKey + ':' + sessionId;

    try { if (sessionStorage.getItem(geoKey) === '1') return; } catch (error) {}

    navigator.geolocation.getCurrentPosition(
      function (position) {
        if (!enabled) { return; }
        var data = {
          write_key: writeKey,
          session_identifier: sessionId,
          latitude: position.coords.latitude,
          longitude: position.coords.longitude,
          accuracy: position.coords.accuracy || null
        };
        if (consentRevision) {
          data.consent_revision = consentRevision;
        }
        var attempts = 0;
        function deliver() {
          if (!enabled || (data.consent_revision || null) !== (consentRevision || null) || ++attempts > 6 || new URL(geoEndpoint, location.href).origin !== location.origin) return;
          fetch(geoEndpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data), credentials: 'same-origin' }).then(function (response) {
            if (!enabled) return;
            if (response.ok) { try { sessionStorage.setItem(geoKey, '1'); } catch (error) {} }
            else if (response.status === 404 || response.status === 422 || response.status === 429 || response.status >= 500) setTimeout(deliver, Math.min(30000, 1000 * Math.pow(2, attempts - 1)));
          }).catch(function () { if (enabled) setTimeout(deliver, Math.min(30000, 1000 * Math.pow(2, attempts - 1))); });
        }
        deliver();
      },
      function () {},
      { timeout: 10000, maximumAge: 300000 }
    );
  }

  function browserPlatform() {
    var ua = navigator.userAgent.toLowerCase();

    if (ua.indexOf('ipad') !== -1) { return 'ipados'; }
    if (ua.indexOf('iphone') !== -1 || ua.indexOf('ipod') !== -1) { return 'ios'; }
    if (ua.indexOf('android') !== -1) { return 'android'; }
    if (ua.indexOf('macintosh') !== -1 || ua.indexOf('mac os') !== -1) { return 'macos'; }
    if (ua.indexOf('windows') !== -1) { return 'windows'; }
    if (ua.indexOf('linux') !== -1) { return 'linux'; }

    return 'web';
  }

  function browserFamily(platform) {
    return platform === 'ios' || platform === 'android' || platform === 'ipados' ? 'mobile'
      : platform === 'macos' || platform === 'windows' || platform === 'linux' ? 'desktop'
      : 'web';
  }

  function parseInlineProps(raw) {
    if (!raw) { return {}; }

    try {
      var parsed = JSON.parse(raw);

      return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
    } catch (error) {
      return {};
    }
  }

  function inlineLabel(element) {
    if (!element) { return null; }

    if (element.dataset.signalLabel) {
      return normalizeText(element.dataset.signalLabel);
    }

    return null;
  }

  function inlineEventPayload(name, category, element, extraProperties) {
    var platform = browserPlatform();
    var props = parseInlineProps(element.dataset.signalProps);
    var signalComponent = element.dataset.signalComponent
      || (element.closest && element.closest('[data-signal-component]') ? (element.closest('[data-signal-component]') || {}).dataset.signalComponent : null)
      || null;
    var signalControl = element.dataset.signalControl || element.name || element.id || null;
    var signalEntityType = element.dataset.signalEntityType || null;
    var signalEntityId = element.dataset.signalEntityId || null;

    props.surface = (pageProperties && pageProperties.surface) || 'public';
    props.page = window.location.pathname;
    props.client_origin = 'web';
    props.client_origin_source = 'browser_tracker';
    props.client_platform = platform;
    props.client_family = browserFamily(platform);
    props.client_transport = 'web';
    props.component = signalComponent;
    props.control = signalControl;
    props.label = inlineLabel(element);
    props.entity_type = signalEntityType;
    props.entity_id = signalEntityId;

    if (element instanceof HTMLAnchorElement) {
      props.href = element.origin + element.pathname;
    }

    if (extraProperties && typeof extraProperties === 'object') {
      Object.keys(extraProperties).forEach(function (k) {
        props[k] = extraProperties[k];
      });
    }

    var context = currentTrackingContext();

    return {
      write_key: context.write_key,
      event_name: name,
      event_category: category || name.split('.')[0] || 'ui',
      external_id: context.external_id,
      anonymous_id: context.anonymous_id,
      session_identifier: context.session_identifier,
      session_started_at: context.session_started_at,
      occurred_at: context.occurred_at,
      path: context.path,
      url: context.url,
      referrer: context.referrer,
      utm_source: context.utm_source,
      utm_medium: context.utm_medium,
      utm_campaign: context.utm_campaign,
      utm_content: context.utm_content,
      utm_term: context.utm_term,
      properties: props
    };
  }

  function installInlineAttributeTracking() {
    if (!inlineTrackingEnabled || !batchEndpoint) { return; }

    addClickHandler(function (event) {
      var trigger = event.target instanceof Element
        ? event.target.closest('[data-signal-event]')
        : null;

      if (!enabled || !trigger || trigger.matches('[disabled], [aria-disabled="true"]') || trigger.closest('[data-signal-private],[contenteditable],input[type="password"]')) {
        return;
      }

      track(inlineEventPayload(
        trigger.dataset.signalEvent,
        trigger.dataset.signalCategory || null,
        trigger
      ));
    });

    document.addEventListener('submit', function (event) {
      var form = event.target instanceof HTMLFormElement ? event.target : null;

      if (!enabled || !form || !form.dataset.signalSubmitEvent || form.closest('[data-signal-private]')) {
        return;
      }

      track(inlineEventPayload(
        form.dataset.signalSubmitEvent,
        form.dataset.signalCategory || null,
        form
      ));
    }, true);

    document.addEventListener('change', function (event) {
      var target = event.target instanceof HTMLElement ? event.target : null;

      if (!enabled || !target || target.closest('[data-signal-private],[contenteditable],input[type="password"]')) { return; }

      var trigger = target.closest ? target.closest('[data-signal-change-event]') : null;

      if (!trigger) { return; }

      track(inlineEventPayload(
        trigger.dataset.signalChangeEvent,
        trigger.dataset.signalCategory || null,
        trigger,
        {
          field_name: target.getAttribute('name') || target.id || null,
          field_type: target.getAttribute('type') || target.tagName.toLowerCase()
        }
      ));
    }, true);
  }

  function flushActive() {
    if (!enabled || !engagementEnabled || activeSince === null || !activeContext) return;
    var now = performance.now();
    var duration = Math.min(60000, Math.max(0, Math.floor(now - activeSince)));
    activeSince = now;
    if (duration < 1000) return;
    track(Object.assign({}, activeContext, {
      event_name: 'custom.engagement.active',
      event_category: 'engagement',
      occurred_at: new Date().toISOString(),
      active_duration_milliseconds: duration
    }));
  }

  function scrollTrackersComplete() {
    return (!engagementEnabled || scrollDepth >= 100) && (!heatmapsEnabled || heatmapDepth >= 100);
  }

  function scrollTrackerActive() {
    if (!enabled) return false;
    if (!engagementEnabled && !heatmapsEnabled) return false;
    return !scrollTrackersComplete();
  }

  function attachScroll() {
    if (scrollListening || !scrollTrackerActive()) return;
    scrollListening = true;
    window.addEventListener('scroll', onScroll, { passive: true });
  }

  function detachScroll() {
    if (!scrollListening) return;
    scrollListening = false;
    window.removeEventListener('scroll', onScroll, { passive: true });
  }

  function heatmapPageElement() {
    if (cachedHeatmapPage && cachedHeatmapPage.isConnected) return cachedHeatmapPage;
    cachedHeatmapPage = document.querySelector('[data-signals-heatmap-version]');
    return cachedHeatmapPage;
  }

  function resetScrollTracking() {
    scrollDepth = 0;
    heatmapDepth = 0;
    cachedHeatmapPage = null;
    attachScroll();
  }

  function onScroll() {
    if (scrollScheduled || !enabled) return;
    scrollScheduled = true;
    window.requestAnimationFrame(function () {
      scrollScheduled = false;
      if (!enabled) return;
      if (engagementEnabled && scrollDepth < 100) {
        var root = document.documentElement;
        if (root.scrollHeight > window.innerHeight) {
          var percent = Math.min(100, Math.floor((window.scrollY + window.innerHeight) * 100 / root.scrollHeight));
          [25, 50, 75, 100].forEach(function (threshold) {
            if (threshold > scrollDepth && percent >= threshold) {
              scrollDepth = threshold;
              track(Object.assign(currentTrackingContext(), {
                event_name: 'custom.engagement.scroll', event_category: 'engagement',
                properties: { depth_percent: threshold }
              }));
            }
          });
        }
      }
      if (heatmapsEnabled && heatmapDepth < 100) {
        var page = heatmapPageElement();
        if (page && !page.closest('[data-signal-private]')) {
          var version = page.dataset.signalsHeatmapVersion;
          if (/^[A-Za-z0-9._-]{1,64}$/.test(version || '')) {
            var bounds = page.getBoundingClientRect();
            if (bounds.height > window.innerHeight) {
              var depth = Math.max(0, Math.min(100, Math.floor((window.innerHeight - bounds.top) / bounds.height * 100)));
              [25, 50, 75, 100].forEach(function (threshold) {
                if (threshold > heatmapDepth && depth >= threshold) {
                  heatmapDepth = threshold;
                  track(Object.assign(currentTrackingContext(), {
                    event_name: 'custom.engagement.heatmap_scroll', event_category: 'engagement',
                    properties: { depth_percent: threshold, viewport_class: window.innerWidth < 768 ? 'mobile' : 'desktop', page_version: version }
                  }));
                }
              });
            }
          }
        }
      }
      if (scrollTrackersComplete()) detachScroll();
    });
  }

  function installEngagement() {
    if (!engagementEnabled) return;

    if (engagement) engagement.stop();
    engagement = createSignalsEngagement({
      enabled: function () { return enabled; },
      context: currentTrackingContext,
      emit: function (name, properties, context) {
        track(Object.assign({}, context || currentTrackingContext(), { event_name: name, event_category: 'engagement', occurred_at: new Date().toISOString(), properties: properties }));
      }
    });
    startHeartbeat();
    attachScroll();
  }

  function installHeatmaps() {
    if (!heatmapsEnabled) return;
    attachScroll();
    addClickHandler(function (event) {
      if (!enabled || !(event.target instanceof Element) || !event.isTrusted || event.button !== 0) return;
      if (event.target.closest('form,input,textarea,select,option,[contenteditable],[data-signal-private]')) return;
      var page = heatmapPageElement();
      if (!page || !page.contains(event.target)) return;
      var version = page.dataset.signalsHeatmapVersion;
      if (!/^[A-Za-z0-9._-]{1,64}$/.test(version || '') || window.innerWidth <= 0 || window.innerHeight <= 0) return;
      var x = Math.max(0, Math.min(9, Math.floor(event.clientX * 10 / window.innerWidth)));
      var y = Math.max(0, Math.min(9, Math.floor(event.clientY * 10 / window.innerHeight)));
      track(Object.assign(currentTrackingContext(), {
        event_name: 'custom.engagement.heatmap_click', event_category: 'engagement',
        properties: { heatmap_cell: y * 10 + x, viewport_class: window.innerWidth < 768 ? 'mobile' : 'desktop', page_version: version }
      }));
    });
  }

  function installPerformance() {
    if (script.dataset.enablePerformance !== 'true' || typeof performance === 'undefined') return;
    var reported = new Set();
    var release = /^[A-Za-z0-9._-]{1,64}$/.test(script.dataset.performanceRelease || '') ? script.dataset.performanceRelease : null;
    function releaseProperties(properties) {
      return release === null ? properties : Object.assign({}, properties, { release_version: release });
    }
    var context = currentTrackingContext();
    var metrics = createSignalsPerformance();
    var observers = [];
    var finished = false;

    function measure(name, value) {
      if (!enabled || reported.has(name) || !Number.isFinite(value) || value < 0 || value > 600000) return;
      reported.add(name);
      track(Object.assign({}, context, {
        occurred_at: new Date().toISOString(),
        event_name: 'custom.performance.metric', event_category: 'performance',
        properties: releaseProperties({ metric_name: name, metric_value: Math.round(value), metric_unit: name === 'CLS' ? 'cls_milli' : 'ms' })
      }));
    }
    var navigation = performance.getEntriesByType('navigation')[0];
    function navigationMetrics() {
      if (!navigation) return;
      if (navigation.responseStart > 0) measure('TTFB', navigation.responseStart - navigation.startTime);
      if (navigation.domContentLoadedEventEnd > 0) measure('DOM_CONTENT_LOADED', navigation.domContentLoadedEventEnd - navigation.startTime);
      if (navigation.loadEventEnd > 0) measure('LOAD', navigation.loadEventEnd - navigation.startTime);
    }
    navigationMetrics();
    window.addEventListener('load', function () { setTimeout(navigationMetrics, 0); }, { once: true });
    if (document.visibilityState === 'visible' && typeof PerformanceObserver === 'function') {
      ['paint', 'largest-contentful-paint', 'layout-shift', 'event'].forEach(function (type) {
        function read(entries) {
          if (!enabled || finished) return;
          if (type === 'paint') {
            entries.forEach(function (entry) {
              if (entry.name === 'first-contentful-paint') measure('FCP', entry.startTime);
            });
          } else {
            metrics.observe(type, entries);
          }
        }
        try {
          var observer = new PerformanceObserver(function (list) { read(list.getEntries()); });
          var options = { type: type, buffered: true };
          if (type === 'event') options.durationThreshold = 16;
          observer.observe(options);
          if (Array.isArray(PerformanceObserver.supportedEntryTypes) && PerformanceObserver.supportedEntryTypes.includes(type)) metrics.enable(type);
          observers.push({ observer: observer, read: read });
        } catch (error) {}
      });
    }
    finalizePerformance = function () {
      if (finished) return;
      observers.forEach(function (entry) {
        entry.read(entry.observer.takeRecords());
        entry.observer.disconnect();
      });
      finished = true;
      if (!enabled) return;
      navigationMetrics();
      var values = metrics.snapshot(performance.interactionCount);
      Object.keys(values).forEach(function (name) { measure(name, values[name]); });
    };
    window.addEventListener('signals:consent-withdrawn', finalizePerformance, { once: true });
    var errors = 0;
    ['error', 'unhandledrejection'].forEach(function (kind) {
      window.addEventListener(kind, function (event) {
        if (!enabled || errors >= 5) return;
        errors++;
        var category = kind === 'error' && event.target && event.target !== window ? 'resource_error' : kind;
        track(Object.assign(currentTrackingContext(), {
          event_name: 'custom.performance.error', event_category: 'error',
          properties: releaseProperties({ error_kind: category })
        }));
      }, true);
    });
  }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState !== 'visible') {
      finalizePerformance();
      flushActive();
      activeSince = null;
      if (enabled && transport) transport.flush(true);
    } else if (activeContext && activeSince === null) {
      activeSince = performance.now();
    }
  });

  window.addEventListener('pagehide', function () {
    if (engagement) engagement.abandon();
    finalizePerformance();
    flushActive();
    activeSince = null;
    if (enabled && transport) transport.flush(true);
  });

  window.addEventListener('pageshow', function (event) {
    if (!event.persisted || !enabled) return;
    activeSince = document.visibilityState === 'visible' ? performance.now() : null;
    attachScroll();
    if (lastUrl !== window.location.origin + window.location.pathname) {
      sendPageView();
    } else if (activeContext) {
      activeContext = currentTrackingContext();
    }
  });

  window.Signals = Object.freeze({
    formCompleted: function (key) { return engagement ? engagement.formCompleted(key) : false; },
    search: function (resultCount) { return engagement ? engagement.search(resultCount) : false; },
    track: function (name, properties) {
      if (!enabled || typeof name !== 'string' || name.length > 255) return false;
      return transport.enqueue(Object.assign(currentTrackingContext(), {
        event_name: name, event_category: 'custom', properties: properties || {}
      }));
    }
  });

  sendIdentify();
  sendPageView();
  installEngagement();
  installPerformance();
  installHeatmaps();
  installInteractionTracking();
  installInlineAttributeTracking();
  document.addEventListener('click', dispatchClick, true);
  setTimeout(captureGeolocation, 500);
})();
