<?php
require_once __DIR__ . '/auth.php';
$admin = wajib_login($pdo);

$kategori = daftar_kategori($pdo);

// Tentukan pos aktif
$katId = (int)($_GET['kat'] ?? 0);
$katAktif = null;
foreach ($kategori as $k) if ($k['id'] == $katId) { $katAktif = $k; break; }
if (!$katAktif && $kategori) { $katAktif = $kategori[0]; $katId = (int)$katAktif['id']; }

$msg = ''; $msgType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi    = $_POST['aksi'] ?? '';
    $postKat = (int)($_POST['kat'] ?? $katId);

    if ($aksi === 'tambah_user') {
        $nama = trim($_POST['nama'] ?? '');
        if ($nama === '') { $msg = 'Nama anggota tidak boleh kosong.'; $msgType = 'error'; }
        else {
            $pdo->prepare('INSERT INTO users (nama) VALUES (?)')->execute([$nama]);
            $msg = 'Anggota "' . e($nama) . '" berhasil ditambahkan.';
        }
    }
    elseif ($aksi === 'tambah_saldo' || $aksi === 'kurangi_saldo') {
        $uid     = (int)($_POST['user_id'] ?? 0);
        $nominal = (float)($_POST['nominal'] ?? 0);
        $kt      = (int)($_POST['kategori_id'] ?? $postKat);
        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$uid]); $u = $stmt->fetch();
        if (!$u) { $msg = 'Anggota tidak ditemukan.'; $msgType = 'error'; }
        elseif ($nominal <= 0) { $msg = 'Nominal harus lebih dari 0.'; $msgType = 'error'; }
        else {
            $jenis = $aksi === 'tambah_saldo' ? 'masuk' : 'keluar';
            $ket   = $aksi === 'tambah_saldo' ? 'Pembayaran' : 'Pengurangan';
            $pdo->prepare('INSERT INTO transaksi (user_id, kategori_id, jenis, nominal, keterangan) VALUES (?,?,?,?,?)')
                ->execute([$uid, $kt, $jenis, $nominal, $ket]);
            $msg = ($jenis === 'masuk' ? 'Berhasil menambah ' : 'Berhasil mengurangi ')
                 . rupiah($nominal) . ($jenis === 'masuk' ? ' untuk ' : ' dari ') . e($u['nama']) . '.';
        }
    }
    elseif ($aksi === 'hapus_user') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        $msg = 'Anggota berhasil dihapus (dari semua pos).';
    }
    elseif ($aksi === 'pengeluaran_kas') {
        $nominal = (int)round((float)($_POST['nominal'] ?? 0));
        $ket     = trim($_POST['keterangan'] ?? '');
        $kt      = (int)($_POST['kategori_id'] ?? $postKat);

        if ($nominal <= 0) { $msg = 'Nominal pengeluaran harus lebih dari 0.'; $msgType = 'error'; }
        else {
            // Ambil saldo semua anggota di pos ini
            $rows = anggota_per_kategori($pdo, $kt);
            $saldos = [];
            foreach ($rows as $r) $saldos[(int)$r['id']] = (int)round((float)$r['saldo']);

            $hasil = bagi_pengeluaran($saldos, $nominal);

            if ($hasil === false) {
                $totalSaldo = 0; foreach ($saldos as $s) if ($s > 0) $totalSaldo += $s;
                $msg = 'Saldo kas tidak mencukupi. Total saldo ' . rupiah($totalSaldo)
                     . ' < pengeluaran ' . rupiah($nominal) . '. Pengeluaran dibatalkan.';
                $msgType = 'error';
            } else {
                // Semua perubahan dalam satu transaksi DB: sukses semua atau batal semua
                try {
                    $pdo->beginTransaction();

                    $insP = $pdo->prepare('INSERT INTO pengeluaran (kategori_id, nominal, keterangan) VALUES (?,?,?)');
                    $insP->execute([$kt, $nominal, $ket !== '' ? $ket : 'Pengeluaran kas']);
                    $pid = (int)$pdo->lastInsertId();

                    $insD = $pdo->prepare('INSERT INTO pengeluaran_detail (pengeluaran_id, user_id, nominal) VALUES (?,?,?)');
                    $insT = $pdo->prepare('INSERT INTO transaksi (user_id, kategori_id, pengeluaran_id, jenis, nominal, keterangan) VALUES (?,?,?,?,?,?)');

                    foreach ($hasil as $uid => $bayar) {
                        if ($bayar <= 0) continue;
                        $insD->execute([$pid, $uid, $bayar]);
                        $insT->execute([$uid, $kt, $pid, 'keluar', $bayar, 'Pengeluaran: ' . ($ket !== '' ? $ket : 'kas')]);
                    }

                    $pdo->commit();
                    $msg = 'Pengeluaran ' . rupiah($nominal) . ' berhasil dibagi rata ke ' . count($hasil) . ' anggota.';
                } catch (Throwable $ex) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $msg = 'Gagal memproses pengeluaran, semua perubahan dibatalkan. (' . e($ex->getMessage()) . ')';
                    $msgType = 'error';
                }
            }
        }
    }
    elseif ($aksi === 'batch_saldo') {
        $op   = (($_POST['operasi'] ?? 'tambah') === 'kurangi') ? 'keluar' : 'masuk';
        $kt   = (int)($_POST['kategori_id'] ?? $postKat);
        $data = $_POST['nominal'] ?? [];

        // Saldo saat ini (dipakai saat "kurangi" agar tidak minus)
        $saldoNow = [];
        if ($op === 'keluar') {
            foreach (anggota_per_kategori($pdo, $kt) as $r) $saldoNow[(int)$r['id']] = (int)round((float)$r['saldo']);
        }

        $ket = $op === 'masuk' ? 'Bayar (input massal)' : 'Pengurangan (input massal)';
        $count = 0; $totalNom = 0; $dibatasi = 0;
        try {
            $pdo->beginTransaction();
            $insT = $pdo->prepare('INSERT INTO transaksi (user_id, kategori_id, jenis, nominal, keterangan) VALUES (?,?,?,?,?)');
            foreach ($data as $uid => $val) {
                $uid = (int)$uid;
                $v   = (int)round((float)$val);
                if ($v <= 0) continue;                       // kosong/0 -> tidak berubah
                if ($op === 'keluar') {
                    $s = $saldoNow[$uid] ?? 0;
                    if ($s <= 0) { $dibatasi++; continue; }   // sudah 0, lewati
                    if ($v > $s) { $v = $s; $dibatasi++; }    // batasi agar tidak minus
                }
                $insT->execute([$uid, $kt, $op, $v, $ket]);
                $count++; $totalNom += $v;
            }
            $pdo->commit();
            $arah = $op === 'masuk' ? 'ditambah' : 'dikurangi';
            $msg  = $count > 0
                  ? "Saldo $count anggota berhasil $arah (total " . rupiah($totalNom) . ")."
                  : 'Tidak ada perubahan — semua kolom kosong.';
            if ($op === 'keluar' && $dibatasi > 0) $msg .= " ($dibatasi anggota dibatasi agar saldo tidak minus.)";
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $msg = 'Gagal menyimpan perubahan massal, semua dibatalkan. (' . e($ex->getMessage()) . ')';
            $msgType = 'error';
        }
    }

    $_SESSION['flash'] = ['msg' => $msg, 'type' => $msgType];
    header('Location: dashboard.php?kat=' . $postKat); exit;
}

