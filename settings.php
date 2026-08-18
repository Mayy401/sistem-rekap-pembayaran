<?php
require_once __DIR__ . '/auth.php';
$admin = wajib_login($pdo);

$msg = ''; $msgType = 'success';
$UPLOAD_DIR = __DIR__ . '/uploads';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $form = $_POST['form'] ?? '';

    /* ---------- Identitas & logo ---------- */
    if ($form === 'aplikasi') {
        $namaApp = trim($_POST['nama_aplikasi'] ?? '');
        if ($namaApp === '') { $msg = 'Nama aplikasi tidak boleh kosong.'; $msgType = 'error'; }
        else {
            $up = $pdo->prepare('INSERT INTO pengaturan (`key`,`value`) VALUES (?,?)
                                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)');
            $up->execute(['nama_aplikasi', $namaApp]);
            $msg = 'Identitas aplikasi disimpan.';

            if (!empty($_FILES['logo']['name']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
                $izin = ['png','jpg','jpeg','webp','svg'];
                $ext  = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, $izin, true)) { $msg = 'Logo gagal: format harus PNG/JPG/WEBP/SVG.'; $msgType = 'error'; }
                elseif ($_FILES['logo']['size'] > 2*1024*1024) { $msg = 'Logo gagal: maksimal 2 MB.'; $msgType = 'error'; }
                else {
                    if (!is_dir($UPLOAD_DIR)) @mkdir($UPLOAD_DIR, 0755, true);
                    $namaFile = 'logo_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['logo']['tmp_name'], $UPLOAD_DIR . '/' . $namaFile)) {
                        $lama = trim((string)setting($pdo,'logo',''));
                        if ($lama !== '' && file_exists(__DIR__.'/'.$lama)) @unlink(__DIR__.'/'.$lama);
                        $up->execute(['logo', 'uploads/'.$namaFile]);
                        $msg = 'Identitas & logo baru berhasil disimpan.';
                    } else { $msg = 'Identitas disimpan, tapi logo gagal diunggah (cek izin folder uploads).'; $msgType = 'error'; }
                }
            }
            if (!empty($_POST['hapus_logo'])) {
                $lama = trim((string)setting($pdo,'logo',''));
                if ($lama !== '' && file_exists(__DIR__.'/'.$lama)) @unlink(__DIR__.'/'.$lama);
                $up->execute(['logo','']);
                $msg = 'Logo dikembalikan ke bawaan.';
            }
            _load_settings($pdo, true);
        }
    }

    /* ---------- Pos pembayaran ---------- */
    elseif ($form === 'kategori_tambah') {
        $nama = trim($_POST['nama'] ?? '');
        $target = (float)($_POST['target'] ?? 0);
        if ($nama === '') { $msg = 'Nama pos tidak boleh kosong.'; $msgType = 'error'; }
        else {
            $maxU = (int)$pdo->query('SELECT COALESCE(MAX(urutan),0) m FROM kategori')->fetch()['m'];
            $pdo->prepare('INSERT INTO kategori (nama, target, urutan) VALUES (?,?,?)')
                ->execute([$nama, $target, $maxU + 1]);
            $msg = 'Pos "' . e($nama) . '" berhasil ditambahkan.';
        }
    }
    elseif ($form === 'kategori_simpan') {
        $id = (int)($_POST['id'] ?? 0);
        $nama = trim($_POST['nama'] ?? '');
        $target = (float)($_POST['target'] ?? 0);
        if ($nama === '') { $msg = 'Nama pos tidak boleh kosong.'; $msgType = 'error'; }
        else {
            $pdo->prepare('UPDATE kategori SET nama = ?, target = ? WHERE id = ?')->execute([$nama, $target, $id]);
            $msg = 'Pos "' . e($nama) . '" diperbarui.';
        }
    }
    elseif ($form === 'kategori_hapus') {
        $id = (int)($_POST['id'] ?? 0);
        $jml = (int)$pdo->query('SELECT COUNT(*) c FROM kategori')->fetch()['c'];
        if ($jml <= 1) { $msg = 'Minimal harus ada satu pos pembayaran.'; $msgType = 'error'; }
        else {
            $pdo->prepare('DELETE FROM transaksi WHERE kategori_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM kategori WHERE id = ?')->execute([$id]);
            $msg = 'Pos beserta seluruh riwayatnya berhasil dihapus.';
        }
    }

    /* ---------- Akun admin ---------- */
    elseif ($form === 'akun') {
        $usernameBaru = trim($_POST['username'] ?? '');
        $passLama = $_POST['password_lama'] ?? '';
        $passBaru = $_POST['password_baru'] ?? '';
        $passKonf = $_POST['password_konfirmasi'] ?? '';
        if ($usernameBaru === '') { $msg = 'Username tidak boleh kosong.'; $msgType = 'error'; }
        elseif (!password_verify($passLama, $admin['password'])) { $msg = 'Password lama salah.'; $msgType = 'error'; }
        else {
            $cek = $pdo->prepare('SELECT id FROM admin WHERE username = ? AND id <> ? LIMIT 1');
            $cek->execute([$usernameBaru, $admin['id']]);
            if ($cek->fetch()) { $msg = 'Username sudah dipakai.'; $msgType = 'error'; }
            else {
                $pdo->prepare('UPDATE admin SET username = ? WHERE id = ?')->execute([$usernameBaru, $admin['id']]);
                if ($passBaru !== '') {
                    if (strlen($passBaru) < 6) { $msg = 'Username tersimpan, tapi password baru minimal 6 karakter.'; $msgType = 'error'; }
                    elseif ($passBaru !== $passKonf) { $msg = 'Username tersimpan, tapi konfirmasi password tidak cocok.'; $msgType = 'error'; }
                    else {
                        $pdo->prepare('UPDATE admin SET password = ? WHERE id = ?')
                            ->execute([password_hash($passBaru, PASSWORD_DEFAULT), $admin['id']]);
                        $msg = 'Username dan password berhasil diperbarui.';
                    }
                } else { $msg = 'Username berhasil diperbarui.'; }
                $s = $pdo->prepare('SELECT * FROM admin WHERE id = ?'); $s->execute([$admin['id']]); $admin = $s->fetch();
            }
        }
    }
}

