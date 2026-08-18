<?php
/* =========================================================
   PENJAGA SESI ADMIN + AUTO LOGIN (REMEMBER ME)
   Sertakan file ini di setiap halaman admin yang wajib login.
   ========================================================= */
require_once __DIR__ . '/config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Cek status login admin.
 * Urutan: 1) sesi aktif  2) cookie "remember" valid  3) belum login.
 * Mengembalikan data admin (array) jika login, atau null jika belum.
 */
function admin_saat_ini($pdo) {
    // 1) Sudah ada sesi aktif
    if (!empty($_SESSION['admin_id'])) {
        $stmt = $pdo->prepare('SELECT * FROM admin WHERE id = ? LIMIT 1');
        $stmt->execute([$_SESSION['admin_id']]);
        $admin = $stmt->fetch();
        if ($admin) return $admin;
        // sesi rusak
        $_SESSION = [];
    }

    // 2) Coba auto-login dari cookie remember me
    if (!empty($_COOKIE['remember'])) {
        $parts = explode(':', $_COOKIE['remember'], 2);
        if (count($parts) === 2) {
            list($id, $token) = $parts;
            $stmt = $pdo->prepare('SELECT * FROM admin WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $admin = $stmt->fetch();

            if ($admin
                && !empty($admin['remember_token'])
                && !empty($admin['token_expires'])
                && strtotime($admin['token_expires']) > time()
                && hash_equals($admin['remember_token'], hash('sha256', $token))
            ) {
                // Token valid -> pulihkan sesi
                $_SESSION['admin_id'] = $admin['id'];
                return $admin;
            }
        }
        // cookie tidak valid -> hapus
        setcookie('remember', '', time() - 3600, '/');
    }

    return null;
}

/** Buat & simpan token remember-me, lalu pasang cookie 30 hari */
function pasang_remember($pdo, $adminId) {
    $token   = bin2hex(random_bytes(32));
    $hash    = hash('sha256', $token);
    $expires = date('Y-m-d H:i:s', strtotime('+30 days'));

    $stmt = $pdo->prepare('UPDATE admin SET remember_token = ?, token_expires = ? WHERE id = ?');
    $stmt->execute([$hash, $expires, $adminId]);

    // httponly biar aman dari JS, samesite Lax
    setcookie('remember', $adminId . ':' . $token, [
        'expires'  => time() + 60 * 60 * 24 * 30,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** Hapus sesi + token + cookie (dipakai saat logout) */
function bersihkan_login($pdo, $adminId = null) {
    if ($adminId) {
        $stmt = $pdo->prepare('UPDATE admin SET remember_token = NULL, token_expires = NULL WHERE id = ?');
        $stmt->execute([$adminId]);
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    setcookie('remember', '', time() - 3600, '/');
}

/** Paksa login: kalau belum login -> lempar ke login.php */
function wajib_login($pdo) {
    $admin = admin_saat_ini($pdo);
    if (!$admin) {
        header('Location: login.php');
        exit;
    }
    return $admin;
}
