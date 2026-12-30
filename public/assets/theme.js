// Runs before paint so a saved colour theme does not flash.
(() => {
  let theme = null;
  try { theme = localStorage.getItem("mb-theme"); } catch (error) {}
  if (theme !== "light" && theme !== "dark") {
    theme = window.matchMedia("(prefers-color-scheme: light)").matches ? "light" : "dark";
  }
  document.documentElement.setAttribute("data-bs-theme", theme);
})();
