(function () {
  "use strict";

  const els = {
    tunnelBadge: document.getElementById("tunnelBadge"),
    autoRefresh: document.getElementById("autoRefresh"),
    clearLogsBtn: document.getElementById("clearLogsBtn"),
    kpiVisitors: document.getElementById("kpiVisitors"),
    kpiGps: document.getElementById("kpiGps"),
    kpiIps: document.getElementById("kpiIps"),
    kpiCountries: document.getElementById("kpiCountries"),
    kpiEvents: document.getElementById("kpiEvents"),
    countriesList: document.getElementById("countriesList"),
    ispsList: document.getElementById("ispsList"),
    searchInput: document.getElementById("searchInput"),
    sessionsBody: document.getElementById("sessionsBody"),
    sessionDrawer: document.getElementById("sessionDrawer"),
    drawerTitle: document.getElementById("drawerTitle"),
    drawerContent: document.getElementById("drawerContent"),
    closeDrawerBtn: document.getElementById("closeDrawerBtn"),
    activePageBadge: document.getElementById("activePageBadge"),
    dropZone: document.getElementById("dropZone"),
    pageFileInput: document.getElementById("pageFileInput"),
    browsePageBtn: document.getElementById("browsePageBtn"),
    pagesList: document.getElementById("pagesList"),
    toast: document.getElementById("toast"),
    trackingBadge: document.getElementById("trackingBadge"),
    servicePortInput: document.getElementById("servicePortInput"),
    toggleServiceBtn: document.getElementById("toggleServiceBtn"),
    serviceStatusText: document.getElementById("serviceStatusText"),
    toggleTunnelBtn: document.getElementById("toggleTunnelBtn"),
    tunnelProviderSelect: document.getElementById("tunnelProviderSelect"),
    dnsVerifiedBadge: document.getElementById("dnsVerifiedBadge"),
    shortenLinkBtn: document.getElementById("shortenLinkBtn"),
    copyLinkBtn: document.getElementById("copyLinkBtn"),
    openLinkBtn: document.getElementById("openLinkBtn"),
    stepServiceCard: document.getElementById("stepServiceCard"),
    stepTunnelCard: document.getElementById("stepTunnelCard"),
    stepTrackingCard: document.getElementById("stepTrackingCard"),
    activeUrlInput: document.getElementById("activeUrlInput"),
    toggleTrackingBtn: document.getElementById("toggleTrackingBtn"),
    trackingStatusText: document.getElementById("trackingStatusText"),
    sidebarSetupDot: document.getElementById("sidebarSetupDot"),
    firstTimeSetupModal: document.getElementById("firstTimeSetupModal"),
    firstTimeSetupMsg: document.getElementById("firstTimeSetupMsg"),
    dismissSetupModalBtn: document.getElementById("dismissSetupModalBtn"),
    appLogSourceSelect: document.getElementById("appLogSourceSelect"),
    clearAppLogsBtn: document.getElementById("clearAppLogsBtn"),
    appLogHighlights: document.getElementById("appLogHighlights"),
    appLogHighlightList: document.getElementById("appLogHighlightList"),
    appLogContainer: document.getElementById("appLogContainer"),
  };

  let latestData = null;
  let controlState = null;

  function showToast(msg) {
    els.toast.textContent = msg;
    els.toast.classList.remove("hidden");
    setTimeout(() => els.toast.classList.add("hidden"), 3000);
  }

  function renderBreakdown(container, mapObj, emptyText) {
    container.textContent = "";
    const entries = Object.entries(mapObj || {});
    if (entries.length === 0) {
      const p = document.createElement("p");
      p.className = "empty";
      p.textContent = emptyText;
      container.appendChild(p);
      return;
    }
    for (const [label, count] of entries.slice(0, 8)) {
      const row = document.createElement("div");
      row.className = "breakdown-row";
      const nameSpan = document.createElement("span");
      nameSpan.textContent = label;
      const countStrong = document.createElement("strong");
      countStrong.textContent = String(count);
      row.appendChild(nameSpan);
      row.appendChild(countStrong);
      container.appendChild(row);
    }
  }

  function statusBadge(status) {
    const span = document.createElement("span");
    span.className = "badge " + (status === "granted" ? "badge-green" : status === "denied" ? "badge-red" : "badge-amber");
    span.textContent = status || "pending";
    return span;
  }

  function openDrawer(session) {
    els.drawerTitle.textContent = `Session ${session.visitor_id}`;
    els.drawerContent.textContent = "";

    const sections = [
      { title: "Device & Browser", value: JSON.stringify(session.device || { user_agent: session.user_agent }, null, 2) },
      { title: "GeoIP & Network", value: JSON.stringify(session.geoip || {}, null, 2) },
      { title: "GPS History", value: JSON.stringify(session.gps_history || [], null, 2) },
      { title: "Raw Event Timeline", value: (session.events || []).map((e) => `[${e.ts}] (${e.event})\n${e.text}`).join("\n---\n") },
    ];

    for (const sec of sections) {
      const box = document.createElement("div");
      box.className = "detail-box";
      const h3 = document.createElement("h3");
      h3.textContent = sec.title;
      const pre = document.createElement("pre");
      pre.textContent = sec.value || "(empty)";
      box.appendChild(h3);
      box.appendChild(pre);
      els.drawerContent.appendChild(box);
    }

    els.sessionDrawer.classList.remove("hidden");
  }

  function renderSessions() {
    if (!latestData) return;
    const q = (els.searchInput.value || "").trim().toLowerCase();
    const sessions = (latestData.sessions || []).filter((s) => {
      if (!q) return true;
      const hay = [
        s.visitor_id,
        s.ip,
        s.user_agent,
        s.geoip?.country,
        s.geoip?.city,
        s.geoip?.isp,
      ].join(" ").toLowerCase();
      return hay.includes(q);
    });

    els.sessionsBody.textContent = "";
    if (sessions.length === 0) {
      const tr = document.createElement("tr");
      const td = document.createElement("td");
      td.colSpan = 8;
      td.className = "empty";
      td.textContent = "No matching visitor sessions.";
      tr.appendChild(td);
      els.sessionsBody.appendChild(tr);
      return;
    }

    for (const s of sessions) {
      const tr = document.createElement("tr");

      const tdId = document.createElement("td");
      tdId.textContent = s.visitor_id;

      const tdIp = document.createElement("td");
      tdIp.textContent = s.ip || "—";

      const tdLoc = document.createElement("td");
      const locParts = [s.geoip?.city, s.geoip?.country].filter(Boolean);
      tdLoc.textContent = locParts.length ? locParts.join(", ") : "—";

      const tdIsp = document.createElement("td");
      tdIsp.textContent = s.geoip?.isp || "—";

      const tdGps = document.createElement("td");
      if (s.gps && s.gps.lat !== undefined && s.gps.lon !== undefined) {
        const a = document.createElement("a");
        a.href = `https://www.google.com/maps/place/${encodeURIComponent(s.gps.lat)},${encodeURIComponent(s.gps.lon)}`;
        a.target = "_blank";
        a.rel = "noopener noreferrer";
        a.style.color = "#6ee7b7";
        const acc = s.gps.accuracy ? ` (±${Math.round(Number(s.gps.accuracy))}m)` : "";
        a.textContent = `${s.gps.lat}, ${s.gps.lon}${acc}`;
        tdGps.appendChild(a);
      } else {
        tdGps.textContent = "—";
      }

      const tdStatus = document.createElement("td");
      tdStatus.appendChild(statusBadge(s.location_status));

      const tdSeen = document.createElement("td");
      tdSeen.textContent = s.last_seen ? new Date(s.last_seen).toLocaleTimeString() : "—";

      const tdAction = document.createElement("td");
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "btn btn-secondary btn-sm";
      btn.textContent = "Inspect";
      btn.addEventListener("click", () => openDrawer(s));
      tdAction.appendChild(btn);

      tr.append(tdId, tdIp, tdLoc, tdIsp, tdGps, tdStatus, tdSeen, tdAction);
      els.sessionsBody.appendChild(tr);
    }
  }

  async function refreshAnalytics() {
    try {
      const res = await fetch("./api/analytics.php");
      if (!res.ok) return;
      latestData = await res.json();

      els.kpiVisitors.textContent = String(latestData.kpis.unique_visitors);
      els.kpiGps.textContent = String(latestData.kpis.gps_captures);
      els.kpiIps.textContent = String(latestData.kpis.unique_ips);
      els.kpiCountries.textContent = String(latestData.kpis.countries_count);
      els.kpiEvents.textContent = String(latestData.kpis.total_events);

      if (latestData.status.forwarding_link) {
        els.tunnelBadge.textContent = latestData.status.forwarding_link;
        els.tunnelBadge.className = "badge badge-green";
      } else {
        els.tunnelBadge.textContent = "Local Mode";
        els.tunnelBadge.className = "badge badge-muted";
      }
      els.activePageBadge.textContent = `Active: ${latestData.status.active_page}`;

      renderBreakdown(els.countriesList, latestData.breakdowns.countries, "No GeoIP data yet.");
      renderBreakdown(els.ispsList, latestData.breakdowns.isps, "No ISP data yet.");
      renderSessions();
    } catch (_) {}
  }

  async function refreshPages() {
    try {
      const res = await fetch("./api/pages.php");
      if (!res.ok) return;
      const data = await res.json();
      els.activePageBadge.textContent = `Active: ${data.active}`;
      els.pagesList.textContent = "";

      for (const page of data.pages || []) {
        const item = document.createElement("div");
        item.className = "page-item";

        const meta = document.createElement("div");
        meta.className = "page-meta";
        const title = document.createElement("strong");
        title.textContent = page.name;
        const sub = document.createElement("span");
        sub.className = "subtitle";
        sub.textContent = `${page.filename} • ${(page.size / 1024).toFixed(1)} KB`;
        meta.append(title, sub);

        const actions = document.createElement("div");
        actions.className = "page-actions";

        if (page.active) {
          const badge = document.createElement("span");
          badge.className = "badge badge-green";
          badge.textContent = "Active";
          actions.appendChild(badge);
        } else {
          const actBtn = document.createElement("button");
          actBtn.type = "button";
          actBtn.className = "btn btn-sm";
          actBtn.textContent = "Activate";
          actBtn.addEventListener("click", async () => {
            const r = await fetch("./api/pages.php?action=activate", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ id: page.id }),
            });
            if (r.ok) {
              showToast(`Activated "${page.name}"`);
              refreshPages();
              refreshAnalytics();
            }
          });
          actions.appendChild(actBtn);
        }

        if (!page.builtin) {
          const delBtn = document.createElement("button");
          delBtn.type = "button";
          delBtn.className = "btn btn-danger btn-sm";
          delBtn.textContent = "Delete";
          delBtn.addEventListener("click", async () => {
            const r = await fetch("./api/pages.php?action=delete", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ id: page.id }),
            });
            if (r.ok) {
              showToast(`Deleted "${page.name}"`);
              refreshPages();
            }
          });
          actions.appendChild(delBtn);
        }

        item.append(meta, actions);
        els.pagesList.appendChild(item);
      }
    } catch (_) {}
  }

  async function uploadPageFile(file) {
    if (!file) return;
    const form = new FormData();
    form.append("page", file);
    const res = await fetch("./api/pages.php?action=upload", { method: "POST", body: form });
    const data = await res.json();
    if (res.ok && data.ok) {
      showToast(`Uploaded ${data.filename}`);
      refreshPages();
    } else {
      showToast(`Upload failed: ${data.error || "unknown error"}`);
    }
  }

  els.searchInput.addEventListener("input", renderSessions);
  els.closeDrawerBtn.addEventListener("click", () => els.sessionDrawer.classList.add("hidden"));
  els.clearLogsBtn.addEventListener("click", async () => {
    if (!confirm("Clear all captured session logs?")) return;
    const res = await fetch("./api/analytics.php?action=clear", { method: "POST" });
    if (res.ok) {
      showToast("Logs cleared");
      refreshAnalytics();
    }
  });

  els.browsePageBtn.addEventListener("click", () => els.pageFileInput.click());
  els.pageFileInput.addEventListener("change", (e) => uploadPageFile(e.target.files[0]));
  els.dropZone.addEventListener("dragover", (e) => {
    e.preventDefault();
    els.dropZone.classList.add("dragover");
  });
  els.dropZone.addEventListener("dragleave", () => els.dropZone.classList.remove("dragover"));
  els.dropZone.addEventListener("drop", (e) => {
    e.preventDefault();
    els.dropZone.classList.remove("dragover");
    if (e.dataTransfer.files.length) {
      uploadPageFile(e.dataTransfer.files[0]);
    }
  });

  async function controlAction(action, body = {}) {
    const res = await fetch(`./api/control.php?action=${encodeURIComponent(action)}`, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(body),
    });
    const data = await res.json();
    if (!res.ok) {
      showToast(data.message || `Action failed: ${data.error || "unknown error"}`);
      return null;
    }
    renderControlState(data);
    return data;
  }

  function renderControlState(state) {
    controlState = state;
    if (state.service_port && document.activeElement !== els.servicePortInput) {
      els.servicePortInput.value = String(state.service_port);
    }

    if (state.service_running) {
      els.toggleServiceBtn.textContent = "Stop Service";
      els.toggleServiceBtn.className = "btn btn-danger";
      els.serviceStatusText.textContent = `Running on ${state.service_url}`;
      els.stepServiceCard.classList.add("step-done");
    } else {
      els.toggleServiceBtn.textContent = "Start Service";
      els.toggleServiceBtn.className = "btn";
      els.serviceStatusText.textContent = "Stopped";
      els.stepServiceCard.classList.remove("step-done");
    }

    if (state.tunnel_status === "starting") {
      els.toggleTunnelBtn.textContent = "Stop Tunnel";
      els.toggleTunnelBtn.className = "btn btn-danger";
      els.stepTunnelCard.classList.remove("step-done");
      els.dnsVerifiedBadge.textContent = `Starting (${state.tunnel_stage})...`;
      els.dnsVerifiedBadge.className = "badge badge-amber";
    } else if (state.tunnel_running) {
      els.toggleTunnelBtn.textContent = "Stop Tunnel";
      els.toggleTunnelBtn.className = "btn btn-danger";
      els.stepTunnelCard.classList.add("step-done");
      els.dnsVerifiedBadge.textContent = state.dns_verified ? `DNS Verified (${state.tunnel_provider})` : "Tunnel Active";
      els.dnsVerifiedBadge.className = state.dns_verified ? "badge badge-green" : "badge badge-amber";
    } else {
      els.toggleTunnelBtn.textContent = "Start Tunnel";
      els.toggleTunnelBtn.className = "btn btn-secondary";
      els.stepTunnelCard.classList.remove("step-done");
      if (state.tunnel_status === "error" && state.tunnel_error) {
        els.dnsVerifiedBadge.textContent = `Error: ${state.tunnel_error}`;
        els.dnsVerifiedBadge.className = "badge badge-red";
      } else {
        els.dnsVerifiedBadge.className = "badge badge-muted hidden";
      }
    }

    const displayUrl = state.short_url || state.active_url || "";
    els.activeUrlInput.value = displayUrl;
    if (displayUrl) {
      els.openLinkBtn.href = displayUrl;
      els.openLinkBtn.classList.remove("hidden");
    } else {
      els.openLinkBtn.classList.add("hidden");
    }

    if (state.tracking_enabled) {
      els.trackingBadge.textContent = "Tracking: Active";
      els.trackingBadge.className = "badge badge-green";
      els.toggleTrackingBtn.textContent = "Pause Tracking";
      els.toggleTrackingBtn.className = "btn btn-danger";
      els.trackingStatusText.textContent = "Active — capturing visits, GeoIP, and GPS";
      els.stepTrackingCard.classList.add("step-done");
    } else {
      els.trackingBadge.textContent = "Tracking: Paused";
      els.trackingBadge.className = "badge badge-amber";
      els.toggleTrackingBtn.textContent = "Start Tracking";
      els.toggleTrackingBtn.className = "btn";
      els.trackingStatusText.textContent = "Paused — visits will not be logged until started";
      els.stepTrackingCard.classList.remove("step-done");
    }
  }

  async function fetchWithTimeout(url, opts = {}, timeoutMs = 4500) {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), timeoutMs);
    try {
      return await fetch(url, { ...opts, signal: ctrl.signal });
    } finally {
      clearTimeout(timer);
    }
  }

  function classifyLogLine(line) {
    if (/(\[ERROR\]|\[!\]|error:|failed|nxdomain|exception|fatal|timeout)/i.test(line)) {
      return "log-error";
    }
    if (/(\[WARN\]|warning:|fallback|paused|slowed)/i.test(line)) {
      return "log-warn";
    }
    if (/(\[OK\]|\[+\]|ready|verified|started|complete)/i.test(line)) {
      return "log-ok";
    }
    return "log-info";
  }

  async function refreshLogs() {
    try {
      const src = els.appLogSourceSelect ? els.appLogSourceSelect.value : "app";
      const res = await fetchWithTimeout(`./api/logs.php?source=${encodeURIComponent(src)}`);
      if (!res.ok) return;
      const data = await res.json();

      els.appLogHighlightList.textContent = "";
      const errs = data.highlights?.errors || [];
      const warns = data.highlights?.warnings || [];
      if (errs.length === 0 && warns.length === 0) {
        els.appLogHighlights.classList.add("hidden");
      } else {
        els.appLogHighlights.classList.remove("hidden");
        for (const e of errs) {
          const li = document.createElement("li");
          li.className = "highlight-error";
          li.textContent = e;
          els.appLogHighlightList.appendChild(li);
        }
        for (const w of warns) {
          const li = document.createElement("li");
          li.className = "highlight-warn";
          li.textContent = w;
          els.appLogHighlightList.appendChild(li);
        }
      }

      els.appLogContainer.textContent = "";
      const lines = String(data.content || "").split(/\r?\n/).filter((l) => l.trim() !== "");
      if (lines.length === 0) {
        const div = document.createElement("div");
        div.className = "log-line log-info";
        div.textContent = "No log entries yet.";
        els.appLogContainer.appendChild(div);
      } else {
        for (const line of lines) {
          const div = document.createElement("div");
          div.className = `log-line ${classifyLogLine(line)}`;
          div.textContent = line;
          els.appLogContainer.appendChild(div);
        }
        els.appLogContainer.scrollTop = els.appLogContainer.scrollHeight;
      }
    } catch (_) {}
  }

  async function refreshControl() {
    try {
      const res = await fetchWithTimeout("./api/control.php");
      if (!res.ok) return;
      renderControlState(await res.json());
    } catch (_) {}
  }

  els.toggleServiceBtn.addEventListener("click", async () => {
    if (controlState?.service_running) {
      if (await controlAction("stop_service")) showToast("Service stopped");
    } else {
      const port = Number(els.servicePortInput.value || 8080);
      if (await controlAction("start_service", { port })) showToast(`Service started on port ${port}`);
    }
  });

  els.toggleTunnelBtn.addEventListener("click", async () => {
    if (controlState?.tunnel_running || controlState?.tunnel_status === "starting") {
      if (await controlAction("stop_tunnel")) showToast("Tunnel stopped");
    } else {
      const provider = els.tunnelProviderSelect.value || "auto";
      showToast(`Starting tunnel (${provider}) — watch Live Logs below`);
      await controlAction("start_tunnel", { provider });
      refreshLogs();
    }
  });

  els.shortenLinkBtn.addEventListener("click", async () => {
    const res = await controlAction("shorten");
    if (res) showToast(res.note || "Link shortened");
  });

  els.copyLinkBtn.addEventListener("click", async () => {
    const val = els.activeUrlInput.value;
    if (!val) {
      showToast("No active URL to copy");
      return;
    }
    try {
      await navigator.clipboard.writeText(val);
      showToast("Copied link to clipboard");
    } catch (_) {
      els.activeUrlInput.select();
      document.execCommand("copy");
      showToast("Copied link");
    }
  });

  els.toggleTrackingBtn.addEventListener("click", async () => {
    const next = !(controlState?.tracking_enabled);
    if (await controlAction("set_tracking", { enabled: next })) {
      showToast(next ? "Tracking started" : "Tracking paused");
    }
  });

  async function checkSetupPopup() {
    try {
      const res = await fetch("./api/setup.php");
      if (!res.ok) return;
      const data = await res.json();
      if (els.sidebarSetupDot) {
        els.sidebarSetupDot.className = data.ready ? "status-dot dot-green" : "status-dot dot-amber";
      }
      const seen = localStorage.getItem("geloc_setup_seen") === "1";
      const missing = Object.entries(data.checks || {})
        .filter(([, ok]) => !ok)
        .map(([k]) => k);
      if (!data.ready) {
        els.firstTimeSetupMsg.textContent = `Missing required prerequisites (${missing.join(", ") || "setup needed"}). Open the Setup page to run the OS installer and view highlighted logs.`;
        els.firstTimeSetupModal.classList.remove("hidden");
      } else if (!seen) {
        els.firstTimeSetupMsg.textContent = `Detected ${data.os} (${data.arch}) — all prerequisites are ready! You can review or re-run setup anytime from the left sidebar.`;
        els.firstTimeSetupModal.classList.remove("hidden");
      }
    } catch (_) {}
  }

  if (els.dismissSetupModalBtn) {
    els.dismissSetupModalBtn.addEventListener("click", () => {
      localStorage.setItem("geloc_setup_seen", "1");
      els.firstTimeSetupModal.classList.add("hidden");
    });
  }
  const openSetupModalLink = document.getElementById("openSetupModalLink");
  if (openSetupModalLink) {
    openSetupModalLink.addEventListener("click", () => {
      localStorage.setItem("geloc_setup_seen", "1");
    });
  }

  if (els.appLogSourceSelect) {
    els.appLogSourceSelect.addEventListener("change", refreshLogs);
  }
  if (els.clearAppLogsBtn) {
    els.clearAppLogsBtn.addEventListener("click", async () => {
      const res = await fetchWithTimeout("./api/logs.php?action=clear", { method: "POST" });
      if (res.ok) {
        showToast("App logs cleared");
        refreshLogs();
      }
    });
  }

  async function pollLoop() {
    if (els.autoRefresh.checked || controlState?.tunnel_status === "starting") {
      await refreshControl();
      await refreshLogs();
      await refreshAnalytics();
    }
    const delay = controlState?.tunnel_status === "starting" ? 1000 : 2500;
    setTimeout(pollLoop, delay);
  }

  refreshPages();
  checkSetupPopup();
  pollLoop();
})();
