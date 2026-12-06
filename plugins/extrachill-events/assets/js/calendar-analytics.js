(function () {
  const config = window.ecCalendarAnalytics;
  if (!config?.endpoint) {
    return;
  }

  const triggers = new Set([
    "search",
    "date_range",
    "scope",
    "taxonomy_filter",
    "clear",
    "pagination",
    "geo",
    "initial",
  ]);
  const searchTimers = new WeakMap();

  // Mirrors extrachill_analytics_normalize_calendar_search_term(); the server
  // re-normalizes authoritatively, this only keeps payloads small.
  function normalizeSearchTerm(term) {
    return Array.from(term.replace(/\s+/gu, " ").trim().toLowerCase())
      .slice(0, 100)
      .join("")
      .trim();
  }

  function send(eventData) {
    const data = JSON.stringify({
      input: {
        event_data: eventData,
        source_url: window.location.origin + window.location.pathname,
      },
    });
    if (
      navigator.sendBeacon?.(
        config.endpoint,
        new Blob([data], { type: "application/json" }),
      )
    ) {
      return;
    }
    fetch(config.endpoint, {
      method: "POST",
      body: data,
      headers: { "Content-Type": "application/json" },
      keepalive: true,
    }).catch(() => {});
  }

  function trackQuery(event) {
    const {
      trigger,
      query,
      archive,
      result_count: count,
      fallback_shown: fallbackShown,
      fallback_count: fallbackCount,
    } = event.detail || {};
    if (
      !triggers.has(trigger) ||
      !query ||
      typeof query !== "object" ||
      Array.isArray(query) ||
      !Number.isSafeInteger(count) ||
      count < 0
    ) {
      return;
    }

    const data = {
      trigger,
      scope: typeof query.scope === "string" ? query.scope : "",
      has_date_range: Boolean(query.date_start || query.date_end),
      result_count: count,
      route: config.route || "other",
    };
    // Optional empty-archive fallback fields (data-machine-events). result_count
    // stays the requested query's count; fallback_count is what was shown instead.
    if (typeof fallbackShown === "boolean") {
      data.fallback_shown = fallbackShown;
    }
    if (Number.isSafeInteger(fallbackCount) && fallbackCount >= 0) {
      data.fallback_count = fallbackCount;
    }
    const term = query.search_term ?? query.event_search;
    if (query.has_search !== false && typeof term === "string") {
      const normalized = normalizeSearchTerm(term);
      if (normalized) {
        data.search_term = normalized;
      }
    }
    if (query.tax_filter && typeof query.tax_filter === "object") {
      data.taxonomies = Object.fromEntries(
        Object.entries(query.tax_filter)
          .filter(
            ([taxonomy, ids]) =>
              /^[a-z0-9_-]{1,32}$/.test(taxonomy) && Array.isArray(ids),
          )
          .slice(0, 8)
          .map(([taxonomy, ids]) => [
            taxonomy,
            ids
              .map(Number)
              .filter((id) => Number.isSafeInteger(id) && id > 0)
              .slice(0, 25),
          ]),
      );
    }
    const archiveId = Number(archive?.term_id);
    if (
      typeof archive?.taxonomy === "string" &&
      Number.isSafeInteger(archiveId) &&
      archiveId > 0
    ) {
      data.archive_taxonomy = archive.taxonomy;
      data.archive_term = archiveId;
    }

    if (trigger !== "search") {
      send(data);
      return;
    }
    // Each calendar debounces independently; other controls send immediately.
    const calendar = event.target;
    clearTimeout(searchTimers.get(calendar));
    searchTimers.set(
      calendar,
      setTimeout(() => {
        searchTimers.delete(calendar);
        send(data);
      }, 500),
    );
  }

  // Data Machine #4076 may not be installed yet. Legacy detail-less events
  // are ignored, including when upstream reuses the content-updated signal.
  document.addEventListener("data-machine-calendar-query-changed", trackQuery);
  document.addEventListener(
    "data-machine-calendar-content-updated",
    trackQuery,
    true,
  );
})();
