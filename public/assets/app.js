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
