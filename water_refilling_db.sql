-- Water Refilling Station & Delivery Management System
-- MySQL / XAMPP (MariaDB compatible)
-- Import this file using phpMyAdmin or run it in MySQL.
-- Database name: water_refilling_db

CREATE DATABASE IF NOT EXISTS water_refilling_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE water_refilling_db;

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS financial_transactions;
DROP TABLE IF EXISTS shift_remittances;
DROP TABLE IF EXISTS expenses;
DROP TABLE IF EXISTS payments;
DROP TABLE IF EXISTS container_deposits;
DROP TABLE IF EXISTS order_items;
DROP TABLE IF EXISTS orders;
DROP TABLE IF EXISTS delivery_trips;
DROP TABLE IF EXISTS gallon_ledgers;
DROP TABLE IF EXISTS consumables_usage_logs;
DROP TABLE IF EXISTS consumables_purchases;
DROP TABLE IF EXISTS maintenance_logs;
DROP TABLE IF EXISTS consumables_inventory;
DROP TABLE IF EXISTS container_assets;
DROP TABLE IF EXISTS products;
DROP TABLE IF EXISTS customers;
DROP TABLE IF EXISTS delivery_zones;
DROP TABLE IF EXISTS suppliers;
DROP TABLE IF EXISTS users;
DROP TABLE IF EXISTS employees;
DROP TABLE IF EXISTS roles;

SET FOREIGN_KEY_CHECKS = 1;

