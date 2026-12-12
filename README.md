# QuickBill POS

A complete Point of Sale and Inventory Management System for small retail, grocery, stationery and electronics shops.

- **Backend:** Core PHP (no framework), MySQL / MariaDB, PDO prepared statements, PHP sessions
- **Frontend:** HTML5, CSS3, Vanilla JavaScript, Lucide icons, Inter font
- **Scanner:** html5-qrcode (bundled in `assets/vendor/`, no CDN needed)
- **No Node.js, React, Vue or build step.** Copy the folder, import one SQL file, log in.

---

## Contents

1. [What it does](#1-what-it-does)
2. [Requirements](#2-requirements)
3. [Install on XAMPP](#3-install-on-xampp)
4. [Default admin](#4-default-admin)
5. [Shop settings](#5-shop-settings)
6. [How the barcode scanner works](#6-how-the-barcode-scanner-works)
7. [Testing the barcode scanner](#7-testing-the-barcode-scanner)
8. [Feature test checklist](#8-feature-test-checklist)
9. [Deploy on Hostinger](#9-deploy-on-hostinger)
10. [Security notes](#10-security-notes)
11. [Project structure](#11-project-structure)
12. [Database](#12-database)
13. [Development stages](#13-development-stages)
14. [Troubleshooting](#14-troubleshooting)
15. [Known limits](#15-known-limits)

---

## 1. What it does

| Area | Features |
|---|---|
| Login | Admin login, bcrypt password hashing, session protection, login throttling, CSRF tokens, forced change of the demo password |
| Dashboard | Today's revenue, total sales, products, categories, low-stock count, 7-day sales chart, payment mix, recent sales, low-stock alerts, best sellers — all read from MySQL |
| Products | Add, edit, view, delete, search, category and stock filters, image upload, SKU, barcode, purchase price, selling price, GST %, stock, low-stock level |
| Categories | Add, edit, delete, product counts |
| POS billing | Search by name / SKU / barcode, tap-to-add product tiles, camera scanner, USB scanner support, cart with quantity controls, bill discount (₹ or %), GST, stock validation |
| Hold bills | Park a bill, serve the next customer, bring the bill back later (stored in MySQL) |
| Checkout | Split payment across Cash, UPI and Card, remaining balance, change due, underpayment blocked, everything saved in one database transaction |
| Receipt | Printable 58 mm and 80 mm thermal layouts |
| Inventory | Stock overview, add / remove / set count, low-stock alerts, full stock history, per-product movement |
| Sales | Sales list, invoice search, date filter, sale details, payment breakdown, daily summary |

---

## 2. Requirements

- PHP **8.0 or newer** (developed and tested on PHP 8.2) with these extensions: `pdo_mysql`, `curl`, `mbstring`, `fileinfo`
- MySQL 5.7+ or MariaDB 10.3+ (tested on MariaDB 10.11)
- Apache with `.htaccess` support (XAMPP and Hostinger both qualify)
- A modern browser. Camera scanning needs **HTTPS or `http://localhost`** — this is a browser rule, not a QuickBill rule.

XAMPP 8.x already includes all of the above.

---

## 3. Install on XAMPP

1. **Copy the folder.** Put `quickbill-pos` inside `C:\xampp\htdocs\` so that you have `C:\xampp\htdocs\quickbill-pos\index.php`.
2. **Start services.** Open the XAMPP Control Panel and start **Apache** and **MySQL**.
3. **Import the database.**
   - Open <http://localhost/phpmyadmin>
   - Click **Import** (top menu, with no database selected)
   - Choose `quickbill-pos/database/quickbill.sql` and click **Import**
   - The file creates the `quickbill` database, all tables, sample categories, 28 sample products and the demo admin.
4. **Check the connection settings.** Open `config/db.php`. The XAMPP defaults are already filled in (host `127.0.0.1`, port `3306`, database `quickbill`, user `root`, empty password):

   ```php
   define('DB_HOST', getenv('QB_DB_HOST') ?: '127.0.0.1');
   define('DB_PORT', getenv('QB_DB_PORT') ?: '3306');
   define('DB_NAME', getenv('QB_DB_NAME') ?: 'quickbill');
   define('DB_USER', getenv('QB_DB_USER') ?: 'root');
   define('DB_PASS', getenv('QB_DB_PASS') !== false ? getenv('QB_DB_PASS') : '');
   ```

   Change them only if your MySQL uses a different user, password or port. The `getenv(...)` part lets a server override the values with environment variables; on XAMPP it is simply ignored.
5. **Open the app:** <http://localhost/quickbill-pos/>

> Importing `quickbill.sql` again **drops and recreates every QuickBill table**. Use it to reset to a clean demo, never on a shop with real sales.

---

## 4. Default admin

| Username | Password |
|---|---|
| `admin` | `Admin@123` |

- Only the bcrypt hash is stored in the `users` table. There is no plain-text password anywhere in the project.
- A yellow banner asks you to change the demo password until you do. Open the user menu (top right) → **Change password** (`profile.php`) and set your own password (8 characters or more).
- After 5 wrong passwords the account is locked for 5 minutes.

**Forgot the password?** Run this once in a terminal to create a new hash:

```
php -r "echo password_hash('YourNewPassword', PASSWORD_DEFAULT);"
```

Then in phpMyAdmin run (paste the hash you got):

```sql
UPDATE users SET password_hash = 'PASTE_HASH_HERE', failed_attempts = 0, locked_until = NULL WHERE username = 'admin';
```

---

## 5. Shop settings

Edit `config/app.php`:

| Setting | Meaning |
|---|---|
| `SHOP_NAME`, `SHOP_ADDRESS`, `SHOP_PHONE`, `SHOP_GSTIN` | Printed on every receipt |
| `RECEIPT_FOOTER` | Last line of the receipt |
| `CURRENCY_SYMBOL`, `APP_TIMEZONE` | Default `₹` and `Asia/Kolkata` |
| `PRICES_INCLUDE_GST` | `false` = GST is added on top of the selling price. `true` = selling prices already include GST (MRP style) |
| `DEFAULT_GST_PERCENT` | Pre-filled GST for new products (default 18) |
| `DEFAULT_LOW_STOCK_THRESHOLD` | Pre-filled low-stock level (default 5) |
| `EXTERNAL_LOOKUP_ENABLED` | Turn online catalog lookup on or off |
| `LOOKUP_CONTACT_EMAIL` | **Set your own e-mail.** The Open Food Facts projects ask every app to identify itself with a contact address |
| `UPCITEMDB_ENABLED` | Extra catalog for general merchandise (free trial tier, about 100 lookups a day per IP) |

---

## 6. How the barcode scanner works

**Any barcode can be scanned and sold.** The scanner never refuses a code because the product is missing from your list. What changes is where the product details come from:

```
Scan / type a code
      │
      ▼
1. Your own products table ──► found ──► added to the bill
      │ not found
      ▼
2. Online catalogs (asked by the PHP server, not the browser)
      │    Open Food Facts · Open Products Facts · Open Beauty Facts · Open Pet Food Facts · UPCitemdb
      │
      ├─► found ──► name, brand, category, photo and description are suggested
      │             you check them and type YOUR selling price, GST and stock
      │             ──► saved to your products ──► added to the bill
      │ not found, or catalogs unreachable
      ▼
3. Manual form ──► you type name, category, price, GST and stock
                  ──► saved with that barcode ──► added to the bill
```

After step 2 or 3 the product is in your own database, so the next scan of the same code is instant (step 1).

**Supported formats:** EAN-13, EAN-8, UPC-A, UPC-E, Code 128, Code 39, Code 93, ITF, Codabar, GS1 DataBar, QR, Data Matrix, PDF417, Aztec.

**Four ways to enter a code**

| Method | Where |
|---|---|
| Phone / laptop camera | **Scan barcode** button on the POS (or `F4`) |
| Photo of a barcode | **Scan a photo** inside the scanner window |
| Typing or pasting | The box inside the scanner window, or the POS search box + Enter |
| USB / Bluetooth barcode scanner | Just scan while the POS page is open — no button needed |

**Rules the scanner follows**

- Barcodes are text, never numbers, so leading zeros are kept (`036000291452` stays `036000291452`).
- A UPC-A code and the same code written as EAN-13 with a leading `0` are treated as one product, so no duplicates.
- One barcode can belong to only one product (unique index in MySQL).
- Holding a code in front of the camera adds it **once**. Take it away and show it again to add one more.
- Prices are never copied from an online catalog. The cashier always enters the selling price and stock, and confirms GST.
- Nothing is invented. If no catalog knows the code, the form is empty and says so.
- Online lookups have a 6-second timeout. If a catalog is down, the cashier simply gets the manual form — no technical error is shown.
- Codes that are not retail product numbers (for example a QR code with a web link, or your own shelf tag `SHELF-0042`) skip the online step and go straight to the manual form.

---

## 7. Testing the barcode scanner

### Without a camera (works everywhere)

Open **POS Billing → Scan barcode** and type these into the "Or type it" box:

| Type this | Format | What should happen |
|---|---|---|
| `8901000001016` | EAN-13 | Basmati Rice 1kg is added to the bill (local product) |
| `96385074` | EAN-8 | Pocket Eraser is added |
| `036000291452` | UPC-A, leading zero | USB-C Charging Cable 1m is added |
| `0036000291452` | same code as EAN-13 | The **same** cable is found — no duplicate |
| `QB-LED-9W` | Code 128 text | LED Bulb 9W is added |
| `3017620422003` | EAN-13 | Not local → found online (Nutella). A review form opens with price and stock **empty** |
| `5449000000996` | EAN-13 | Not local → found online (Coca-Cola) |
| `8901999999998` | EAN-13 | Not local, not in any catalog → empty manual form |
| `SHELF-TAG-0042` | free text | Not a retail code → manual form straight away |
| `8901000001017` | wrong check digit | Warning that the number may be misread; you may still save it |

The two online examples need an internet connection on the server. Catalog contents change over time, so if one of them stops being listed, you will get the manual form instead — that is the designed fallback.

### With a camera

1. Open the POS on `http://localhost/quickbill-pos/` (laptop webcam) **or** on an `https://` address (phone).
2. Press **Scan barcode**. The browser asks for camera permission — choose **Allow**.
3. Hold a product barcode inside the frame, 10–20 cm away, in good light. The back camera is chosen automatically on phones; use the camera drop-down to switch.
4. A beep and a green flash confirm the read.

To test without real products, display a barcode image on another screen, or print one from any free online barcode generator using the numbers in the table above.

### Using a phone on the same Wi-Fi

Browsers block the camera on plain `http://192.168.x.x` addresses. Options:

- Use **Scan a photo** (opens the phone's camera app and reads the picture) — works over plain HTTP.
- Or serve the app over HTTPS: enable SSL in XAMPP and open `https://192.168.x.x/quickbill-pos/` (accept the certificate warning), or use a tunnel such as ngrok or Cloudflare Tunnel.
- On Hostinger with SSL enabled the camera works normally.

### USB barcode scanner

Plug it in, open **POS Billing**, and scan. A USB scanner behaves like a very fast keyboard that ends with Enter; QuickBill recognises that pattern anywhere on the POS page. Known products go straight to the bill, unknown ones open the lookup window.

### If the camera is blocked

The scanner window shows what went wrong (permission denied, no camera, camera in use, page not secure) and keeps **Scan a photo** and manual entry available, so billing never stops.

---

## 8. Feature test checklist

Log in first with `admin` / `Admin@123`.

| # | Test | Steps | Expected |
|---|---|---|---|
| 1 | Login and logout | Enter a wrong password, then the right one. Use the user menu → **Sign out**. Then open `dashboard.php` directly | Wrong password is refused. After sign-out every page sends you back to the login page |
| 2 | Product CRUD | **Products → Add product**, fill the form, save. Then edit it, view it and delete it | Product appears in the list, changes are saved, delete asks for confirmation |
| 3 | Products on the POS | Open **POS Billing** | The new product is shown as a tile with price and stock |
| 4 | Search | Type part of a name, a SKU (`SKU-000001`) or a barcode in the POS search box | The tile list narrows as you type. Enter on an exact barcode or SKU adds it |
| 5 | Scanner reads a code | See section 7 | Code and format are shown in the scanner window |
| 6 | Local barcode → cart | Scan or type `8901000001016` | Basmati Rice 1kg is added |
| 7 | Unknown barcode → online lookup | Type `3017620422003` | "Found in Open Food Facts" with suggested details |
| 8 | Review and save online product | Press save with an empty price → error. Enter price and stock → **Save & add to bill** | Product is created in **Products** and added to the bill |
| 9 | Manual unknown product | Type `SHELF-TAG-0042`, fill the form, save | Product is created with that barcode and added to the bill |
| 10 | Scan twice | Scan the same code again | Quantity becomes 2, no second line |
| 11 | Stock limits | Tap **Detergent Powder 1kg** (2 in stock) three times; tap **Instant Noodles 70g** (0 in stock) | Third tap is refused with a message; the out-of-stock tile cannot be added |
| 12 | Discount and GST | Add items, choose **%** and type `10` | Subtotal, discount, GST and total update. Check against the receipt |
| 13 | Split payment | **Charge** → enter part in UPI, part in Card, rest in Cash | Received / balance / change update live |
| 14 | Underpayment blocked | Enter less than the total | **Complete sale** stays disabled and shows how much is short |
| 15 | Checkout saves everything | Complete the sale, then open **Sales** and the sale's detail page | Sale, items and each payment row are listed |
| 16 | Stock history | **Inventory → Stock history** | One "Sale" row per item sold with the quantity change and the invoice number |
| 17 | Receipts | On the receipt page switch **58 mm / 80 mm** and press **Print** | Shop name, invoice no., date, items, GST, discount, total, payments, change |
| 18 | Hold and retrieve | Add items → **Hold** → name it. Refresh the page. Press **Held** → **Retrieve** | The bill comes back exactly as it was |
| 19 | Mobile and desktop | Open the app on a phone, or shrink the browser window | Sidebar becomes a drawer, the cart becomes a full-screen panel with a floating "items / total" bar |

Useful POS keys: `F2` search box, `F4` scanner, `F9` charge.

**Checking in phpMyAdmin**

```sql
SELECT invoice_no, subtotal, discount_amount, gst_amount, total_amount, amount_received, change_due FROM sales ORDER BY id DESC LIMIT 5;
SELECT * FROM sale_items  ORDER BY id DESC LIMIT 10;
SELECT * FROM payments    ORDER BY id DESC LIMIT 10;
SELECT * FROM stock_history ORDER BY id DESC LIMIT 10;
```

---

## 9. Deploy on Hostinger

1. **Create the database.** hPanel → **Databases → MySQL Databases** → create a database and a user. Note the database name, user name and password (they look like `u123456789_quickbill`).
2. **Prepare the SQL file.** Shared hosting does not let you create databases from SQL. Open `database/quickbill.sql` in a text editor and delete the two lines marked `[LOCAL ONLY]`:

   ```sql
   CREATE DATABASE IF NOT EXISTS `quickbill` ...;   -- [LOCAL ONLY]
   USE `quickbill`;                                  -- [LOCAL ONLY]
   ```

3. **Import.** hPanel → **phpMyAdmin** → select your new database → **Import** → choose the edited file.
4. **Upload the files.** hPanel → **File Manager** → `public_html`. Upload the *contents* of `quickbill-pos` (for the main domain) or the folder itself (for `yourdomain.com/quickbill-pos`). Uploading a ZIP and extracting it is fastest. Make sure hidden `.htaccess` files are included.
5. **Edit `config/db.php`** in File Manager:

   ```php
   define('DB_HOST', 'localhost');
   define('DB_PORT', '3306');
   define('DB_NAME', 'u123456789_quickbill');
   define('DB_USER', 'u123456789_admin');
   define('DB_PASS', 'your-database-password');
   ```

   Each line in the file starts as `define('DB_X', getenv(...) ?: 'default');` — replace everything after the comma with your plain value, as shown above.
6. **Turn on HTTPS.** hPanel → **Security → SSL** → install the free certificate and enable **Force HTTPS**. HTTPS is required for the camera and makes the session cookie `Secure` automatically.
7. **PHP version.** hPanel → **Advanced → PHP Configuration** → choose PHP 8.1 or newer. Check that `curl`, `pdo_mysql`, `mbstring` and `fileinfo` are ticked under PHP extensions.
8. **Folder permission.** `assets/images/products/` must be writable by PHP (755 is normally enough on Hostinger).
9. **First login.** Sign in with `admin` / `Admin@123` and change the password immediately. Then edit `config/app.php` with your shop details and your contact e-mail.
10. **Go live with clean data.** Delete the sample products you do not sell, or empty the sample rows before opening the shop.

---

## 10. Security notes

| Requirement | Where it is done |
|---|---|
| PDO prepared statements | Every query. Emulated prepares are off (`config/db.php`) |
| Input validation | Server-side in every form handler and API (`includes/functions.php` validators) |
| Output escaping | `e()` wraps `htmlspecialchars()`; JavaScript uses `QB.escapeHtml()` |
| CSRF protection | Token on every POST form and `X-CSRF-Token` header on every API call; checked with `hash_equals()` |
| Session security | HttpOnly, SameSite, Secure on HTTPS, strict mode, ID regenerated at login, idle timeout (`includes/auth.php`) |
| Password hashing | `password_hash()` / `password_verify()`, rehash on login when needed |
| Upload validation | Size limit, real MIME type check (not the file extension), image header check, random file name, script execution disabled in the upload folder |
| Protected pages | `require_login()` at the top of every page and API |
| Server-side checkout | The cart stores only product IDs and quantities. Prices, GST, discount and totals are recalculated from MySQL at checkout. A total sent by the browser is used only to detect that the bill changed |
| Transactions | Checkout locks product rows (`SELECT … FOR UPDATE`), writes sale, items, payments, stock and history, and commits or rolls back as one unit |
| Credentials | `config/`, `includes/` and `database/` are blocked by `.htaccess`; include files refuse direct access |
| Errors | Raw database errors go to the PHP error log; visitors see a plain message |
| Stock integrity | Stock changes only through `change_stock()`, which always writes a `stock_history` row with reason and quantity |

---

## 11. Project structure

```
quickbill-pos/
├── index.php                 Redirects to dashboard or login
├── login.php                 Admin sign-in
├── logout.php                Sign-out (POST + CSRF)
├── dashboard.php             Overview
├── products.php              Product list, add, edit, view, delete
├── categories.php            Category management
├── inventory.php             Stock overview, adjustments, history
├── pos.php                   Billing screen
├── checkout.php              Payment and sale completion
├── receipt.php               58 mm / 80 mm printable receipt
├── sales.php                 Sales list, detail, daily summary
├── profile.php               Change password
├── .htaccess                 Apache hardening
├── README.md
│
├── api/
│   ├── barcode_lookup.php    Local → online catalogs → unknown
│   ├── product_search.php    POS tile search
│   ├── product_create.php    Save a scanned product
│   ├── cart.php              Cart add / update / remove / clear / discount
│   └── held_bills.php        Hold, list, retrieve, discard
│
├── assets/
│   ├── css/style.css
│   ├── js/
│   │   ├── script.js         Shared helpers (QB.api, toasts, modals)
│   │   ├── nav.js            Sidebar and menus
│   │   ├── barcode-scanner.js  Universal scanner
│   │   ├── pos.js            Billing screen
│   │   ├── checkout.js       Payment calculator
│   │   └── products.js       Product, category and inventory forms
│   ├── vendor/               html5-qrcode and Lucide (local copies)
│   ├── images/logo.png
│   ├── images/products/      Uploaded product photos
│   └── video/                Reserved for your own media
│
├── config/
│   ├── app.php               Shop and app settings
│   └── db.php                Database connection
│
├── includes/
│   ├── auth.php              Sessions, login, CSRF
│   ├── functions.php         Validation, barcodes, bill maths, stock, lookups
│   ├── header.php  sidebar.php  footer.php
│
└── database/quickbill.sql    Schema + sample data
```

`cart.php`, `held_bills.php`, `checkout.js`, `pos.js`, `profile.php`, `config/app.php` and `assets/vendor/` are additions to the requested structure. They keep each file focused and let the app run with no internet connection (except online barcode lookup and the Inter web font, which falls back to the system font).

---

## 12. Database

Database name: `quickbill` (utf8mb4, InnoDB).

| Table | Purpose |
|---|---|
| `users` | Admin accounts (bcrypt hash, lockout fields) |
| `categories` | Product categories (unique name) |
| `products` | Catalog. Unique `sku`, unique `barcode` (VARCHAR), DECIMAL prices, `stock_qty` |
| `sales` | One row per invoice (unique `invoice_no`, totals, received, change) |
| `sale_items` | Lines of each sale with a snapshot of name, price and GST |
| `payments` | One row per method used; UPI and Card rows are flagged `is_demo = 1` |
| `stock_history` | Every stock change: type, quantity change, stock after, reason, user, linked sale |
| `held_bills`, `held_bill_items` | Parked bills |
| `barcode_lookup_cache` | Remembers online catalog answers to avoid repeat requests |

Invoice numbers look like `QB-20260115-000042` (date + sale ID), so they are unique and sortable.

---

## 13. Development stages

| Stage | Scope | Files |
|---|---|---|
| 1 | Database schema and sample data | `database/quickbill.sql` |
| 2 | Configuration and DB connection | `config/db.php`, `config/app.php` |
| 3 | Authentication | `includes/auth.php`, `login.php`, `logout.php`, `index.php`, `profile.php` |
| 4 | Shared layout | `includes/header.php`, `sidebar.php`, `footer.php`, `assets/css/style.css`, `assets/js/script.js`, `nav.js` |
| 5 | Products and categories | `products.php`, `categories.php`, `assets/js/products.js` |
| 6 | Inventory | `inventory.php`, `change_stock()` in `includes/functions.php` |
| 7 | POS and cart | `pos.php`, `api/product_search.php`, `api/cart.php`, `api/held_bills.php`, `assets/js/pos.js` |
| 8 | Universal barcode scanner | `api/barcode_lookup.php`, `api/product_create.php`, `assets/js/barcode-scanner.js` |
| 9 | Checkout, payments, receipt | `checkout.php`, `assets/js/checkout.js`, `receipt.php` |
| 10 | Sales reports and dashboard | `sales.php`, `dashboard.php` |

---

## 14. Troubleshooting

| Problem | Fix |
|---|---|
| "Database connection failed" | MySQL is not running, the SQL file was not imported, or `config/db.php` has the wrong user / password / port |
| Blank page or error 500 | Look at the PHP error log (`C:\xampp\php\logs\php_error_log` or `C:\xampp\apache\logs\error.log`). On Hostinger: hPanel → PHP Configuration → enable error log |
| Camera button says "not available" | Page is not on HTTPS or localhost, permission was denied (click the lock icon in the address bar → allow camera), or another app is using the camera. Use **Scan a photo** or type the code meanwhile |
| Every unknown code goes to the manual form, even Nutella | The server cannot reach the online catalogs. In `C:\xampp\php\php.ini` make sure `extension=curl` is enabled and `curl.cainfo` points to a CA bundle (XAMPP ships one at `C:\xampp\apache\bin\curl-ca-bundle.crt`). Restart Apache |
| Image upload fails | The file is over 2 MB or not JPG / PNG / WEBP / GIF, or `assets/images/products/` is not writable |
| Logged out too often | Raise `SESSION_IDLE_TIMEOUT` in `config/app.php` |
| Login sends you straight back to the login page ("Your form session expired") | The browser is not keeping the session cookie. Allow cookies for the site. This also happens when the app is shown inside a frame on another website and the browser blocks third-party cookies — open the app in its own tab instead (the two `SESSION_…` preview switches in `config/app.php` exist for that framed case only) |
| "Your form session expired" on saving a form | The page was open for a long time. Reload it and submit again |
| Receipt prints with big margins | In the print dialog pick the thermal printer, set margins to **None** and turn off headers and footers |
| `.htaccess` rules ignored (Apache) | `AllowOverride All` must be on for the folder (it is by default in XAMPP and on Hostinger) |

---

## 15. Known limits

Please read these — they are deliberate and honest limits, not bugs.

- **Product recognition is not universal.** Every barcode can be *scanned and sold*, but no free catalog knows every product in the world. Open Food Facts and its sister projects are community-maintained and strongest for packaged food and cosmetics; local and unbranded items are often missing. For those, the cashier fills in a short form once and the product is known from then on.
- **Catalog details may be wrong or in another language.** That is why the review step exists and why prices are never taken from a catalog.
- **UPI and Card are recorded, not processed.** QuickBill has no payment gateway. The cashier collects the money on the shop's own UPI QR or card machine and types the amount. These rows are stored with `is_demo = 1` and the receipt carries a footnote saying so. Do not treat them as confirmed gateway transactions.
- **One role.** The schema has `admin` and `cashier` roles, but screens for managing extra users are not included; every account currently has full access.
- **No returns / refunds screen.** A returned item is entered as an inventory addition with reason "Customer return"; the original invoice is not changed.
- **GST is a single rate per product** (no CGST / SGST / IGST split on the receipt).
- **Online lookup needs internet on the server.** Everything else works offline on a local XAMPP machine.
