"use strict";

document.addEventListener("DOMContentLoaded", function () {
  const icons = {
    "dashboard.php": "layout-dashboard",
    "pos.php": "scan-barcode",
    "products.php": "package",
    "inventory.php": "warehouse",
    "sales.php": "receipt",
    "logout.php": "log-out",
  };

  const currentPage = window.location.pathname.split("/").pop();

  document.querySelectorAll(".main-nav a").forEach((link) => {
    const href = link.getAttribute("href");

    const iconName = icons[href];

    if (iconName && !link.querySelector("[data-lucide]")) {
      const icon = document.createElement("i");

      icon.setAttribute("data-lucide", iconName);

      link.prepend(icon);
    }

    if (href === currentPage) {
      link.classList.add("active");
    } else {
      link.classList.remove("active");
    }
  });

  if (window.lucide) {
    lucide.createIcons();
  }
});
