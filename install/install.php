<?php
// install/install.php
// Automated Installer for Expense Manager

// Secure session cookie params
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $_SERVER['SERVER_PORT'] == 443;
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '', // host only; a Host header with a port would make the browser drop the cookie
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax'
]);
session_start();

// Helper to determine root path
$rootDir = dirname(__DIR__);
$envFile = $rootDir . '/.env';

// Block reinstallation if already set up
$installLockFile = __DIR__ . '/.installed';
// (.env is written in step 2, so a session that is mid-install may continue; a finished install never can.)
$installInProgress = !empty($_SESSION['install_in_progress']) && !file_exists($installLockFile);
if (file_exists($installLockFile) || (file_exists($envFile) && !$installInProgress)) {
    http_response_code(403);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Already Installed</title>'
       . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head>'
       . '<body class="bg-light d-flex align-items-center justify-content-center" style="min-height:100vh">'
       . '<div class="text-center p-5">'
       . '<h2 class="fw-bold">Already Installed</h2>'
       . '<p class="text-muted">Expense Manager is already configured. Delete or rename <code>.env</code> to reinstall.</p>'
       . '<a href="../index.php" class="btn btn-primary">Go to Login</a>'
       . '</div></body></html>';
    exit();
}

// Functions
function writeEnvFile($path, $data)
{
    $content = "";
    foreach ($data as $key => $value) {
        $content .= "{$key}={$value}\n";
    }
    return file_put_contents($path, $content);
}

/**
 * Why this server cannot run the app, or null when it can.
 */
function serverProblem()
{
    if (PHP_VERSION_ID < 80100) {
        return 'PHP 8.1 or newer is required (this server runs ' . PHP_VERSION . ').';
    }
    $missing = array_filter(['pdo_mysql', 'curl', 'mbstring', 'openssl'], function ($ext) {
        return !extension_loaded($ext);
    });
    return $missing ? 'Missing PHP extensions: ' . implode(', ', $missing) . '.' : null;
}

/**
 * Split an SQL file into single statements. Semicolons inside quotes, backticks and comments do not
 * end a statement, and comments are dropped. DELIMITER (stored routines) is not supported.
 *
 * @return string[]
 */
function splitSql($sql)
{
    $sql = preg_replace('/^\xEF\xBB\xBF/', '', $sql);
    $pattern = '~(?<quoted>\'(?:[^\'\\\\]|\\\\.|\'\')*+\'|"(?:[^"\\\\]|\\\\.|"")*+"|`[^`]*+`)'
        . '|(?<comment>--(?=\s|$)[^\n]*+|\#[^\n]*+|/\*(?!!).*?\*/)'
        . '|(?<end>;)|(?<other>[^\'"`;\#/-]++|.)~s';
    if (!preg_match_all($pattern, $sql, $tokens, PREG_SET_ORDER)) {
        return [];
    }
    $statements = [];
    $current = '';
    foreach ($tokens as $token) {
        if (($token['end'] ?? '') !== '') {
            $statements[] = trim($current);
            $current = '';
        } elseif (($token['comment'] ?? '') !== '') {
            $current .= ' ';
        } else {
            $current .= $token[0];
        }
    }
    $statements[] = trim($current);
    return array_values(array_filter($statements, function ($statement) {
        return $statement !== '';
    }));
}

/**
 * Run one statement and discard its result. Not exec(): a statement that returns rows, such as
 * EXECUTE of a prepared SELECT, would leave them pending and make the next statement fail.
 */
function runSql(PDO $pdo, $sql)
{
    $result = $pdo->query($sql);
    if ($result !== false) {
        $result->closeCursor();
    }
}

