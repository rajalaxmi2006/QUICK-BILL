/**
 * QuickBill POS — navigation behaviour (sidebar drawer + user menu).
 * File: assets/js/nav.js
 */
(function () {
    'use strict';

    var sidebar = document.getElementById('sidebar');
    var toggle = document.getElementById('sidebarToggle');
    var backdrop = document.getElementById('sidebarBackdrop');

    /* ---- Sidebar drawer (tablet + mobile) --------------------------------- */

    function setSidebar(open) {
        if (!sidebar) { return; }
        sidebar.classList.toggle('is-open', open);
        if (backdrop) { backdrop.hidden = !open; }
        if (toggle) { toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); }
    }

    if (toggle) {
        toggle.addEventListener('click', function () {
            setSidebar(!sidebar.classList.contains('is-open'));
        });
    }
    if (backdrop) {
        backdrop.addEventListener('click', function () { setSidebar(false); });
    }
    if (sidebar) {
        // Following a link closes the drawer so the page is visible straight away.
        sidebar.addEventListener('click', function (event) {
            if (event.target.closest('a')) { setSidebar(false); }
        });
    }
    window.addEventListener('resize', function () {
        if (window.innerWidth >= 1024) { setSidebar(false); }
    });

    /* ---- User menu --------------------------------------------------------- */

    var userMenu = document.getElementById('userMenu');
    var userTrigger = document.getElementById('userMenuTrigger');

    function setUserMenu(open) {
        if (!userMenu) { return; }
        userMenu.classList.toggle('is-open', open);
        userTrigger.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    if (userMenu && userTrigger) {
        userTrigger.addEventListener('click', function (event) {
            event.stopPropagation();
            setUserMenu(!userMenu.classList.contains('is-open'));
        });
        document.addEventListener('click', function (event) {
            if (!userMenu.contains(event.target)) { setUserMenu(false); }
        });
    }

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') { return; }
        setUserMenu(false);
        if (sidebar && sidebar.classList.contains('is-open')) { setSidebar(false); }
    });
})();