if (!empty($_SESSION['flash'])) {
    $msg = $_SESSION['flash']['msg']; $msgType = $_SESSION['flash']['type'];
    unset($_SESSION['flash']);
}

$logoAktif = app_logo($pdo);
$namaApp   = app_name($pdo);

$users = $katAktif ? anggota_per_kategori($pdo, $katId) : [];
$target = $katAktif ? (float)$katAktif['target'] : 0;
$total = 0; $lunas = 0;
foreach ($users as $u) {
    $total += (float)$u['saldo'];
    if ($target > 0 && $u['saldo'] >= $target) $lunas++;
}
$bulanan = $katAktif ? bulanan_kategori($pdo, $katId) : [];
$maxBulan = 0; foreach ($bulanan as $b) $maxBulan = max($maxBulan, (float)$b['masuk']);

// Fitur pengeluaran hanya untuk pos Kas (nama mengandung "kas")
$isKas = $katAktif && stripos($katAktif['nama'], 'kas') !== false;
$riwayat = $isKas ? riwayat_pengeluaran($pdo, $katId) : [];

function tgl_id($ts) {
    if (!$ts) return 'Belum ada pembayaran';
    return 'Terakhir bayar ' . date('d M Y', strtotime($ts));
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dashboard — <?= e($namaApp) ?></title>
<link rel="icon" href="<?= e($logoAktif) ?>" type="image/svg+xml">
<link rel="stylesheet" href="style.css?v=7">
</head>
<body>
<header class="topbar">
  <div class="brand"><img src="<?= e($logoAktif) ?>" class="logo" alt="Logo"><span><?= e($namaApp) ?><small>Panel Admin</small></span></div>
  <nav>
    <a href="index.php" target="_blank">Halaman Publik</a>
    <a href="settings.php">Pengaturan</a>
    <a href="logout.php" class="danger">Logout</a>
  </nav>
</header>

<main class="wrap">
  <?php if ($msg): ?><div class="alert <?= $msgType ?>"><?= $msg ?></div><?php endif; ?>

  <?php if (!$kategori): ?>
    <div class="card"><p>Belum ada pos pembayaran. Silakan buat dulu di
      <a href="settings.php">Pengaturan &rsaquo; Kelola Pos</a>.</p></div>
  <?php else: ?>

  <!-- Tab pos pembayaran -->
  <div class="tabs">
    <?php foreach ($kategori as $k): ?>
      <a href="dashboard.php?kat=<?= (int)$k['id'] ?>" class="tab <?= $k['id']==$katId?'active':'' ?>">
        <?= e($k['nama']) ?>
      </a>
    <?php endforeach; ?>
    <a href="settings.php" class="tab tab-add" title="Kelola pos">＋ Pos</a>
  </div>

  <section class="stat-cards">
    <div class="stat big">
      <span class="stat-label">Total <?= e($katAktif['nama']) ?></span>
      <span class="stat-value"><?= rupiah($total) ?></span>
    </div>
    <div class="stat">
      <span class="stat-label">Jumlah Anggota</span>
      <span class="stat-value"><?= count($users) ?></span>
    </div>
    <?php if ($target > 0): ?>
    <div class="stat">
      <span class="stat-label">Sudah Lunas</span>
      <span class="stat-value"><?= $lunas ?><small class="stat-sub">/ <?= count($users) ?></small></span>
    </div>
    <?php endif; ?>
  </section>

  <?php if ($bulanan): ?>
  <section class="card">
    <h2>Dana Masuk per Bulan · <?= e($katAktif['nama']) ?></h2>
    <div class="bulanan">
      <?php foreach ($bulanan as $b):
        $w = $maxBulan > 0 ? round((float)$b['masuk'] / $maxBulan * 100) : 0; ?>
        <div class="bulan-row">
          <div class="bulan-label"><?= e(label_bulan($b['ym'])) ?></div>
          <div class="bulan-bar"><span style="width:<?= $w ?>%"></span></div>
          <div class="bulan-total"><?= rupiah($b['masuk']) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="card">
    <h2>Tambah Anggota <span class="muted note-inline">(berlaku untuk semua pos)</span></h2>
    <form method="post" class="row-form">
      <input type="hidden" name="aksi" value="tambah_user">
      <input type="hidden" name="kat" value="<?= $katId ?>">
      <input type="text" name="nama" placeholder="Nama anggota" required>
      <button class="btn btn-primary">+ Tambah</button>
    </form>
  </section>

  <?php if ($users): ?>
  <section class="card">
    <h2>Input Saldo Massal <span class="muted note-inline">(ubah banyak anggota sekaligus lalu simpan)</span></h2>
    <div class="batch-toolbar">
      <div class="seg">
        <label class="seg-opt active"><input type="radio" name="op_ui" value="tambah" checked onchange="updateSeg()"> Tambah</label>
        <label class="seg-opt"><input type="radio" name="op_ui" value="kurangi" onchange="updateSeg()"> Kurangi</label>
      </div>
      <div class="batch-fill">
        <input type="number" id="isiNilai" placeholder="Nominal" min="0" step="500">
        <button type="button" class="btn btn-sm" onclick="isiSemua()">Isi semua</button>
        <button type="button" class="btn btn-sm" onclick="kosongkanSemua()">Kosongkan</button>
      </div>
    </div>
    <form method="post" id="batchForm" onsubmit="return siapkanBatch()">
      <input type="hidden" name="aksi" value="batch_saldo">
      <input type="hidden" name="kat" value="<?= $katId ?>">
      <input type="hidden" name="kategori_id" value="<?= $katId ?>">
      <input type="hidden" name="operasi" id="operasi" value="tambah">
      <div class="batch-list">
        <?php foreach ($users as $u): ?>
          <div class="batch-row" data-nama="<?= e(strtolower($u['nama'])) ?>">
            <div class="batch-name">
              <span class="avatar sm" style="background:<?= avatar_color($u['nama']) ?>"><?= e(initials($u['nama'])) ?></span>
              <span><?= e($u['nama']) ?><small class="muted"> · <?= rupiah($u['saldo']) ?></small></span>
            </div>
            <input type="number" class="batch-input" name="nominal[<?= (int)$u['id'] ?>]" min="0" step="500" placeholder="0">
          </div>
        <?php endforeach; ?>
      </div>
      <button class="btn btn-primary btn-block">Simpan Perubahan Semua</button>
    </form>
  </section>
  <?php endif; ?>

  <?php if ($isKas): ?>
  <section class="card expense-card">
    <h2>Pengeluaran Kas <span class="muted note-inline">(dibagi rata ke semua anggota)</span></h2>
    <p class="muted" style="margin:-6px 0 14px">Nominal pengeluaran dibagi rata ke seluruh anggota, dibatasi saldo masing-masing. Jika total saldo kas tidak cukup, pengeluaran otomatis dibatalkan dan saldo tidak berubah.</p>
    <form method="post" class="row-form" onsubmit="return confirm('Proses pengeluaran ini? Saldo anggota akan berkurang sesuai pembagian.');">
      <input type="hidden" name="aksi" value="pengeluaran_kas">
      <input type="hidden" name="kat" value="<?= $katId ?>">
      <input type="hidden" name="kategori_id" value="<?= $katId ?>">
      <input type="number" name="nominal" placeholder="Nominal pengeluaran (mis. 30000)" min="0" step="500" required>
      <input type="text" name="keterangan" placeholder="Keterangan (mis. Beli spidol)">
      <button class="btn btn-red">Proses Pengeluaran</button>
    </form>

    <?php if ($riwayat): ?>
      <h3 class="sub-h">Riwayat Pengeluaran</h3>
      <div class="riwayat-list">
        <?php foreach ($riwayat as $p): ?>
          <div class="riwayat-row" onclick="openPengeluaran(<?= (int)$p['id'] ?>)">
            <div class="riwayat-info">
              <div class="riwayat-ket"><?= e($p['keterangan'] ?: 'Pengeluaran kas') ?></div>
              <div class="riwayat-sub muted"><?= date('d M Y · H:i', strtotime($p['waktu'])) ?> · <?= (int)$p['jml'] ?> anggota</div>
            </div>
            <div class="riwayat-nom">−<?= rupiah($p['nominal']) ?><span class="lihat">Detail &rsaquo;</span></div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>

  <section class="card">
    <div class="card-head">
      <h2>Daftar Anggota · <?= e($katAktif['nama']) ?></h2>
      <input type="text" id="cari" class="search" placeholder="Cari nama…" onkeyup="filterAnggota()">
    </div>

    <?php if (!$users): ?>
      <p class="muted">Belum ada anggota. Tambahkan di atas.</p>
    <?php else: ?>
    <div class="member-list" id="daftar">
      <?php foreach ($users as $u):
        $st = status_bayar($u['saldo'], $target); ?>
        <div class="member" data-nama="<?= e(strtolower($u['nama'])) ?>">
          <div class="member-main">
            <div class="avatar" style="background:<?= avatar_color($u['nama']) ?>"><?= e(initials($u['nama'])) ?></div>
            <div class="member-info">
              <div class="member-name"><span class="nama-link" data-id="<?= (int)$u['id'] ?>" data-nama="<?= e($u['nama']) ?>" onclick="openDetail(this.dataset.id, this.dataset.nama)"><?= e($u['nama']) ?></span> <span class="pill <?= $st['kelas'] ?>"><?= e($st['label']) ?></span></div>
              <div class="member-sub"><?= e(tgl_id($u['terakhir_bayar'])) ?></div>
              <?php if ($target > 0): ?><div class="progress"><span style="width:<?= $st['persen'] ?>%"></span></div><?php endif; ?>
            </div>
            <div class="member-saldo"><?= rupiah($u['saldo']) ?></div>
          </div>
          <div class="member-actions">
            <form method="post" class="inline-form">
              <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
              <input type="hidden" name="kategori_id" value="<?= $katId ?>">
              <input type="hidden" name="kat" value="<?= $katId ?>">
              <input type="number" name="nominal" placeholder="Nominal" min="0" step="500" required>
              <button class="btn btn-sm btn-green" name="aksi" value="tambah_saldo">+ Tambah</button>
              <button class="btn btn-sm btn-amber" name="aksi" value="kurangi_saldo">− Kurangi</button>
            </form>
            <form method="post" onsubmit="return confirm('Hapus anggota ini dari SEMUA pos beserta riwayatnya?');">
              <input type="hidden" name="aksi" value="hapus_user">
              <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
              <input type="hidden" name="kat" value="<?= $katId ?>">
              <button class="btn btn-sm btn-ghost-red" title="Hapus">Hapus</button>
            </form>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <p class="muted empty-hint" id="kosongCari" style="display:none">Tidak ada anggota yang cocok.</p>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</main>

<!-- Modal rincian bulanan anggota -->
<div class="modal-overlay" id="modal" onclick="if(event.target===this)closeModal()">
  <div class="modal-card">
    <button class="modal-close" onclick="closeModal()" aria-label="Tutup">×</button>
    <div class="modal-head">
      <div class="avatar" id="modalAvatar"></div>
      <div><h3 id="modalTitle"></h3><div class="modal-sub muted" id="modalSub"></div></div>
    </div>
    <div id="modalBody"></div>
  </div>
</div>

<script>
var KAT = <?= (int)$katId ?>;
var POSNAME = <?= json_encode($katAktif ? $katAktif['nama'] : '') ?>;
var PALET = ['#3a63d0','#159a5a','#c77d0a','#8b46c9','#c94684','#2ba3b8','#d1642e','#5a6acf'];
function rupiah(n){ return 'Rp ' + Number(n).toLocaleString('id-ID'); }
function inisial(n){ var k=n.trim().split(/\s+/); var s=(k[0]||'?').charAt(0); if(k.length>1)s+=k[k.length-1].charAt(0); return s.toUpperCase(); }
function warna(n){ var s=0; for(var i=0;i<n.length;i++)s+=n.charCodeAt(i); return PALET[s%PALET.length]; }

function filterAnggota(){
  var q = document.getElementById('cari').value.toLowerCase().trim();
  var items = document.querySelectorAll('#daftar .member'); var tampil = 0;
  items.forEach(function(el){
    var cocok = el.dataset.nama.indexOf(q) !== -1;
    el.style.display = cocok ? '' : 'none'; if (cocok) tampil++;
  });
  var k = document.getElementById('kosongCari'); if (k) k.style.display = tampil ? 'none' : 'block';
}

/* ---- Input saldo massal ---- */
function updateSeg(){
  document.querySelectorAll('.seg-opt').forEach(function(l){
    l.classList.toggle('active', l.querySelector('input').checked);
  });
}
function isiSemua(){
  var v=document.getElementById('isiNilai').value;
  document.querySelectorAll('.batch-input').forEach(function(i){ i.value=v; });
}
function kosongkanSemua(){
  document.querySelectorAll('.batch-input').forEach(function(i){ i.value=''; });
}
function siapkanBatch(){
  var sel=document.querySelector('input[name=op_ui]:checked');
  var op=sel?sel.value:'tambah';
  document.getElementById('operasi').value=op;
  var ada=false;
  document.querySelectorAll('.batch-input').forEach(function(i){ if(parseFloat(i.value)>0) ada=true; });
  if(!ada){ alert('Belum ada nominal yang diisi.'); return false; }
  var kata = op==='kurangi' ? 'mengurangi' : 'menambah';
  return confirm('Yakin '+kata+' saldo untuk semua anggota yang diisi?');
}

async function openDetail(id, nama){
  var m=document.getElementById('modal');
  document.getElementById('modalTitle').textContent=nama;
  document.getElementById('modalSub').textContent='Pos: '+POSNAME;
  var av=document.getElementById('modalAvatar'); av.textContent=inisial(nama); av.style.background=warna(nama);
  document.getElementById('modalBody').innerHTML='<p class="muted">Memuat…</p>';
  m.classList.add('show');
  try{
    var res=await fetch('api.php?kat='+KAT+'&user='+id+'&_='+Date.now());
    var d=await res.json();
    if(!d.rincian.length){ document.getElementById('modalBody').innerHTML='<p class="muted">Belum ada pembayaran di pos ini.</p>'; return; }
    var rows=d.rincian.map(function(r){
      var extra=r.keluar>0?' <span class="mini-note">(−'+rupiah(r.keluar)+')</span>':'';
      return '<tr><td>'+r.bulan+'</td><td class="ta-right saldo">'+rupiah(r.masuk)+extra+'</td></tr>';
    }).join('');
    document.getElementById('modalBody').innerHTML=
      '<table class="tbl mini"><thead><tr><th>Bulan</th><th class="ta-right">Dibayar</th></tr></thead><tbody>'+rows+'</tbody></table>'
      +'<div class="modal-total">Total dibayar <b>'+rupiah(d.total)+'</b></div>';
  }catch(e){ document.getElementById('modalBody').innerHTML='<p class="muted">Gagal memuat data.</p>'; }
}
function closeModal(){ document.getElementById('modal').classList.remove('show'); }
document.addEventListener('keydown',function(e){ if(e.key==='Escape')closeModal(); });

async function openPengeluaran(id){
  var m=document.getElementById('modal');
  var av=document.getElementById('modalAvatar'); av.textContent='Rp'; av.style.background='#cf3f3f';
  document.getElementById('modalTitle').textContent='Detail Pengeluaran';
  document.getElementById('modalSub').textContent='';
  document.getElementById('modalBody').innerHTML='<p class="muted">Memuat…</p>';
  m.classList.add('show');
  try{
    var res=await fetch('api.php?pengeluaran='+id+'&_='+Date.now());
    var d=await res.json();
    document.getElementById('modalSub').textContent=(d.keterangan||'Pengeluaran')+' · '+d.waktu;
    var rows=d.rincian.map(function(r){
      return '<tr><td>'+r.nama+'</td><td class="ta-right saldo">'+rupiah(r.nominal)+'</td></tr>';
    }).join('');
    document.getElementById('modalBody').innerHTML=
      '<table class="tbl mini"><thead><tr><th>Anggota</th><th class="ta-right">Menanggung</th></tr></thead><tbody>'+rows+'</tbody></table>'
      +'<div class="modal-total">Total pengeluaran <b>'+rupiah(d.nominal)+'</b></div>';
  }catch(e){ document.getElementById('modalBody').innerHTML='<p class="muted">Gagal memuat data.</p>'; }
}
</script>
</body>
</html>
