<?php require 'config/db.php';
auth();
$products = $db->query('SELECT id,name,sku,barcode,selling_price,gst,stock FROM products ORDER BY name')->fetchAll(); ?>
<!doctype html>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Billing | QuickBill</title>
<link rel="stylesheet" href="assets/css/style.css">
<header><b>QuickBill POS</b>
    <nav><a href="dashboard.php">Dashboard</a><a href="pos.php">Billing</a><a href="products.php">Products</a><a href="inventory.php">Inventory</a><a href="sales.php">Sales</a><a href="logout.php">Log out</a></nav>
</header>
<main>
    <section class="box">
        <div id="reader"></div>
        <input id="barcode" placeholder="Scan barcode" autofocus>
        <input id="search" placeholder="Search name, SKU or barcode">
        <div id="results"></div>
    </section>
    <section class="box">
        <table>
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Qty</th>
                    <th>Disc %</th>
                    <th>Amount</th>
                    <th></th>
                </tr>
            </thead>
            <tbody id="cart"></tbody>
        </table>
        <label>Bill discount % <input id="disc" type="number" min="0" max="100" value="0"></label>
        <div id="totals"></div>
        <button id="pay">Pay</button> <button id="hold">Hold</button> <button id="recall">Retrieve</button> <button id="clear">Clear</button>
        <p id="msg" class="err"></p>
    </section>
</main>
<dialog id="modal">
    <h2>Payment: ₹<span id="due"></span></h2>
    <p>Use one method, or enter several to split. UPI and card are recorded only, not charged.</p>
    <label>Cash <input id="cash" type="number" min="0" step="0.01"></label>
    <label>UPI <input id="upi" type="number" min="0" step="0.01"></label>
    <label>Card <input id="card" type="number" min="0" step="0.01"></label>
    <p id="balance"></p><button id="confirm">Complete sale</button> <button id="close">Cancel (Esc)</button>
</dialog>
<script>
    const PRODUCTS = <?= json_encode($products, JSON_HEX_TAG) ?>,
        CSRF = "<?= $_SESSION['csrf'] ?>";
</script>
<script src="assets/js/script.js"></script>
<script src="https://cdn.jsdelivr.net/npm/lucide@0.468.0/dist/umd/lucide.min.js"></script>
<script src="assets/js/nav.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html5-qrcode/2.3.8/html5-qrcode.min.js"></script>
<script>
    let last = '',
        when = 0;
    new Html5QrcodeScanner('reader', {
        fps: 10,
        qrbox: {
            width: 250,
            height: 120
        }
    }).render(code => {
        if (code === last && Date.now() - when < 2000) return;
        last = code;
        when = Date.now();
        const p = PRODUCTS.find(x => x.barcode === code);
        p ? add(p) : say('Unknown barcode: ' + code);
    });
</script>