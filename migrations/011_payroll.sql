CREATE TABLE IF NOT EXISTS payroll_periods (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    technician_id INT NOT NULL,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    engineer_rate DECIMAL(5,2) NOT NULL,
    approved_by INT NOT NULL,
    approved_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY period_dates (technician_id, start_date, end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payroll_lines (
    order_id INT PRIMARY KEY,
    period_id BIGINT UNSIGNED NOT NULL,
    finance_date DATE NOT NULL,
    device_type VARCHAR(100) NOT NULL,
    customer_total DECIMAL(15,2) NOT NULL,
    inventory_cost DECIMAL(18,2) NOT NULL,
    extra_expenses DECIMAL(15,2) NOT NULL,
    KEY payroll_dates (finance_date),
    FOREIGN KEY (period_id) REFERENCES payroll_periods(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
