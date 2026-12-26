-- Run this file in phpMyAdmin after selecting/creating db_project_mt.
-- The application also creates these tables automatically on first load.
USE db_project_mt;

CREATE TABLE IF NOT EXISTS companies (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    company_name VARCHAR(190) NOT NULL,
    contact_person VARCHAR(150) NULL,
    phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    address TEXT NULL,
    website VARCHAR(255) NULL,
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_companies_name (company_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    customer_name VARCHAR(150) NOT NULL,
    designation VARCHAR(120) NULL,
    company_id INT UNSIGNED NULL,
    phone VARCHAR(40) NULL,
    alternate_phone VARCHAR(40) NULL,
    email VARCHAR(190) NULL,
    notes TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_customers_company (company_id),
    CONSTRAINT fk_customers_company FOREIGN KEY (company_id) REFERENCES companies(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(190) NOT NULL,
    description TEXT NULL,
    unit VARCHAR(60) NULL,
    price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS departments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    department_name VARCHAR(150) NOT NULL,
    key_activities TEXT NULL,
    description TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_departments_name (department_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS employees (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    employee_name VARCHAR(150) NOT NULL,
    address TEXT NULL,
    mobile VARCHAR(40) NULL,
    department_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_employees_department (department_id),
    CONSTRAINT fk_employees_department FOREIGN KEY (department_id) REFERENCES departments(id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_task_orders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    client_id INT UNSIGNED NOT NULL,
    to_number VARCHAR(100) NULL,
    project_name VARCHAR(190) NOT NULL,
    order_type VARCHAR(190) NOT NULL DEFAULT 'Production Order',
    department_ids TEXT NULL,
    production_status ENUM('Open','In Progress','On Hold','Completed','Cancelled') NOT NULL DEFAULT 'Open',
    delivery_at DATETIME NULL,
    delivery_location VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_task_orders_client (client_id),
    KEY idx_task_orders_created (created_at),
    CONSTRAINT fk_task_orders_client FOREIGN KEY (client_id) REFERENCES customers(id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_task_order_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    task_order_id INT UNSIGNED NOT NULL,
    serial_no INT UNSIGNED NOT NULL,
    item_name VARCHAR(190) NOT NULL,
    item_description TEXT NULL,
    size_text VARCHAR(100) NULL,
    size_sqft DECIMAL(12,4) NULL,
    quantity DECIMAL(12,3) NOT NULL DEFAULT 0,
    unit VARCHAR(40) NOT NULL,
    total_units DECIMAL(12,3) NOT NULL DEFAULT 0,
    unit_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
    line_total DECIMAL(14,2) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_task_order_items_order (task_order_id),
    CONSTRAINT fk_mt_task_order_items_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_employee_assignments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    department_id INT UNSIGNED NOT NULL,
    employee_id INT UNSIGNED NOT NULL,
    task_order_id INT UNSIGNED NULL,
    task_order_item_id INT UNSIGNED NULL,
    title VARCHAR(190) NOT NULL,
    details TEXT NULL,
    status ENUM('Pending','In Progress','On Hold','Completed','Cancelled') NOT NULL DEFAULT 'Pending',
    due_at DATETIME NULL,
    assigned_by INT UNSIGNED NULL,
    created_by INT UNSIGNED NULL,
    completed_at DATETIME NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_mt_employee_assignments_department (department_id,status,due_at),
    KEY idx_mt_employee_assignments_employee (employee_id,status,due_at),
    KEY idx_mt_employee_assignments_task_order (task_order_id),
    KEY idx_mt_employee_assignments_item (task_order_item_id),
    CONSTRAINT fk_mt_employee_assignments_department FOREIGN KEY (department_id) REFERENCES departments(id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_mt_employee_assignments_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_mt_employee_assignments_task_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_mt_employee_assignments_item FOREIGN KEY (task_order_item_id) REFERENCES mt_task_order_items(id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_employee_assignment_updates (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    assignment_id BIGINT UNSIGNED NOT NULL,
    progress_note TEXT NOT NULL,
    status ENUM('Pending','In Progress','On Hold','Completed','Cancelled') NOT NULL,
    updated_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_mt_employee_assignment_updates_history (assignment_id,created_at),
    CONSTRAINT fk_mt_employee_assignment_updates_assignment FOREIGN KEY (assignment_id) REFERENCES mt_employee_assignments(id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_bills (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bill_number VARCHAR(40) NULL,
    company_id INT UNSIGNED NULL,
    client_id INT UNSIGNED NULL,
    total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_mt_bills_number (bill_number),
    KEY idx_mt_bills_company (company_id),
    KEY idx_mt_bills_client (client_id),
    CONSTRAINT fk_mt_bills_company FOREIGN KEY (company_id) REFERENCES companies(id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_mt_bills_client FOREIGN KEY (client_id) REFERENCES customers(id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_bill_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bill_id INT UNSIGNED NOT NULL,
    task_order_id INT UNSIGNED NOT NULL,
    task_order_item_id INT UNSIGNED NOT NULL,
    serial_no INT UNSIGNED NOT NULL,
    item_name VARCHAR(190) NOT NULL,
    item_description TEXT NULL,
    size_text VARCHAR(100) NULL,
    quantity DECIMAL(12,3) NOT NULL,
    unit VARCHAR(40) NOT NULL,
    total_units DECIMAL(12,3) NOT NULL,
    unit_rate DECIMAL(12,2) NOT NULL,
    line_total DECIMAL(14,2) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_mt_bill_item_source (bill_id, task_order_item_id),
    KEY idx_mt_bill_items_task_order (task_order_id),
    KEY idx_mt_bill_items_task_order_line (task_order_item_id),
    CONSTRAINT fk_mt_bill_items_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_mt_bill_items_task_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_mt_bill_items_task_order_line FOREIGN KEY (task_order_item_id) REFERENCES mt_task_order_items(id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_bill_status_updates (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bill_id INT UNSIGNED NOT NULL,
    status_code VARCHAR(40) NOT NULL DEFAULT 'Unpaid',
    received_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
    settled_short TINYINT(1) NOT NULL DEFAULT 0,
    follow_up_at DATE NULL,
    note TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_mt_bill_status_bill (bill_id, id),
    CONSTRAINT fk_mt_bill_status_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_money_receipts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    receipt_number VARCHAR(40) NULL,
    client_id INT UNSIGNED NOT NULL,
    company_id INT UNSIGNED NULL,
    amount_total DECIMAL(14,2) NOT NULL,
    payment_method VARCHAR(60) NOT NULL,
    payment_date DATE NOT NULL,
    note TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_mt_money_receipts_number (receipt_number),
    KEY idx_mt_money_receipts_client_date (client_id,payment_date,id),
    CONSTRAINT fk_mt_money_receipts_client FOREIGN KEY (client_id) REFERENCES customers(id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_mt_money_receipts_company FOREIGN KEY (company_id) REFERENCES companies(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_bill_discounts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bill_id INT UNSIGNED NOT NULL,
    discount_amount DECIMAL(14,2) NOT NULL,
    discount_date DATE NOT NULL,
    note TEXT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_mt_bill_discounts_bill_date (bill_id,discount_date,id),
    CONSTRAINT fk_mt_bill_discounts_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mt_bill_payments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    bill_id INT UNSIGNED NOT NULL,
    payment_amount DECIMAL(14,2) NOT NULL,
    payment_date DATETIME NOT NULL,
    note TEXT NULL,
    receipt_id INT UNSIGNED NULL,
    payment_method VARCHAR(60) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_mt_bill_payments_bill (bill_id, payment_date, id),
    KEY idx_mt_bill_payments_date (payment_date),
    CONSTRAINT fk_mt_bill_payments_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_mt_bill_payments_receipt FOREIGN KEY (receipt_id) REFERENCES mt_money_receipts(id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Existing projects are migrated by config/schema.php when opened.
