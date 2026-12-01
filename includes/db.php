<?php

declare(strict_types=1);

function db_mysql_connection_hint(PDOException $exception, string $host): string
{
    $message = $exception->getMessage();
    $code = (int) $exception->getCode();
    if ($code === 2002 || str_contains($message, '2002')) {
        $tip = $host === 'localhost'
            ? ' Try mysql.host = "127.0.0.1" in config.php (some servers cannot reach MySQL via "localhost").'
            : ' Check mysql.host and mysql.port in config.php.';
        return 'Could not connect to MySQL.' . $tip;
    }
    if ($code === 1045 || str_contains($message, '1045')) {
        return 'MySQL rejected the username or password. Use the cPanel MySQL user and password in config.php.';
    }
    if ($code === 1049 || str_contains($message, '1049')) {
        return 'MySQL database not found. Create the database in cPanel and set mysql.name to the full name (often prefixed, e.g. cpaneluser_officemail).';
    }
    if ($code === 2006 || str_contains($message, '2006')) {
        return 'MySQL server is not running or is unreachable from this host.';
    }
    return 'Database connection failed. Check db_driver and the mysql settings in config.php.';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $driver = (string) config('db_driver', 'sqlite');
    if ($driver === 'mysql') {
        $mysql = config('mysql');
        if (!is_array($mysql)) {
            throw new RuntimeException('config.php is missing the mysql section.');
        }
        $host = (string) ($mysql['host'] ?? 'localhost');
        $port = (int) ($mysql['port'] ?? 3306);
        $name = (string) ($mysql['name'] ?? '');
        $user = (string) ($mysql['user'] ?? '');
        $pass = (string) ($mysql['pass'] ?? '');
        if ($name === '' || $user === '') {
            throw new RuntimeException('Set mysql.name and mysql.user in config.php (cPanel database name and user).');
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);
        try {
            $pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $exception) {
            throw new RuntimeException(db_mysql_connection_hint($exception, $host), 0, $exception);
        }
    } else {
        $path = (string) config('sqlite_path');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    return $pdo;
}

function db_boot(): void
{
    $driver = (string) config('db_driver', 'sqlite');
    $pdo = db();
    if ($driver === 'mysql') {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS employees (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(190) NOT NULL,
                email VARCHAR(190) NOT NULL UNIQUE,
                role VARCHAR(20) NOT NULL DEFAULT \'staff\',
                active TINYINT NOT NULL DEFAULT 1,
                password_hash VARCHAR(255) NULL,
                recovery_hash VARCHAR(255) NULL,
                created_at VARCHAR(40) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS demo_messages (
                id INT AUTO_INCREMENT PRIMARY KEY,
                owner_email VARCHAR(190) NOT NULL,
                folder VARCHAR(20) NOT NULL,
                from_name VARCHAR(190) NOT NULL,
                from_email VARCHAR(190) NOT NULL,
                to_json TEXT NOT NULL,
                cc_json TEXT NOT NULL,
                subject VARCHAR(255) NOT NULL,
                snippet VARCHAR(255) NOT NULL,
                body MEDIUMTEXT NOT NULL,
                message_date VARCHAR(40) NOT NULL,
                seen TINYINT NOT NULL DEFAULT 0,
                starred TINYINT NOT NULL DEFAULT 0,
                INDEX idx_demo_owner (owner_email, folder)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS employees (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                role TEXT NOT NULL DEFAULT \'staff\',
                active INTEGER NOT NULL DEFAULT 1,
                password_hash TEXT,
                recovery_hash TEXT,
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS demo_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_email TEXT NOT NULL,
                folder TEXT NOT NULL,
                from_name TEXT NOT NULL,
                from_email TEXT NOT NULL,
                to_json TEXT NOT NULL,
                cc_json TEXT NOT NULL,
                subject TEXT NOT NULL,
                snippet TEXT NOT NULL,
                body TEXT NOT NULL,
                message_date TEXT NOT NULL,
                seen INTEGER NOT NULL DEFAULT 0,
                starred INTEGER NOT NULL DEFAULT 0
            )'
        );
    }

    ensure_attachments_schema();
    ensure_signature_schema();

    ensure_employee(
        (string) config('admin_name'),
        (string) config('admin_email'),
        'admin'
    );
    if (config('demo_mode')) {
        ensure_employee('Jane Mensah', 'jane@office.local', 'staff');
        ensure_employee('Kofi Asante', 'kofi@office.local', 'staff');
    }
}

function ensure_employee(string $name, string $email, string $role): void
{
    $email = strtolower(trim($email));
    $existing = employee_by_email($email);
    if ($existing) {
        return;
    }
    $hash = config('demo_mode') ? password_hash((string) config('demo_password'), PASSWORD_DEFAULT) : null;
    $stmt = db()->prepare(
        'INSERT INTO employees (name, email, role, active, password_hash, created_at)
         VALUES (?, ?, ?, 1, ?, ?)'
    );
    $stmt->execute([$name, $email, $role, $hash, gmdate('c')]);
}

function employee_by_email(string $email): ?array
{
    $stmt = db()->prepare('SELECT * FROM employees WHERE email = ? LIMIT 1');
    $stmt->execute([strtolower(trim($email))]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function employee_by_id(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM employees WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function list_employees(bool $activeOnly = false): array
{
    $sql = 'SELECT * FROM employees';
    if ($activeOnly) {
        $sql .= ' WHERE active = 1';
    }
    $sql .= (string) config('db_driver') === 'mysql'
        ? ' ORDER BY name ASC'
        : ' ORDER BY name COLLATE NOCASE';
    return db()->query($sql)->fetchAll();
}

function create_employee(string $name, string $email, string $role): void
{
    $email = strtolower(trim($email));
    if (employee_by_email($email)) {
        throw new RuntimeException('That mailbox is already in the directory.');
    }
    $hash = config('demo_mode') ? password_hash((string) config('demo_password'), PASSWORD_DEFAULT) : null;
    $stmt = db()->prepare(
        'INSERT INTO employees (name, email, role, active, password_hash, created_at)
         VALUES (?, ?, ?, 1, ?, ?)'
    );
    $stmt->execute([trim($name), $email, $role === 'admin' ? 'admin' : 'staff', $hash, gmdate('c')]);
}

function update_employee(int $id, array $patch): void
{
    $current = employee_by_id($id);
    if (!$current) {
        throw new RuntimeException('Staff member not found.');
    }
    $stmt = db()->prepare('UPDATE employees SET name = ?, email = ?, role = ?, active = ? WHERE id = ?');
    $stmt->execute([
        trim((string) ($patch['name'] ?? $current['name'])),
        strtolower(trim((string) ($patch['email'] ?? $current['email']))),
        (($patch['role'] ?? $current['role']) === 'admin') ? 'admin' : 'staff',
        !empty($patch['active']) ? 1 : 0,
        $id,
    ]);
}

function set_password_hash(string $email, string $hash): void
{
    $stmt = db()->prepare('UPDATE employees SET password_hash = ? WHERE email = ?');
    $stmt->execute([$hash, strtolower(trim($email))]);
}

function set_recovery_hash(string $email, string $hash): void
{
    $stmt = db()->prepare('UPDATE employees SET recovery_hash = ? WHERE email = ?');
    $stmt->execute([$hash, strtolower(trim($email))]);
}
