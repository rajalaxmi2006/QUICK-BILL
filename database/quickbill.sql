CREATE DATABASE IF NOT EXISTS quickbill CHARACTER SET utf8mb4;
USE quickbill;
CREATE TABLE users(id INT AUTO_INCREMENT PRIMARY KEY,username VARCHAR(50) UNIQUE NOT NULL,password VARCHAR(255) NOT NULL,name VARCHAR(80) NOT NULL);
CREATE TABLE categories(id INT AUTO_INCREMENT PRIMARY KEY,name VARCHAR(60) UNIQUE NOT NULL);
CREATE TABLE products(id INT AUTO_INCREMENT PRIMARY KEY,category_id INT NOT NULL,name VARCHAR(120) NOT NULL,sku VARCHAR(40) UNIQUE NOT NULL,barcode VARCHAR(40) UNIQUE NOT NULL,purchase_price DECIMAL(10,2) NOT NULL,selling_price DECIMAL(10,2) NOT NULL,gst DECIMAL(5,2) NOT NULL DEFAULT 0,stock INT UNSIGNED NOT NULL DEFAULT 0,image VARCHAR(255),FOREIGN KEY(category_id) REFERENCES categories(id));
CREATE TABLE sales(id INT AUTO_INCREMENT PRIMARY KEY,invoice_no VARCHAR(30) UNIQUE,user_id INT NOT NULL,subtotal DECIMAL(12,2),discount DECIMAL(12,2),gst DECIMAL(12,2),total DECIMAL(12,2),change_due DECIMAL(12,2),created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(created_at),FOREIGN KEY(user_id) REFERENCES users(id));
CREATE TABLE sale_items(id INT AUTO_INCREMENT PRIMARY KEY,sale_id INT NOT NULL,product_id INT NOT NULL,name VARCHAR(120),qty INT,price DECIMAL(10,2),discount DECIMAL(12,2),gst DECIMAL(12,2),total DECIMAL(12,2),FOREIGN KEY(sale_id) REFERENCES sales(id),FOREIGN KEY(product_id) REFERENCES products(id));
CREATE TABLE payments(id INT AUTO_INCREMENT PRIMARY KEY,sale_id INT NOT NULL,method ENUM('cash','upi','card') NOT NULL,amount DECIMAL(12,2) NOT NULL,FOREIGN KEY(sale_id) REFERENCES sales(id));
CREATE TABLE stock_history(id INT AUTO_INCREMENT PRIMARY KEY,product_id INT NOT NULL,change_qty INT NOT NULL,reason VARCHAR(60),created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(product_id) REFERENCES products(id));
INSERT INTO categories(name) VALUES('Grocery'),('Beverages'),('Personal care');
INSERT INTO products(category_id,name,sku,barcode,purchase_price,selling_price,gst,stock) VALUES
(1,'Basmati Rice 1kg','GR001','890100000001',80,110,5,50),
(1,'Biscuits','GR002','890100000002',7,10,5,100),
(2,'Mango Juice 1L','BV001','890100000003',70,95,5,30),
(2,'Water 1L','BV002','890100000004',12,20,5,80),
(3,'Soap','PC001','890100000005',28,40,18,40),
(3,'Toothpaste','PC002','890100000006',60,85,18,5);
INSERT INTO products(category_id,name,sku,barcode,purchase_price,selling_price,gst,stock) VALUES
(1,'Sugar 1kg','GR003','890100000007',40,48,5,60),
(1,'Tea 250g','GR004','890100000008',110,140,5,35),
(2,'Milk 500ml','BV003','890100000009',26,30,0,40),
(3,'Shampoo','PC003','890100000010',90,120,18,25);
INSERT IGNORE INTO products(category_id,name,sku,barcode,purchase_price,selling_price,gst,stock) VALUES
(1,'Wheat Flour 1kg','GR005','890100000011',42,55,5,45),
(1,'Salt 1kg','GR006','890100000012',18,25,0,70),
(1,'Cooking Oil 1L','GR007','890100000013',130,160,5,30),
(1,'Toor Dal 1kg','GR008','890100000014',120,150,5,28),
(1,'Noodles','GR009','890100000015',11,15,5,90),
(2,'Coffee 100g','BV004','890100000016',150,190,5,20),
(2,'Cola 750ml','BV005','890100000017',32,40,18,48),
(3,'Hand Wash','PC004','890100000018',70,99,18,22),
(3,'Detergent 1kg','PC005','890100000019',95,125,18,26),
(3,'Face Cream','PC006','890100000020',110,150,18,4);
INSERT IGNORE INTO products(category_id,name,sku,barcode,purchase_price,selling_price,gst,stock) VALUES
(1,'Poha 500g','GR010','890100000021',30,42,5,35),
(1,'Besan 500g','GR011','890100000022',48,62,5,32),
(1,'Turmeric Powder 100g','GR012','890100000023',24,35,5,50),
(1,'Chilli Powder 100g','GR013','890100000024',32,45,5,46),
(1,'Potato Chips','GR014','890100000025',15,20,5,75),
(2,'Orange Juice 1L','BV006','890100000026',75,100,5,24),
(2,'Lassi 200ml','BV007','890100000027',18,25,5,36),
(3,'Toothbrush','PC007','890100000028',20,35,18,55),
(3,'Coconut Hair Oil 200ml','PC008','890100000029',70,95,18,27),
(3,'Body Lotion','PC009','890100000030',140,185,18,3);