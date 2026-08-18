<?php
require_once __DIR__ . '/auth.php';

if (admin_saat_ini($pdo)) { header('Location: dashboard.php'); exit; }

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $stmt = $pdo->prepare('SELECT * FROM admin WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $admin = $stmt->fetch();
    if ($admin && password_verify($password, $admin['password'])) {
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $admin['id'];
        pasang_remember($pdo, $admin['id']);
        header('Location: dashboard.php'); exit;
    } else {
        $error = 'Username atau password salah.';
    }
}
$logoAktif = app_logo($pdo);
$namaApp   = app_name($pdo);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Login Admin — <?= e($namaApp) ?></title>
<link rel="icon" href="<?= e($logoAktif) ?>" type="image/svg+xml">
<link rel="stylesheet" href="style.css?v=7">
</head>
<body class="auth-bg">
  <div class="auth-card">
    <div class="auth-head">
      <img src="<?= e($logoAktif) ?>" class="logo lg" alt="Logo <?= e($namaApp) ?>">
      <h1><?= e($namaApp) ?></h1>
      <p>Masuk sebagai admin</p>
    </div>
    <?php if ($error): ?><div class="alert error"><?= e($error) ?></div><?php endif; ?>
    <form method="post" autocomplete="off">
      <label>Username</label>
      <input type="text" name="username" required autofocus>
      <label>Password</label>
      <input type="password" name="password" required>
      <button type="submit" class="btn btn-primary btn-block">Masuk</button>
    </form>
  </div>
</body>
</html>
