<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    redirect('mail.php');
}

$mode = ($_GET['mode'] ?? 'login') === 'forgot' ? 'forgot' : 'login';
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        if (($_POST['action'] ?? '') === 'forgot') {
            reset_with_recovery(
                (string) ($_POST['email'] ?? ''),
                (string) ($_POST['recovery'] ?? ''),
                (string) ($_POST['new_password'] ?? ''),
                (string) ($_POST['confirm_password'] ?? '')
            );
            $success = 'Password reset. Sign in with your new password.';
            $mode = 'login';
        } else {
            login_user((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
            redirect('mail.php');
        }
    } catch (Throwable $exception) {
        $error = $exception->getMessage();
        if (($_POST['action'] ?? '') === 'forgot') {
            $mode = 'forgot';
        }
    }
}

$email = (string) ($_POST['email'] ?? (config('demo_mode') ? config('admin_email') : ''));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sign in · <?= e((string) config('company_name')) ?></title>
  <link rel="icon" href="assets/logo.svg">
  <link rel="stylesheet" href="assets/app.css">
</head>
<body>
  <main class="login-wrap">
    <form class="login-card" method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="<?= $mode === 'forgot' ? 'forgot' : 'login' ?>">
      <div class="brand-row">
        <img src="assets/logo.svg" alt="Walls and Gates">
        <div>
          <p class="eyebrow"><?= e((string) config('company_name')) ?></p>
          <h1><?= $mode === 'forgot' ? 'Reset password' : 'Sign in' ?></h1>
        </div>
      </div>
      <?php if ($error): ?><p class="alert error"><?= e($error) ?></p><?php endif; ?>
      <?php if ($success): ?><p class="alert ok"><?= e($success) ?></p><?php endif; ?>
      <label>Email
        <input type="email" name="email" required value="<?= e($email) ?>">
      </label>
      <?php if ($mode === 'login'): ?>
        <label>Password
          <input type="password" name="password" required>
        </label>
        <?php if (config('demo_mode')): ?>
          <p style="text-align:right"><a href="login.php?mode=forgot">Forgot password?</a></p>
        <?php endif; ?>
        <button class="btn block" type="submit">Sign in</button>
        <?php if (config('demo_mode')): ?>
          <p class="muted">Demo mode is on. Use <strong><?= e((string) config('admin_email')) ?></strong> with password <strong><?= e((string) config('demo_password')) ?></strong>.</p>
        <?php else: ?>
          <p class="muted">Use the same email and password as your office webmail. Reset mailbox passwords in cPanel.</p>
        <?php endif; ?>
      <?php else: ?>
        <?php if (!config('demo_mode')): ?>
          <p class="alert error">Password reset in this app is only available in demo mode. Reset the mailbox password in cPanel.</p>
          <p style="text-align:right"><a href="login.php">Back to sign in</a></p>
        <?php else: ?>
        <label>Recovery answer
          <span class="muted">The answer you saved, such as a childhood pet name</span>
          <input type="text" name="recovery" required autocomplete="off">
        </label>
        <label>New password
          <input type="password" name="new_password" minlength="8" required>
        </label>
        <label>Confirm new password
          <input type="password" name="confirm_password" minlength="8" required>
        </label>
        <p style="text-align:right"><a href="login.php">Back to sign in</a></p>
        <button class="btn block" type="submit">Reset password</button>
        <?php endif; ?>
      <?php endif; ?>
    </form>
  </main>
</body>
</html>
