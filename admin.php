<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
if ($user['role'] !== 'admin') {
    redirect('mail.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'add') {
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid mailbox address.');
            }
            create_employee((string) ($_POST['name'] ?? ''), $email, (string) ($_POST['role'] ?? 'staff'));
            flash('ok', 'Staff member added. This does not create a cPanel mailbox.');
        } elseif ($action === 'role') {
            $person = employee_by_id((int) ($_POST['id'] ?? 0));
            if (!$person) {
                throw new RuntimeException('Staff member not found.');
            }
            $newRole = (string) ($_POST['role'] ?? 'staff');
            if ((int) $person['id'] === (int) $user['id'] && $newRole !== 'admin') {
                throw new RuntimeException('You cannot remove your own admin role.');
            }
            update_employee((int) $person['id'], [
                'name' => $person['name'],
                'email' => $person['email'],
                'role' => $newRole,
                'active' => (int) $person['active'],
            ]);
        } elseif ($action === 'active') {
            $person = employee_by_id((int) ($_POST['id'] ?? 0));
            if (!$person) {
                throw new RuntimeException('Staff member not found.');
            }
            if ((int) $person['id'] === (int) $user['id'] && (int) $person['active']) {
                throw new RuntimeException('You cannot deactivate your own account.');
            }
            update_employee((int) $person['id'], [
                'name' => $person['name'],
                'email' => $person['email'],
                'role' => $person['role'],
                'active' => (int) $person['active'] ? 0 : 1,
            ]);
        }
    } catch (Throwable $exception) {
        flash('error', $exception->getMessage());
    }
    redirect('admin.php');
}

$flash = take_flash();
$staff = list_employees(false);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Staff directory · <?= e((string) config('company_name')) ?></title>
  <link rel="icon" href="assets/logo.svg">
  <link rel="stylesheet" href="assets/app.css">
</head>
<body>
  <main class="page">
    <p><a href="mail.php">← Back to mail</a></p>
    <div class="brand-row">
      <img src="assets/logo.svg" alt="" width="48" height="48">
      <div>
        <p class="eyebrow">Walls and Gates</p>
        <h1 style="margin:4px 0 0;color:var(--brand);letter-spacing:-0.02em">Staff directory</h1>
      </div>
    </div>
    <p class="muted" style="margin-top:8px">Add people who already have a mailbox. This does not create email accounts.</p>
    <?php if ($flash): ?><p class="alert <?= $flash['type'] === 'error' ? 'error' : 'ok' ?>"><?= e($flash['message']) ?></p><?php endif; ?>
    <form class="card grid" method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add">
      <label>Name<input name="name" required></label>
      <label>Existing mailbox<input type="email" name="email" required></label>
      <label>Role
        <select name="role">
          <option value="staff">Staff</option>
          <option value="secretary">Secretary</option>
          <option value="admin">Admin</option>
        </select>
      </label>
      <p class="muted" style="margin:0">Secretaries can send to all staff like admins, but cannot open Admin.</p>
      <button class="btn" type="submit">Add staff</button>
    </form>
    <div class="card" style="padding:0;overflow:auto">
      <table>
        <thead>
          <tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th></tr>
        </thead>
        <tbody>
          <?php foreach ($staff as $person): ?>
            <tr>
              <td><?= e($person['name']) ?></td>
              <td><?= e($person['email']) ?></td>
              <td>
                <form method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="role">
                  <input type="hidden" name="id" value="<?= (int) $person['id'] ?>">
                  <select name="role" onchange="this.form.submit()">
                    <option value="staff" <?= $person['role'] === 'staff' ? 'selected' : '' ?>>Staff</option>
                    <option value="secretary" <?= $person['role'] === 'secretary' ? 'selected' : '' ?>>Secretary</option>
                    <option value="admin" <?= $person['role'] === 'admin' ? 'selected' : '' ?>>Admin</option>
                  </select>
                </form>
              </td>
              <td>
                <form method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="active">
                  <input type="hidden" name="id" value="<?= (int) $person['id'] ?>">
                  <button class="pill <?= (int) $person['active'] ? '' : 'off' ?>" type="submit">
                    <?= (int) $person['active'] ? 'Active' : 'Deactivated' ?>
                  </button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </main>
</body>
</html>
