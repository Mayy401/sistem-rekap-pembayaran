<?php
/* =========================================================
   config.php — berisi mesin aplikasi (aman ditimpa saat update).
   Data koneksi database ADA DI FILE TERPISAH: koneksi.php
   (supaya password database tidak hilang saat file ini di-update).
   ========================================================= */
if (!file_exists(__DIR__ . '/koneksi.php')) {
    die('File "koneksi.php" belum ada. Buat dulu file koneksi.php berisi data database kamu (lihat CARA-PASANG.txt).');
}
require_once __DIR__ . '/koneksi.php';

/* Nama default (dipakai jika belum diatur dari panel admin) */
define('APP_NAME', 'Uang Kas');

/* ========================================================= */

date_default_timezone_set('Asia/Jakarta');

try {
    $pdo = new PDO(
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    die('Koneksi database gagal. Cek config.php. (' . $e->getMessage() . ')');
}

/* =========================================================
   HELPER
   ========================================================= */

/** Escape output biar aman dari XSS */
function e($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

/** Format Rupiah: 15000 -> Rp 15.000 */
function rupiah($angka) {
    return 'Rp ' . number_format((float)$angka, 0, ',', '.');
}

/* ---------- Pengaturan (tersimpan di DB) ---------- */

function _load_settings($pdo, $force = false) {
    if (isset($GLOBALS['__settings']) && !$force) return $GLOBALS['__settings'];
    $s = [];
    try {
        foreach ($pdo->query('SELECT `key`,`value` FROM pengaturan') as $r) {
            $s[$r['key']] = $r['value'];
        }
    } catch (Throwable $e) { /* tabel belum ada -> pakai default */ }
    return $GLOBALS['__settings'] = $s;
}

/** Ambil satu pengaturan */
function setting($pdo, $key, $default = null) {
    $s = _load_settings($pdo);
    return array_key_exists($key, $s) ? $s[$key] : $default;
}

/** Nama aplikasi (dari DB, fallback ke konstanta) */
function app_name($pdo) {
    $n = trim((string)setting($pdo, 'nama_aplikasi', ''));
    return $n !== '' ? $n : APP_NAME;
}

/** Path logo aktif (dari DB, fallback ke logo.svg bawaan) */
function app_logo($pdo) {
    $l = trim((string)setting($pdo, 'logo', ''));
    if ($l !== '' && file_exists(__DIR__ . '/' . $l)) return $l;
    return 'logo.svg';
}

/** Target kas per anggota (untuk status & progress) */
function target_kas($pdo) {
    return (float)setting($pdo, 'target_kas', 0);
}

/* ---------- Tampilan anggota ---------- */

/** Inisial dari nama: "Ahmad Fauzi" -> "AF" */
function initials($name) {
    $name = trim($name);
    if ($name === '') return '?';
    $kata = preg_split('/\s+/', $name);
    $ini = strtoupper(mb_substr($kata[0], 0, 1));
    if (count($kata) > 1) $ini .= strtoupper(mb_substr(end($kata), 0, 1));
    return $ini;
}

/** Warna avatar deterministik berdasarkan nama */
function avatar_color($name) {
    $palet = ['#3a63d0','#159a5a','#c77d0a','#8b46c9','#c94684','#2ba3b8','#d1642e','#5a6acf'];
    $sum = 0;
    for ($i = 0; $i < strlen($name); $i++) $sum += ord($name[$i]);
    return $palet[$sum % count($palet)];
}

/**
 * Hitung status pembayaran anggota terhadap target.
 * return: ['label','kelas','persen']
 */
function status_bayar($saldo, $target) {
    $saldo = (float)$saldo;
    if ($target <= 0) {
        return ['label' => $saldo > 0 ? 'Aktif' : 'Belum bayar',
                'kelas' => $saldo > 0 ? 'ok' : 'off', 'persen' => $saldo > 0 ? 100 : 0];
    }
    $persen = max(0, min(100, round($saldo / $target * 100)));
    if ($saldo >= $target)  return ['label' => 'Lunas', 'kelas' => 'ok', 'persen' => 100];
    if ($saldo > 0)         return ['label' => 'Kurang ' . rupiah($target - $saldo), 'kelas' => 'warn', 'persen' => $persen];
    return ['label' => 'Belum bayar', 'kelas' => 'off', 'persen' => 0];
}

/* =========================================================
   KATEGORI / POS PEMBAYARAN (multi-pos)
   ========================================================= */

/** Daftar semua pos pembayaran (Kas, PDL, dll) */
function daftar_kategori($pdo) {
    try {
        return $pdo->query('SELECT * FROM kategori ORDER BY urutan, id')->fetchAll();
    } catch (Throwable $e) { return []; }
}

/** Ambil satu kategori berdasarkan id */
function kategori_by_id($pdo, $id) {
    $s = $pdo->prepare('SELECT * FROM kategori WHERE id = ? LIMIT 1');
    $s->execute([(int)$id]);
    return $s->fetch();
}

/**
 * Ambil anggota + saldo & tanggal bayar untuk SATU kategori.
 * Saldo dihitung dari transaksi (masuk - keluar).
 */
function anggota_per_kategori($pdo, $katId) {
    $sql = "
        SELECT u.id, u.nama,
          COALESCE(SUM(CASE t.jenis WHEN 'masuk' THEN t.nominal WHEN 'keluar' THEN -t.nominal END),0) AS saldo,
          MAX(CASE WHEN t.jenis='masuk' THEN t.waktu END) AS terakhir_bayar
        FROM users u
        LEFT JOIN transaksi t ON t.user_id = u.id AND t.kategori_id = ?
        GROUP BY u.id, u.nama
        ORDER BY u.nama ASC
    ";
    $st = $pdo->prepare($sql);
    $st->execute([(int)$katId]);
    return $st->fetchAll();
}

/* =========================================================
   RINCIAN BULANAN (per pos & per anggota)
   ========================================================= */

function bulan_singkat($m) {
    static $b = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',
                 7=>'Jul',8=>'Agu',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];
    return $b[(int)$m] ?? $m;
}

/** '2026-08' -> 'Agu 2026' */
function label_bulan($ym) {
    $p = explode('-', $ym);
    if (count($p) < 2) return $ym;
    return bulan_singkat($p[1]) . ' ' . $p[0];
}

/** Total dana masuk per bulan untuk satu pos */
function bulanan_kategori($pdo, $katId) {
    $st = $pdo->prepare("
        SELECT DATE_FORMAT(waktu,'%Y-%m') ym,
               SUM(CASE WHEN jenis='masuk' THEN nominal ELSE 0 END) masuk
        FROM transaksi WHERE kategori_id = ?
        GROUP BY ym ORDER BY ym DESC");
    $st->execute([(int)$katId]);
    return $st->fetchAll();
}

/** Pembayaran per bulan untuk satu anggota di satu pos */
function bulanan_anggota($pdo, $katId, $userId) {
    $st = $pdo->prepare("
        SELECT DATE_FORMAT(waktu,'%Y-%m') ym,
               SUM(CASE WHEN jenis='masuk'  THEN nominal ELSE 0 END) masuk,
               SUM(CASE WHEN jenis='keluar' THEN nominal ELSE 0 END) keluar
        FROM transaksi WHERE kategori_id = ? AND user_id = ?
        GROUP BY ym ORDER BY ym DESC");
    $st->execute([(int)$katId, (int)$userId]);
    return $st->fetchAll();
}

/* =========================================================
   PENGELUARAN KAS — bagi rata dibatasi saldo (water-filling)
   ========================================================= */

/**
 * Membagi nominal pengeluaran ke anggota secara rata,
 * tetapi tiap anggota dibatasi saldo miliknya.
 *
 * @param array $saldos  [user_id => saldo(int rupiah)]
 * @param int   $nominal nominal pengeluaran
 * @return array|false   [user_id => bayar(int)] , atau false jika saldo total < nominal
 */
function bagi_pengeluaran(array $saldos, int $nominal) {
    // hanya anggota yang punya saldo > 0 yang ikut menanggung
    $cap = [];
    foreach ($saldos as $id => $s) { $s = (int)$s; if ($s > 0) $cap[$id] = $s; }

    if ($nominal <= 0) return [];
    if (array_sum($cap) < $nominal) return false;   // saldo kas tidak mencukupi

    $bayar = [];
    foreach ($cap as $id => $s) $bayar[$id] = 0;
    $sisa  = $nominal;   // nominal yang belum terbagi
    $guard = 0;          // pengaman anti-loop

    while ($sisa > 0) {
        // anggota yang masih punya ruang (belum bayar sampai batas saldo)
        $mampu = [];
        foreach ($cap as $id => $s) if ($bayar[$id] < $s) $mampu[] = $id;
        $n = count($mampu);
        if ($n === 0) break;

        $base  = intdiv($sisa, $n);   // bagian rata (dibulatkan ke bawah)
        $lebih = $sisa - $base * $n;  // sisa rupiah pembulatan (0..n-1)

        $terbagi = 0; $i = 0;
        foreach ($mampu as $id) {
            // sebar sisa rupiah 1-per-1 ke anggota pertama agar total tetap pas
            $tambah = $base + ($i < $lebih ? 1 : 0);
            $ruang  = $cap[$id] - $bayar[$id];
            if ($tambah > $ruang) $tambah = $ruang;   // jangan melebihi saldo
            $bayar[$id] += $tambah;
            $terbagi    += $tambah;
            $i++;
        }

        $sisa -= $terbagi;
        if ($terbagi === 0) break;          // tidak ada progres -> stop
        if (++$guard > 100000) break;       // pengaman
    }

    if ($sisa > 0) return false;            // pengaman: gagal terbagi penuh
    return array_filter($bayar, function ($v) { return $v > 0; });
}

/** Riwayat pengeluaran satu pos (untuk daftar di dashboard) */
function riwayat_pengeluaran($pdo, $katId, $limit = 20) {
    $st = $pdo->prepare("
        SELECT p.*,
          (SELECT COUNT(*) FROM pengeluaran_detail d WHERE d.pengeluaran_id = p.id) AS jml
        FROM pengeluaran p
        WHERE p.kategori_id = ?
        ORDER BY p.waktu DESC, p.id DESC
        LIMIT " . (int)$limit);
    $st->execute([(int)$katId]);
    return $st->fetchAll();
}
