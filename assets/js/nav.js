const icons = {
  "dashboard.php": "layout-dashboard",
  "pos.php": "scan-barcode",
  "products.php": "package",
  "inventory.php": "warehouse",
  "sales.php": "receipt",
  "logout.php": "log-out",
};
document.querySelectorAll("header nav a").forEach((a) => {
  a.insertAdjacentHTML(
    "afterbegin",
    `<i data-lucide="${icons[a.getAttribute("href")]}"></i>`,
  );
});
lucide.createIcons();
