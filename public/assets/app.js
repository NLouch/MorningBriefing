document.querySelectorAll("[data-theme-toggle]").forEach((button) => {
  const html = document.documentElement;
  const meta = document.querySelector('meta[name="theme-color"]');
  const sync = () => {
    const light = html.getAttribute("data-bs-theme") === "light";
    button.setAttribute("aria-pressed", light ? "true" : "false");
    button.title = light ? "Switch to dark mode" : "Switch to light mode";
    if (meta) meta.setAttribute("content", getComputedStyle(document.body).backgroundColor);
  };
  button.hidden = false;
  sync();
  button.addEventListener("click", () => {
    const next = html.getAttribute("data-bs-theme") === "light" ? "dark" : "light";
    html.setAttribute("data-bs-theme", next);
    try { localStorage.setItem("mb-theme", next); } catch (error) {}
    sync();
  });
});

document.querySelectorAll("form[data-once]").forEach((form) => {
  const original = form.querySelector("button")?.textContent ?? "Confirm and start";
  form.addEventListener("submit", (event) => {
    if (form.dataset.sent) {
      event.preventDefault();
      return;
    }
    form.dataset.sent = "1";
    const button = form.querySelector("button");
    if (button) {
      button.disabled = true;
      button.textContent = form.dataset.once || "Starting…";
    }
  });
  window.addEventListener("pageshow", () => {
    delete form.dataset.sent;
    const button = form.querySelector("button");
    if (button) {
      button.disabled = false;
      button.textContent = original;
    }
  });
});

const dealFilter = document.querySelector("form[data-deal-filter]");
if (dealFilter) {
  const label = dealFilter.querySelector("[data-deal-filter-label]");
  const bar = dealFilter.querySelector("progress");
  const shown = Number(dealFilter.dataset.done);
  let failures = 0;
  dealFilter.querySelector("button").hidden = true;
  const tick = async () => {
    try {
      const response = await fetch(dealFilter.action, {
        method: "POST",
        body: new URLSearchParams(new FormData(dealFilter)),
        headers: { Accept: "application/json" },
        credentials: "same-origin",
      });
      if (!response.ok || !(response.headers.get("content-type") || "").includes("application/json")) {
        throw new Error("progress");
      }
      const data = await response.json();
      failures = 0;
      if (data.state !== "active" || data.done !== shown) {
        window.location.reload();
        return;
      }
      label.textContent = data.label;
      bar.value = data.done;
      setTimeout(tick, 4000);
    } catch (error) {
      failures += 1;
      if (failures >= 5) {
        label.textContent = "Progress updates stopped. Reload this page to continue.";
        return;
      }
      label.textContent = "Reconnecting to check progress…";
      setTimeout(tick, 5000 * failures);
    }
  };
  setTimeout(tick, 300);
}

const liveDraft = document.querySelector("form[data-live-draft]");
if (liveDraft) {
  const label = liveDraft.querySelector("[data-live-draft-label]");
  const bar = liveDraft.querySelector("progress");
  const shown = Number(liveDraft.dataset.done);
  let failures = 0;
  liveDraft.querySelector("button").hidden = true;
  const tick = async () => {
    try {
      const response = await fetch(liveDraft.action, {
        method: "POST",
        body: new URLSearchParams(new FormData(liveDraft)),
        headers: { Accept: "application/json" },
        credentials: "same-origin",
      });
      if (!response.ok || !(response.headers.get("content-type") || "").includes("application/json")) {
        throw new Error("progress");
      }
      const data = await response.json();
      failures = 0;
      if (data.state !== "active" || data.done !== shown) {
        window.location.reload();
        return;
      }
      label.textContent = data.label;
      bar.value = data.done;
      setTimeout(tick, 4000);
    } catch (error) {
      failures += 1;
      if (failures >= 5) {
        label.textContent = "Progress updates stopped. Reload this page to continue.";
        return;
      }
      label.textContent = "Reconnecting to check progress…";
      setTimeout(tick, 5000 * failures);
    }
  };
  setTimeout(tick, 300);
}

