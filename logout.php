<?php
require_once __DIR__ . '/auth.php';

$admin = admin_saat_ini($pdo);
bersihkan_login($pdo, $admin['id'] ?? null);

header('Location: login.php');
exit;
