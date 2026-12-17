(function () {
  "use strict";

  const els = {
    setupOsText: document.getElementById("setupOsText"),
    setupReadyBadge: document.getElementById("setupReadyBadge"),
    sidebarSetupDot: document.getElementById("sidebarSetupDot"),
    runSetupBtn: document.getElementById("runSetupBtn"),
    clearSetupLogsBtn: document.getElementById("clearSetupLogsBtn"),
    errorHighlightBox: document.getElementById("errorHighlightBox"),
    errorHighlightList: document.getElementById("errorHighlightList"),
    setupChecks: document.getElementById("setupChecks"),
    liveLogContainer: document.getElementById("liveLogContainer"),
    historyLogContainer: document.getElementById("historyLogContainer"),
    toast: document.getElementById("toast"),
  };

  function showToast(msg) {
    els.toast.textContent = msg;
    els.toast.classList.remove("hidden");
    setTimeout(() => els.toast.classList.add("hidden"), 3000);
  }

  function classifyLogLine(line) {
    if (/(\[ERROR\]|\[!\]|error:|failed|exception|fatal|not recognized|cannot find|permission denied)/i.test(line)) {
      return "log-error";
    }
    if (/(\[WARN\]|warning:|fallback)/i.test(line)) {
      return "log-warn";
    }
    if (/(\[OK\]|\[+\]|complete|ready|installed|enabled)/i.test(line)) {
      return "log-ok";
    }
    return "log-info";
  }

  function renderLogLines(container, text, emptyMsg) {
    container.textContent = "";
    const lines = String(text || "").split(/\r?\n/).filter((l) => l.trim() !== "");
    if (lines.length === 0) {
      const div = document.createElement("div");
      div.className = "log-line log-info";
      div.textContent = emptyMsg;
      container.appendChild(div);
      return;
    }
    for (const line of lines) {
      const div = document.createElement("div");
      div.className = `log-line ${classifyLogLine(line)}`;
      div.textContent = line;
      container.appendChild(div);
    }
  }

  function renderHighlights(highlights) {
    const errors = highlights?.errors || [];
    const warnings = highlights?.warnings || [];
    els.errorHighlightList.textContent = "";
    if (errors.length === 0 && warnings.length === 0) {
      els.errorHighlightBox.classList.add("hidden");
      return;
    }
    els.errorHighlightBox.classList.remove("hidden");
    for (const err of errors) {
      const li = document.createElement("li");
      li.className = "highlight-error";
      li.textContent = err;
      els.errorHighlightList.appendChild(li);
    }
    for (const warn of warnings) {
      const li = document.createElement("li");
      li.className = "highlight-warn";
      li.textContent = warn;
      els.errorHighlightList.appendChild(li);
    }
  }

  function renderStatus(data) {
    els.setupOsText.textContent = `Detected OS: ${data.os} (${data.arch}) • Installer: ${data.installer}`;
    els.setupReadyBadge.textContent = data.ready ? "All Prerequisites Ready" : "Action Needed";
    els.setupReadyBadge.className = data.ready ? "badge badge-green" : "badge badge-amber";
    els.sidebarSetupDot.className = data.ready ? "status-dot dot-green" : "status-dot dot-amber";

    els.setupChecks.textContent = "";
    for (const [key, ok] of Object.entries(data.checks || {})) {
      const card = document.createElement("div");
      card.className = "check-item";
      const name = document.createElement("span");
      name.textContent = key;
      const pill = document.createElement("span");
      pill.className = ok ? "badge badge-green" : "badge badge-red";
      pill.textContent = ok ? "OK" : "Missing";
      card.append(name, pill);
      els.setupChecks.appendChild(card);
    }

    if (data.history_log !== undefined) {
      renderLogLines(els.historyLogContainer, data.history_log, "No saved setup runs yet.");
    }
    if (data.highlights) {
      renderHighlights(data.highlights);
    }
  }

  async function refreshSetup() {
    try {
      const res = await fetch("./api/setup.php");
      if (!res.ok) return;
      renderStatus(await res.json());
    } catch (_) {}
  }

  els.runSetupBtn.addEventListener("click", async () => {
    els.runSetupBtn.disabled = true;
    els.runSetupBtn.textContent = "Running Setup...";
    renderLogLines(els.liveLogContainer, "Executing OS-specific installer...", "");
    try {
      const res = await fetch("./api/setup.php", { method: "POST" });
      const data = await res.json();
      renderLogLines(els.liveLogContainer, data.output || "(no output)", "(no output)");
      renderHighlights(data.highlights || {});
      if (data.status) renderStatus(data.status);
      showToast(data.ok ? "Auto-setup completed successfully" : `Setup failed (exit ${data.exit_code})`);
    } catch (_) {
      renderHighlights({ errors: ["[ERROR] Failed to reach /api/setup.php"], warnings: [] });
      showToast("Setup request failed");
    } finally {
      els.runSetupBtn.disabled = false;
      els.runSetupBtn.textContent = "Run Advanced Auto-Setup";
    }
  });

  els.clearSetupLogsBtn.addEventListener("click", async () => {
    const res = await fetch("./api/setup.php?action=clear_logs", { method: "POST" });
    if (res.ok) {
      showToast("Setup logs cleared");
      refreshSetup();
    }
  });

  refreshSetup();
})();
