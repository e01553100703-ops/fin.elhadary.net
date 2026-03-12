<?php

$config = require __DIR__ . '/../config.php';
$GLOBALS['config'] = $config;

function get_master_db_config(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $cfg = [
        'host' => (string) ($GLOBALS['config']['db_host'] ?? 'localhost'),
        'user' => (string) ($GLOBALS['config']['db_user'] ?? 'root'),
        'pass' => (string) ($GLOBALS['config']['db_pass'] ?? ''),
        'db'   => (string) ($GLOBALS['config']['db_name'] ?? ''),
        'port' => null,
    ];

    $configPath = __DIR__ . '/../add/db_config.php';
    if (is_file($configPath) && is_readable($configPath)) {
        $source = @file_get_contents($configPath);
        if (is_string($source) && $source !== '') {
            $patterns = [
                'host' => '/\$servername\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/u',
                'user' => '/\$username\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/u',
                'pass' => '/\$password\s*=\s*[\'"]([^\'"]*)[\'"]\s*;/u',
                'db'   => '/\$dbname\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/u',
            ];
            foreach ($patterns as $key => $pattern) {
                if (preg_match($pattern, $source, $match) && isset($match[1]) && $match[1] !== '') {
                    $cfg[$key] = $match[1];
                }
            }
        }
    }

    if (strpos($cfg['host'], ':') !== false) {
        [$rawHost, $rawPort] = explode(':', $cfg['host'], 2);
        $cfg['host'] = $rawHost;
        if (is_numeric($rawPort)) {
            $cfg['port'] = (int) $rawPort;
        }
    }

    if ($cfg['db'] === '') {
        throw new RuntimeException('لم يتم ضبط قاعدة بيانات الاشتراكات الرئيسية.');
    }

    return $cached = $cfg;
}

function master_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = get_master_db_config();
    $dsn = sprintf(
        'mysql:host=%s;%sdbname=%s;charset=utf8mb4',
        $cfg['host'],
        $cfg['port'] ? 'port=' . (int) $cfg['port'] . ';' : '',
        $cfg['db']
    );

    try {
        $pdo = new PDO(
            $dsn,
            $cfg['user'],
            $cfg['pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]
        );
        return $pdo;
    } catch (PDOException $e) {
        throw new RuntimeException('فشل الاتصال بقاعدة بيانات الاشتراكات: ' . $e->getMessage(), 0, $e);
    }
}

function db_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table));
    return (bool) $stmt->fetchColumn();
}

function db_column_exists(PDO $pdo, string $table, string $column): bool
{
    $tableName = str_replace('`', '``', $table);
    $columnQuoted = $pdo->quote($column);
    $sql = sprintf("SHOW COLUMNS FROM `%s` LIKE %s", $tableName, $columnQuoted);
    $stmt = $pdo->query($sql);
    return (bool) $stmt->fetchColumn();
}

