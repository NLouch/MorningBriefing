(() => {
  const still = window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  if (window.DataTable) {
    document.querySelectorAll("table[data-table]").forEach((table) => {
      const rows = table.tBodies[0] ? table.tBodies[0].rows.length : 0;
      const length = Number(table.dataset.pageLength) || 10;
      const paged = rows > length;
      new DataTable(table, {
        responsive: true,
        autoWidth: false,
        order: [],
        pageLength: length,
        paging: paged,
        info: paged,
        searching: rows > 5,
        lengthChange: false,
        layout: {
          topStart: null,
          topEnd: rows > 5 ? "search" : null,
          bottomStart: paged ? "info" : null,
          bottomEnd: paged ? "paging" : null,
        },
        language: { search: "", searchPlaceholder: "Search this table" },
      });
    });
  }

  const toasts = document.querySelector("[data-toasts]");
  if (toasts && window.bootstrap) {
    document.querySelectorAll("[data-toast]").forEach((notice) => {
      const toast = document.createElement("div");
      toast.className = "toast align-items-center text-bg-dark border-0";
      toast.setAttribute("role", "status");
      toast.setAttribute("aria-live", "polite");
      toast.setAttribute("aria-atomic", "true");
      const wrap = document.createElement("div");
      wrap.className = "d-flex";
      const body = document.createElement("div");
      body.className = "toast-body d-flex gap-2 align-items-center";
      const icon = document.createElement("i");
      icon.className = "fa-solid fa-circle-check text-success";
      icon.setAttribute("aria-hidden", "true");
      body.append(icon, document.createTextNode(notice.textContent.trim()));
      const close = document.createElement("button");
      close.type = "button";
      close.className = "btn-close btn-close-white me-2 m-auto";
      close.setAttribute("data-bs-dismiss", "toast");
      close.setAttribute("aria-label", "Close");
      wrap.append(body, close);
      toast.append(wrap);
      toasts.append(toast);
      notice.hidden = true;
      new bootstrap.Toast(toast, { delay: 6000, animation: !still }).show();
    });
  }

  document.querySelectorAll("[data-open]").forEach((link) => {
    const target = document.getElementById(link.dataset.open);
    if (target) link.addEventListener("click", () => { target.open = true; });
  });

  const step = document.querySelector(".setup-steps [aria-current]");
  if (step) step.parentElement.scrollLeft = step.offsetLeft - step.parentElement.offsetLeft - 16;

  document.querySelectorAll("[data-voice-picker]").forEach((card) => {
    const select = card.querySelector("[data-voice-select]");
    const name = card.querySelector("[data-voice-display]");
    const meta = card.querySelector("[data-voice-meta]");
    if (!select || !name) return;
    let lastAuto = name.value;
    const apply = () => {
      const option = select.selectedOptions[0];
      const chosen = option && option.dataset.voiceName ? option.dataset.voiceName : "";
      if (meta) meta.textContent = option && option.dataset.voiceDetail ? option.dataset.voiceDetail : (option && option.value && !option.dataset.voiceName ? "This saved voice is no longer in the ElevenLabs account." : "");
      if (chosen && (name.value === "" || name.value === lastAuto)) {
        name.value = chosen;
        lastAuto = chosen;
      }
    };
    select.addEventListener("change", apply);
    if (name.value === "") apply();
  });

  if (!still) {
    document.querySelectorAll("[data-count]").forEach((el) => {
      const end = Number(el.dataset.count);
      if (!(end > 0)) return;
      const begin = performance.now();
      const frame = (now) => {
        const t = Math.min(1, (now - begin) / 800);
        el.textContent = String(Math.round(end * (1 - (1 - t) ** 3)));
        if (t < 1) requestAnimationFrame(frame);
      };
      requestAnimationFrame(frame);
    });
  }

  if (!window.Chart) return;
  Chart.defaults.font.family = "Inter, system-ui, sans-serif";
  Chart.defaults.font.size = 11;
  Chart.defaults.color = "#5b6b7b";
  Chart.defaults.borderColor = "#edf1f5";
  Chart.defaults.maintainAspectRatio = false;
  Chart.defaults.plugins.legend.labels.usePointStyle = true;
  Chart.defaults.plugins.legend.labels.boxWidth = 8;
  Chart.defaults.plugins.tooltip.backgroundColor = "#0f1b26";
  Chart.defaults.plugins.tooltip.padding = 10;
  Chart.defaults.plugins.tooltip.cornerRadius = 8;
  if (still) Chart.defaults.animation = false;
  else Object.assign(Chart.defaults.animation, { duration: 900, easing: "easeOutQuart" });

  const palette = ["#0b8a7d", "#3b82c4", "#e3a21a", "#7c5cd6", "#d6453a"];
  const money = (v) => `£${Number(v).toFixed(2)}`;
  const axes = (tick, extra = {}) => ({
    x: { grid: { display: false }, ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 8 }, ...extra.x },
    y: { beginAtZero: true, border: { display: false }, ticks: { callback: tick, maxTicksLimit: 6 }, ...extra.y },
  });
  const tip = (fmt) => ({ callbacks: { label: (c) => ` ${c.dataset.label ? c.dataset.label + ": " : ""}${fmt(c.parsed.y ?? c.parsed)}` } });
  const gradient = (ctx, area, color) => {
    if (!area) return color;
    const g = ctx.createLinearGradient(0, area.top, 0, area.bottom);
    g.addColorStop(0, `${color}55`);
    g.addColorStop(1, `${color}00`);
    return g;
  };
  const donut = (d, colors) => ({
    type: "doughnut",
    data: { labels: d.labels, datasets: [{ data: d.values, backgroundColor: colors, borderWidth: 2, borderColor: "#fff", hoverOffset: 6 }] },
    options: { cutout: "70%", plugins: { legend: { position: "bottom" }, tooltip: { callbacks: { label: (c) => ` ${c.label}: ${money(c.parsed)}` } } } },
  });

  const builders = {
    spend: (d) => ({
      type: "line",
      data: { labels: d.labels, datasets: [{ label: "Spent", data: d.values, borderColor: palette[0], borderWidth: 2.5, fill: true, tension: 0.35, cubicInterpolationMode: "monotone", pointRadius: 0, pointHoverRadius: 5, backgroundColor: (c) => gradient(c.chart.ctx, c.chart.chartArea, palette[0]) }] },
      options: { interaction: { mode: "index", intersect: false }, scales: axes(money), plugins: { legend: { display: false }, tooltip: tip(money) } },
    }),
    budget: (d) => donut(d, [palette[0], palette[2], "#e3e9ef"]),
    kinds: (d) => donut(d, palette),
    runs: (d) => ({
      type: "bar",
      data: { labels: d.labels, datasets: [
        { label: "Runs", data: d.values.map((v, i) => v - d.failed[i]), backgroundColor: palette[1], borderRadius: 4 },
        { label: "Failed", data: d.failed, backgroundColor: palette[4], borderRadius: 4 },
      ] },
      options: { scales: axes((v) => v, { x: { stacked: true }, y: { stacked: true, ticks: { precision: 0, maxTicksLimit: 6 } } }), plugins: { legend: { position: "bottom" } } },
    }),
    durations: (d) => ({
      type: "line",
      data: { labels: d.labels, datasets: [{ label: "Length", data: d.values, borderColor: palette[3], backgroundColor: (c) => gradient(c.chart.ctx, c.chart.chartArea, palette[3]), fill: true, borderWidth: 2.5, tension: 0.3, pointRadius: 4, pointBackgroundColor: palette[3] }] },
      options: { scales: axes((v) => `${v}m`), plugins: { legend: { display: false }, tooltip: tip((v) => `${v} min`) } },
    }),
    costs: (d) => {
      const sets = [{ type: "bar", label: "Cost", data: d.values, backgroundColor: palette[0], borderRadius: 6, maxBarThickness: 36, order: 2 }];
      if (d.limit) sets.push({ type: "line", label: "Limit", data: d.values.map(() => d.limit), borderColor: palette[4], borderDash: [6, 4], borderWidth: 1.5, pointRadius: 0, fill: false, order: 1 });
      return { type: "bar", data: { labels: d.labels, datasets: sets }, options: { scales: axes(money), plugins: { legend: { display: Boolean(d.limit), position: "bottom" }, tooltip: tip(money) } } };
    },
  };

  document.querySelectorAll("canvas[data-chart]").forEach((canvas) => {
    const build = builders[canvas.dataset.chart];
    if (build) new Chart(canvas, build(JSON.parse(canvas.dataset.series)));
  });
})();
