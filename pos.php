<?php

require_once __DIR__ . '/includes/header.php';

$products = all("
    SELECT
        id,
        name,
        sku,
        barcode,
        selling_price,
        gst,
        stock
    FROM products
    ORDER BY name
");

?>

<div class="pos-container">

    <div class="pos-heading">

        <div>
            <span class="pos-eyebrow">QUICKBILL CHECKOUT</span>
            <h1 style="color:aqua;">Point of Sale</h1>
            <p style="color: white;">Scan products, manage your cart and complete sales.</p>
        </div>

        <div class="pos-status">
            <span></span>
            Billing system ready
        </div>

    </div>

    <div class="pos-layout">

        <!-- PRODUCT SECTION -->

        <section class="pos-products">

            <div class="pos-section-heading">

                <div>
                    <h2>Products</h2>
                    <p>Select or scan a product to add it to your cart.</p>
                </div>

                <span class="product-count">
                    <?= count($products) ?> Products
                </span>

            </div>

            <!-- Barcode input -->

            <div class="barcode-section">

                <label for="barcode" class="barcode-label">
                    <i data-lucide="scan-barcode"></i>
                    Barcode Scanner Input
                </label>

                <input
                    type="text"
                    id="barcode"
                    placeholder="Scan or enter barcode and press Enter..."
                    autocomplete="off"
                    autofocus>

            </div>

            <!-- Product search -->

            <div class="pos-search-area">

                <i data-lucide="search"></i>

                <input
                    type="text"
                    id="search"
                    placeholder="Search product by name, SKU or barcode..."
                    autocomplete="off">

            </div>

            <div id="results" class="pos-results"></div>

            <!-- Camera scanner -->

            <div class="scanner-section">

                <div class="scanner-heading">

                    <div>
                        <h3>Camera Barcode Scanner</h3>
                        <p id="scanner-status">Scanner stopped</p>
                    </div>

                    <span
                        id="scanner-indicator"
                        class="scanner-indicator">
                    </span>

                </div>

                <div id="reader" class="scanner-reader"></div>

                <div class="scanner-controls">

                    <button
                        type="button"
                        id="start-scanner">

                        <i data-lucide="camera"></i>
                        Start Scanning

                    </button>

                    <button
                        type="button"
                        id="stop-scanner"
                        disabled>

                        <i data-lucide="camera-off"></i>
                        Stop Scanning

                    </button>

                </div>

            </div>

        </section>

        <!-- CART SECTION -->

        <section class="pos-cart-panel">

            <div class="pos-cart-title">

                <div class="cart-icon">
                    <i data-lucide="shopping-cart"></i>
                </div>

                <div>
                    <h2>Current Bill</h2>
                    <p>Review your selected products</p>
                </div>

            </div>

            <div class="cart-table-wrapper">

                <table class="pos-cart-table">

                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Qty</th>
                            <th>Price</th>
                            <th>Amount</th>
                            <th></th>
                        </tr>
                    </thead>

                    <tbody id="cart">

                        <tr>
                            <td colspan="5" class="empty-cart">
                                <i data-lucide="shopping-basket"></i>
                                <p>Your cart is empty</p>
                                <span>Add products to start billing.</span>
                            </td>
                        </tr>

                    </tbody>

                </table>

            </div>

            <!-- Bill discount -->

            <div class="bill-discount">

                <label for="bill-disc">
                    Bill Discount (%)
                </label>

                <input
                    type="number"
                    id="bill-disc"
                    min="0"
                    max="100"
                    step="0.01"
                    value="0">

            </div>

            <!-- Bill totals -->

            <div class="pos-total-area">

                <div class="total-line">
                    <span>Subtotal</span>
                    <strong id="sub">₹0.00</strong>
                </div>

                <div class="total-line">
                    <span>Discount</span>
                    <strong id="discount">₹0.00</strong>
                </div>

                <div class="total-line">
                    <span>GST</span>
                    <strong id="tax">₹0.00</strong>
                </div>

                <div class="total-line grand-total">
                    <span>Total Payable</span>
                    <strong id="total">₹0.00</strong>
                </div>

            </div>

            <!-- Checkout -->

            <button
                type="button"
                id="pay"
                class="pos-checkout-btn">

                <i data-lucide="credit-card"></i>
                Proceed to Payment

            </button>

            <!-- Cart actions -->

            <div class="pos-action-buttons">

                <button type="button" id="hold">
                    <i data-lucide="pause"></i>
                    Hold Bill
                </button>

                <button type="button" id="retrieve">
                    <i data-lucide="rotate-ccw"></i>
                    Retrieve Bill
                </button>

                <button type="button" id="clear">
                    <i data-lucide="trash-2"></i>
                    Clear
                </button>

            </div>

            <div class="keyboard-hint">
                Keyboard shortcuts:
                F1 Search · F2 Barcode · F4 Hold · F5 Retrieve · F8 Pay
            </div>

        </section>

    </div>

</div>

<!-- PAYMENT MODAL -->

<div id="modal" class="payment-modal" style="display:none;">

    <div class="payment-dialog">

        <div class="payment-header">

            <div class="payment-icon">
                <i data-lucide="wallet"></i>
            </div>

            <div>
                <h2>Complete Payment</h2>
                <p>Choose your payment method.</p>
            </div>

            <button type="button" id="cancel" aria-label="Close payment">
                &times;
            </button>

        </div>

        <div class="payment-due">
            <span>Amount Due</span>
            <strong id="due">₹0.00</strong>
        </div>

        <!-- UPI QR -->

        <div class="upi-section">

            <h3>UPI Payment</h3>

            <div id="upi-qr"></div>

            <p id="upi-amount">Scan QR to pay</p>

            <small>
                Demo payment request only. No bank verification is performed.
            </small>

        </div>

        <!-- Payment methods -->

        <div class="payment-methods">

            <label>
                <input
                    type="number"
                    id="cash"
                    min="0"
                    step="0.01"
                    value="0">
                <span>Cash Amount (₹)</span>
            </label>

            <label>
                <input
                    type="number"
                    id="upi"
                    min="0"
                    step="0.01"
                    value="0">
                <span>UPI Amount (₹)</span>
            </label>

            <label>
                <input
                    type="number"
                    id="card"
                    min="0"
                    step="0.01"
                    value="0"
                    readonly>
                <span>Card Amount (₹)</span>
            </label>

        </div>

        <button
            type="button"
            id="card-demo-open"
            class="demo-card-btn">

            <i data-lucide="credit-card"></i>
            Open Demo Card Payment

        </button>

        <div class="payment-balance">

            <div>
                <span>Remaining</span>
                <strong id="remaining">₹0.00</strong>
            </div>

            <div>
                <span>Change</span>
                <strong id="change">₹0.00</strong>
            </div>

        </div>

        <div class="payment-actions">

            <button type="button" id="confirm">
                Confirm Payment
            </button>

            <button type="button" id="cancel">
                Cancel
            </button>

        </div>

        <p class="payment-disclaimer">
            UPI and card transactions are recorded as demo payments.
            They are not verified with a bank or payment gateway.
        </p>

    </div>

</div>

<!-- DEMO CARD MODAL -->

<div id="cardModal" class="payment-modal" style="display:none;">

    <div class="demo-card-dialog">

        <div class="demo-card-header">

            <div>
                <h2>Card Payment</h2>
                <span class="demo-label">DEMO MODE</span>
            </div>

            <button
                type="button"
                id="card-demo-cancel"
                aria-label="Close">
                &times;
            </button>

        </div>

        <div class="demo-card-visual">

            <div class="demo-card-top">
                <span>QUICKBILL</span>
                <i data-lucide="credit-card"></i>
            </div>

            <div class="demo-card-number">
                **** **** **** 4242
            </div>

            <div class="demo-card-bottom">
                <span>DEMO CUSTOMER</span>
                <span>12/30</span>
            </div>

        </div>

        <div class="demo-amount-box">

            <span>Payment Amount</span>
            <strong id="card-demo-amount">₹0.00</strong>

        </div>

        <p id="card-demo-message">
            This is a simulated card transaction. No real payment will occur.
        </p>

        <div class="demo-card-actions">

            <button
                type="button"
                id="card-demo-success">
                Simulate Successful Payment
            </button>

            <button
                type="button"
                id="card-demo-cancel">
                Cancel
            </button>

        </div>

    </div>

</div>

<!-- PRODUCT DATA -->

<script>
    const PRODUCTS = <?= json_encode(
                            $products,
                            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                        ) ?>;

    const CSRF = <?= json_encode($_SESSION['csrf']) ?>;
</script>

<!-- LIBRARIES -->

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>

<script src="https://unpkg.com/html5-qrcode"></script>

<!-- MAIN POS JAVASCRIPT -->

<script src="assets/js/script.js"></script>

<!-- CAMERA BARCODE SCANNER -->

<script>
    let barcodeScanner = null;
    let scannerRunning = false;
    let scannerStarting = false;

    const startButton = document.getElementById('start-scanner');
    const stopButton = document.getElementById('stop-scanner');

    const scannerStatus = document.getElementById('scanner-status');
    const scannerIndicator = document.getElementById('scanner-indicator');

    function updateScannerUI(running, message) {

        scannerRunning = running;

        scannerStatus.textContent = message;

        scannerIndicator.classList.toggle('active', running);

        startButton.disabled = running || scannerStarting;

        stopButton.disabled = !running;
    }

    async function startBarcodeScanner() {

        if (scannerRunning || scannerStarting) {
            return;
        }

        if (typeof Html5Qrcode === 'undefined') {

            scannerStatus.textContent = 'Scanner library not loaded';

            return;
        }

        scannerStarting = true;

        startButton.disabled = true;

        scannerStatus.textContent = 'Starting camera...';

        try {

            barcodeScanner = new Html5Qrcode('reader');

            await barcodeScanner.start({
                    facingMode: 'environment'
                },

                {
                    fps: 10,

                    qrbox: {
                        width: 250,
                        height: 120
                    }
                },

                (decodedText) => {

                    const barcodeInput = document.getElementById('barcode');

                    barcodeInput.value = decodedText;

                    barcodeInput.dispatchEvent(
                        new KeyboardEvent('keydown', {
                            key: 'Enter',
                            bubbles: true
                        })
                    );

                    stopBarcodeScanner();
                },

                () => {}
            );

            scannerStarting = false;

            updateScannerUI(true, 'Camera scanning is active');

        } catch (error) {

            scannerStarting = false;

            barcodeScanner = null;

            updateScannerUI(
                false,
                'Unable to start camera. Check permissions.'
            );

            console.error('Scanner start error:', error);
        }
    }

    async function stopBarcodeScanner() {

        if (scannerStarting) {
            scannerStatus.textContent = 'Camera is starting. Please wait.';
            return;
        }

        if (!barcodeScanner || !scannerRunning) {
            return;
        }

        stopButton.disabled = true;

        scannerStatus.textContent = 'Stopping camera...';

        try {

            await barcodeScanner.stop();

            await barcodeScanner.clear();

            barcodeScanner = null;

            updateScannerUI(false, 'Scanner stopped');

        } catch (error) {

            console.error('Scanner stop error:', error);

            scannerStatus.textContent = 'Could not stop scanner';

            stopButton.disabled = false;
        }
    }

    startButton.addEventListener('click', startBarcodeScanner);

    stopButton.addEventListener('click', stopBarcodeScanner);

    document.addEventListener('visibilitychange', () => {

        if (document.hidden && scannerRunning) {
            stopBarcodeScanner();
        }
    });

    if (window.lucide) {
        lucide.createIcons();
    }
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>