function db_index_exists(PDO $pdo, string $table, string $index): bool
{
    $tableName = str_replace('`', '``', $table);
    $stmt = $pdo->prepare(sprintf("SHOW INDEX FROM `%s` WHERE Key_name = :idx", $tableName));
    $stmt->execute([':idx' => $index]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Ensure the core tables exist so that migrations can safely run.
 * Runs lightweight CREATE TABLE IF NOT EXISTS in the background.
 */
function ensure_base_tables(PDO $pdo): void
{
    // users
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(100) NOT NULL UNIQUE,
            full_name VARCHAR(150) NOT NULL,
            password VARCHAR(255) NOT NULL,
            role ENUM('admin','sales') NOT NULL DEFAULT 'sales',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // warehouses
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS warehouses (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            manager_id INT UNSIGNED DEFAULT NULL,
            phone VARCHAR(30) DEFAULT NULL,
            location VARCHAR(190) DEFAULT NULL,
            created_by INT UNSIGNED DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // clients
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS clients (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            phone VARCHAR(40) DEFAULT NULL,
            email VARCHAR(150) DEFAULT NULL,
            address VARCHAR(255) DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // products (without strict FKs; migrations may add constraints later)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS products (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            warehouse_id INT UNSIGNED NOT NULL,
            category_id INT UNSIGNED DEFAULT NULL,
            name VARCHAR(200) NOT NULL,
            sku VARCHAR(120) DEFAULT NULL,
            unit_price DECIMAL(12,2) DEFAULT NULL,
            quantity INT UNSIGNED DEFAULT 0,
            created_by INT UNSIGNED NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_products_name (name),
            INDEX idx_products_sku (sku)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // audit_log (used by logs page)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS audit_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED DEFAULT NULL,
            action VARCHAR(100) NOT NULL,
            entity VARCHAR(100) NOT NULL,
            entity_id INT UNSIGNED DEFAULT NULL,
            details LONGTEXT,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // login rate-limiting bucket
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS login_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(190) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            first_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            locked_until DATETIME DEFAULT NULL,
            UNIQUE KEY uniq_login_attempt_user_ip (username, ip_address),
            INDEX idx_login_attempts_locked (locked_until),
            INDEX idx_login_attempts_last (last_attempt_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // Ensure there is at least one admin user if empty
    try {
        $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count === 0) {
            $username = 'admin';
            $fullName = 'مدير النظام';
            $bootstrapPassword = trim((string) getenv('FIN_BOOTSTRAP_ADMIN_PASSWORD'));
            if ($bootstrapPassword === '') {
                try {
                    $bootstrapPassword = bin2hex(random_bytes(16));
                } catch (Throwable $randomError) {
                    $bootstrapPassword = hash('sha256', uniqid('', true) . mt_rand());
                }
                error_log('Bootstrap admin created with a random password. Set FIN_BOOTSTRAP_ADMIN_PASSWORD to control first-time admin password.');
            }
            $password = password_hash($bootstrapPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('INSERT INTO users (username, full_name, password, role) VALUES (:u, :f, :p, :r)');
            $stmt->execute([':u' => $username, ':f' => $fullName, ':p' => $password, ':r' => 'admin']);
        }
    } catch (Throwable $e) {
        // ignore if users table not readable yet
    }
}

/**
 * Ensure tables from add/client_schema.sql exist.
 * - Executes only CREATE TABLE and ALTER TABLE statements.
 * - CREATE TABLE is rewritten to CREATE TABLE IF NOT EXISTS for idempotency.
 * - ALTER TABLE statements are attempted and safely ignored on duplicate errors.
 */
function ensure_client_schema(PDO $pdo): void
{
    static $ran = false;
    if ($ran) return; // run once per request
    $ran = true;

    $path = __DIR__ . '/../add/client_schema.sql';
    if (!is_file($path) || !is_readable($path)) {
        return;
    }

    $sql = @file_get_contents($path);
    if (!is_string($sql) || $sql === '') {
        return;
    }

    // Normalize whitespace
    $sqlNorm = str_replace(["\r\n", "\r"], "\n", $sql);

    // Collect CREATE TABLE statements
    $creates = [];
    if (preg_match_all('/CREATE\s+TABLE\s+`?([a-zA-Z0-9_]+)`?\s*\(.*?\)\s*ENGINE=.*?;/ims', $sqlNorm, $mCreate)) {
        foreach ($mCreate[0] as $stmt) {
            $stmtIf = preg_replace('/^CREATE\s+TABLE/i', 'CREATE TABLE IF NOT EXISTS', $stmt);
            $creates[] = $stmtIf;
        }
    }

    // Collect ALTER TABLE statements (indexes, constraints, auto_increment)
    $alters = [];
    if (preg_match_all('/ALTER\s+TABLE\s+`?[a-zA-Z0-9_]+`?.*?;/ims', $sqlNorm, $mAlter)) {
        foreach ($mAlter[0] as $stmt) {
            $alters[] = $stmt;
        }
    }

    // Execute CREATEs first
    foreach ($creates as $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (Throwable $e) {
            // ignore to avoid breaking main flow
        }
    }

    // Then try ALTERs (idempotent; ignore errors)
    foreach ($alters as $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (Throwable $e) {
            // ignore duplicate key/constraint errors
        }
    }
}
function run_migrations(PDO $pdo): void
{
    if (!db_table_exists($pdo, 'users') || !db_table_exists($pdo, 'products')) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS suppliers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            contact_name VARCHAR(150) DEFAULT NULL,
            phone VARCHAR(40) DEFAULT NULL,
            email VARCHAR(150) DEFAULT NULL,
            address VARCHAR(255) DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS purchase_orders (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            supplier_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            order_number VARCHAR(60) NOT NULL UNIQUE,
            order_date DATE NOT NULL,
            due_date DATE DEFAULT NULL,
            payment_status ENUM('pending', 'partial', 'paid') NOT NULL DEFAULT 'pending',
            amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_po_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE RESTRICT ON UPDATE CASCADE,
            CONSTRAINT fk_po_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS purchase_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            purchase_order_id INT UNSIGNED NOT NULL,
            product_id INT UNSIGNED NOT NULL,
            description VARCHAR(200) DEFAULT NULL,
            quantity DECIMAL(12,2) NOT NULL DEFAULT 0,
            unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
            line_total DECIMAL(12,2) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_po_items_order FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_po_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    if (!db_column_exists($pdo, 'purchase_orders', 'due_date')) {
        $pdo->exec("ALTER TABLE purchase_orders ADD COLUMN due_date DATE DEFAULT NULL AFTER order_date");
    }

    if (!db_column_exists($pdo, 'purchase_orders', 'amount_paid')) {
        $pdo->exec("ALTER TABLE purchase_orders ADD COLUMN amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER payment_status");
    }

    if (!db_column_exists($pdo, 'purchase_orders', 'total_amount')) {
        $pdo->exec("ALTER TABLE purchase_orders ADD COLUMN total_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER amount_paid");
    }

    if (!db_column_exists($pdo, 'purchase_orders', 'warehouse_id')) {
        $pdo->exec("ALTER TABLE purchase_orders ADD COLUMN warehouse_id INT UNSIGNED DEFAULT NULL AFTER supplier_id");
        $pdo->exec("ALTER TABLE purchase_orders ADD CONSTRAINT fk_po_warehouse FOREIGN KEY (warehouse_id) REFERENCES warehouses(id) ON DELETE SET NULL ON UPDATE CASCADE");
    }

    if (!db_column_exists($pdo, 'purchase_orders', 'user_id')) {
        $pdo->exec("ALTER TABLE purchase_orders ADD COLUMN user_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER supplier_id");
        $pdo->exec("ALTER TABLE purchase_orders ADD CONSTRAINT fk_po_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE");
    }

    if (!db_column_exists($pdo, 'suppliers', 'contact_name')) {
        $pdo->exec("ALTER TABLE suppliers ADD COLUMN contact_name VARCHAR(150) DEFAULT NULL AFTER name");
    }

    if (!db_column_exists($pdo, 'suppliers', 'notes')) {
        $pdo->exec("ALTER TABLE suppliers ADD COLUMN notes TEXT DEFAULT NULL AFTER address");
    }

    if (!db_column_exists($pdo, 'suppliers', 'name_normalized')) {
        try {
            $pdo->exec("ALTER TABLE suppliers ADD COLUMN name_normalized VARCHAR(190) NOT NULL DEFAULT '' AFTER name");
        } catch (Throwable $e) {
        }
    }
    if (db_column_exists($pdo, 'suppliers', 'name_normalized')) {
        try {
            $pdo->exec("UPDATE suppliers SET name_normalized = LOWER(TRIM(REGEXP_REPLACE(name, '\\\\s+', ' '))) WHERE name_normalized = '' OR name_normalized IS NULL");
        } catch (Throwable $e) {
        }
        if (!db_index_exists($pdo, 'suppliers', 'uniq_suppliers_name_normalized')) {
            try {
                $pdo->exec("ALTER TABLE suppliers ADD UNIQUE KEY uniq_suppliers_name_normalized (name_normalized)");
            } catch (Throwable $e) {
            }
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cash_accounts (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            manager_id INT UNSIGNED DEFAULT NULL,
            opening_balance DECIMAL(12,2) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_cash_accounts_manager FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cash_transactions (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            account_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            description VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_cash_transactions_account FOREIGN KEY (account_id) REFERENCES cash_accounts(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_cash_transactions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS expenses (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            title VARCHAR(190) NOT NULL,
            description TEXT DEFAULT NULL,
            amount DECIMAL(12,2) NOT NULL,
            expense_date DATE NOT NULL,
            priority ENUM('critical', 'important', 'optional') NOT NULL DEFAULT 'important',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_expenses_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    if (!db_column_exists($pdo, 'expenses', 'cash_transaction_id')) {
        $pdo->exec("ALTER TABLE expenses ADD COLUMN cash_transaction_id BIGINT UNSIGNED DEFAULT NULL AFTER user_id");
        $pdo->exec("ALTER TABLE expenses ADD CONSTRAINT fk_expenses_cash_transaction FOREIGN KEY (cash_transaction_id) REFERENCES cash_transactions(id) ON DELETE SET NULL ON UPDATE CASCADE");
    }


    $pdo->exec("
        CREATE TABLE IF NOT EXISTS clients (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            phone VARCHAR(40) DEFAULT NULL,
            email VARCHAR(150) DEFAULT NULL,
            address VARCHAR(255) DEFAULT NULL,
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sales (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            cash_account_id INT UNSIGNED DEFAULT NULL,
            cash_transaction_id BIGINT UNSIGNED DEFAULT NULL,
            amount DECIMAL(12,2) NOT NULL,
            amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
            sale_date DATE NOT NULL,
            status ENUM('pending', 'partial', 'paid') NOT NULL DEFAULT 'pending',
            notes TEXT DEFAULT NULL,
            inventory_applied TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_sales_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT ON UPDATE CASCADE,
            CONSTRAINT fk_sales_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE,
            CONSTRAINT fk_sales_cash_account FOREIGN KEY (cash_account_id) REFERENCES cash_accounts(id) ON DELETE SET NULL ON UPDATE CASCADE,
            CONSTRAINT fk_sales_cash_transaction FOREIGN KEY (cash_transaction_id) REFERENCES cash_transactions(id) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    if (!db_column_exists($pdo, 'sales', 'cash_account_id')) {
        $pdo->exec("ALTER TABLE sales ADD COLUMN cash_account_id INT UNSIGNED DEFAULT NULL AFTER user_id");
        $pdo->exec("ALTER TABLE sales ADD CONSTRAINT fk_sales_cash_account FOREIGN KEY (cash_account_id) REFERENCES cash_accounts(id) ON DELETE SET NULL ON UPDATE CASCADE");
    }

    if (!db_column_exists($pdo, 'sales', 'cash_transaction_id')) {
        $pdo->exec("ALTER TABLE sales ADD COLUMN cash_transaction_id BIGINT UNSIGNED DEFAULT NULL AFTER cash_account_id");
        $pdo->exec("ALTER TABLE sales ADD CONSTRAINT fk_sales_cash_transaction FOREIGN KEY (cash_transaction_id) REFERENCES cash_transactions(id) ON DELETE SET NULL ON UPDATE CASCADE");
    }

    if (!db_column_exists($pdo, 'sales', 'inventory_applied')) {
        $pdo->exec("ALTER TABLE sales ADD COLUMN inventory_applied TINYINT(1) NOT NULL DEFAULT 0 AFTER notes");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sale_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sale_id INT UNSIGNED NOT NULL,
            product_id INT UNSIGNED NOT NULL,
            description VARCHAR(200) DEFAULT NULL,
            quantity DECIMAL(12,2) NOT NULL DEFAULT 0,
            unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            line_total DECIMAL(12,2) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_sale_items_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_sale_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS client_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id INT UNSIGNED NOT NULL,
            sale_id INT UNSIGNED DEFAULT NULL,
            user_id INT UNSIGNED NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            payment_date DATE NOT NULL,
            notes VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_client_payments_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_client_payments_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE SET NULL ON UPDATE CASCADE,
            CONSTRAINT fk_client_payments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS employees (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            phone VARCHAR(40) DEFAULT NULL,
            job_title VARCHAR(150) DEFAULT NULL,
            salary DECIMAL(12,2) NOT NULL DEFAULT 0,
            pay_day TINYINT UNSIGNED NOT NULL DEFAULT 1,
            salary_effective_date DATE DEFAULT NULL,
            accrued_carry DECIMAL(12,2) NOT NULL DEFAULT 0,
            last_raise_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            last_raise_date DATE DEFAULT NULL,
            hire_date DATE DEFAULT NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS employee_payments (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            employee_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            cash_account_id INT UNSIGNED DEFAULT NULL,
            cash_transaction_id BIGINT UNSIGNED DEFAULT NULL,
            amount DECIMAL(12,2) NOT NULL,
            payment_date DATE NOT NULL,
            type ENUM('salary','withdrawal','deduction','bonus','commission') NOT NULL DEFAULT 'salary',
            reference VARCHAR(190) DEFAULT NULL,
            notes VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_employee_payments_emp FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_employee_payments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE CASCADE,
            CONSTRAINT fk_employee_payments_cash_account FOREIGN KEY (cash_account_id) REFERENCES cash_accounts(id) ON DELETE SET NULL ON UPDATE CASCADE,
            CONSTRAINT fk_employee_payments_cash_tx FOREIGN KEY (cash_transaction_id) REFERENCES cash_transactions(id) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    if (!db_column_exists($pdo, 'employees', 'pay_day')) {
        try { $pdo->exec("ALTER TABLE employees ADD COLUMN pay_day TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER salary"); } catch (Throwable $e) {}
    }
    if (!db_column_exists($pdo, 'employees', 'salary_effective_date')) {
        try { $pdo->exec("ALTER TABLE employees ADD COLUMN salary_effective_date DATE DEFAULT NULL AFTER pay_day"); } catch (Throwable $e) {}
    }
    if (!db_column_exists($pdo, 'employees', 'accrued_carry')) {
        try { $pdo->exec("ALTER TABLE employees ADD COLUMN accrued_carry DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER salary_effective_date"); } catch (Throwable $e) {}
    }
    if (!db_column_exists($pdo, 'employees', 'last_raise_amount')) {
        try { $pdo->exec("ALTER TABLE employees ADD COLUMN last_raise_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER accrued_carry"); } catch (Throwable $e) {}
    }
    if (!db_column_exists($pdo, 'employees', 'last_raise_date')) {
        try { $pdo->exec("ALTER TABLE employees ADD COLUMN last_raise_date DATE DEFAULT NULL AFTER last_raise_amount"); } catch (Throwable $e) {}
    }

    if (!db_column_exists($pdo, 'employee_payments', 'type')) {
        try { $pdo->exec("ALTER TABLE employee_payments ADD COLUMN type ENUM('salary','withdrawal','deduction','bonus','commission') NOT NULL DEFAULT 'salary' AFTER payment_date"); } catch (Throwable $e) {}
    } else {
        try { $pdo->exec("ALTER TABLE employee_payments MODIFY COLUMN type ENUM('salary','withdrawal','deduction','bonus','commission') NOT NULL DEFAULT 'salary'"); } catch (Throwable $e) {}
    }
    if (!db_column_exists($pdo, 'employee_payments', 'reference')) {
        try { $pdo->exec("ALTER TABLE employee_payments ADD COLUMN reference VARCHAR(190) DEFAULT NULL AFTER type"); } catch (Throwable $e) {}
    }
    if (!db_column_exists($pdo, 'employee_payments', 'cash_account_id')) {
        try { $pdo->exec("ALTER TABLE employee_payments ADD COLUMN cash_account_id INT UNSIGNED DEFAULT NULL AFTER user_id"); } catch (Throwable $e) {}
    }
    if (!db_column_exists($pdo, 'employee_payments', 'cash_transaction_id')) {
        try { $pdo->exec("ALTER TABLE employee_payments ADD COLUMN cash_transaction_id BIGINT UNSIGNED DEFAULT NULL AFTER cash_account_id"); } catch (Throwable $e) {}
    }
    if (!db_index_exists($pdo, 'employee_payments', 'idx_employee_payments_cash_account')) {
        try { $pdo->exec("ALTER TABLE employee_payments ADD INDEX idx_employee_payments_cash_account (cash_account_id)"); } catch (Throwable $e) {}
    }
    if (!db_index_exists($pdo, 'employee_payments', 'idx_employee_payments_cash_tx')) {
        try { $pdo->exec("ALTER TABLE employee_payments ADD INDEX idx_employee_payments_cash_tx (cash_transaction_id)"); } catch (Throwable $e) {}
    }
    try { $pdo->exec("ALTER TABLE employee_payments ADD CONSTRAINT fk_employee_payments_cash_account FOREIGN KEY (cash_account_id) REFERENCES cash_accounts(id) ON DELETE SET NULL ON UPDATE CASCADE"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE employee_payments ADD CONSTRAINT fk_employee_payments_cash_tx FOREIGN KEY (cash_transaction_id) REFERENCES cash_transactions(id) ON DELETE SET NULL ON UPDATE CASCADE"); } catch (Throwable $e) {}

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_permissions (
            user_id INT UNSIGNED NOT NULL,
            permission VARCHAR(100) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, permission),
            CONSTRAINT fk_user_permissions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // --- Product Categories ---
    $pdo->exec("\n        CREATE TABLE IF NOT EXISTS categories (\n            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,\n            name VARCHAR(150) NOT NULL,\n            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,\n            UNIQUE KEY uniq_category_name (name)\n        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n    ");
    if (!db_column_exists($pdo, 'products', 'category_id')) {
        $pdo->exec("ALTER TABLE products ADD COLUMN category_id INT UNSIGNED DEFAULT NULL AFTER warehouse_id");
        try { $pdo->exec("ALTER TABLE products ADD CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE SET NULL ON UPDATE CASCADE"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE products ADD INDEX idx_products_category (category_id)"); } catch (Throwable $e) {}
    }

    if (!db_column_exists($pdo, 'products', 'low_stock_threshold')) {
        $pdo->exec("ALTER TABLE products ADD COLUMN low_stock_threshold INT UNSIGNED DEFAULT NULL AFTER quantity");
    }

    // --- App settings per client DB ---
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_settings (
            `key` VARCHAR(191) NOT NULL PRIMARY KEY,
            `value` LONGTEXT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // Ensure legacy tables have a primary key on id before enforcing AUTO_INCREMENT.
    $primaryKeyFixes = [
        'categories' => 'id',
    ];
    foreach ($primaryKeyFixes as $table => $column) {
        if (!db_table_exists($pdo, $table)) {
            continue;
        }
        try {
            $pdo->exec(sprintf("ALTER TABLE `%s` ADD PRIMARY KEY (`%s`)", $table, $column));
        } catch (Throwable $e) {
            // Ignore errors (e.g., PK already exists or duplicate IDs)
        }
    }

    // Ensure legacy installations promote primary keys to AUTO_INCREMENT where required.
    $autoIncrementFixes = [
        'cash_accounts'      => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'cash_transactions'  => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
        'categories'         => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'clients'            => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'client_payments'    => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
        'expenses'           => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'purchase_orders'    => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'purchase_items'     => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'sales'              => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'sale_items'         => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'suppliers'          => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'employees'          => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'employee_payments'  => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
        'users'              => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'warehouses'         => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'products'           => 'INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'audit_log'          => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
    ];

    foreach ($autoIncrementFixes as $table => $definition) {
        if (!db_table_exists($pdo, $table)) {
            continue;
        }

        try {
            $pdo->exec(sprintf("ALTER TABLE `%s` MODIFY `id` %s", $table, $definition));
        } catch (Throwable $e) {
            // Ignore errors (e.g., lack of privileges, column already matches definition)
        }
    }
}

function db(): PDO
{
    static $pdo = null;
    static $activeDbName = null;

    // Ensure session is available to read selected DB (avoid relying on helpers to prevent circular deps)
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (!headers_sent()) {
            $params = session_get_cookie_params();
            $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
            @session_set_cookie_params([
                'lifetime' => $params['lifetime'] ?? 0,
                'path' => $params['path'] ?? '/',
                'domain' => $params['domain'] ?? '',
                'secure' => $secure,
                'httponly' => true,
                'samesite' => 'Lax'
            ]);
            if (!empty($GLOBALS['config']['session_name'])) {
                @session_name($GLOBALS['config']['session_name']);
            }
        }
        if (!empty($GLOBALS['config']['session_lifetime'])) {
            @ini_set('session.gc_maxlifetime', (string) (int) $GLOBALS['config']['session_lifetime']);
        }
        @session_start();
    }

    $configuredDb = (string) ($GLOBALS['config']['db_name'] ?? '');
    $selectedDb = isset($_SESSION['selected_db']) && is_string($_SESSION['selected_db']) ? $_SESSION['selected_db'] : '';
    if ($selectedDb !== '' && preg_match('/^[A-Za-z0-9_]+$/', $selectedDb)) {
        $dbName = $selectedDb;
    } else {
        $dbName = $configuredDb;
    }

    if ($pdo instanceof PDO && $activeDbName === $dbName) {
        run_migrations($pdo);
        return $pdo;
    }

    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $GLOBALS['config']['db_host'], $dbName);

    try {
        $pdo = new PDO(
            $dsn,
            $GLOBALS['config']['db_user'],
            $GLOBALS['config']['db_pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]
        );
        $activeDbName = $dbName;
    } catch (PDOException $e) {
        if ($selectedDb !== '' && $dbName !== $configuredDb) {
            unset($_SESSION['selected_db']);
            unset($_SESSION['is_system_admin']);
            if (!isset($_SESSION['flash']['error']) || !is_array($_SESSION['flash']['error'])) {
                $_SESSION['flash']['error'] = [];
            }
            $_SESSION['flash']['error'][] = 'تعذر الاتصال ببيانات العميل المحددة. يرجى تسجيل الدخول مرة أخرى.';

            if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !headers_sent()) {
                $baseUrl = rtrim((string) ($GLOBALS['config']['base_url'] ?? ''), '/');
                if ($baseUrl !== '') {
                    header('Location: ' . $baseUrl . '/index.php', true, 302);
                    exit;
                }
            }

            http_response_code(503);
            exit('تعذر الاتصال ببيانات العميل المحددة. يرجى تسجيل الدخول مرة أخرى.');
        }

        error_log('Database connection failed: ' . $e->getMessage());
        http_response_code(500);
        exit('حدث خطأ في الاتصال بقاعدة البيانات. يرجى المحاولة لاحقاً.');
    }

    // Background verification/bootstrap then migrations
    ensure_base_tables($pdo);
    // Try to bring DB to the shape defined by client_schema.sql (best-effort)
    ensure_client_schema($pdo);
    run_migrations($pdo);

    return $pdo;
}

function ensure_master_customer_tracking(PDO $pdo): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }
    $ensured = true;

    try {
        if (!db_table_exists($pdo, 'customers')) {
            return;
        }

        if (!db_column_exists($pdo, 'customers', 'last_login_at')) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN last_login_at DATETIME NULL DEFAULT NULL AFTER subscription_end_date");
        }

        if (!db_column_exists($pdo, 'customers', 'last_login_ip')) {
            $pdo->exec("ALTER TABLE customers ADD COLUMN last_login_ip VARCHAR(45) NULL DEFAULT NULL AFTER last_login_at");
        }
    } catch (Throwable $e) {
        // optional columns; ignore on failure
    }
}