const liveAudio = document.querySelector("form[data-live-audio]");
if (liveAudio) {
  const label = liveAudio.querySelector("[data-live-draft-label]");
  const bar = liveAudio.querySelector("progress");
  let failures = 0;
  liveAudio.querySelector("button").hidden = true;
  const tick = async () => {
    try {
      const response = await fetch(liveAudio.action, {
        method: "POST",
        body: new URLSearchParams(new FormData(liveAudio)),
        headers: { Accept: "application/json" },
        credentials: "same-origin",
      });
      if (!response.ok || !(response.headers.get("content-type") || "").includes("application/json")) {
        throw new Error("progress");
      }
      const data = await response.json();
      failures = 0;
      if (data.state !== "active") {
        window.location.reload();
        return;
      }
      const stalled = data.done === bar.value;
      label.textContent = data.label;
      bar.value = data.done;
      setTimeout(tick, stalled ? 3000 : 200);
    } catch (error) {
      failures += 1;
      if (failures >= 5) {
        label.textContent = "Progress updates stopped. Reload this page to continue.";
        return;
      }
      label.textContent = "Reconnecting to continue…";
      setTimeout(tick, 5000 * failures);
    }
  };
  setTimeout(tick, 300);
}

document.querySelectorAll("[data-seek]").forEach((button) => {
  const player = document.getElementById(button.dataset.player || "live-audio-player");
  if (!player) return;
  button.addEventListener("click", () => {
    player.currentTime = Number(button.dataset.seek) / 1000;
    player.play().catch(() => {});
  });
});

document.querySelectorAll("[data-copy]").forEach((button) => {
  const field = document.querySelector(button.dataset.copy);
  if (!field) return;
  button.addEventListener("click", async () => {
    field.select();
    try {
      await navigator.clipboard.writeText(field.value);
      button.textContent = "Copied";
    } catch (error) {
      button.textContent = "Press Ctrl+C to copy";
    }
  });
});

