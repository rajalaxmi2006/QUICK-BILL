-- ============================================================================
--  QuickBill POS — database schema + sample data
--  Compatible with MySQL 5.7+/8.x and MariaDB 10.4+ (XAMPP default).
--
--  XAMPP:     import this file from phpMyAdmin > Import (it creates `quickbill`).
--  Hostinger: shared hosting does not allow CREATE DATABASE. Create the database
--             in hPanel first, select it in phpMyAdmin, and DELETE the two
--             statements marked [LOCAL ONLY] below before importing.
--
--  WARNING: importing this file drops and recreates every QuickBill table.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+05:30';

CREATE DATABASE IF NOT EXISTS `quickbill` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; -- [LOCAL ONLY]
USE `quickbill`;                                                                              -- [LOCAL ONLY]

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `barcode_lookup_cache`;
DROP TABLE IF EXISTS `held_bill_items`;
DROP TABLE IF EXISTS `held_bills`;
DROP TABLE IF EXISTS `stock_history`;
DROP TABLE IF EXISTS `payments`;
DROP TABLE IF EXISTS `sale_items`;
DROP TABLE IF EXISTS `sales`;
DROP TABLE IF EXISTS `products`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `users`;
SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- 1. users
-- ----------------------------------------------------------------------------
CREATE TABLE `users` (
  `id`                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`                 VARCHAR(100) NOT NULL,
  `username`             VARCHAR(50)  NOT NULL,
  `email`                VARCHAR(150) DEFAULT NULL,
  `password_hash`        VARCHAR(255) NOT NULL,
  `role`                 ENUM('admin','cashier') NOT NULL DEFAULT 'admin',
  `is_active`            TINYINT(1) NOT NULL DEFAULT 1,
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `failed_attempts`      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until`         DATETIME DEFAULT NULL,
  `last_login_at`        DATETIME DEFAULT NULL,
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. categories
-- ----------------------------------------------------------------------------
CREATE TABLE `categories` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`        VARCHAR(100) NOT NULL,
  `description` VARCHAR(255) DEFAULT NULL,
  `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_categories_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. products
--    * barcode is VARCHAR with a binary collation: leading zeros are preserved
--      and codes are compared exactly (case-sensitive), as scanners emit them.
--    * source / external_source / external_image_url describe products that
--      were created from an external barcode lookup.
-- ----------------------------------------------------------------------------
CREATE TABLE `products` (
  `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `category_id`         INT UNSIGNED DEFAULT NULL,
  `name`                VARCHAR(190) NOT NULL,
  `brand`               VARCHAR(120) DEFAULT NULL,
  `sku`                 VARCHAR(64)  NOT NULL,
  `barcode`             VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `barcode_format`      VARCHAR(20)  DEFAULT NULL,
  `description`         TEXT DEFAULT NULL,
  `purchase_price`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `selling_price`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gst_percent`         DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
  `stock_qty`           INT NOT NULL DEFAULT 0,
  `low_stock_threshold` INT NOT NULL DEFAULT 5,
  `unit`                VARCHAR(20) NOT NULL DEFAULT 'pcs',
  `image`               VARCHAR(255) DEFAULT NULL,
  `source`              ENUM('manual','external_lookup','scanner_manual') NOT NULL DEFAULT 'manual',
  `external_source`     VARCHAR(60)  DEFAULT NULL,
  `external_image_url`  VARCHAR(500) DEFAULT NULL,
  `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_products_sku` (`sku`),
  UNIQUE KEY `uq_products_barcode` (`barcode`),
  KEY `idx_products_name` (`name`),
  KEY `idx_products_category` (`category_id`),
  KEY `idx_products_stock` (`stock_qty`),
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`)
    REFERENCES `categories` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `chk_products_stock` CHECK (`stock_qty` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. sales
-- ----------------------------------------------------------------------------
CREATE TABLE `sales` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `invoice_no`         VARCHAR(40) NOT NULL,
  `user_id`            INT UNSIGNED DEFAULT NULL,
  `customer_name`      VARCHAR(120) DEFAULT NULL,
  `item_count`         INT UNSIGNED NOT NULL DEFAULT 0,
  `subtotal`           DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `discount_type`      ENUM('none','percent','flat') NOT NULL DEFAULT 'none',
  `discount_value`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `discount_amount`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `taxable_amount`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gst_amount`         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `total_amount`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `amount_received`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `change_due`         DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `prices_include_gst` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sales_invoice` (`invoice_no`),
  KEY `idx_sales_created` (`created_at`),
  KEY `idx_sales_user` (`user_id`),
  CONSTRAINT `fk_sales_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. sale_items  (name/SKU/barcode/prices are snapshots taken at sale time, so
--                 old invoices stay correct after a product is edited/deleted)
-- ----------------------------------------------------------------------------
CREATE TABLE `sale_items` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sale_id`         INT UNSIGNED NOT NULL,
  `product_id`      INT UNSIGNED DEFAULT NULL,
  `product_name`    VARCHAR(190) NOT NULL,
  `sku`             VARCHAR(64)  DEFAULT NULL,
  `barcode`         VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `quantity`        INT UNSIGNED NOT NULL,
  `unit_price`      DECIMAL(12,2) NOT NULL,
  `purchase_price`  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `gst_percent`     DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
  `line_subtotal`   DECIMAL(12,2) NOT NULL,
  `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `taxable_amount`  DECIMAL(12,2) NOT NULL,
  `gst_amount`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `line_total`      DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sale_items_sale` (`sale_id`),
  KEY `idx_sale_items_product` (`product_id`),
  CONSTRAINT `fk_sale_items_sale` FOREIGN KEY (`sale_id`)
    REFERENCES `sales` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_sale_items_product` FOREIGN KEY (`product_id`)
    REFERENCES `products` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. payments  (one row per tender used on a sale)
--    amount           = portion of the bill settled by this method
--    amount_tendered  = what the customer handed over (cash may exceed amount)
--    is_demo          = 1 when the amount was only recorded by the cashier and
--                       NOT confirmed by a payment gateway (all UPI/card rows)
-- ----------------------------------------------------------------------------
CREATE TABLE `payments` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sale_id`         INT UNSIGNED NOT NULL,
  `method`          ENUM('cash','upi','card') NOT NULL,
  `amount`          DECIMAL(12,2) NOT NULL,
  `amount_tendered` DECIMAL(12,2) NOT NULL,
  `reference`       VARCHAR(100) DEFAULT NULL,
  `is_demo`         TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_payments_sale` (`sale_id`),
  KEY `idx_payments_method` (`method`),
  CONSTRAINT `fk_payments_sale` FOREIGN KEY (`sale_id`)
    REFERENCES `sales` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. stock_history  (every stock change is written here — never update
--                    products.stock_qty without inserting a row)
-- ----------------------------------------------------------------------------
CREATE TABLE `stock_history` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id`   INT UNSIGNED NOT NULL,
  `change_qty`   INT NOT NULL,
  `stock_before` INT NOT NULL,
  `stock_after`  INT NOT NULL,
  `type`         ENUM('initial','purchase','sale','adjustment_in','adjustment_out','damage','return','correction') NOT NULL,
  `reason`       VARCHAR(255) NOT NULL,
  `sale_id`      INT UNSIGNED DEFAULT NULL,
  `user_id`      INT UNSIGNED DEFAULT NULL,
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_stock_history_product` (`product_id`, `created_at`),
  KEY `idx_stock_history_created` (`created_at`),
  KEY `idx_stock_history_sale` (`sale_id`),
  CONSTRAINT `fk_stock_history_product` FOREIGN KEY (`product_id`)
    REFERENCES `products` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_stock_history_sale` FOREIGN KEY (`sale_id`)
    REFERENCES `sales` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_stock_history_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. held_bills  +  9. held_bill_items  (parked carts, survive refresh/logout)
-- ----------------------------------------------------------------------------
CREATE TABLE `held_bills` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `reference`      VARCHAR(40) NOT NULL,
  `user_id`        INT UNSIGNED DEFAULT NULL,
  `customer_name`  VARCHAR(120) DEFAULT NULL,
  `note`           VARCHAR(255) DEFAULT NULL,
  `discount_type`  ENUM('none','percent','flat') NOT NULL DEFAULT 'none',
  `discount_value` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_held_bills_reference` (`reference`),
  KEY `idx_held_bills_created` (`created_at`),
  CONSTRAINT `fk_held_bills_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `held_bill_items` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `held_bill_id` INT UNSIGNED NOT NULL,
  `product_id`   INT UNSIGNED NOT NULL,
  `quantity`     INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_held_item` (`held_bill_id`, `product_id`),
  KEY `idx_held_items_product` (`product_id`),
  CONSTRAINT `fk_held_items_bill` FOREIGN KEY (`held_bill_id`)
    REFERENCES `held_bills` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_held_items_product` FOREIGN KEY (`product_id`)
    REFERENCES `products` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. barcode_lookup_cache  (support table)
--     Remembers answers from the external product catalogs so the same barcode
--     is not requested again and again (keeps us inside their rate limits).
-- ----------------------------------------------------------------------------
CREATE TABLE `barcode_lookup_cache` (
  `barcode`    VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `status`     ENUM('found','not_found') NOT NULL,
  `source`     VARCHAR(60) DEFAULT NULL,
  `payload`    TEXT DEFAULT NULL,
  `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`barcode`),
  KEY `idx_lookup_cache_fetched` (`fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
--  SAMPLE DATA
-- ============================================================================

-- Demo administrator.
--   username: admin      password: Admin@123
-- Only the bcrypt hash is stored. must_change_password = 1 makes QuickBill ask
-- for a new password right after the first login.
INSERT INTO `users` (`id`, `name`, `username`, `email`, `password_hash`, `role`, `must_change_password`) VALUES
(1, 'Store Admin', 'admin', 'admin@example.com', '$2y$10$YPAtNsic5zL.FKpZ0HMeleMYZLEtcuBqt8457W2PKzldCV8ZU3Wqa', 'admin', 1);

INSERT INTO `categories` (`id`, `name`, `description`) VALUES
(1, 'Groceries',        'Staples, pulses, oils and cooking essentials'),
(2, 'Beverages',        'Water, juices, tea and coffee'),
(3, 'Snacks',           'Biscuits, chips, chocolates and instant food'),
(4, 'Personal Care',    'Soaps, shampoos and oral care'),
(5, 'Household',        'Cleaning and laundry supplies'),
(6, 'Stationery',       'Notebooks, pens and office paper'),
(7, 'Electronics',      'Cables, batteries and small electricals'),
(8, 'Dairy & Bakery',   'Milk, bread and butter');

-- Sample products. Barcodes are demo values with valid check digits and cover
-- EAN-13, EAN-8, UPC-A (note the leading zero) and an alphanumeric Code 128.
INSERT INTO `products`
(`id`, `category_id`, `name`, `brand`, `sku`, `barcode`, `barcode_format`, `purchase_price`, `selling_price`, `gst_percent`, `stock_qty`, `low_stock_threshold`, `unit`) VALUES
(1, 1, 'Basmati Rice 1kg', 'Daawat', 'SKU-000001', '8901000001016', 'EAN_13', 92.00, 120.00, 5.00, 40, 8, 'pkt'),
(2, 1, 'Toor Dal 1kg', 'Tata Sampann', 'SKU-000002', '8901000001023', 'EAN_13', 138.00, 165.00, 5.00, 30, 6, 'pkt'),
(3, 1, 'Sunflower Oil 1L', 'Fortune', 'SKU-000003', '8901000001030', 'EAN_13', 128.00, 149.00, 5.00, 24, 6, 'btl'),
(4, 1, 'Iodised Salt 1kg', 'Tata', 'SKU-000004', '8901000001047', 'EAN_13', 22.00, 28.00, 5.00, 60, 10, 'pkt'),
(5, 1, 'Sugar 1kg', 'Madhur', 'SKU-000005', '8901000001054', 'EAN_13', 42.00, 52.00, 5.00, 4, 8, 'pkt'),
(6, 2, 'Mineral Water 1L', 'Bisleri', 'SKU-000006', '8901000002013', 'EAN_13', 12.00, 20.00, 18.00, 96, 24, 'btl'),
(7, 2, 'Mango Drink 600ml', 'Frooti', 'SKU-000007', '8901000002020', 'EAN_13', 28.00, 40.00, 12.00, 36, 10, 'btl'),
(8, 2, 'Instant Coffee 50g', 'Nescafe', 'SKU-000008', '8901000002037', 'EAN_13', 128.00, 160.00, 18.00, 18, 5, 'jar'),
(9, 2, 'Assam Tea 250g', 'Red Label', 'SKU-000009', '8901000002044', 'EAN_13', 112.00, 140.00, 5.00, 22, 5, 'pkt'),
(10, 3, 'Glucose Biscuits 100g', 'Parle', 'SKU-000010', '8901000003010', 'EAN_13', 8.00, 10.00, 18.00, 120, 30, 'pkt'),
(11, 3, 'Salted Potato Chips 52g', 'Lays', 'SKU-000011', '8901000003027', 'EAN_13', 15.00, 20.00, 12.00, 3, 12, 'pkt'),
(12, 3, 'Milk Chocolate Bar 40g', 'Cadbury', 'SKU-000012', '8901000003034', 'EAN_13', 32.00, 40.00, 18.00, 48, 12, 'pcs'),
(13, 3, 'Instant Noodles 70g', 'Maggi', 'SKU-000013', '8901000003041', 'EAN_13', 11.00, 14.00, 12.00, 0, 20, 'pkt'),
(14, 4, 'Bathing Soap 125g', 'Lux', 'SKU-000014', '8901000004017', 'EAN_13', 30.00, 38.00, 18.00, 54, 12, 'pcs'),
(15, 4, 'Toothpaste 150g', 'Colgate', 'SKU-000015', '8901000004024', 'EAN_13', 82.00, 105.00, 18.00, 26, 6, 'pcs'),
(16, 4, 'Shampoo 180ml', 'Dove', 'SKU-000016', '8901000004031', 'EAN_13', 148.00, 185.00, 18.00, 14, 5, 'btl'),
(17, 5, 'Dishwash Liquid 500ml', 'Vim', 'SKU-000017', '8901000005014', 'EAN_13', 86.00, 110.00, 18.00, 20, 5, 'btl'),
(18, 5, 'Detergent Powder 1kg', 'Surf Excel', 'SKU-000018', '8901000005021', 'EAN_13', 118.00, 145.00, 18.00, 2, 6, 'pkt'),
(19, 6, 'Ruled Notebook 200 Pages', 'Classmate', 'SKU-000019', '8901000006011', 'EAN_13', 48.00, 65.00, 12.00, 45, 10, 'pcs'),
(20, 6, 'Ball Pen Blue (Pack of 5)', 'Reynolds', 'SKU-000020', '8901000006028', 'EAN_13', 26.00, 40.00, 18.00, 60, 12, 'pack'),
(21, 6, 'A4 Copier Paper 500 Sheets', 'JK Copier', 'SKU-000021', '8901000006035', 'EAN_13', 245.00, 310.00, 12.00, 12, 4, 'ream'),
(22, 6, 'Pocket Eraser', 'Apsara', 'SKU-000022', '96385074', 'EAN_8', 2.00, 5.00, 18.00, 150, 30, 'pcs'),
(23, 7, 'USB-C Charging Cable 1m', 'Portronics', 'SKU-000023', '036000291452', 'UPC_A', 95.00, 199.00, 18.00, 16, 4, 'pcs'),
(24, 7, 'AA Alkaline Batteries (Pack of 4)', 'Duracell', 'SKU-000024', '8901000007025', 'EAN_13', 132.00, 180.00, 18.00, 5, 6, 'pack'),
(25, 7, 'LED Bulb 9W', 'Philips', 'SKU-000025', 'QB-LED-9W', 'CODE_128', 68.00, 110.00, 18.00, 28, 6, 'pcs'),
(26, 8, 'Toned Milk 500ml', 'Amul', 'SKU-000026', '8901000008015', 'EAN_13', 25.00, 29.00, 0.00, 30, 10, 'pkt'),
(27, 8, 'Whole Wheat Bread 400g', 'Britannia', 'SKU-000027', '8901000008022', 'EAN_13', 38.00, 50.00, 0.00, 9, 5, 'pcs'),
(28, 8, 'Salted Butter 100g', 'Amul', 'SKU-000028', '8901000008039', 'EAN_13', 52.00, 60.00, 12.00, 15, 5, 'pcs');

-- Opening stock is recorded in the stock ledger like every other movement.
INSERT INTO `stock_history` (`product_id`, `change_qty`, `stock_before`, `stock_after`, `type`, `reason`, `user_id`)
SELECT `id`, `stock_qty`, 0, `stock_qty`, 'initial', 'Opening stock (sample data)', 1
FROM `products`
WHERE `stock_qty` > 0;
