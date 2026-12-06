<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    redirect('mail.php');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e((string) config('company_name')) ?> Mail</title>
  <link rel="icon" href="assets/logo.svg">
  <link rel="stylesheet" href="assets/app.css">
  <meta http-equiv="refresh" content="2;url=login.php">
</head>
<body>
  <main class="splash">
    <div class="splash-card">
      <div class="logo-frame rise"><img src="assets/logo.svg" alt="Walls and Gates"></div>
      <div class="rise-late">
        <p class="eyebrow">Walls and Gates</p>
        <h1>Mail</h1>
        <p class="muted">Office communication</p>
        <div class="dot"></div>
      </div>
    </div>
  </main>
</body>
</html>