const root = document.querySelector("[data-player-root]");
if (root) {
  const audio = root.querySelector("audio");
  const now = root.querySelector("[data-now-playing]");
  const errorBox = root.querySelector("[data-player-error]");
  const speed = root.querySelector("[data-speed]");
  const restart = root.querySelector("[data-restart]");
  const chapters = [...root.querySelectorAll("[data-chapter-map] li")].map((li) => ({ id: li.dataset.id, start: Number(li.dataset.start), title: li.textContent }));
  const chapterButtons = [...document.querySelectorAll("[data-chapter]")];
  const lines = [...document.querySelectorAll("[data-line]")];
  const follow = document.querySelector("[data-follow]");
  const asked = Number(new URLSearchParams(window.location.search).get("t"));
  const start = asked > 0 ? asked : Number(root.dataset.resume);
  let lastSaved = start;
  let currentLine = null;

  const applyStart = () => {
    if (start > 0 && audio.currentTime === 0) audio.currentTime = start / 1000;
    update();
  };
  if (audio.readyState >= 1) applyStart();
  else audio.addEventListener("loadedmetadata", applyStart, { once: true });

  const index = () => {
    const ms = audio.currentTime * 1000;
    let i = 0;
    chapters.forEach((c, n) => { if (c.start <= ms + 50) i = n; });
    return i;
  };
  const update = () => {
    const c = chapters[index()];
    if (c && now.textContent !== c.title) {
      now.textContent = c.title;
      chapterButtons.forEach((b) => {
        if (b.dataset.chapter === c.id) b.setAttribute("aria-current", "true");
        else b.removeAttribute("aria-current");
      });
    }
    if (lines.length) {
      const ms = audio.currentTime * 1000;
      let line = null;
      for (const l of lines) {
        if (Number(l.dataset.line) <= ms + 50) line = l;
        else break;
      }
      if (line !== currentLine) {
        if (currentLine) currentLine.classList.remove("is-current");
        if (line) {
          line.classList.add("is-current");
          if (follow && follow.checked && !line.hidden) line.scrollIntoView({ block: "center", behavior: "smooth" });
        }
        currentLine = line;
      }
    }
  };
  const save = (completed = false) => {
    const position = Math.round(audio.currentTime * 1000);
    if (!completed && (position === lastSaved || position === 0)) return;
    lastSaved = position;
    const body = new URLSearchParams({ _csrf: root.dataset.csrf, position_ms: String(position), completed: completed ? "1" : "" });
    fetch(root.dataset.progress, { method: "POST", body, headers: { Accept: "application/json" }, credentials: "same-origin", keepalive: true }).catch(() => {});
  };
  audio.addEventListener("timeupdate", () => {
    update();
    if (!audio.paused && Math.abs(audio.currentTime * 1000 - lastSaved) >= 15000) save();
  });
  audio.addEventListener("seeked", update);
  audio.addEventListener("pause", () => { if (!audio.ended) save(); });
  audio.addEventListener("ended", () => save(true));
  audio.addEventListener("play", () => { restart.hidden = false; });
  window.addEventListener("pagehide", () => { if (!audio.paused) save(); });
  audio.addEventListener("error", () => { errorBox.hidden = false; });
  root.querySelector("[data-retry]").addEventListener("click", () => {
    errorBox.hidden = true;
    audio.load();
    audio.play().catch(() => {});
  });
  root.querySelectorAll("[data-skip]").forEach((b) => b.addEventListener("click", () => {
    audio.currentTime = Math.max(0, Math.min(audio.duration || Infinity, audio.currentTime + Number(b.dataset.skip)));
  }));
  const step = (dir) => {
    let i = index();
    if (dir < 0 && audio.currentTime * 1000 - chapters[i].start < 3000) i -= 1;
    if (dir > 0) i += 1;
    const c = chapters[Math.max(0, Math.min(chapters.length - 1, i))];
    if (c) audio.currentTime = c.start / 1000;
  };
  root.querySelectorAll("[data-chapter-step]").forEach((b) => b.addEventListener("click", () => step(Number(b.dataset.chapterStep))));
  restart.addEventListener("click", () => {
    audio.currentTime = 0;
    audio.play().catch(() => {});
  });
  try {
    const stored = localStorage.getItem("mb-speed");
    if (stored && [...speed.options].some((o) => o.value === stored)) speed.value = stored;
  } catch (error) {}
  const applySpeed = () => { audio.defaultPlaybackRate = Number(speed.value); audio.playbackRate = Number(speed.value); };
  applySpeed();
  speed.addEventListener("change", () => {
    applySpeed();
    try { localStorage.setItem("mb-speed", speed.value); } catch (error) {}
  });
  const toggle = root.querySelector("[data-toggle-play]");
  const scrub = root.querySelector("[data-scrub]");
  const seekbar = root.querySelector("[data-seekbar]");
  const elapsed = root.querySelector("[data-elapsed]");
  const remaining = root.querySelector("[data-remaining]");
  const clock = (seconds) => {
    const t = Math.max(0, Math.floor(seconds));
    const h = Math.floor(t / 3600);
    const m = Math.floor((t % 3600) / 60);
    const s = String(t % 60).padStart(2, "0");
    return h ? `${h}:${String(m).padStart(2, "0")}:${s}` : `${m}:${s}`;
  };
  const total = () => (Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : Number(seekbar.max));
  let dragging = false;
  const paint = (at) => {
    const end = total();
    seekbar.max = String(Math.max(1, Math.round(end)));
    if (!dragging) seekbar.value = String(Math.round(at));
    seekbar.style.setProperty("--fill", `${Math.min(100, (at / end) * 100)}%`);
    seekbar.setAttribute("aria-valuetext", `${clock(at)} of ${clock(end)}`);
    elapsed.textContent = clock(at);
    remaining.textContent = `-${clock(end - at)}`;
  };
  const playing = () => {
    const on = !audio.paused && !audio.ended;
    root.classList.toggle("is-playing", on);
    toggle.setAttribute("aria-label", on ? "Pause" : "Play");
    toggle.querySelector("i").className = `fa-solid ${on ? "fa-pause" : "fa-play"}`;
  };
  audio.controls = false;
  root.classList.add("is-enhanced");
  toggle.hidden = false;
  scrub.hidden = false;
  toggle.addEventListener("click", () => { audio.paused ? audio.play().catch(() => {}) : audio.pause(); });
  ["play", "pause", "ended"].forEach((name) => audio.addEventListener(name, playing));
  ["timeupdate", "seeked", "loadedmetadata", "durationchange"].forEach((name) => audio.addEventListener(name, () => { if (!dragging) paint(audio.currentTime); }));
  seekbar.addEventListener("input", () => { dragging = true; paint(Number(seekbar.value)); });
  seekbar.addEventListener("change", () => { dragging = false; audio.currentTime = Number(seekbar.value); paint(audio.currentTime); });
  playing();
  paint(audio.currentTime);
  document.querySelectorAll("[data-play-episode]").forEach((b) => {
    b.addEventListener("click", () => { audio.paused ? audio.play().catch(() => {}) : audio.pause(); });
    audio.addEventListener("play", () => { b.textContent = "Pause"; });
    audio.addEventListener("pause", () => { b.textContent = "Continue listening"; });
  });
  if ("mediaSession" in navigator && "MediaMetadata" in window) {
    audio.addEventListener("play", () => {
      navigator.mediaSession.metadata = new MediaMetadata({ title: root.dataset.title, artist: root.dataset.show, album: root.dataset.show, artwork: [{ src: new URL(root.dataset.art, location.href).href, sizes: "600x600" }] });
      const set = (action, fn) => { try { navigator.mediaSession.setActionHandler(action, fn); } catch (error) {} };
      set("seekbackward", () => { audio.currentTime = Math.max(0, audio.currentTime - 15); });
      set("seekforward", () => { audio.currentTime += 30; });
      set("previoustrack", () => step(-1));
      set("nexttrack", () => step(1));
    });
  }
}

