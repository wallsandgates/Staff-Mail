<?php

declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $driver = (string) config('db_driver', 'sqlite');
    if ($driver === 'mysql') {
        $mysql = config('mysql');
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $mysql['host'],
            (int) ($mysql['port'] ?? 3306),
            $mysql['name']
        );
        $pdo = new PDO($dsn, $mysql['user'], $mysql['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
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

    db_migrate($driver);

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

function normalize_employee_role(string $role): string
{
    $role = strtolower(trim($role));
    return in_array($role, ['admin', 'secretary', 'staff'], true) ? $role : 'staff';
}

/** Admins and secretaries may broadcast to all staff; regular staff may not. */
function can_send_all_staff(array $user): bool
{
    return in_array(normalize_employee_role((string) ($user['role'] ?? 'staff')), ['admin', 'secretary'], true);
}

function role_label(string $role): string
{
    return match (normalize_employee_role($role)) {
        'admin' => 'Admin',
        'secretary' => 'Secretary',
        default => 'Staff',
    };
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
    $stmt->execute([trim($name), $email, normalize_employee_role($role), $hash, gmdate('c')]);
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
        normalize_employee_role((string) ($patch['role'] ?? $current['role'])),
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

function db_has_column(string $table, string $column): bool
{
    if ((string) config('db_driver', 'sqlite') === 'mysql') {
        $stmt = db()->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE ?');
        $stmt->execute([$column]);
        return (bool) $stmt->fetch();
    }
    foreach (db()->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $row) {
        if ($row['name'] === $column) {
            return true;
        }
    }
    return false;
}

/** Adds columns and tables introduced after the first release, so existing installs keep working. */
function db_migrate(string $driver): void
{
    $mysql = $driver === 'mysql';
    $columns = [
        ['employees', 'signature_text', $mysql ? 'TEXT NULL' : 'TEXT'],
        ['employees', 'signature_image', $mysql ? 'MEDIUMTEXT NULL' : 'TEXT'],
        ['employees', 'signature_image_type', $mysql ? 'VARCHAR(50) NULL' : 'TEXT'],
        ['demo_messages', 'raw_mime', $mysql ? 'LONGTEXT NULL' : 'TEXT'],
    ];
    foreach ($columns as [$table, $column, $type]) {
        if (!db_has_column($table, $column)) {
            db()->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $type);
        }
    }

    if ($mysql) {
        db()->exec(
            'CREATE TABLE IF NOT EXISTS drafts (
                id INT AUTO_INCREMENT PRIMARY KEY,
                owner_email VARCHAR(190) NOT NULL,
                to_json TEXT NOT NULL,
                cc_json TEXT NOT NULL,
                custom_to TEXT NOT NULL,
                custom_cc TEXT NOT NULL,
                all_staff TINYINT NOT NULL DEFAULT 0,
                subject TEXT NOT NULL,
                body MEDIUMTEXT NOT NULL,
                updated_at VARCHAR(40) NOT NULL,
                INDEX idx_drafts_owner (owner_email)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } else {
        db()->exec(
            'CREATE TABLE IF NOT EXISTS drafts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_email TEXT NOT NULL,
                to_json TEXT NOT NULL,
                cc_json TEXT NOT NULL,
                custom_to TEXT NOT NULL,
                custom_cc TEXT NOT NULL,
                all_staff INTEGER NOT NULL DEFAULT 0,
                subject TEXT NOT NULL,
                body TEXT NOT NULL,
                updated_at TEXT NOT NULL
            )'
        );
    }
}

function delete_employee(int $id, array $actingUser): void
{
    $person = employee_by_id($id);
    if (!$person) {
        throw new RuntimeException('Staff member not found.');
    }
    if ((int) $person['id'] === (int) $actingUser['id']) {
        throw new RuntimeException('You cannot delete your own account.');
    }
    if ($person['role'] === 'admin') {
        $admins = (int) db()->query("SELECT COUNT(*) FROM employees WHERE role = 'admin'")->fetchColumn();
        if ($admins <= 1) {
            throw new RuntimeException('You cannot delete the last admin.');
        }
    }
    $email = strtolower((string) $person['email']);
    db()->prepare('DELETE FROM drafts WHERE owner_email = ?')->execute([$email]);
    db()->prepare('DELETE FROM demo_messages WHERE owner_email = ?')->execute([$email]);
    db()->prepare('DELETE FROM employees WHERE id = ?')->execute([$id]);
}

function set_signature(string $email, string $text, ?string $imageBase64, ?string $imageType, bool $keepImage): void
{
    $email = strtolower(trim($email));
    if ($keepImage) {
        $stmt = db()->prepare('UPDATE employees SET signature_text = ? WHERE email = ?');
        $stmt->execute([$text, $email]);
        return;
    }
    $stmt = db()->prepare('UPDATE employees SET signature_text = ?, signature_image = ?, signature_image_type = ? WHERE email = ?');
    $stmt->execute([$text, $imageBase64, $imageType, $email]);
}

/** Returns ['text' => string, 'image' => binary|null, 'type' => mime|null] for a user row. */
function user_signature(array $user): array
{
    $signature = employee_signature($user);
    $binary = null;
    $type = null;
    if (!empty($signature['image'])) {
        $binary = signature_image_bytes($signature['image']);
        $type = (string) ($signature['image']['mime'] ?? 'image/png');
    }
    return [
        'text' => $signature['text'],
        'image' => $binary,
        'type' => $binary !== null ? $type : null,
    ];
}

function draft_row_to_array(array $row): array
{
    $row['to'] = json_decode((string) $row['to_json'], true) ?: [];
    $row['cc'] = json_decode((string) $row['cc_json'], true) ?: [];
    return $row;
}

function get_draft(string $owner, int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM drafts WHERE id = ? AND owner_email = ? LIMIT 1');
    $stmt->execute([$id, strtolower($owner)]);
    $row = $stmt->fetch();
    return $row ? draft_row_to_array($row) : null;
}

function list_drafts(string $owner): array
{
    $stmt = db()->prepare('SELECT * FROM drafts WHERE owner_email = ? ORDER BY updated_at DESC');
    $stmt->execute([strtolower($owner)]);
    return array_map('draft_row_to_array', $stmt->fetchAll());
}

/**
 * Creates or updates a draft and returns its id. Returns 0 when the draft is empty
 * (it is removed) or when $id points at a draft that no longer exists, for example
 * because the message was sent while an autosave was still in flight.
 */
function save_draft(string $owner, int $id, array $fields): int
{
    $owner = strtolower($owner);
    $to = array_values(array_filter(array_map('strval', (array) ($fields['to'] ?? []))));
    $cc = array_values(array_filter(array_map('strval', (array) ($fields['cc'] ?? []))));
    $customTo = trim((string) ($fields['custom_to'] ?? ''));
    $customCc = trim((string) ($fields['custom_cc'] ?? ''));
    $allStaff = !empty($fields['all_staff']) ? 1 : 0;
    $subject = (string) ($fields['subject'] ?? '');
    $body = (string) ($fields['body'] ?? '');

    $empty = !$to && !$cc && $customTo === '' && $customCc === '' && !$allStaff
        && trim($subject) === '' && trim($body) === '';
    if ($empty) {
        if ($id > 0) {
            delete_draft($owner, $id);
        }
        return 0;
    }

    $values = [json_encode($to), json_encode($cc), $customTo, $customCc, $allStaff, $subject, $body, gmdate('c')];
    if ($id > 0) {
        if (!get_draft($owner, $id)) {
            return 0;
        }
        $stmt = db()->prepare(
            'UPDATE drafts SET to_json = ?, cc_json = ?, custom_to = ?, custom_cc = ?, all_staff = ?, subject = ?, body = ?, updated_at = ?
             WHERE id = ? AND owner_email = ?'
        );
        $stmt->execute(array_merge($values, [$id, $owner]));
        return $id;
    }
    $stmt = db()->prepare(
        'INSERT INTO drafts (to_json, cc_json, custom_to, custom_cc, all_staff, subject, body, updated_at, owner_email)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute(array_merge($values, [$owner]));
    return (int) db()->lastInsertId();
}

function delete_draft(string $owner, int $id): void
{
    $stmt = db()->prepare('DELETE FROM drafts WHERE id = ? AND owner_email = ?');
    $stmt->execute([$id, strtolower($owner)]);
}