// 1. Handle Form Submission
$step = isset($_POST['step']) ? intval($_POST['step']) : 1;
$error = "";
$success = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($step === 2) {
        // DB Configuration Step
        $host = trim($_POST['db_host']);
        $name = trim($_POST['db_name']);
        $user = trim($_POST['db_user']);
        $pass = $_POST['db_pass'];
        $appUrl = rtrim(trim($_POST['app_url'] ?? ''), '/');
        $timezone = (string) ($_POST['app_timezone'] ?? '');
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = 'Asia/Dubai';
        }
        $problem = serverProblem();
        if ($problem !== null) {
            $error = $problem;
        } elseif ($appUrl !== '' && (!filter_var($appUrl, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $appUrl))) {
            $error = "Application URL must start with http:// or https://";
        } elseif (preg_match('/[\x00-\x1F\x7F]/', $host . $name . $user . $pass . $appUrl)) {
            $error = "The values must not contain line breaks or other control characters.";
        } elseif ($pass !== trim($pass, "\"'")) {
            // config.php strips every quote from both ends of a value in .env
            $error = "The database password must not start or end with a quote character. Please choose another one.";
        }
        if ($error !== '') {
            $step = 1;
        }

        if ($error === '') try {
            // Test Connection
            $dsn = "mysql:host=$host;dbname=$name;charset=utf8mb4";
            $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            // The migrations use ADD COLUMN IF NOT EXISTS, which MySQL does not support
            $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
            $isMariaDb = stripos($version, 'mariadb') !== false;
            if (!$isMariaDb || version_compare(preg_replace('/^5\.5\.5-/', '', $version), '10.3', '<')) {
                throw new RuntimeException("MariaDB 10.3 or newer is required. This database server reports: $version");
            }

            // Save to .env
            $envData = [
                'DB_HOST' => $host,
                'DB_NAME' => $name,
                'DB_USER' => $user,
                'DB_PASS' => '"' . $pass . '"', // config.php does no unescaping, so nothing is escaped here
                // "production" redirects every request to HTTPS
                'APP_ENV' => stripos($appUrl, 'http://') === 0 ? 'development' : 'production',
                'APP_TIMEZONE' => $timezone,
                'APP_URL' => $appUrl,
                'CRON_SECRET' => bin2hex(random_bytes(32))
            ];

            if (writeEnvFile($envFile, $envData)) {
                @chmod($envFile, 0640); // holds the database password
                // Determine base URL for next step redirect if needed,
                // but we carry state via session or hidden inputs.
                // For simplicity, we just move to next step in UI.
                $step = 3;
                $_SESSION['db_config'] = $envData; // Temp store
                $_SESSION['install_in_progress'] = true; // lets steps 3-5 run although .env now exists
            } else {
                $error = "Failed to write .env file. Check permissions for $rootDir";
                $step = 1; // Stay here
            }

        } catch (PDOException $e) {
            $error = "Connection Failed. Please check your credentials.";
            if ($e->getCode() == 1045) {
                $error = "Access Denied: Invalid Username or Password.";
            }
            if ($e->getCode() == 2002) {
                $error = "Connection Failed: Could not find Database Host.";
            }
            $step = 1;
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
            $step = 1;
        }
    } elseif ($step === 3) {
        // Table Creation Step
        $envData = $_SESSION['db_config'] ?? [];
        if (empty($envData)) {
            $step = 1;
            $error = "Session expired. Please start again.";
        } else {
            $current = 'base tables'; // named in the error message
            try {
                $dsn = "mysql:host={$envData['DB_HOST']};dbname={$envData['DB_NAME']};charset=utf8mb4";
                $pdo = new PDO($dsn, $envData['DB_USER'], substr($envData['DB_PASS'], 1, -1), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

                // DATA TABLES
                $queries = [
                    "CREATE TABLE IF NOT EXISTS tenants (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        family_name VARCHAR(100) NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    )",
                    "CREATE TABLE IF NOT EXISTS users (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tenant_id INT,
                        name VARCHAR(100) NOT NULL,
                        email VARCHAR(150) NOT NULL UNIQUE,
                        password VARCHAR(255) NOT NULL,
                        role ENUM('root_admin', 'family_admin', 'user') DEFAULT 'user',
                        permission ENUM('edit', 'read_only') DEFAULT 'edit',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE SET NULL
                    )",
                    "CREATE TABLE IF NOT EXISTS banks (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        bank_name VARCHAR(100) NOT NULL,
                        account_type VARCHAR(50) DEFAULT 'Current',
                        account_number VARCHAR(100),
                        iban VARCHAR(100),
                        currency VARCHAR(10) DEFAULT 'AED',
                        notes TEXT,
                        is_default TINYINT(1) DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS cards (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        bank_name VARCHAR(100) NOT NULL,
                        card_name VARCHAR(100),
                        card_type VARCHAR(50) DEFAULT 'Credit',
                        network VARCHAR(50),
                        tier VARCHAR(50),
                        limit_amount DECIMAL(15,2),
                        bill_day INT,
                        statement_day INT,
                        cashback_struct TEXT,
                        bank_url TEXT,
                        features TEXT,
                        bank_id INT,
                        first_four VARCHAR(4),
                        last_four VARCHAR(4),
                        fee_type VARCHAR(20) DEFAULT 'LTF',
                        card_image TEXT,
                        is_default TINYINT(1) DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS expenses (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        spent_by_user_id INT,
                        amount DECIMAL(15,2) NOT NULL,
                        description VARCHAR(255) NOT NULL,
                        category VARCHAR(100) NOT NULL,
                        payment_method VARCHAR(50) DEFAULT 'Cash',
                        card_id INT,
                        balance_bank_id INT DEFAULT NULL,
                        balance_amount DECIMAL(15,2) DEFAULT NULL,
                        expense_date DATE NOT NULL,
                        is_subscription TINYINT(1) DEFAULT 0,
                        currency VARCHAR(3) DEFAULT 'AED',
                        original_amount DECIMAL(15,2),
                        tags VARCHAR(255),
                        cashback_earned DECIMAL(10,2) DEFAULT 0,
                        is_fixed TINYINT(1) DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
                        FOREIGN KEY (spent_by_user_id) REFERENCES users(id) ON DELETE SET NULL
                    )",
                    "CREATE TABLE IF NOT EXISTS income (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        amount DECIMAL(15,2) NOT NULL,
                        description VARCHAR(255) NOT NULL,
                        category VARCHAR(100),
                        income_date DATE NOT NULL,
                        is_recurring TINYINT(1) DEFAULT 0,
                        recurrence_day INT,
                        currency VARCHAR(3) DEFAULT 'AED',
                        balance_bank_id INT DEFAULT NULL,
                        balance_amount DECIMAL(15,2) DEFAULT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS bank_balances (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        bank_name VARCHAR(100) NOT NULL,
                        amount DECIMAL(15,2) NOT NULL,
                        balance_date DATE NOT NULL,
                        bank_id INT NULL,
                        currency VARCHAR(3) DEFAULT 'AED',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX idx_bank_balances_bank_date (bank_id, balance_date, id),
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS card_payments (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        card_id INT NOT NULL,
                        bank_id INT,
                        amount DECIMAL(15,2) NOT NULL,
                        payment_date DATE NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS reminders (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        title VARCHAR(255) NOT NULL,
                        alert_date DATETIME NOT NULL,
                        is_recurring TINYINT(1) DEFAULT 0,
                        recurrence_type VARCHAR(20) DEFAULT 'none',
                        color VARCHAR(20) DEFAULT 'primary',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS sinking_funds (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        name VARCHAR(100) NOT NULL,
                        category VARCHAR(50) DEFAULT 'General',
                        target_amount DECIMAL(15,2) NOT NULL,
                        current_saved DECIMAL(15,2) DEFAULT 0,
                        target_date DATE NOT NULL,
                        icon VARCHAR(50) DEFAULT 'fa-bullseye',
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS zakath_calculations (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        cycle_name VARCHAR(100) NOT NULL,
                        cash_balance DECIMAL(15,2) DEFAULT 0,
                        gold_silver DECIMAL(15,2) DEFAULT 0,
                        investments DECIMAL(15,2) DEFAULT 0,
                        liabilities DECIMAL(15,2) DEFAULT 0,
                        total_zakath DECIMAL(15,2) NOT NULL,
                        status ENUM('Pending', 'Paid') DEFAULT 'Pending',
                        due_date DATE DEFAULT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS sadaqa_tracker (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        title VARCHAR(255) NOT NULL,
                        amount DECIMAL(10,2) NOT NULL,
                        category VARCHAR(50) NOT NULL DEFAULT 'General',
                        sadaqa_date DATE NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS company_incentives (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        title VARCHAR(255) DEFAULT 'Monthly Incentive',
                        amount DECIMAL(10,2) NOT NULL,
                        incentive_date DATE NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS lending_tracker (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        borrower_name VARCHAR(100) NOT NULL,
                        amount DECIMAL(10,2) NOT NULL,
                        currency VARCHAR(10) DEFAULT 'AED',
                        lent_date DATE NOT NULL,
                        due_date DATE DEFAULT NULL,
                        status ENUM('Pending', 'Paid', 'Partially Paid') DEFAULT 'Pending',
                        notes TEXT,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS interest_tracker (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        title VARCHAR(255) NOT NULL,
                        amount DECIMAL(10,2) NOT NULL,
                        interest_date DATE NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS url_cache (
                        url_hash VARCHAR(64) PRIMARY KEY,
                        url_data TEXT,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                    )",
                    "CREATE TABLE IF NOT EXISTS audit_logs (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        action VARCHAR(100) NOT NULL,
                        context TEXT,
                        ip_address VARCHAR(45),
                        user_agent TEXT,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX (user_id),
                        INDEX (tenant_id),
                        INDEX (action),
                        INDEX (created_at),
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS budgets (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT,
                        category VARCHAR(100) NOT NULL,
                        amount DECIMAL(15,2) NOT NULL,
                        currency VARCHAR(3) DEFAULT 'AED',
                        month INT NOT NULL,
                        year INT NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY user_cat_period (tenant_id, category, month, year),
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS user_preferences (
                        user_id INT PRIMARY KEY,
                        base_currency VARCHAR(3) DEFAULT 'AED',
                        theme_preference VARCHAR(20) DEFAULT 'dark',
                        notifications_enabled TINYINT(1) DEFAULT 1,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS password_resets (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        token_hash CHAR(64) NOT NULL UNIQUE,
                        expires_at DATETIME NOT NULL,
                        used_at DATETIME DEFAULT NULL,
                        request_ip VARCHAR(45) DEFAULT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        INDEX (user_id),
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS login_attempts (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        ip VARCHAR(45) NOT NULL,
                        email VARCHAR(255) NOT NULL DEFAULT '',
                        attempted_at DATETIME NOT NULL,
                        success TINYINT(1) NOT NULL DEFAULT 0,
                        INDEX idx_ip_attempted (ip, attempted_at),
                        INDEX idx_email_attempted (email, attempted_at)
                    )",
                    "CREATE TABLE IF NOT EXISTS signup_attempts (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        ip VARCHAR(45) NOT NULL,
                        attempted_at DATETIME NOT NULL,
                        INDEX idx_signup_ip (ip, attempted_at)
                    )",
                    "CREATE TABLE IF NOT EXISTS exchange_rate_cache (
                        from_currency CHAR(3) NOT NULL,
                        to_currency CHAR(3) NOT NULL,
                        rate DECIMAL(15,6) NOT NULL,
                        fetched_at DATETIME NOT NULL,
                        PRIMARY KEY (from_currency, to_currency)
                    )",
                    "CREATE TABLE IF NOT EXISTS reminder_email_log (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        reminder_id INT NOT NULL,
                        offset_days INT NOT NULL,
                        sent_date DATE NOT NULL,
                        sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY unique_send (reminder_id, offset_days, sent_date),
                        FOREIGN KEY (reminder_id) REFERENCES reminders(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS net_worth_items (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tenant_id INT NOT NULL,
                        name VARCHAR(150) NOT NULL,
                        type ENUM('asset','liability') NOT NULL,
                        category VARCHAR(80) NOT NULL DEFAULT 'Other',
                        amount DECIMAL(15,2) NOT NULL DEFAULT 0,
                        notes VARCHAR(255),
                        sort_order INT DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        INDEX idx_tenant (tenant_id)
                    )",
                    "CREATE TABLE IF NOT EXISTS net_worth_snapshots (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        tenant_id INT NOT NULL,
                        snap_year SMALLINT NOT NULL,
                        snap_month TINYINT NOT NULL,
                        total_assets DECIMAL(15,2) NOT NULL DEFAULT 0,
                        total_liabilities DECIMAL(15,2) NOT NULL DEFAULT 0,
                        net_worth DECIMAL(15,2) NOT NULL DEFAULT 0,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY unique_snap (tenant_id, snap_year, snap_month)
                    )",
                    "CREATE TABLE IF NOT EXISTS trips (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        user_id INT NOT NULL,
                        tenant_id INT NOT NULL,
                        location VARCHAR(255) NOT NULL,
                        start_date DATE NOT NULL,
                        end_date DATE NOT NULL,
                        outbound_flight_number VARCHAR(100) DEFAULT NULL,
                        return_flight_number VARCHAR(100) DEFAULT NULL,
                        outbound_flight_status VARCHAR(50) DEFAULT 'Scheduled',
                        outbound_flight_time VARCHAR(50) DEFAULT NULL,
                        outbound_dep_airport VARCHAR(10) DEFAULT NULL,
                        outbound_arr_airport VARCHAR(10) DEFAULT NULL,
                        return_flight_status VARCHAR(50) DEFAULT 'Scheduled',
                        return_flight_time VARCHAR(50) DEFAULT NULL,
                        return_dep_airport VARCHAR(10) DEFAULT NULL,
                        return_arr_airport VARCHAR(10) DEFAULT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )",
                    "CREATE TABLE IF NOT EXISTS trip_expenses (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        trip_id INT NOT NULL,
                        tenant_id INT NOT NULL,
                        description VARCHAR(255) NOT NULL,
                        amount DECIMAL(15,2) NOT NULL,
                        expense_date DATE NOT NULL,
                        tag VARCHAR(100) NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        FOREIGN KEY (trip_id) REFERENCES trips(id) ON DELETE CASCADE,
                        FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
                    )"
                ];

                foreach ($queries as $sql) {
                    runSql($pdo, $sql);
                }

                // Bring the base schema up to date with every release migration, oldest first
                // (they are idempotent: IF NOT EXISTS everywhere). Keeps fresh installs identical
                // to upgraded ones without copying each table definition here. The names start with
                // the date; files of the same date do not depend on each other and run by name.
                $migrations = glob($rootDir . '/migrations/20*.sql') ?: [];
                if (!$migrations) {
                    throw new RuntimeException('No migration files found');
                }
                sort($migrations, SORT_STRING);
                foreach ($migrations as $migration) {
                    $current = 'migrations/' . basename($migration);
                    $migrationSql = file_get_contents($migration);
                    if ($migrationSql === false) {
                        throw new RuntimeException('Could not read the file');
                    }
                    foreach (splitSql($migrationSql) as $statement) {
                        runSql($pdo, $statement);
                    }
                }

                // Last, so the copies also have the columns added by the migrations
                $current = 'archive tables';
                runSql($pdo, "CREATE TABLE IF NOT EXISTS expenses_archive LIKE expenses");
                runSql($pdo, "CREATE TABLE IF NOT EXISTS income_archive LIKE income");

                $step = 4; // Move to Account Creation

            } catch (Exception $e) {
                error_log("Installer failed at $current: " . $e->getMessage());
                $error = "Schema creation failed at: $current. The database user needs CREATE, ALTER, INDEX, DROP and "
                    . "REFERENCES rights. The exact message is in the PHP error log. You can try again after fixing it.";
                $step = 3; // Retry
            }
        }
    } elseif ($step === 4) {
        // Admin Account Creation
        $envData = $_SESSION['db_config'] ?? [];
        $email = trim($_POST['email'] ?? '');
        $pass = (string) ($_POST['password'] ?? '');
        $name = trim($_POST['name'] ?? '');

        // Same rules as signup / password reset
        $pwError = null;
        if (strlen($pass) < 8) {
            $pwError = 'Password must be at least 8 characters long.';
        } elseif (strlen($pass) > 72) {
            $pwError = 'Password must be at most 72 characters long.';
        } elseif (!preg_match('/[A-Za-z]/', $pass) || !preg_match('/[0-9]/', $pass)) {
            $pwError = 'Password must contain at least one letter and one number.';
        }

        if (empty($envData)) {
            $error = "Session expired. Please start again.";
            $step = 1;
        } elseif ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Please enter your name and a valid email address.";
            $step = 4;
        } elseif ($pwError !== null) {
            $error = $pwError;
            $step = 4;
        } else try {
            $dsn = "mysql:host={$envData['DB_HOST']};dbname={$envData['DB_NAME']};charset=utf8mb4";
            $pdo = new PDO($dsn, $envData['DB_USER'], substr($envData['DB_PASS'], 1, -1), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

            // Check if user exists
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetchColumn() > 0) {
                $error = "User already exists. Please login or use a different email.";
                $step = 4;
            } else {
                // 1. Create Default Tenant
                $stmt = $pdo->prepare("INSERT INTO tenants (family_name) VALUES (?)");
                $stmt->execute([$name . "'s Family"]);
                $tenantId = $pdo->lastInsertId();

                // 2. Create Admin User linked to Tenant
                $hashed = password_hash($pass, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (tenant_id, name, email, password, role, permission) VALUES (?, ?, ?, ?, 'family_admin', 'edit')");
                $stmt->execute([$tenantId, $name, $email, $hashed]);

                $success = "Installation Complete!";
                $step = 5;
                // Write secondary install lock file
                file_put_contents($installLockFile, date('c'));
                unset($_SESSION['install_in_progress'], $_SESSION['db_config']);
            }

        } catch (Exception $e) {
            error_log('Installer could not create the account: ' . $e->getMessage());
            $error = "Account Setup Failed. Please try again.";
            $step = 4;
        }
    } elseif ($step === 5) {
        // Cleanup and finish
        // Self-destruction logic is triggered by the button click (GET or POST)
        // Here we just redirect or show the final "Go" button
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Install Expense Manager</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #6c5ce7;
            --bg-gradient: linear-gradient(135deg, #a8c0ff 0%, #3f2b96 100%);
        }

        body {
            background: var(--bg-gradient);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: 'Inter', sans-serif;
        }

        .glass-panel {
            background: rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(10px);
            border-radius: 20px;
            box-shadow: 0 8px 32px 0 rgba(31, 38, 135, 0.37);
            border: 1px solid rgba(255, 255, 255, 0.18);
            overflow: hidden;
        }

        .step-indicator {
            display: flex;
            justify-content: space-between;
            margin-bottom: 2rem;
            position: relative;
        }

        .step-indicator::before {
            content: '';
            position: absolute;
            top: 15px;
            left: 0;
            right: 0;
            height: 3px;
            background: #e9ecef;
            z-index: 0;
        }

        .step {
            width: 35px;
            height: 35px;
            background: #e9ecef;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            position: relative;
            z-index: 1;
            color: #6c757d;
            transition: all 0.3s;
        }

        .step.active {
            background: var(--primary-color);
            color: white;
            box-shadow: 0 0 0 5px rgba(108, 92, 231, 0.2);
        }

        .step.completed {
            background: #2ecc71;
            color: white;
        }
    </style>
</head>

<body>

    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-6">
                <div class="glass-panel p-5">
                    <div class="text-center mb-4">
                        <i class="fa-solid fa-wallet fa-3x text-primary mb-3"></i>
                        <h2 class="fw-bold">Expense Manager Setup</h2>
                        <p class="text-muted">Follow the steps to configure your application</p>
                    </div>

                    <!-- Progress Steps -->
                    <div class="step-indicator px-4">
                        <div
                            class="step <?php echo $step >= 1 ? 'active' : ''; ?> <?php echo $step > 1 ? 'completed' : ''; ?>">
                            1</div>
                        <div
                            class="step <?php echo $step >= 2 ? 'active' : ''; ?> <?php echo $step > 2 ? 'completed' : ''; ?>">
                            2</div>
                        <div
                            class="step <?php echo $step >= 3 ? 'active' : ''; ?> <?php echo $step > 3 ? 'completed' : ''; ?>">
                            3</div>
                        <div
                            class="step <?php echo $step >= 4 ? 'active' : ''; ?> <?php echo $step > 4 ? 'completed' : ''; ?>">
                            4</div>
                    </div>

                    <!-- Error Messages -->
                    <?php if ($error): ?>
                        <div class="alert alert-danger shadow-sm border-0 shake-animation">
                            <i class="fa-solid fa-triangle-exclamation me-2"></i>
                            <?php echo htmlspecialchars($error); ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST">

                        <!-- STEP 1: WELCOME & CONNECT -->
                        <?php if ($step === 1): ?>
                            <input type="hidden" name="step" value="2">
                            <h4 class="fw-bold mb-3">Database Connection</h4>
                            <div class="mb-3">
                                <label class="form-label" for="db_host">Database Host</label>
                                <input type="text" name="db_host" id="db_host" class="form-control form-control-lg"
                                    placeholder="localhost" value="localhost" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="db_name">Database Name</label>
                                <input type="text" name="db_name" id="db_name" class="form-control form-control-lg"
                                    placeholder="expense_manager" required>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label class="form-label" for="db_user">Username</label>
                                    <input type="text" name="db_user" id="db_user" class="form-control" placeholder="root"
                                        required>
                                </div>
                                <div class="col-6">
                                    <label class="form-label" for="db_pass">Password</label>
                                    <input type="password" name="db_pass" id="db_pass" class="form-control"
                                        placeholder="******">
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label" for="app_url">Application URL</label>
                                <input type="url" name="app_url" id="app_url" class="form-control form-control-lg"
                                    placeholder="https://yourdomain.com/expenses"
                                    value="<?php echo htmlspecialchars(($secure ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/' . chr(92)), ENT_QUOTES); ?>" required>
                                <div class="form-text">Public address of the app, used in emailed links. The app runs at the domain root
                                    or in a folder named <code>/expenses/</code>. An https:// address turns on the redirect to HTTPS.</div>
                            </div>

                            <div class="mb-4">
                                <label class="form-label" for="app_timezone">Application Timezone</label>
                                <select name="app_timezone" id="app_timezone" class="form-select form-control-lg">
                                    <option value="Asia/Dubai" selected>Asia/Dubai (GST)</option>
                                    <option value="UTC">UTC</option>
                                    <option value="America/New_York">New York (EST)</option>
                                    <option value="Europe/London">London (GMT)</option>
                                    <option value="Asia/Kolkata">Kolkata (IST)</option>
                                    <option value="Asia/Riyadh">Riyadh (AST)</option>
                                    <option value="Australia/Sydney">Sydney (AEDT)</option>
                                    <!-- Add more as needed -->
                                </select>
                                <div class="form-text">This will be saved to your .env file.</div>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 py-3 fw-bold shadow">
                                Check Connection <i class="fa-solid fa-arrow-right ms-2"></i>
                            </button>
                        <?php endif; ?>

                        <!-- STEP 3 (Skipped 2 logic implicit): CREATE TABLES -->
                        <?php if ($step === 3): ?>
                            <input type="hidden" name="step" value="3"> <!-- Submits to itself for processing -->
                            <div class="text-center py-4">
                                <output class="spinner-border text-primary mb-3" style="display:none;"
                                    id="installSpinner"></output>
                                <i class="fa-solid fa-database fa-4x text-info mb-3" id="dbIcon"></i>
                                <h4 class="fw-bold">Database Connected!</h4>
                                <p class="text-muted">We are ready to install the database schema.</p>

                                <div class="alert alert-info border-0 bg-info-subtle text-info-emphasis text-start">
                                    <small>
                                        <i class="fa-solid fa-list-check me-2"></i> <strong>Will Create:</strong><br>
                                        Users, Banks, Cards, Expenses, Income, Reminders, Goals, Zakath, Sadaqa, Company,
                                        Lending, Budgets, Audit Logs, Sinking Funds...
                                    </small>
                                </div>

                                <button type="submit" class="btn btn-success w-100 py-3 fw-bold shadow"
                                    onclick="showLoader()">
                                    Install Database Tables <i class="fa-solid fa-hammer ms-2"></i>
                                </button>
                            </div>
                            <script nonce="<?php echo $GLOBALS['csp_nonce'] ?? ''; ?>">
                                function showLoader() {
                                    document.getElementById('installSpinner').style.display = 'inline-block';
                                    document.getElementById('dbIcon').style.display = 'none';
                                }
                            </script>
                        <?php endif; ?>

                        <!-- STEP 4: CREATE ADMIN -->
                        <?php if ($step === 4): ?>
                            <input type="hidden" name="step" value="4">
                            <h4 class="fw-bold mb-3">Create Admin Account</h4>
                            <div class="mb-3">
                                <label class="form-label" for="admin_name">Full Name</label>
                                <input type="text" name="name" id="admin_name" class="form-control form-control-lg"
                                    placeholder="John Doe" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label" for="admin_email">Email Address</label>
                                <input type="email" name="email" id="admin_email" class="form-control form-control-lg"
                                    placeholder="john@example.com" required>
                            </div>
                            <div class="mb-4">
                                <label class="form-label" for="admin_password">Password</label>
                                <input type="password" name="password" id="admin_password"
                                    class="form-control form-control-lg" required>
                            </div>

                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <span class="text-muted small">Need more users? Add them after signing in, under
                                    Administration &gt; Family Settings.</span>
                            </div>

                            <button type="submit" class="btn btn-primary w-100 py-3 fw-bold shadow">
                                Create Account <i class="fa-solid fa-check ms-2"></i>
                            </button>
                        <?php endif; ?>

                        <!-- STEP 5: SUCCESS & CLEANUP -->
                        <?php if ($step === 5): ?>
                            <div class="text-center py-5">
                                <div class="mb-4 text-success">
                                    <i class="fa-solid fa-circle-check fa-5x "></i>
                                </div>
                                <h3 class="fw-bold text-success">Installation Complete!</h3>
                                <p class="text-muted mb-4">Your Expense Manager is ready to use.</p>

                                <a href="finish_install.php" class="btn btn-dark btn-lg w-100 py-3 fw-bold shadow mb-3">
                                    Go to Sign In <i class="fa-solid fa-rocket ms-2"></i>
                                </a>
                                <p class="text-danger small"><i class="fa-solid fa-shield-halved me-1"></i> This button also
                                    deletes the installer scripts. Please delete what is left of the
                                    <code>install/</code> folder yourself.</p>
                            </div>
                        <?php endif; ?>

                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>

</html>
