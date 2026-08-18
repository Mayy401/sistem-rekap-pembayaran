<?php
require_once __DIR__ . '/config.php';
$logoAktif = app_logo($pdo);
$namaApp   = app_name($pdo);
$kategori  = daftar_kategori($pdo);

$katId = (int)($_GET['kat'] ?? 0);
$katAktif = null;
foreach ($kategori as $k) if ($k['id'] == $katId) { $katAktif = $k; break; }
if (!$katAktif && $kategori) { $katAktif = $kategori[0]; $katId = (int)$katAktif['id']; }
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($namaApp) ?> — Rekap</title>
<link rel="icon" href="<?= e($logoAktif) ?>" type="image/svg+xml">
<link rel="stylesheet" href="style.css?v=7">
</head>
<body>
<header class="topbar">
  <div class="brand"><img src="<?= e($logoAktif) ?>" class="logo" alt="Logo"><span><?= e($namaApp) ?><small>Rekap Pembayaran</small></span></div>
  <nav><a href="login.php">Login Admin</a></nav>
</header>

<main class="wrap">
  <?php if (!$kategori): ?>
    <div class="card"><p class="muted">Belum ada pos pembayaran.</p></div>
  <?php else: ?>

  <div class="tabs">
    <?php foreach ($kategori as $k): ?>
      <a href="index.php?kat=<?= (int)$k['id'] ?>" class="tab <?= $k['id']==$katId?'active':'' ?>"><?= e($k['nama']) ?></a>
    <?php endforeach; ?>
  </div>

  <section class="stat-cards">
    <div class="stat big">
      <span class="stat-label">Total <?= e($katAktif['nama']) ?></span>
      <span class="stat-value" id="totalKas">Rp 0</span>
    </div>
    <div class="stat">
      <span class="stat-label">Jumlah Anggota</span>
      <span class="stat-value" id="jmlAnggota">0</span>
    </div>
    <div class="stat" id="statLunas" style="display:none">
      <span class="stat-label">Sudah Lunas</span>
      <span class="stat-value"><span id="jmlLunas">0</span><small class="stat-sub">/ <span id="jmlTotal">0</span></small></span>
    </div>
  </section>

  <section class="card">
    <h2>Dana Masuk per Bulan · <?= e($katAktif['nama']) ?></h2>
    <div id="bulanan"><p class="muted">Memuat…</p></div>
  </section>

  <section class="card">
    <div class="card-head">
      <h2>Rincian · <?= e($katAktif['nama']) ?></h2>
      <span class="live"><span class="live-dot"></span> realtime</span>
    </div>
    <p class="muted tip">💡 Klik nama anggota untuk melihat pembayaran per bulannya.</p>
    <input type="text" id="cari" class="search full" placeholder="Cari nama…" onkeyup="render()">
    <div class="member-list" id="daftar"><p class="muted">Memuat data…</p></div>
    <p class="muted empty-hint" id="kosong" style="display:none">Tidak ada anggota yang cocok.</p>
    <p class="updated muted">Diperbarui otomatis · terakhir: <span id="updatedAt">—</span></p>
  </section>
  <?php endif; ?>
</main>

<footer class="foot"><?= e($namaApp) ?> · data diperbarui otomatis</footer>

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
var DATA = { users: [], target: 0, bulanan: [] };
var PALET = ['#3a63d0','#159a5a','#c77d0a','#8b46c9','#c94684','#2ba3b8','#d1642e','#5a6acf'];
function rupiah(n){ return 'Rp ' + Number(n).toLocaleString('id-ID'); }
function inisial(n){ var k=n.trim().split(/\s+/); var s=(k[0]||'?').charAt(0); if(k.length>1)s+=k[k.length-1].charAt(0); return s.toUpperCase(); }
function warna(n){ var s=0; for(var i=0;i<n.length;i++)s+=n.charCodeAt(i); return PALET[s%PALET.length]; }
function status(saldo,target){
  if(target<=0) return {label: saldo>0?'Sudah bayar':'Belum bayar', kelas: saldo>0?'ok':'off', persen: saldo>0?100:0};
  var p=Math.max(0,Math.min(100,Math.round(saldo/target*100)));
  if(saldo>=target) return {label:'Lunas',kelas:'ok',persen:100};
  if(saldo>0) return {label:'Kurang '+rupiah(target-saldo),kelas:'warn',persen:p};
  return {label:'Belum bayar',kelas:'off',persen:0};
}

function renderBulanan(){
  var box=document.getElementById('bulanan');
  if(!DATA.bulanan.length){ box.innerHTML='<p class="muted">Belum ada pemasukan.</p>'; return; }
  var max=Math.max.apply(null,DATA.bulanan.map(function(b){return b.total;}))||1;
  box.innerHTML=DATA.bulanan.map(function(b){
    var w=Math.round(b.total/max*100);
    return '<div class="bulan-row"><div class="bulan-label">'+b.bulan+'</div>'
      +'<div class="bulan-bar"><span style="width:'+w+'%"></span></div>'
      +'<div class="bulan-total">'+rupiah(b.total)+'</div></div>';
  }).join('');
}

function render(){
  var q=document.getElementById('cari').value.toLowerCase().trim();
  var box=document.getElementById('daftar');
  var list=DATA.users.filter(function(u){return u.nama.toLowerCase().indexOf(q)!==-1;});
  if(!DATA.users.length){ box.innerHTML='<p class="muted">Belum ada anggota.</p>'; document.getElementById('kosong').style.display='none'; return; }
  document.getElementById('kosong').style.display=list.length?'none':'block';
  box.innerHTML=list.map(function(u){
    var st=status(u.saldo,DATA.target);
    var sub=u.terakhir?('Terakhir bayar '+u.terakhir):'Belum ada pembayaran';
    var prog=DATA.target>0?'<div class="progress"><span style="width:'+st.persen+'%"></span></div>':'';
    return '<div class="member clickable" onclick="openDetail('+u.id+',\''+u.nama.replace(/'/g,"\\'")+'\')"><div class="member-main">'
      +'<div class="avatar" style="background:'+warna(u.nama)+'">'+inisial(u.nama)+'</div>'
      +'<div class="member-info"><div class="member-name">'+u.nama+' <span class="pill '+st.kelas+'">'+st.label+'</span></div>'
      +'<div class="member-sub">'+sub+'</div>'+prog+'</div>'
      +'<div class="member-saldo">'+rupiah(u.saldo)+'<span class="lihat">Lihat &rsaquo;</span></div></div></div>';
  }).join('');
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

async function muat(){
  try{
    var res=await fetch('api.php?kat='+KAT+'&_='+Date.now());
    var d=await res.json();
    DATA.users=d.users; DATA.target=d.target; DATA.bulanan=d.bulanan;
    document.getElementById('totalKas').textContent=rupiah(d.total);
    document.getElementById('jmlAnggota').textContent=d.jumlah;
    if(d.target>0){ document.getElementById('statLunas').style.display='';
      document.getElementById('jmlLunas').textContent=d.lunas;
      document.getElementById('jmlTotal').textContent=d.jumlah; }
    renderBulanan(); render();
    document.getElementById('updatedAt').textContent=new Date().toLocaleTimeString('id-ID');
  }catch(e){ document.getElementById('updatedAt').textContent='gagal memuat, mencoba lagi…'; }
}
<?php if ($kategori): ?>muat(); setInterval(muat,4000);<?php endif; ?>
</script>
</body>
</html>
