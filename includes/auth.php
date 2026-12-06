<?php

declare(strict_types=1);

function current_user(): ?array
{
    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    $user = employee_by_id($id);
    if (!$user || !(int) $user['active']) {
        return null;
    }
    $user['mailbox_password'] = (string) ($_SESSION['mailbox_password'] ?? '');
    return $user;
}

function login_user(string $email, string $password): array
{
    $employee = employee_by_email($email);
    if (!$employee || !(int) $employee['active']) {
        throw new RuntimeException('This mailbox is not registered. Ask an admin to add you.');
    }

    if (config('demo_mode')) {
        $hash = (string) ($employee['password_hash'] ?? '');
        $ok = $hash !== ''
            ? password_verify($password, $hash)
            : hash_equals((string) config('demo_password'), $password);
        if (!$ok) {
            throw new RuntimeException('Wrong email or password.');
        }
    } else {
        $client = new ImapClient();
        $client->connect(
            (string) config('imap_host'),
            (int) config('imap_port'),
            (bool) config('imap_secure'),
            (bool) config('allow_bad_cert')
        );
        try {
            $client->login($employee['email'], $password);
        } catch (Throwable $error) {
            $detail = trim($error->getMessage());
            if ($detail === 'Could not reach the mail server.') {
                throw new RuntimeException($detail . ' Check imap_host and imap_port in config.php.');
            }
            throw new RuntimeException('Wrong email or password.');
        } finally {
            $client->close();
        }
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $employee['id'];
    $_SESSION['mailbox_password'] = $password;
    return $employee;
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

function normalize_recovery(string $value): string
{
    $value = strtolower(trim($value));
    return preg_replace('/\s+/', ' ', $value) ?? $value;
}

function change_own_password(array $user, string $current, string $new, string $confirm, string $recovery): void
{
    if (strlen($new) < 8) {
        throw new RuntimeException('New password must be at least 8 characters.');
    }
    if ($new !== $confirm) {
        throw new RuntimeException('New passwords do not match.');
    }
    if ($current === $new) {
        throw new RuntimeException('Choose a different password from your current one.');
    }
    if (strlen(trim($recovery)) < 2) {
        throw new RuntimeException('Add a recovery answer, such as a childhood pet name.');
    }

    login_user($user['email'], $current);

    if (!config('demo_mode')) {
        throw new RuntimeException('Mailbox passwords are changed in cPanel. This screen only updates the recovery answer in demo mode.');
    }

    set_password_hash($user['email'], password_hash($new, PASSWORD_DEFAULT));
    set_recovery_hash($user['email'], password_hash(normalize_recovery($recovery), PASSWORD_DEFAULT));
    $_SESSION['mailbox_password'] = $new;
}

function reset_with_recovery(string $email, string $recovery, string $new, string $confirm): void
{
    if (!config('demo_mode')) {
        throw new RuntimeException('On the live mail server, reset the mailbox password in cPanel.');
    }
    if (strlen($new) < 8) {
        throw new RuntimeException('New password must be at least 8 characters.');
    }
    if ($new !== $confirm) {
        throw new RuntimeException('New passwords do not match.');
    }
    $employee = employee_by_email($email);
    if (!$employee || !(int) $employee['active']) {
        throw new RuntimeException('No active account found for that email.');
    }
    $hash = (string) ($employee['recovery_hash'] ?? '');
    if ($hash === '' || !password_verify(normalize_recovery($recovery), $hash)) {
        throw new RuntimeException($hash === ''
            ? 'This account has no recovery answer yet. Sign in and set one under Change password.'
            : 'Recovery answer is incorrect.');
    }
    set_password_hash($employee['email'], password_hash($new, PASSWORD_DEFAULT));
}
