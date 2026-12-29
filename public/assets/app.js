document.querySelectorAll("[data-toggle]").forEach((button) => {
  const target = document.querySelector(button.getAttribute("data-toggle"));
  if (!target) return;
  const setOpen = (open) => {
    target.classList.toggle("open", open);
    button.setAttribute("aria-expanded", open ? "true" : "false");
    button.textContent = open ? "Close" : "Menu";
  };
  button.addEventListener("click", () => setOpen(!target.classList.contains("open")));
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape") setOpen(false);
  });
});

document.querySelectorAll("form[data-once]").forEach((form) => {
  form.addEventListener("submit", (event) => {
    if (form.dataset.sent) {
      event.preventDefault();
      return;
    }
    form.dataset.sent = "1";
    const button = form.querySelector("button");
    if (button) {
      button.disabled = true;
      button.textContent = "Starting…";
    }
  });
  window.addEventListener("pageshow", () => {
    delete form.dataset.sent;
    const button = form.querySelector("button");
    if (button) {
      button.disabled = false;
      button.textContent = "Confirm and start";
    }
  });
});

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
      label.textContent = "Reconnecting to continue audio…";
      setTimeout(tick, 5000 * failures);
    }
  };
  setTimeout(tick, 300);
}

const livePlayer = document.getElementById("live-audio-player");
if (livePlayer) {
  document.querySelectorAll("[data-seek]").forEach((button) => {
    button.addEventListener("click", () => {
      livePlayer.currentTime = Number(button.dataset.seek) / 1000;
      livePlayer.play().catch(() => {});
    });
  });
}