-- 1. Roles
CREATE TABLE roles (
    role_id INT AUTO_INCREMENT PRIMARY KEY,
    role_name VARCHAR(50) NOT NULL UNIQUE,
    description VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. Employees
CREATE TABLE employees (
    employee_id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    contact_number VARCHAR(30),
    email VARCHAR(150) UNIQUE,
    address TEXT,
    position VARCHAR(100),
    date_hired DATE,
    employment_status ENUM('Active','Inactive') DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 3. Users
CREATE TABLE users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    employee_id INT NULL UNIQUE,
    role_id INT NOT NULL,
    username VARCHAR(80) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    contact_number VARCHAR(30),
    vehicle_plate_number VARCHAR(30),
    account_status ENUM('Active','Inactive','Locked') DEFAULT 'Active',
    last_login DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_employee FOREIGN KEY (employee_id) REFERENCES employees(employee_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(role_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 4. Suppliers
CREATE TABLE suppliers (
    supplier_id INT AUTO_INCREMENT PRIMARY KEY,
    supplier_name VARCHAR(150) NOT NULL,
    contact_person VARCHAR(120),
    contact_number VARCHAR(30),
    email VARCHAR(150),
    address TEXT,
    status ENUM('Active','Inactive') DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 5. Delivery zones
CREATE TABLE delivery_zones (
    zone_id INT AUTO_INCREMENT PRIMARY KEY,
    zone_name VARCHAR(120) NOT NULL,
    barangay VARCHAR(120) NOT NULL,
    purok_street VARCHAR(150),
    delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    default_rider_id INT NULL,
    status ENUM('Active','Inactive') DEFAULT 'Active',
    CONSTRAINT fk_zone_default_rider FOREIGN KEY (default_rider_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 6. Customers
CREATE TABLE customers (
    customer_id INT AUTO_INCREMENT PRIMARY KEY,
    customer_code VARCHAR(30) UNIQUE,
    customer_name VARCHAR(150) NOT NULL,
    customer_type ENUM('Household','Sari-Sari Store','Corporate/Office','Other') DEFAULT 'Household',
    contact_number VARCHAR(30),
    email VARCHAR(150),
    address TEXT NOT NULL,
    barangay VARCHAR(120),
    purok_street VARCHAR(150),
    landmark VARCHAR(255),
    zone_id INT NULL,
    credit_limit DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    average_refill_days DECIMAL(6,2) NULL,
    last_refill_date DATE NULL,
    next_predicted_refill_date DATE NULL,
    recurring_schedule VARCHAR(150),
    customer_status ENUM('Active','Inactive') DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_customers_zone FOREIGN KEY (zone_id) REFERENCES delivery_zones(zone_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_customer_name (customer_name),
    INDEX idx_predicted_refill (next_predicted_refill_date)
) ENGINE=InnoDB;

-- 7. Products
CREATE TABLE products (
    product_id INT AUTO_INCREMENT PRIMARY KEY,
    product_code VARCHAR(40) UNIQUE,
    product_name VARCHAR(150) NOT NULL,
    water_type ENUM('Purified','Mineral','Alkaline','Other') DEFAULT 'Purified',
    container_type ENUM('Round','Slim','None','Other') DEFAULT 'Round',
    unit VARCHAR(30) DEFAULT 'gallon',
    walk_in_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    delivery_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    product_description TEXT,
    product_status ENUM('Active','Inactive') DEFAULT 'Active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 8. Container assets
CREATE TABLE container_assets (
    container_id INT AUTO_INCREMENT PRIMARY KEY,
    container_type ENUM('Round','Slim','Other') NOT NULL,
    total_quantity INT NOT NULL DEFAULT 0,
    in_station_quantity INT NOT NULL DEFAULT 0,
    with_customers_quantity INT NOT NULL DEFAULT 0,
    damaged_quantity INT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CHECK (total_quantity >= 0),
    CHECK (in_station_quantity >= 0),
    CHECK (with_customers_quantity >= 0),
    CHECK (damaged_quantity >= 0)
) ENGINE=InnoDB;

-- 9. Gallon ledgers
CREATE TABLE gallon_ledgers (
    ledger_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    container_id INT NOT NULL,
    order_id BIGINT NULL,
    transaction_type ENUM('Borrowed','Swapped','Returned','Lost','Damaged') NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    transaction_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    due_return_date DATE NULL,
    return_status ENUM('Pending','Returned','Overdue','Lost','Damaged','Not Applicable') DEFAULT 'Pending',
    remarks VARCHAR(255),
    recorded_by INT NULL,
    CONSTRAINT fk_gallon_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_gallon_container FOREIGN KEY (container_id) REFERENCES container_assets(container_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_gallon_user FOREIGN KEY (recorded_by) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_gallon_due_date (due_return_date),
    INDEX idx_gallon_customer (customer_id)
) ENGINE=InnoDB;

-- 10. Container deposits
CREATE TABLE container_deposits (
    deposit_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    order_id BIGINT NULL,
    ledger_id BIGINT NULL,
    deposit_amount DECIMAL(10,2) NOT NULL,
    refunded_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    deposit_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    refund_date DATETIME NULL,
    deposit_status ENUM('Held','Partially Refunded','Refunded','Forfeited') DEFAULT 'Held',
    remarks VARCHAR(255),
    CONSTRAINT fk_deposit_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_deposit_ledger FOREIGN KEY (ledger_id) REFERENCES gallon_ledgers(ledger_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 11. Consumables inventory
CREATE TABLE consumables_inventory (
    consumable_id INT AUTO_INCREMENT PRIMARY KEY,
    consumable_name VARCHAR(150) NOT NULL UNIQUE,
    unit VARCHAR(30) DEFAULT 'piece',
    current_stock DECIMAL(12,2) NOT NULL DEFAULT 0,
    minimum_stock_level DECIMAL(12,2) NOT NULL DEFAULT 0,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 12. Consumables purchases
CREATE TABLE consumables_purchases (
    purchase_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    consumable_id INT NOT NULL,
    supplier_id INT NULL,
    purchase_date DATE NOT NULL,
    quantity DECIMAL(12,2) NOT NULL,
    unit_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    received_by INT NULL,
    batch_number VARCHAR(80),
    remarks VARCHAR(255),
    CONSTRAINT fk_cp_consumable FOREIGN KEY (consumable_id) REFERENCES consumables_inventory(consumable_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_cp_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(supplier_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_cp_user FOREIGN KEY (received_by) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 13. Consumables usage logs
CREATE TABLE consumables_usage_logs (
    usage_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    consumable_id INT NOT NULL,
    user_id INT NULL,
    usage_date DATE NOT NULL,
    expected_usage DECIMAL(12,2) NOT NULL DEFAULT 0,
    actual_usage DECIMAL(12,2) NOT NULL DEFAULT 0,
    remarks VARCHAR(255),
    CONSTRAINT fk_usage_consumable FOREIGN KEY (consumable_id) REFERENCES consumables_inventory(consumable_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_usage_user FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 14. Maintenance logs
CREATE TABLE maintenance_logs (
    maintenance_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    maintenance_type ENUM('Filter Replacement','UV Lamp Inspection','UV Lamp Replacement','Backwash','TDS Reading','Other') NOT NULL,
    maintenance_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    filter_details VARCHAR(255),
    uv_lamp_hours INT NULL,
    tds_reading DECIMAL(8,2) NULL,
    next_maintenance_date DATE NULL,
    maintenance_status ENUM('Scheduled','Completed','Overdue') DEFAULT 'Completed',
    performed_by INT NULL,
    remarks TEXT,
    CONSTRAINT fk_maintenance_user FOREIGN KEY (performed_by) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_maintenance_date (maintenance_date)
) ENGINE=InnoDB;

-- 15. Delivery trips
CREATE TABLE delivery_trips (
    trip_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    trip_number VARCHAR(40) NOT NULL UNIQUE,
    rider_id INT NOT NULL,
    zone_id INT NULL,
    trip_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    full_gallons_loaded INT NOT NULL DEFAULT 0,
    empty_gallons_returned INT NOT NULL DEFAULT 0,
    cash_collected DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    cash_remitted DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    trip_status ENUM('Pending','Assigned','In Transit','Completed','Cancelled') DEFAULT 'Pending',
    remarks VARCHAR(255),
    CONSTRAINT fk_trip_rider FOREIGN KEY (rider_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_trip_zone FOREIGN KEY (zone_id) REFERENCES delivery_zones(zone_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 16. Orders
CREATE TABLE orders (
    order_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    order_number VARCHAR(40) NOT NULL UNIQUE,
    customer_id INT NULL,
    trip_id BIGINT NULL,
    order_type ENUM('Walk-in','Delivery') NOT NULL,
    container_mode ENUM('Swap','Borrow','Buy New Container','Own Container','Not Applicable') DEFAULT 'Own Container',
    order_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delivery_address TEXT,
    zone_id INT NULL,
    delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    payment_status ENUM('Unpaid','Partially Paid','Paid','Credit') DEFAULT 'Unpaid',
    delivery_status ENUM('Not Applicable','Pending','Batched','In Transit','Completed','Failed','Cancelled') DEFAULT 'Not Applicable',
    created_by INT NULL,
    remarks VARCHAR(255),
    CONSTRAINT fk_order_customer FOREIGN KEY (customer_id) REFERENCES customers(customer_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_order_trip FOREIGN KEY (trip_id) REFERENCES delivery_trips(trip_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_order_zone FOREIGN KEY (zone_id) REFERENCES delivery_zones(zone_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT fk_order_user FOREIGN KEY (created_by) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_order_date (order_date),
    INDEX idx_order_delivery_status (delivery_status)
) ENGINE=InnoDB;

-- Add order references after the orders table exists.
ALTER TABLE gallon_ledgers
    ADD CONSTRAINT fk_gallon_order FOREIGN KEY (order_id) REFERENCES orders(order_id)
        ON UPDATE CASCADE ON DELETE SET NULL;

ALTER TABLE container_deposits
    ADD CONSTRAINT fk_deposit_order FOREIGN KEY (order_id) REFERENCES orders(order_id)
        ON UPDATE CASCADE ON DELETE SET NULL;

-- 17. Order items
CREATE TABLE order_items (
    order_item_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT NOT NULL,
    product_id INT NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    unit_price DECIMAL(10,2) NOT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    container_type ENUM('Round','Slim','None','Other') DEFAULT 'Round',
    CONSTRAINT fk_item_order FOREIGN KEY (order_id) REFERENCES orders(order_id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_item_product FOREIGN KEY (product_id) REFERENCES products(product_id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 18. Payments
CREATE TABLE payments (
    payment_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT NOT NULL,
    payment_method ENUM('Cash','GCash','E-Wallet','Store Credit','Office Credit','Other') NOT NULL,
    payment_amount DECIMAL(12,2) NOT NULL,
    payment_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    payment_status ENUM('Pending','Completed','Failed','Refunded') DEFAULT 'Completed',
    received_by INT NULL,
    reference_number VARCHAR(100),
    CONSTRAINT fk_payment_order FOREIGN KEY (order_id) REFERENCES orders(order_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payment_user FOREIGN KEY (received_by) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 19. Expenses
CREATE TABLE expenses (
    expense_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    expense_category VARCHAR(100) NOT NULL,
    description VARCHAR(255),
    amount DECIMAL(12,2) NOT NULL,
    expense_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    paid_by INT NULL,
    CONSTRAINT fk_expense_user FOREIGN KEY (paid_by) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 20. Shift remittances
CREATE TABLE shift_remittances (
    remittance_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    trip_id BIGINT NULL,
    shift_date DATE NOT NULL,
    beginning_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    cash_collections DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    gcash_collections DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    other_collections DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    deposits_collected DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    deposits_refunded DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    rider_remittance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total_expenses DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    ending_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    closing_notes VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_remittance_user FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_remittance_trip FOREIGN KEY (trip_id) REFERENCES delivery_trips(trip_id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- 21. Financial transactions
CREATE TABLE financial_transactions (
    transaction_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    transaction_type ENUM('Sale','Payment','Expense','Deposit','Deposit Refund','Rider Remittance','Other') NOT NULL,
    reference_table VARCHAR(60),
    reference_id BIGINT,
    amount DECIMAL(12,2) NOT NULL,
    transaction_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    recorded_by INT NULL,
    description VARCHAR(255),
    CONSTRAINT fk_financial_user FOREIGN KEY (recorded_by) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_financial_date (transaction_date)
) ENGINE=InnoDB;

-- 22. Notifications
CREATE TABLE notifications (
    notification_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    notification_type VARCHAR(80) NOT NULL,
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    related_table VARCHAR(60),
    related_id BIGINT,
    is_read BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- 23. Audit logs
CREATE TABLE audit_logs (
    log_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    activity_type VARCHAR(100) NOT NULL,
    activity_description TEXT,
    affected_table VARCHAR(80),
    affected_record_id BIGINT,
    previous_value TEXT,
    new_value TEXT,
    activity_datetime DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip_address VARCHAR(45),
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(user_id)
        ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_audit_datetime (activity_datetime)
) ENGINE=InnoDB;

-- Starter roles (change permissions in your application as needed)
INSERT INTO roles (role_name, description) VALUES
('Owner/Admin', 'Full system access'),
('Station Cashier', 'Walk-in sales, delivery orders, payments, and shift closing'),
('Delivery Rider', 'Assigned delivery trips and delivery status updates'),
('Station Helper', 'Consumables usage and station maintenance');

-- Starter product records (prices are placeholders; update to the station's actual prices)
INSERT INTO products
(product_code, product_name, water_type, container_type, unit, walk_in_price, delivery_price)
VALUES
('PUR-ROUND', 'Purified Water - 5 Gallon Round', 'Purified', 'Round', 'gallon', 0.00, 0.00),
('PUR-SLIM', 'Purified Water - 5 Gallon Slim', 'Purified', 'Slim', 'gallon', 0.00, 0.00),
('MIN-ROUND', 'Mineral Water - 5 Gallon Round', 'Mineral', 'Round', 'gallon', 0.00, 0.00),
('ALK-SLIM', 'Alkaline Water - 5 Gallon Slim', 'Alkaline', 'Slim', 'gallon', 0.00, 0.00),
('EMPTY-ROUND', 'New Empty Round Container', 'Other', 'Round', 'piece', 0.00, 0.00),
('EMPTY-SLIM', 'New Empty Slim Container', 'Other', 'Slim', 'piece', 0.00, 0.00);

-- Starter consumables (initial quantities are zero; enter actual stock)
INSERT INTO consumables_inventory
(consumable_name, unit, current_stock, minimum_stock_level)
VALUES
('Heat-Shrink Seal', 'piece', 0, 0),
('Faucet Valve', 'piece', 0, 0),
('Round Cap', 'piece', 0, 0),
('Non-Spill Cap', 'piece', 0, 0),
('Sanitizer', 'liter', 0, 0);

-- Notes:
-- 1. Passwords must be stored as secure hashes generated by your application (e.g. PHP password_hash()).
-- 2. Reports and dashboards are best generated using SQL queries/views rather than storing duplicate report data.
-- 3. Refill predictions should be calculated from completed orders and customer history by application logic.
-- 4. Route batching should group eligible pending delivery orders by zone, then assign them to a delivery trip.
