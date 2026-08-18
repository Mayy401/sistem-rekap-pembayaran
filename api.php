<?php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$kategori = daftar_kategori($pdo);
$katId = (int)($_GET['kat'] ?? 0);
$katAktif = null;
foreach ($kategori as $k) if ($k['id'] == $katId) { $katAktif = $k; break; }
if (!$katAktif && $kategori) { $katAktif = $kategori[0]; $katId = (int)$katAktif['id']; }
$namaKat = $katAktif ? htmlspecialchars($katAktif['nama'], ENT_QUOTES, 'UTF-8') : '';

/* ---------- DETAIL: rincian satu pengeluaran ---------- */
if (isset($_GET['pengeluaran'])) {
    $pid = (int)$_GET['pengeluaran'];
    $s = $pdo->prepare('SELECT * FROM pengeluaran WHERE id = ? LIMIT 1');
    $s->execute([$pid]); $p = $s->fetch();

    $d = $pdo->prepare('SELECT d.nominal, u.nama FROM pengeluaran_detail d
                        JOIN users u ON u.id = d.user_id
                        WHERE d.pengeluaran_id = ? ORDER BY d.nominal DESC, u.nama ASC');
    $d->execute([$pid]);
    $rincian = [];
    foreach ($d->fetchAll() as $r) {
        $rincian[] = ['nama' => htmlspecialchars($r['nama'], ENT_QUOTES, 'UTF-8'), 'nominal' => (float)$r['nominal']];
    }
    echo json_encode([
        'nominal'    => $p ? (float)$p['nominal'] : 0,
        'keterangan' => $p ? htmlspecialchars($p['keterangan'], ENT_QUOTES, 'UTF-8') : '',
        'waktu'      => $p ? date('d M Y · H:i', strtotime($p['waktu'])) : '',
        'rincian'    => $rincian,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- DETAIL: rincian bulanan satu anggota ---------- */
if (isset($_GET['user'])) {
    $uid = (int)$_GET['user'];
    $s = $pdo->prepare('SELECT nama FROM users WHERE id = ? LIMIT 1');
    $s->execute([$uid]); $u = $s->fetch();

    $rincian = []; $total = 0;
    foreach (bulanan_anggota($pdo, $katId, $uid) as $r) {
        $masuk  = (float)$r['masuk'];
        $keluar = (float)$r['keluar'];
        if ($masuk == 0 && $keluar == 0) continue;
        $rincian[] = ['bulan' => label_bulan($r['ym']), 'masuk' => $masuk, 'keluar' => $keluar];
        $total += $masuk;
    }
    echo json_encode([
        'nama'     => $u ? htmlspecialchars($u['nama'], ENT_QUOTES, 'UTF-8') : '',
        'kategori' => $namaKat,
        'rincian'  => $rincian,
        'total'    => $total,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- LIST: rekap pos + dana masuk bulanan ---------- */
$target = $katAktif ? (float)$katAktif['target'] : 0;
$rows = $katAktif ? anggota_per_kategori($pdo, $katId) : [];

$users = []; $total = 0; $lunas = 0;
foreach ($rows as $r) {
    $saldo = (float)$r['saldo'];
    $total += $saldo;
    if ($target > 0 && $saldo >= $target) $lunas++;
    $users[] = [
        'id'       => (int)$r['id'],
        'nama'     => htmlspecialchars($r['nama'], ENT_QUOTES, 'UTF-8'),
        'saldo'    => $saldo,
        'terakhir' => $r['terakhir_bayar'] ? date('d M Y', strtotime($r['terakhir_bayar'])) : '',
    ];
}

$bulanan = [];
foreach ($katAktif ? bulanan_kategori($pdo, $katId) : [] as $b) {
    $bulanan[] = ['bulan' => label_bulan($b['ym']), 'total' => (float)$b['masuk']];
}

echo json_encode([
    'kategori' => $namaKat,
    'total'    => $total,
    'target'   => $target,
    'lunas'    => $lunas,
    'jumlah'   => count($users),
    'users'    => $users,
    'bulanan'  => $bulanan,
], JSON_UNESCAPED_UNICODE);
