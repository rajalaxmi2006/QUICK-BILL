# QuickBill POS (core billing)
1. Install XAMPP; start Apache and MySQL.
2. Copy this folder to C:\xampp\htdocs\quickbill-pos
3. Open http://localhost/phpmyadmin, Import, choose database/quickbill.sql
4. Open http://localhost/quickbill-pos and log in: admin / admin123

Flow: login.php -> pos.php (+ script.js) -> checkout.php -> receipt.php; all use config/db.php.
Receipt: set paper size to 58mm or 80mm in the print dialog.

## Test
- Scan 890100000001 twice: quantity becomes 2.
- Add more than 5 Toothpaste: blocked.
- Split a bill between cash and UPI; print it; check stock reduced after reload.
- Short payment: Complete sale stays disabled.

## Demo
Scan, discount, hold/retrieve, split pay, print, then show stock_history in phpMyAdmin.