$logoAktif = app_logo($pdo);
$namaApp   = app_name($pdo);
$kategori  = daftar_kategori($pdo);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Pengaturan — <?= e($namaApp) ?></title>
<link rel="icon" href="<?= e($logoAktif) ?>" type="image/svg+xml">
<link rel="stylesheet" href="style.css?v=7">
</head>
<body>
<header class="topbar">
  <div class="brand"><img src="<?= e($logoAktif) ?>" class="logo" alt="Logo"><span><?= e($namaApp) ?><small>Panel Admin</small></span></div>
  <nav>
    <a href="dashboard.php">Dashboard</a>
    <a href="index.php" target="_blank">Halaman Publik</a>
    <a href="logout.php" class="danger">Logout</a>
  </nav>
</header>

<main class="wrap narrow">
  <?php if ($msg): ?><div class="alert <?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

  <!-- Kelola pos pembayaran -->
  <section class="card">
    <h2>Kelola Pos Pembayaran</h2>
    <p class="muted" style="margin:-6px 0 16px">Tiap pos punya rekap sendiri (mis. Kas, PDL/Baju). Isi <b>Target</b> untuk pos berharga tetap seperti PDL agar muncul status Lunas/Belum; isi 0 untuk kas biasa.</p>

    <?php foreach ($kategori as $k): ?>
    <form method="post" class="pos-row">
      <input type="hidden" name="form" value="kategori_simpan">
      <input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
      <input type="text" name="nama" value="<?= e($k['nama']) ?>" required>
      <input type="number" name="target" value="<?= (int)$k['target'] ?>" min="0" step="1000" placeholder="Target" title="Target (0 = tanpa target)">
      <button class="btn btn-sm btn-primary">Simpan</button>
      <button class="btn btn-sm btn-ghost-red" formnovalidate
              onclick="this.form.querySelector('[name=form]').value='kategori_hapus'; return confirm('Hapus pos ini beserta semua riwayatnya?');">Hapus</button>
    </form>
    <?php endforeach; ?>

    <hr class="sep">
    <form method="post" class="pos-row">
      <input type="hidden" name="form" value="kategori_tambah">
      <input type="text" name="nama" placeholder="Nama pos baru (mis. Study Tour)" required>
      <input type="number" name="target" placeholder="Target (opsional)" min="0" step="1000">
      <button class="btn btn-sm btn-green">+ Tambah Pos</button>
    </form>
  </section>

  <!-- Identitas & logo -->
  <section class="card">
    <h2>Identitas &amp; Logo</h2>
    <form method="post" enctype="multipart/form-data">
      <input type="hidden" name="form" value="aplikasi">
      <div class="logo-editor">
        <div class="logo-current"><img src="<?= e($logoAktif) ?>?v=<?= time() ?>" alt="Logo saat ini"></div>
        <div class="logo-fields">
          <label>Ganti Logo <span class="muted">(PNG/JPG/WEBP/SVG, maks 2 MB)</span></label>
          <input type="file" name="logo" accept=".png,.jpg,.jpeg,.webp,.svg">
          <label class="check"><input type="checkbox" name="hapus_logo" value="1"> Kembalikan ke logo bawaan</label>
        </div>
      </div>
      <label>Nama Aplikasi</label>
      <input type="text" name="nama_aplikasi" value="<?= e($namaApp) ?>" placeholder="mis. Kas &amp; Iuran Kelas XI-A" required>
      <button class="btn btn-primary btn-block">Simpan Identitas</button>
    </form>
  </section>

  <!-- Akun -->
  <section class="card">
    <h2>Ganti Username &amp; Password</h2>
    <form method="post" autocomplete="off">
      <input type="hidden" name="form" value="akun">
      <label>Username</label>
      <input type="text" name="username" value="<?= e($admin['username']) ?>" required>
      <label>Password Lama <span class="req">*wajib</span></label>
      <input type="password" name="password_lama" placeholder="Masukkan password lama" required>
      <hr class="sep">
      <label>Password Baru <span class="muted">(kosongkan jika tidak diganti)</span></label>
      <input type="password" name="password_baru" placeholder="Minimal 6 karakter">
      <label>Konfirmasi Password Baru</label>
      <input type="password" name="password_konfirmasi" placeholder="Ulangi password baru">
      <button class="btn btn-primary btn-block">Simpan Perubahan Akun</button>
    </form>
  </section>
</main>
</body>
</html>
