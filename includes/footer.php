<?php
/**
 * QuickBill POS — shared page footer and script loader.
 * File: includes/footer.php
 *
 * Pages may set before including this file:
 *   $pageScripts array  Extra script paths to load after the shared scripts
 *   $pageData    array  Data exposed to JavaScript as window.QB_PAGE
 */

if (!defined('QB_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

$pageScripts = $pageScripts ?? [];
$pageData = $pageData ?? [];
?>
        </main>

        <footer class="app-footer">
            <span>&copy; <?= e(date('Y')) ?> <?= e(SHOP_NAME) ?></span>
            <span><?= e(APP_NAME) ?> v<?= e(APP_VERSION) ?></span>
        </footer>
    </div>
</div>

<div class="toast-stack" id="toastStack" aria-live="polite" aria-atomic="false"></div>

<script>
    window.QB_PAGE = <?= json_encode($pageData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= e(asset('assets/vendor/lucide.min.js')) ?>"></script>
<script src="<?= e(asset('assets/js/script.js')) ?>"></script>
<script src="<?= e(asset('assets/js/nav.js')) ?>"></script>
<?php foreach ($pageScripts as $pageScript): ?>
<script src="<?= e(asset($pageScript)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
