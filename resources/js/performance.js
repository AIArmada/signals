export function createSignalsPerformance() {
  var lcp = null;
  var cls = null;
  var shiftStart = null;
  var shiftLast = null;
  var shiftSum = 0;
  var slowest = new Map();

  function enable(type) {
    if (type === 'layout-shift' && cls === null) cls = 0;
  }

  function observe(type, entries) {
    entries.forEach(function (entry) {
      if (type === 'largest-contentful-paint' && Number.isFinite(entry.startTime) && entry.startTime >= 0) {
        lcp = Math.max(lcp || 0, entry.startTime);
      } else if (type === 'layout-shift' && !entry.hadRecentInput && Number.isFinite(entry.value) && entry.value >= 0 && Number.isFinite(entry.startTime)) {
        if (shiftStart === null || entry.startTime - shiftLast >= 1000 || entry.startTime - shiftStart >= 5000) {
          shiftStart = entry.startTime;
          shiftSum = 0;
        }
        shiftLast = entry.startTime;
        shiftSum += entry.value;
        cls = Math.max(cls || 0, shiftSum);
      } else if (type === 'event' && entry.interactionId > 0 && Number.isFinite(entry.duration) && entry.duration >= 0) {
        slowest.set(entry.interactionId, Math.max(slowest.get(entry.interactionId) || 0, entry.duration));
        if (slowest.size > 10) {
          var shortest = Array.from(slowest.entries()).sort(function (a, b) { return a[1] - b[1]; })[0];
          slowest.delete(shortest[0]);
        }
      }
    });
  }

  function snapshot(interactions) {
    var result = {};
    if (lcp !== null) result.LCP = lcp;
    if (cls !== null) result.CLS = cls * 1000;
    if (Number.isSafeInteger(interactions) && interactions > 0 && slowest.size) {
      var durations = Array.from(slowest.values()).sort(function (a, b) { return b - a; });
      var rank = Math.floor(interactions / 50);
      if (rank < durations.length) result.INP = durations[rank];
    }
    return result;
  }

  return Object.freeze({ enable: enable, observe: observe, snapshot: snapshot });
}
