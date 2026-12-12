/**
 * QuickBill POS — universal barcode scanner.
 * File: assets/js/barcode-scanner.js
 * Needs: assets/vendor/html5-qrcode.min.js and assets/js/script.js (QB)
 *
 * The scanner accepts ANY barcode it can read — the product does not have to
 * exist in the shop's product list:
 *
 *   camera / photo / typed code / USB scanner
 *        -> api/barcode_lookup.php
 *             "local"     product is in MySQL        -> added to the bill
 *             "external"  found in an open catalog   -> cashier reviews, sets price/GST/stock, saves
 *             "unknown"   nobody lists the code      -> cashier types the details, saves
 *        -> api/product_create.php stores the new product under that barcode,
 *           so the next scan of the same code is a normal "local" hit.
 *
 * Public API (window.QBScanner):
 *   open({ mode: 'pos' | 'field', target: <input>, autoStart: true })
 *   close()
 *   lookup(code, format)     look a code up without the camera (search box, USB scanner)
 *   isOpen()
 *
 * Events fired on document:
 *   qb:cart             detail = cart snapshot, whenever the scanner changed the bill
 *   qb:product-created  detail = product, after a new product was saved
 */
(function () {
    'use strict';

    var QB = window.QB;
    if (!QB) { return; }

    /** Same code must leave the camera view for this long before it counts as a new scan. */
    var REPEAT_GAP_MS = 1800;
    var STORAGE_CAMERA = 'qb_scan_camera';
    var STORAGE_AUTOADD = 'qb_scan_autoadd';
    var GST_RATES = [0, 5, 12, 18, 28];

    var STATUS_TEXT = {
        idle: 'Camera off',
        starting: 'Starting camera…',
        scanning: 'Scanning',
        looking: 'Looking up…',
        paused: 'Paused',
        error: 'Camera unavailable'
    };

    var state = {
        mode: 'pos',          // 'pos' = look up + bill, 'field' = just fill an input
        target: null,         // input filled in field mode
        reader: null,         // Html5Qrcode instance
        live: false,          // camera is running
        starting: false,
        paused: false,        // a review form is open: ignore camera reads
        busy: false,          // a lookup request is in flight
        lastCode: '',
        lastSeen: 0,
        torch: null,
        torchOn: false,
        cameraError: false,   // the last attempt to start the camera failed
        current: null,        // { product, inCart, qty } shown in the result panel
        pending: null,        // { barcode, format, suggestion } for the review form
        audio: null
    };

    var el = {};  // DOM references, filled by build()

    /* ======================================================================
     * Markup
     * ====================================================================== */

    function build() {
        if (el.modal) { return; }
        var modal = document.createElement('div');
        modal.className = 'modal scan-modal';
        modal.id = 'scannerModal';
        modal.hidden = true;
        modal.innerHTML =
            '<div class="modal-dialog scan-dialog" role="dialog" aria-modal="true" aria-labelledby="scanTitle">' +
              '<div class="modal-head">' +
                '<h2 id="scanTitle"><i data-lucide="scan-barcode"></i>Scan barcode</h2>' +
                '<span class="scan-status" id="scanStatus" data-state="idle" role="status">Camera off</span>' +
                '<button type="button" class="icon-btn" data-modal-close aria-label="Close scanner"><i data-lucide="x"></i></button>' +
              '</div>' +
              '<div class="scan-body" id="scanBody">' +
                '<div class="scan-camera">' +
                  '<div class="scan-view" id="scanView">' +
                    '<div id="scanReader"></div>' +
                    '<div class="scan-frame" aria-hidden="true"><span class="scan-laser"></span></div>' +
                    '<div class="scan-placeholder" id="scanPlaceholder"></div>' +
                  '</div>' +
                  '<div class="scan-controls">' +
                    '<button type="button" class="btn btn-scan" id="scanStart"><i data-lucide="camera"></i>Start camera</button>' +
                    '<button type="button" class="btn btn-secondary" id="scanStop" hidden><i data-lucide="camera-off"></i>Stop camera</button>' +
                    '<select id="scanCameraSelect" aria-label="Choose camera" hidden></select>' +
                    '<button type="button" class="icon-btn" id="scanTorch" title="Flashlight" aria-label="Toggle flashlight" hidden><i data-lucide="flashlight"></i></button>' +
                    '<label class="btn btn-secondary" for="scanFile" title="Read a barcode from a photo"><i data-lucide="image"></i>Scan a photo</label>' +
                    '<input type="file" id="scanFile" accept="image/*" class="visually-hidden">' +
                  '</div>' +
                  '<div class="scan-divider">or type it</div>' +
                  '<form id="scanManualForm" class="input-group" autocomplete="off">' +
                    '<input type="text" id="scanManualInput" maxlength="128" inputmode="text" spellcheck="false" autocapitalize="off" ' +
                           'placeholder="Type or paste any barcode number" aria-label="Barcode number">' +
                    '<button type="submit" class="btn btn-primary"><i data-lucide="search"></i>Look up</button>' +
                  '</form>' +
                  '<label class="check" id="scanAutoAddWrap"><input type="checkbox" id="scanAutoAdd"><span>Add products I already stock straight to the bill</span></label>' +
                  '<p class="scan-formats">Reads EAN-13, EAN-8, UPC-A, UPC-E, Code 128, Code 39, Code 93, ITF, Codabar, GS1 DataBar, QR, Data Matrix, PDF417 and Aztec. ' +
                    'Any code can be scanned — if it is not in your product list yet, you can save it on the spot.</p>' +
                '</div>' +
                '<div class="scan-result" id="scanResult" aria-live="polite"></div>' +
              '</div>' +
            '</div>';
        document.body.appendChild(modal);

        el.modal = modal;
        el.body = modal.querySelector('#scanBody');
        el.status = modal.querySelector('#scanStatus');
        el.view = modal.querySelector('#scanView');
        el.placeholder = modal.querySelector('#scanPlaceholder');
        el.start = modal.querySelector('#scanStart');
        el.stop = modal.querySelector('#scanStop');
        el.cameraSelect = modal.querySelector('#scanCameraSelect');
        el.torch = modal.querySelector('#scanTorch');
        el.file = modal.querySelector('#scanFile');
        el.manualForm = modal.querySelector('#scanManualForm');
        el.manualInput = modal.querySelector('#scanManualInput');
        el.autoAdd = modal.querySelector('#scanAutoAdd');
        el.autoAddWrap = modal.querySelector('#scanAutoAddWrap');
        el.result = modal.querySelector('#scanResult');

        el.autoAdd.checked = readStore(STORAGE_AUTOADD) !== '0';
        el.autoAdd.addEventListener('change', function () { writeStore(STORAGE_AUTOADD, el.autoAdd.checked ? '1' : '0'); });

        el.start.addEventListener('click', function () { startCamera(); });
        el.stop.addEventListener('click', function () { stopCamera().then(function () { showPlaceholder('idle'); }); });
        el.cameraSelect.addEventListener('change', function () {
            writeStore(STORAGE_CAMERA, el.cameraSelect.value);
            stopCamera().then(function () { startCamera(el.cameraSelect.value); });
        });
        el.torch.addEventListener('click', toggleTorch);
        el.file.addEventListener('change', onFileChosen);
        el.manualForm.addEventListener('submit', function (event) {
            event.preventDefault();
            var value = el.manualInput.value;
            if (value.trim() === '') { el.manualInput.focus(); return; }
            el.manualInput.value = '';
            el.manualInput.blur();
            handleCode(value, '', 'manual');
        });

        el.result.addEventListener('click', onResultClick);
        el.result.addEventListener('change', onResultChange);
        el.result.addEventListener('submit', onResultSubmit);

        modal.addEventListener('qb:modal-close', function () {
            stopCamera();
            state.paused = false;
            state.busy = false;
            state.current = null;
            state.pending = null;
            state.lastCode = '';
        });

        document.addEventListener('visibilitychange', function () {
            if (document.hidden && state.live) {
                stopCamera().then(function () { showPlaceholder('idle'); });
            }
        });

        showPlaceholder('idle');
        renderIdle();
        QB.icons();
    }

    /* ======================================================================
     * Small helpers
     * ====================================================================== */

    function readStore(key) { try { return window.localStorage.getItem(key); } catch (e) { return null; } }
    function writeStore(key, value) { try { window.localStorage.setItem(key, value); } catch (e) { /* private mode */ } }
    var esc = QB.escapeHtml;

    function setStatus(name, text) {
        el.status.setAttribute('data-state', name);
        el.status.textContent = text || STATUS_TEXT[name] || '';
    }

    /** Status pill that matches what the scanner is doing right now. */
    function syncStatus() {
        if (state.busy) { setStatus('looking'); }
        else if (state.starting) { setStatus('starting'); }
        else if (state.live && state.paused) { setStatus('paused', 'Paused — finish form'); }
        else if (state.live) { setStatus('scanning', 'Scanning — hold a barcode in the frame'); }
        else if (state.cameraError) { setStatus('error'); }
        else { setStatus('idle'); }
    }

    function formatLabel(format) {
        if (!format) { return ''; }
        var names = { QR_CODE: 'QR code', DATA_MATRIX: 'Data Matrix', PDF_417: 'PDF417', AZTEC: 'Aztec', CODABAR: 'Codabar', ITF: 'ITF',
            RSS_14: 'GS1 DataBar', RSS_EXPANDED: 'GS1 DataBar Exp.' };
        return names[format] || String(format).replace(/_/g, '-').replace(/^CODE-/, 'Code ');
    }

    function codeChip(code, format) {
        var label = formatLabel(format);
        return '<span class="scan-code">' + esc(code) + (label ? '<em>' + esc(label) + '</em>' : '') + '</span>';
    }

    function emit(name, detail) {
        document.dispatchEvent(new CustomEvent(name, { detail: detail }));
    }

    /** Short beep + vibration + green flash so the cashier knows the read worked. */
    function feedback() {
        try {
            var AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (AudioCtx) {
                state.audio = state.audio || new AudioCtx();
                if (state.audio.state === 'suspended') { state.audio.resume(); }
                var osc = state.audio.createOscillator();
                var gain = state.audio.createGain();
                osc.type = 'square';
                osc.frequency.value = 1320;
                gain.gain.value = 0.06;
                osc.connect(gain);
                gain.connect(state.audio.destination);
                osc.start();
                osc.stop(state.audio.currentTime + 0.09);
            }
        } catch (e) { /* sound is optional */ }
        try { if (navigator.vibrate) { navigator.vibrate(60); } } catch (e) { /* optional */ }
        el.view.classList.remove('is-hit');
        void el.view.offsetWidth;
        el.view.classList.add('is-hit');
    }

    /* ======================================================================
     * Camera
     * ====================================================================== */

    function supportedFormats() {
        var F = window.Html5QrcodeSupportedFormats;
        if (!F) { return undefined; }
        return [F.EAN_13, F.EAN_8, F.UPC_A, F.UPC_E, F.CODE_128, F.CODE_39, F.CODE_93, F.ITF, F.CODABAR,
            F.RSS_14, F.RSS_EXPANDED, F.QR_CODE, F.DATA_MATRIX, F.PDF_417, F.AZTEC].filter(function (f) { return f !== undefined; });
    }

    /**
     * Use the browser's built-in BarcodeDetector only when it really supports the
     * retail symbologies; otherwise the bundled ZXing decoder is used.
     */
    function nativeDetectorUsable() {
        if (!('BarcodeDetector' in window) || typeof window.BarcodeDetector.getSupportedFormats !== 'function') {
            return Promise.resolve(false);
        }
        return window.BarcodeDetector.getSupportedFormats().then(function (formats) {
            return ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'qr_code'].every(function (f) {
                return formats.indexOf(f) !== -1;
            });
        }).catch(function () { return false; });
    }

    function createReader(useNative) {
        return new window.Html5Qrcode('scanReader', {
            formatsToSupport: supportedFormats(),
            useBarCodeDetectorIfSupported: useNative,
            experimentalFeatures: { useBarCodeDetectorIfSupported: useNative },
            verbose: false
        });
    }

    function showPlaceholder(kind, message) {
        var html;
        if (kind === 'error') {
            html = '<i data-lucide="camera-off"></i><strong>Camera not available</strong><p>' + esc(message) + '</p>';
        } else if (kind === 'starting') {
            html = '<div class="spinner"></div><strong>Starting camera…</strong><p>Allow camera access if your browser asks.</p>';
        } else {
            html = '<i data-lucide="scan-line"></i><strong>Camera is off</strong>' +
                '<p>Press “Start camera” and hold a barcode inside the frame. The back camera is used when the device has one.</p>';
        }
        el.placeholder.innerHTML = html;
        QB.icons();
    }

    function cameraErrorMessage(error) {
        var name = (error && error.name) || '';
        var text = String((error && error.message) || error || '');
        if (name === 'NotAllowedError' || name === 'SecurityError' || /permission|denied|not allowed/i.test(text)) {
            return 'Camera permission is blocked. Allow the camera for this site in your browser settings and try again. ' +
                'If this page is shown inside another page, open it in its own tab. You can still type the barcode or scan a photo.';
        }
        if (name === 'NotFoundError' || name === 'OverconstrainedError' || /not found|no camera/i.test(text)) {
            return 'No camera was found on this device. Type the barcode, scan a photo, or use a USB barcode scanner.';
        }
        if (name === 'NotReadableError' || name === 'AbortError' || /in use|could not start/i.test(text)) {
            return 'The camera is being used by another app or tab. Close it and try again, or type the barcode.';
        }
        return 'The camera could not be started on this device. Type the barcode or scan a photo instead.';
    }

    function startCamera(deviceId) {
        if (state.live || state.starting) { return Promise.resolve(); }

        if (!window.Html5Qrcode) {
            state.cameraError = true;
            setStatus('error');
            showPlaceholder('error', 'The scanner library did not load. Reload the page, or type the barcode instead.');
            return Promise.resolve();
        }
        if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            state.cameraError = true;
            setStatus('error');
            showPlaceholder('error', 'Browsers only allow the camera on HTTPS pages or on http://localhost. ' +
                'Open the site over HTTPS (or on localhost) to scan with the camera. Typing the barcode and USB scanners work everywhere.');
            return Promise.resolve();
        }

        state.starting = true;
        state.cameraError = false;
        syncStatus();
        showPlaceholder('starting');
        el.start.disabled = true;

        var chosen = deviceId || readStore(STORAGE_CAMERA) || '';
        var size = { width: { ideal: 1280 }, height: { ideal: 720 } };

        function attempt(useDevice, useNative) {
            if (state.reader) {
                try { state.reader.clear(); } catch (e) { /* nothing rendered yet */ }
            }
            state.reader = createReader(useNative);
            var camera = useDevice ? { deviceId: { exact: chosen } } : { facingMode: 'environment' };
            var constraints = useDevice
                ? { deviceId: { exact: chosen }, width: size.width, height: size.height }
                : { facingMode: { ideal: 'environment' }, width: size.width, height: size.height };
            return state.reader.start(camera, {
                fps: 12,
                disableFlip: false,
                videoConstraints: constraints,
                // Wide box: 1D retail barcodes are much wider than they are tall.
                qrbox: function (width, height) {
                    return { width: Math.max(120, Math.floor(width * 0.88)), height: Math.max(90, Math.floor(height * 0.62)) };
                }
            }, onCameraRead, function () { /* no code in this frame — normal */ });
        }

        return nativeDetectorUsable().then(function (useNative) {
            return attempt(chosen !== '', useNative).catch(function (error) {
                // A remembered camera may have been unplugged: fall back to "any back camera".
                if (chosen !== '') {
                    writeStore(STORAGE_CAMERA, '');
                    chosen = '';
                    return attempt(false, useNative);
                }
                throw error;
            });
        }).then(function () {
            state.starting = false;
            state.live = true;
            el.view.classList.add('is-live');
            el.start.hidden = true;
            el.start.disabled = false;
            el.stop.hidden = false;
            syncStatus();
            listCameras();
            detectTorch();
        }).catch(function (error) {
            state.starting = false;
            state.live = false;
            el.start.disabled = false;
            el.start.hidden = false;
            el.stop.hidden = true;
            el.view.classList.remove('is-live');
            state.cameraError = true;
            setStatus('error');
            showPlaceholder('error', cameraErrorMessage(error));
            if (window.console) { console.warn('QuickBill scanner: camera could not start', error); }
        });
    }

    function stopCamera() {
        var reader = state.reader;
        state.torch = null;
        state.torchOn = false;
        if (el.torch) { el.torch.hidden = true; el.torch.classList.remove('is-on'); }

        var done = function () {
            state.live = false;
            state.starting = false;
            if (el.view) { el.view.classList.remove('is-live'); }
            if (el.start) { el.start.hidden = false; el.start.disabled = false; }
            if (el.stop) { el.stop.hidden = true; }
            if (el.status && !state.cameraError) { setStatus('idle'); }
        };

        if (!reader || !state.live) {
            done();
            return Promise.resolve();
        }
        return reader.stop().then(function () {
            try { reader.clear(); } catch (e) { /* already clean */ }
        }).catch(function () { /* camera was already stopped */ }).then(done);
    }

    /** After permission is granted the browser reveals camera names. */
    function listCameras() {
        if (!window.Html5Qrcode || typeof window.Html5Qrcode.getCameras !== 'function') { return; }
        window.Html5Qrcode.getCameras().then(function (cameras) {
            if (!cameras || cameras.length < 2) {
                el.cameraSelect.hidden = true;
                return;
            }
            var activeId = '';
            try {
                var settings = state.reader.getRunningTrackSettings();
                activeId = (settings && settings.deviceId) || '';
            } catch (e) { /* not critical */ }

            el.cameraSelect.innerHTML = cameras.map(function (camera, index) {
                return '<option value="' + esc(camera.id) + '"' + (camera.id === activeId ? ' selected' : '') + '>' +
                    esc(camera.label || ('Camera ' + (index + 1))) + '</option>';
            }).join('');
            el.cameraSelect.hidden = false;
        }).catch(function () { el.cameraSelect.hidden = true; });
    }

    function detectTorch() {
        try {
            var torch = state.reader.getRunningTrackCameraCapabilities().torchFeature();
            if (torch && torch.isSupported()) {
                state.torch = torch;
                el.torch.hidden = false;
            }
        } catch (e) { /* no torch on this camera */ }
    }

    function toggleTorch() {
        if (!state.torch) { return; }
        var next = !state.torchOn;
        state.torch.apply(next).then(function () {
            state.torchOn = next;
            el.torch.classList.toggle('is-on', next);
        }).catch(function () { QB.toast('The flashlight could not be switched on this device.', 'warning'); });
    }

    /** Fallback when live video is not possible: read the code from a photo. */
    function onFileChosen() {
        var file = el.file.files && el.file.files[0];
        el.file.value = '';
        if (!file) { return; }
        if (!window.Html5Qrcode) {
            QB.toast('The scanner library did not load. Type the barcode instead.', 'error');
            return;
        }
        var wasLive = state.live;
        state.busy = true;
        setStatus('looking', 'Reading photo…');

        stopCamera().then(function () {
            return nativeDetectorUsable();
        }).then(function (useNative) {
            if (state.reader) {
                try { state.reader.clear(); } catch (e) { /* fine */ }
            }
            state.reader = createReader(useNative);
            return state.reader.scanFileV2(file, false);
        }).then(function (result) {
            try { state.reader.clear(); } catch (e) { /* fine */ }
            state.busy = false;
            var format = result && result.result && result.result.format ? result.result.format.formatName : '';
            handleCode(result.decodedText, format, 'photo');
        }).catch(function () {
            try { state.reader.clear(); } catch (e) { /* fine */ }
            state.busy = false;
            syncStatus();
            QB.toast('No barcode could be read from that photo. Take a sharper, closer picture, or type the number.', 'warning', 5000);
        }).then(function () {
            if (wasLive && el.modal && !el.modal.hidden) { startCamera(); }
        });
    }

    function onCameraRead(text, result) {
        var format = '';
        try { format = result.result.format.formatName || ''; } catch (e) { /* format is optional */ }
        handleCode(text, format, 'camera');
    }

    /* ======================================================================
     * Scan pipeline
     * ====================================================================== */

    /**
     * Every code — camera, photo, typed, USB scanner — comes through here.
     * Duplicate-read protection: the camera sees the same barcode ~12 times a
     * second, so a code is only accepted again after it has been out of view for
     * REPEAT_GAP_MS. Showing the product again then counts as a second scan.
     */
    function handleCode(raw, format, source) {
        var code = String(raw === null || raw === undefined ? '' : raw).replace(/[\u0000-\u001F\u007F]/g, '').trim();
        if (code === '') { return; }
        var now = Date.now();

        if (source === 'camera') {
            if (state.paused || state.busy) { return; }
            if (code === state.lastCode && now - state.lastSeen < REPEAT_GAP_MS) {
                state.lastSeen = now;
                return;
            }
        } else if (state.busy) {
            return;
        }
        state.lastCode = code;
        state.lastSeen = now;
        format = String(format || '').toUpperCase().replace(/[^A-Z0-9_]/g, '');
        feedback();

        if (state.mode === 'field') {
            fillField(code);
            return;
        }
        lookup(code, format);
    }

    /** Field mode (product form): put the code into the input and close. */
    function fillField(code) {
        if (code.length > 128) {
            QB.toast('That code is longer than 128 characters and cannot be stored as a product barcode.', 'warning', 5000);
            return;
        }
        if (state.target) {
            state.target.value = code;
            state.target.dispatchEvent(new Event('input', { bubbles: true }));
            state.target.dispatchEvent(new Event('change', { bubbles: true }));
        }
        QB.toast('Barcode captured: ' + code, 'success');
        QB.closeModal(el.modal);
        if (state.target) { state.target.focus(); }
    }

    function lookup(code, format) {
        state.busy = true;
        state.current = null;
        state.pending = null;
        syncStatus();
        renderLoading(code, format);

        return QB.api('api/barcode_lookup.php', { params: { code: code, format: format } }).then(function (data) {
            state.busy = false;
            if (data.status === 'local') {
                return showLocalProduct(data.product, data.barcode, data.format);
            }
            // Not in the shop's list: open the review / manual form and pause camera reads.
            state.paused = true;
            state.pending = { barcode: data.barcode, format: data.format || '', suggestion: data.suggestion || null };
            renderProductForm(data);
        }).catch(function (error) {
            state.busy = false;
            renderError(error.message, code, format);
        }).then(syncStatus);
    }

    function cartQty(cart, productId) {
        var qty = 0;
        ((cart && cart.items) || []).forEach(function (item) {
            if (Number(item.product_id) === Number(productId)) { qty = Number(item.quantity); }
        });
        return qty;
    }

    function showLocalProduct(product, barcode, format) {
        state.paused = false;
        state.current = { product: product, barcode: barcode, format: format, inCart: false, qty: 1, note: null };
        el.body.classList.remove('is-reviewing');

        if (!el.autoAdd.checked) {
            renderProduct();
            return Promise.resolve();
        }
        return addCurrentToCart(1);
    }

    function addCurrentToCart(quantity) {
        var current = state.current;
        if (!current) { return Promise.resolve(); }
        return QB.api('api/cart.php', { method: 'POST', body: { action: 'add', product_id: current.product.id, quantity: quantity } })
            .then(function (data) {
                current.inCart = true;
                current.qty = cartQty(data.cart, current.product.id);
                current.note = null;
                emit('qb:cart', data.cart);
                if (state.current === current) { renderProduct(); }
            })
            .catch(function (error) {
                if (error.data && error.data.cart) {
                    emit('qb:cart', error.data.cart);
                    var inBill = cartQty(error.data.cart, current.product.id);
                    current.inCart = inBill > 0;
                    current.qty = inBill > 0 ? inBill : 1;
                }
                current.note = error.message;
                if (state.current === current) { renderProduct(); }
            });
    }

    function setCurrentQuantity(quantity) {
        var current = state.current;
        if (!current) { return; }
        quantity = Math.max(0, Math.min(9999, parseInt(quantity, 10) || 0));

        if (!current.inCart) {
            current.qty = Math.max(1, quantity);
            renderProduct();
            return;
        }
        QB.api('api/cart.php', { method: 'POST', body: { action: 'update', product_id: current.product.id, quantity: quantity } })
            .then(function (data) {
                emit('qb:cart', data.cart);
                var inBill = cartQty(data.cart, current.product.id);
                current.inCart = inBill > 0;
                current.qty = inBill > 0 ? inBill : 1;
                current.note = inBill > 0 ? null : 'Removed from the bill.';
                if (state.current === current) { renderProduct(); }
            })
            .catch(function (error) {
                if (error.data && error.data.cart) {
                    emit('qb:cart', error.data.cart);
                    current.qty = cartQty(error.data.cart, current.product.id) || current.qty;
                }
                current.note = error.message;
                if (state.current === current) { renderProduct(); }
            });
    }

    /* ======================================================================
     * Result panel rendering
     * ====================================================================== */

    function paint(html) {
        el.result.innerHTML = html;
        QB.icons();
        QB.hues(el.result);
    }

    function renderIdle() {
        el.body.classList.remove('is-reviewing');
        paint(
            '<div class="scan-idle">' +
              '<i data-lucide="barcode"></i>' +
              '<strong>Scan any barcode</strong>' +
              '<p>It does not need to be in your product list.</p>' +
              '<ol>' +
                '<li><span><b>In your list</b> — it goes straight onto the bill. Scan it again to add one more.</span></li>' +
                '<li><span><b>Not in your list</b> — open product catalogs are checked online. You review the details and set your own price, GST and stock.</span></li>' +
                '<li><span><b>Not listed anywhere</b> — type the name and price once. It is saved under that barcode for next time.</span></li>' +
              '</ol>' +
            '</div>'
        );
    }

    function renderLoading(code, format) {
        paint(
            '<div class="scan-loading">' +
              '<div class="spinner"></div>' + codeChip(code, format) +
              '<p>Checking your product list, then the online catalogs…</p>' +
            '</div>'
        );
    }

    function renderError(message, code, format) {
        el.body.classList.remove('is-reviewing');
        state.paused = false;
        paint(
            '<div class="scan-banner scan-banner-error"><i data-lucide="circle-alert"></i><div><strong>That code could not be looked up</strong>' +
              esc(message) + '</div></div>' +
            (code ? codeChip(code.length > 80 ? code.slice(0, 80) + '…' : code, format) : '') +
            '<div class="scan-actions">' +
              (code && code.length <= 128 ? '<button type="button" class="btn btn-secondary" data-act="retry"><i data-lucide="rotate-cw"></i>Try again</button>' : '') +
              '<button type="button" class="btn btn-scan" data-act="next"><i data-lucide="scan-line"></i>Scan another</button>' +
            '</div>'
        );
        state.pending = code ? { barcode: code, format: format || '', suggestion: null } : null;
    }

    function productMedia(product) {
        if (product.image_url) {
            return '<img src="' + esc(product.image_url) + '" alt="" loading="lazy">';
        }
        return '<span class="thumb-fallback" data-hue="' + esc(product.category_id || 0) + '">' +
            esc(String(product.name || '?').trim().charAt(0).toUpperCase()) + '</span>';
    }

    function renderProduct() {
        var current = state.current;
        if (!current) { return; }
        var p = current.product;
        var stock = Number(p.stock_qty);
        var gstText = (QB.page.pricesIncludeGst ? 'incl. ' : '+ ') + Number(p.gst_percent) + '% GST';
        var banner;

        if (current.note) {
            banner = '<div class="scan-banner scan-banner-error"><i data-lucide="triangle-alert"></i><div><strong>' +
                (current.inCart ? 'Quantity not changed' : 'Not added to the bill') + '</strong>' + esc(current.note) + '</div></div>';
        } else if (current.inCart) {
            banner = '<div class="scan-banner scan-banner-local"><i data-lucide="circle-check"></i><div><strong>Added to the bill</strong>' +
                current.qty + ' in this bill · ' + stock + ' in stock. Scan it again to add one more.</div></div>';
        } else {
            banner = '<div class="scan-banner scan-banner-local"><i data-lucide="package-check"></i><div><strong>Found in your product list</strong>' +
                (stock > 0 ? stock + ' in stock. Choose a quantity and add it to the bill.' : 'This product is out of stock.') + '</div></div>';
        }

        var meta = [p.brand, p.category_name, p.sku].filter(Boolean).map(esc).join(' · ');
        var html = banner + codeChip(current.barcode || p.barcode || '', current.format) +
            '<div class="scan-product">' +
              '<div class="scan-product-media">' + productMedia(p) + '</div>' +
              '<div><h3>' + esc(p.name) + '</h3><p>' + meta + '</p>' +
              '<p class="scan-price">' + esc(QB.money(p.selling_price)) + ' <small>' + esc(gstText) + '</small></p></div>' +
            '</div>';

        if (stock > 0 || current.inCart) {
            html += '<div class="scan-qty"><span>' + (current.inCart ? 'Quantity in bill' : 'Quantity') + '</span>' +
                '<div class="stepper">' +
                  '<button type="button" data-step="-1" aria-label="Decrease quantity"><i data-lucide="minus"></i></button>' +
                  '<input type="number" id="scanQty" value="' + current.qty + '" min="' + (current.inCart ? 0 : 1) + '" max="9999" step="1" inputmode="numeric" aria-label="Quantity">' +
                  '<button type="button" data-step="1" aria-label="Increase quantity"><i data-lucide="plus"></i></button>' +
                '</div></div>';
        }

        html += '<div class="scan-actions">';
        if (!current.inCart && stock > 0) {
            html += '<button type="button" class="btn btn-primary" data-act="add"><i data-lucide="plus"></i>Add to bill</button>';
        }
        html += '<button type="button" class="btn btn-scan" data-act="next"><i data-lucide="scan-line"></i>Scan next</button>' +
            '<button type="button" class="btn btn-secondary" data-modal-close><i data-lucide="check"></i>Done</button></div>';
        paint(html);
    }

    function categoryOptions(selectedId) {
        var options = '<option value="">No category</option>';
        (QB.page.categories || []).forEach(function (category) {
            options += '<option value="' + esc(category.id) + '"' + (Number(selectedId) === Number(category.id) ? ' selected' : '') + '>' +
                esc(category.name) + '</option>';
        });
        return options + '<option value="__new">+ New category…</option>';
    }

    /**
     * Review form for a barcode that is not in the shop's list.
     * data.status === 'external': descriptive fields are pre-filled from a catalog.
     * data.status === 'unknown':  every field is empty — nothing is invented.
     * In both cases the selling price, GST and stock are typed by the cashier.
     */
    function renderProductForm(data) {
        var s = data.suggestion || {};
        var external = data.status === 'external';
        var useNewCategory = external && !data.category_match_id && s.category;
        var defaultGst = QB.page.defaultGst !== undefined ? Number(QB.page.defaultGst) : 18;
        var banner;

        if (external) {
            banner = '<div class="scan-banner scan-banner-external"><i data-lucide="globe"></i><div><strong>Found in ' + esc(s.source) + '</strong>' +
                'This product is not in your list yet. Check the details below — they come from a public catalog and may be incomplete or wrong. ' +
                'Then enter <b>your</b> selling price, GST and stock.</div></div>';
        } else {
            var titles = {
                not_listed: 'No catalog knows this barcode',
                lookup_unavailable: 'Online catalogs could not be reached',
                not_a_retail_code: 'Not a standard retail barcode',
                check_digit: 'This number may have been misread',
                lookup_disabled: 'New barcode'
            };
            banner = '<div class="scan-banner scan-banner-unknown"><i data-lucide="package-plus"></i><div><strong>' +
                esc(titles[data.reason] || 'New barcode') + '</strong>' + esc(data.message || '') + '</div></div>';
        }

        var gstOptions = GST_RATES.map(function (rate) { return '<option value="' + rate + '">'; }).join('');
        var imageBlock = '';
        if (external && s.image_url) {
            imageBlock =
                '<div class="scan-suggest-image">' +
                  '<img src="' + esc(s.image_url) + '" alt="Catalog photo" referrerpolicy="no-referrer" loading="lazy">' +
                  (s.image_savable
                      ? '<label class="check"><input type="checkbox" name="use_image" checked><span>Save this catalog photo with the product</span></label>'
                      : '<span class="hint">Catalog photo (preview only)</span>') +
                '</div>';
        }

        el.body.classList.add('is-reviewing');
        paint(
            banner +
            '<form class="scan-form" id="scanProductForm" novalidate autocomplete="off">' +
              '<div>' + codeChip(data.barcode, data.format) + '</div>' +
              '<div class="field" data-field="name"><label for="spName">Product name <span class="req">*</span></label>' +
                '<input type="text" id="spName" name="name" maxlength="190" value="' + esc(s.name || '') + '" required></div>' +
              '<div class="field-row">' +
                '<div class="field" data-field="brand"><label for="spBrand">Brand</label>' +
                  '<input type="text" id="spBrand" name="brand" maxlength="120" value="' + esc(s.brand || '') + '" placeholder="Optional"></div>' +
                '<div class="field" data-field="category_id"><label for="spCategory">Category</label>' +
                  '<select id="spCategory" name="category_id">' + categoryOptions(data.category_match_id) + '</select></div>' +
              '</div>' +
              '<div class="field" data-field="new_category" id="spNewCategoryWrap" hidden><label for="spNewCategory">New category name</label>' +
                '<input type="text" id="spNewCategory" name="new_category" maxlength="100" value="' + esc(useNewCategory ? s.category : '') + '"></div>' +
              (external || s.description
                  ? '<div class="field" data-field="description"><label for="spDescription">Description</label>' +
                    '<textarea id="spDescription" name="description" rows="2" maxlength="2000" placeholder="Optional">' + esc(s.description || '') + '</textarea></div>'
                  : '') +
              imageBlock +
              '<div class="scan-required">' +
                '<p class="scan-required-title"><i data-lucide="store"></i>Your shop\'s price, tax and stock — never taken from a catalog</p>' +
                '<div class="field-row">' +
                  '<div class="field" data-field="selling_price"><label for="spPrice">Selling price (' + esc(QB.currency) + ') <span class="req">*</span></label>' +
                    '<input type="number" id="spPrice" name="selling_price" min="0.01" step="0.01" inputmode="decimal" placeholder="0.00" required></div>' +
                  '<div class="field" data-field="gst_percent"><label for="spGst">GST % <span class="req">*</span></label>' +
                    '<input type="number" id="spGst" name="gst_percent" min="0" max="100" step="0.01" inputmode="decimal" list="spGstRates" value="' + esc(defaultGst) + '" required>' +
                    '<datalist id="spGstRates">' + gstOptions + '</datalist></div>' +
                '</div>' +
                '<div class="field-row">' +
                  '<div class="field" data-field="stock"><label for="spStock">Stock on hand <span class="req">*</span></label>' +
                    '<input type="number" id="spStock" name="stock" min="0" max="1000000" step="1" inputmode="numeric" placeholder="How many do you have?" required></div>' +
                  '<div class="field" data-field="purchase_price"><label for="spCost">Purchase price (' + esc(QB.currency) + ')</label>' +
                    '<input type="number" id="spCost" name="purchase_price" min="0" step="0.01" inputmode="decimal" placeholder="Optional"></div>' +
                '</div>' +
                '<span class="hint">GST is pre-filled with your shop default (' + esc(defaultGst) + '%). Change it if this product uses another rate.</span>' +
              '</div>' +
              '<div class="scan-actions">' +
                '<button type="submit" class="btn btn-primary" data-submit="bill"><i data-lucide="shopping-cart"></i>Save &amp; add to bill</button>' +
                '<button type="submit" class="btn btn-secondary" data-submit="save"><i data-lucide="save"></i>Save only</button>' +
                '<button type="button" class="btn btn-ghost" data-act="next">Cancel</button>' +
              '</div>' +
              (external ? '<p class="scan-source">Suggested details: ' + esc(s.source) +
                  (/^Open /.test(s.source || '') ? ' (open data, ODbL licence)' : '') + '. Coverage of public catalogs is incomplete, so not every barcode is found.</p>' : '') +
            '</form>'
        );

        var categorySelect = el.result.querySelector('#spCategory');
        if (useNewCategory) { categorySelect.value = '__new'; }
        toggleNewCategory();

        // Put the cursor where typing is needed first (skip on touch screens to keep the keyboard closed).
        if (!('ontouchstart' in window)) {
            var first = el.result.querySelector(s.name ? '#spPrice' : '#spName');
            if (first) { setTimeout(function () { first.focus(); }, 50); }
        }
    }

    function toggleNewCategory() {
        var select = el.result.querySelector('#spCategory');
        var wrap = el.result.querySelector('#spNewCategoryWrap');
        if (!select || !wrap) { return; }
        wrap.hidden = select.value !== '__new';
    }

    function showFormErrors(form, errors, message) {
        form.querySelectorAll('.field.has-error').forEach(function (field) { field.classList.remove('has-error'); });
        form.querySelectorAll('.field-error, .scan-form-error').forEach(function (node) { node.remove(); });

        var firstInvalid = null;
        Object.keys(errors || {}).forEach(function (name) {
            var field = form.querySelector('[data-field="' + name + '"]');
            if (!field) { return; }
            field.classList.add('has-error');
            var note = document.createElement('small');
            note.className = 'field-error';
            note.textContent = errors[name];
            field.appendChild(note);
            if (name === 'new_category') { field.hidden = false; }
            firstInvalid = firstInvalid || field.querySelector('input, select, textarea');
        });

        if (message && !firstInvalid) {
            var banner = document.createElement('div');
            banner.className = 'scan-banner scan-banner-error scan-form-error';
            banner.innerHTML = '<i data-lucide="circle-alert"></i><div>' + esc(message) + '</div>';
            form.insertBefore(banner, form.firstChild);
            QB.icons();
            banner.scrollIntoView({ block: 'nearest' });
        }
        if (firstInvalid) { firstInvalid.focus(); }
    }

    /** Same checks the server makes, so the cashier gets instant feedback. */
    function validateForm(values, addToBill) {
        var errors = {};
        if (values.name.length < 2) { errors.name = 'Enter the product name.'; }
        if (!(Number(values.selling_price) > 0)) { errors.selling_price = 'Enter your selling price.'; }
        if (values.gst_percent === '' || !(Number(values.gst_percent) >= 0 && Number(values.gst_percent) <= 100)) {
            errors.gst_percent = 'Enter the GST % (0 to 100).';
        }
        if (values.stock === '' || !/^\d+$/.test(values.stock)) {
            errors.stock = 'Enter the stock you have (a whole number).';
        } else if (addToBill && Number(values.stock) < 1) {
            errors.stock = 'Stock must be at least 1 to add it to the bill.';
        }
        if (values.purchase_price !== '' && !(Number(values.purchase_price) >= 0)) { errors.purchase_price = 'Enter a valid purchase price.'; }
        if (values.category_id === '__new' && values.new_category.length < 2) { errors.new_category = 'Enter the new category name.'; }
        return errors;
    }

    function onResultSubmit(event) {
        var form = event.target;
        if (form.id !== 'scanProductForm') { return; }
        event.preventDefault();
        if (!state.pending || form.dataset.saving === '1') { return; }

        var submitter = event.submitter || document.activeElement;
        var addToBill = !(submitter && submitter.getAttribute && submitter.getAttribute('data-submit') === 'save');
        var value = function (name) {
            var input = form.elements[name];
            return input ? String(input.value).trim() : '';
        };
        var values = {
            name: value('name'), brand: value('brand'), description: value('description'),
            category_id: value('category_id'), new_category: value('new_category'),
            selling_price: value('selling_price'), purchase_price: value('purchase_price'),
            gst_percent: value('gst_percent'), stock: value('stock')
        };

        var errors = validateForm(values, addToBill);
        if (Object.keys(errors).length) {
            showFormErrors(form, errors);
            return;
        }

        var suggestion = state.pending.suggestion;
        var useImage = form.elements.use_image ? form.elements.use_image.checked : false;
        var body = {
            barcode: state.pending.barcode,
            barcode_format: state.pending.format,
            name: values.name,
            brand: values.brand,
            description: values.description,
            category_id: values.category_id === '__new' ? '' : values.category_id,
            new_category: values.category_id === '__new' ? values.new_category : '',
            selling_price: values.selling_price,
            purchase_price: values.purchase_price,
            gst_percent: values.gst_percent,
            stock: values.stock,
            external_source: suggestion ? suggestion.source : '',
            image_url: suggestion ? suggestion.image_url : '',
            use_image: useImage,
            add_to_cart: addToBill
        };

        form.dataset.saving = '1';
        var buttons = form.querySelectorAll('button');
        buttons.forEach(function (button) { button.disabled = true; });

        QB.api('api/product_create.php', { method: 'POST', body: body }).then(function (data) {
            QB.toast(data.message, 'success');
            emit('qb:product-created', data.product);
            if (data.cart) { emit('qb:cart', data.cart); }

            // Make the new category available for the next unknown barcode.
            if (data.product.category_id && data.product.category_name) {
                QB.page.categories = QB.page.categories || [];
                var known = QB.page.categories.some(function (c) { return Number(c.id) === Number(data.product.category_id); });
                if (!known) { QB.page.categories.push({ id: data.product.category_id, name: data.product.category_name }); }
            }

            var inBill = cartQty(data.cart, data.product.id);
            state.paused = false;
            state.current = {
                product: data.product, barcode: data.product.barcode, format: state.pending ? state.pending.format : '',
                inCart: inBill > 0, qty: inBill > 0 ? inBill : 1,
                note: addToBill && inBill === 0 ? 'The product was saved, but it could not be added to the bill.' : null
            };
            state.pending = null;
            // The cashier just handled this code: do not re-read it while it is still in front of the camera.
            state.lastSeen = Date.now();
            el.body.classList.remove('is-reviewing');
            renderProduct();
            syncStatus();
        }).catch(function (error) {
            delete form.dataset.saving;
            buttons.forEach(function (button) { button.disabled = false; });

            if (error.data && error.data.conflict && error.data.product) {
                // Someone saved this barcode in the meantime: treat it as a normal local product.
                QB.toast(error.message, 'info');
                showLocalProduct(error.data.product, state.pending.barcode, state.pending.format).then(syncStatus);
                return;
            }
            showFormErrors(form, (error.data && error.data.errors) || {}, error.message);
        });
    }

    function onResultClick(event) {
        var step = event.target.closest('[data-step]');
        if (step && state.current) {
            var input = el.result.querySelector('#scanQty');
            var next = (parseInt(input.value, 10) || 0) + Number(step.getAttribute('data-step'));
            setCurrentQuantity(next);
            return;
        }

        var action = event.target.closest('[data-act]');
        if (!action) { return; }
        var act = action.getAttribute('data-act');

        if (act === 'add' && state.current) {
            action.disabled = true;
            addCurrentToCart(state.current.qty);
        } else if (act === 'retry' && state.pending) {
            lookup(state.pending.barcode, state.pending.format);
        } else if (act === 'next') {
            resume();
        }
    }

    function onResultChange(event) {
        if (event.target.id === 'scanQty') {
            setCurrentQuantity(event.target.value);
        } else if (event.target.id === 'spCategory') {
            toggleNewCategory();
            if (event.target.value === '__new') {
                var input = el.result.querySelector('#spNewCategory');
                if (input) { input.focus(); }
            }
        }
    }

    /** Back to "ready for the next barcode". */
    function resume() {
        state.paused = false;
        state.busy = false;
        state.current = null;
        state.pending = null;
        state.lastSeen = Date.now();   // the code that is still in view must not fire again immediately
        renderIdle();
        syncStatus();
    }

    /* ======================================================================
     * Public API
     * ====================================================================== */

    function open(options) {
        options = options || {};
        build();
        state.mode = options.mode === 'field' ? 'field' : 'pos';
        state.target = options.target || null;
        state.paused = false;
        state.busy = false;
        state.current = null;
        state.pending = null;
        state.lastCode = '';

        var fieldMode = state.mode === 'field';
        el.body.classList.toggle('is-field-mode', fieldMode);
        el.body.classList.remove('is-reviewing');
        el.result.hidden = fieldMode;
        el.autoAddWrap.hidden = fieldMode;
        el.modal.querySelector('#scanTitle').lastChild.textContent = fieldMode ? 'Scan barcode into the form' : 'Scan barcode';
        el.modal.querySelector('.scan-dialog').style.maxWidth = fieldMode ? '520px' : '';
        if (state.cameraError) { state.cameraError = false; setStatus('idle'); showPlaceholder('idle'); }
        renderIdle();

        QB.openModal(el.modal);
        if (options.autoStart !== false) {
            startCamera();
        }
    }

    function close() {
        if (el.modal) { QB.closeModal(el.modal); }
    }

    function isOpen() {
        return !!(el.modal && !el.modal.hidden);
    }

    /** Look a typed / USB-scanned code up without starting the camera. */
    function lookupCode(code, format) {
        if (!isOpen() || state.mode !== 'pos') {
            open({ mode: 'pos', autoStart: false });
        }
        handleCode(code, format || '', 'manual');
    }

    window.QBScanner = { open: open, close: close, isOpen: isOpen, lookup: lookupCode };
})();
