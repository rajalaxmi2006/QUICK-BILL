
CREATE DATABASE IF NOT EXISTS quickbill
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE quickbill;

-- =====================================
-- USERS
-- =====================================

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password VARCHAR(255) NOT NULL,
    name VARCHAR(80) NOT NULL
);

-- =====================================
-- CATEGORIES
-- =====================================

CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) UNIQUE NOT NULL
);

-- =====================================
-- PRODUCTS
-- =====================================

CREATE TABLE IF NOT EXISTS products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    name VARCHAR(120) NOT NULL,
    sku VARCHAR(40) UNIQUE NOT NULL,
    barcode VARCHAR(40) UNIQUE NOT NULL,
    purchase_price DECIMAL(10,2) NOT NULL,
    selling_price DECIMAL(10,2) NOT NULL,
    gst DECIMAL(5,2) NOT NULL DEFAULT 0,
    stock INT UNSIGNED NOT NULL DEFAULT 0,
    image VARCHAR(255),

    FOREIGN KEY (category_id)
        REFERENCES categories(id)
);

-- =====================================
-- SALES
-- =====================================

CREATE TABLE IF NOT EXISTS sales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_no VARCHAR(30) UNIQUE,
    user_id INT NOT NULL,
    subtotal DECIMAL(12,2),
    discount DECIMAL(12,2),
    gst DECIMAL(12,2),
    total DECIMAL(12,2),
    change_due DECIMAL(12,2),

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX (created_at),

    FOREIGN KEY (user_id)
        REFERENCES users(id)
);

-- =====================================
-- SALE ITEMS
-- =====================================

CREATE TABLE IF NOT EXISTS sale_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sale_id INT NOT NULL,
    product_id INT NOT NULL,
    name VARCHAR(120),
    qty INT,
    price DECIMAL(10,2),
    discount DECIMAL(12,2),
    gst DECIMAL(12,2),
    total DECIMAL(12,2),

    FOREIGN KEY (sale_id)
        REFERENCES sales(id),

    FOREIGN KEY (product_id)
        REFERENCES products(id)
);

-- =====================================
-- PAYMENTS
-- =====================================

CREATE TABLE IF NOT EXISTS payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sale_id INT NOT NULL,

    method ENUM('cash','upi','card') NOT NULL,

    amount DECIMAL(12,2) NOT NULL,

    FOREIGN KEY (sale_id)
        REFERENCES sales(id)
);

-- =====================================
-- STOCK HISTORY
-- =====================================

CREATE TABLE IF NOT EXISTS stock_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    product_id INT NOT NULL,
    change_qty INT NOT NULL,
    reason VARCHAR(60),

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (product_id)
        REFERENCES products(id)
);

-- =====================================
-- DEFAULT CATEGORIES
-- =====================================

INSERT IGNORE INTO categories (name) VALUES
('Electronics'),
('Grocery'),
('Clothing'),
('Stationery'),
('Personal Care');

-- =====================================
-- SAMPLE PRODUCTS
-- =====================================

INSERT IGNORE INTO products
(category_id, name, sku, barcode, purchase_price, selling_price, gst, stock)
VALUES
(1, 'Wireless Mouse', 'ELEC001', '8901000000011', 250, 399, 18, 50),
(1, 'USB Keyboard', 'ELEC002', '8901000000012', 350, 549, 18, 35),
(1, 'USB Cable', 'ELEC003', '8901000000013', 60, 99, 18, 100),
(2, 'Rice 1kg', 'GROC001', '8901000000014', 45, 60, 5, 80),
(2, 'Sugar 1kg', 'GROC002', '8901000000015', 38, 45, 5, 70),
(3, 'Cotton T-Shirt', 'CLOT001', '8901000000016', 180, 299, 5, 40),
(4, 'Notebook', 'STAT001', '8901000000017', 25, 40, 12, 100),
(5, 'Hand Wash', 'CARE001', '8901000000018', 65, 99, 18, 60);