const transcript = document.querySelector("[data-transcript]");
if (transcript) {
  const search = transcript.querySelector("[data-transcript-search]");
  const empty = transcript.querySelector("[data-transcript-empty]");
  search.addEventListener("input", () => {
    const q = search.value.trim().toLowerCase();
    let any = false;
    transcript.querySelectorAll(".transcript-chapter").forEach((chapter) => {
      let shown = false;
      chapter.querySelectorAll("[data-line]").forEach((line) => {
        line.hidden = q !== "" && !line.textContent.toLowerCase().includes(q);
        shown = shown || !line.hidden;
      });
      chapter.hidden = !shown;
      any = any || shown;
    });
    empty.hidden = any;
  });
}

document.querySelectorAll("[data-feedback]").forEach((box) => {
  const status = box.querySelector("[data-feedback-status]");
  box.querySelectorAll("[data-dimension]").forEach((b) => b.addEventListener("click", async () => {
    const undo = b.getAttribute("aria-pressed") === "true";
    const body = new URLSearchParams({ _csrf: box.dataset.csrf, episode: box.dataset.episode, dimension: b.dataset.dimension, value: undo ? "undo" : b.dataset.value });
    try {
      const response = await fetch(box.dataset.feedback, { method: "POST", body, headers: { Accept: "application/json" }, credentials: "same-origin" });
      if (!response.ok) throw new Error("feedback");
      box.querySelectorAll(`[data-dimension="${b.dataset.dimension}"]`).forEach((o) => o.setAttribute("aria-pressed", "false"));
      if (!undo) b.setAttribute("aria-pressed", "true");
      status.textContent = undo ? "Feedback removed." : "Thanks. Your feedback is saved.";
    } catch (error) {
      status.textContent = "Feedback could not be saved. Try again.";
    }
  }));
});

document.querySelectorAll("form.schedule-form").forEach((form) => {
  const repeat = form.querySelector("[data-repeat]");
  const sync = () => form.querySelectorAll("[data-when]").forEach((el) => {
    el.hidden = el.dataset.when !== repeat.value;
  });
  repeat.addEventListener("change", sync);
  sync();
});
