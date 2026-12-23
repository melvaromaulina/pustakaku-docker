<?php
require_once __DIR__ . '/../includes/config.php';
require_role('anggota');
$judul = 'Katalog buku';
$uid = (int)$_SESSION['user']['id'];
$warna = ['#14403b', '#2f6f62', '#c08a2e', '#7a3b2e', '#264f73', '#5b4b8a', '#3d6b3a'];

function kartu_buku($b, $warna) {
    $ada = $b['stok'] > 0; ?>
    <div class="col-6 col-md-4 col-xl-3">
      <div class="book">
        <div class="book-cover" style="background:<?= $warna[$b['id'] % count($warna)] ?>">
          <div class="judul"><?= e($b['judul']) ?></div>
          <div class="penulis"><?= e($b['penulis']) ?></div>
        </div>
        <div class="book-body">
          <div class="small text-secondary"><?= e($b['penerbit']) ?>, <?= e($b['tahun']) ?></div>
          <div><span class="badge-status <?= $ada ? 'st-tersedia' : 'st-habis' ?>"><?= $ada ? 'Tersedia (' . (int)$b['stok'] . ')' : 'Habis' ?></span></div>
          <?php if ($ada): ?>
            <a class="btn btn-brass btn-sm mt-auto" href="/anggota/ajukan.php?id=<?= (int)$b['id'] ?>">Ajukan pinjam</a>
          <?php else: ?>
            <button class="btn btn-outline-secondary btn-sm mt-auto" disabled>Belum tersedia</button>
          <?php endif; ?>
        </div>
      </div>
    </div>
<?php }

// FITUR BARU (CI/CD) tahap 2: urutkan katalog dan filter "hanya yang tersedia"
$q = trim((string)($_GET['q'] ?? ''));
$kat = trim((string)($_GET['kategori'] ?? ''));
$tersedia = isset($_GET['tersedia']);

// Pilihan urutan memakai daftar putih, sehingga nilai dari URL tidak pernah
// disisipkan langsung ke query (mencegah SQL injection pada ORDER BY).
$pilihan_urut = [
    'judul_asc'  => ['label' => 'Judul A-Z',       'sql' => 'judul ASC'],
    'judul_desc' => ['label' => 'Judul Z-A',       'sql' => 'judul DESC'],
    'tahun_desc' => ['label' => 'Tahun terbaru',   'sql' => 'tahun DESC, judul ASC'],
    'tahun_asc'  => ['label' => 'Tahun terlama',   'sql' => 'tahun ASC, judul ASC'],
    'stok_desc'  => ['label' => 'Stok terbanyak',  'sql' => 'stok DESC, judul ASC'],
];
$urut = (string)($_GET['urut'] ?? 'judul_asc');
if (!isset($pilihan_urut[$urut])) { $urut = 'judul_asc'; }
$order = $pilihan_urut[$urut]['sql'];

$like = '%' . $q . '%';
$sql = "SELECT * FROM books WHERE (judul LIKE ? OR penulis LIKE ?)";
$tipe = 'ss';
$param = [$like, $like];
if ($kat !== '') { $sql .= " AND kategori = ?"; $tipe .= 's'; $param[] = $kat; }
if ($tersedia) { $sql .= " AND stok > 0"; }
$sql .= " ORDER BY " . $order;
$stmt = $db->prepare($sql);
$stmt->bind_param($tipe, ...$param);
$stmt->execute();
$buku = $stmt->get_result();
$jumlah = $buku->num_rows;
$filter_aktif = ($q !== '' || $kat !== '' || $tersedia || $urut !== 'judul_asc');

$daftar_kategori = $db->query("SELECT DISTINCT kategori FROM books WHERE kategori <> '' ORDER BY kategori")->fetch_all(MYSQLI_ASSOC);

// FITUR PEMBEDA 1: pengingat jatuh tempo (H-2 sampai terlambat)
$s = $db->prepare("SELECT b.judul, DATEDIFF(l.tgl_jatuh_tempo, CURDATE()) AS sisa
                   FROM loans l JOIN books b ON b.id = l.book_id
                   WHERE l.user_id = ? AND l.status = 'Dipinjam'
                     AND l.tgl_jatuh_tempo <= DATE_ADD(CURDATE(), INTERVAL 2 DAY)
                   ORDER BY l.tgl_jatuh_tempo");
$s->bind_param('i', $uid);
$s->execute();
$pengingat = $s->get_result()->fetch_all(MYSQLI_ASSOC);

// FITUR PEMBEDA 2: rekomendasi berdasarkan kategori yang paling sering dipinjam
$rekomendasi = []; $alasan = '';
if ($q === '' && $kat === '') {
    $s = $db->prepare("SELECT b.kategori FROM loans l JOIN books b ON b.id = l.book_id
                       WHERE l.user_id = ? AND l.status <> 'Ditolak' AND b.kategori <> ''
                       GROUP BY b.kategori ORDER BY COUNT(*) DESC LIMIT 1");
    $s->bind_param('i', $uid);
    $s->execute();
    $fav = $s->get_result()->fetch_row()[0] ?? null;

    if ($fav) {
        $s = $db->prepare("SELECT * FROM books WHERE kategori = ? AND stok > 0
                           AND id NOT IN (SELECT book_id FROM loans WHERE user_id = ?)
                           ORDER BY RAND() LIMIT 4");
        $s->bind_param('si', $fav, $uid);
        $s->execute();
        $rekomendasi = $s->get_result()->fetch_all(MYSQLI_ASSOC);
        $alasan = 'Kamu sering meminjam kategori ' . $fav;
    }
    if (!$rekomendasi) {   // belum ada riwayat: tampilkan yang paling populer
        $s = $db->prepare("SELECT b.* FROM books b LEFT JOIN loans l ON l.book_id = b.id AND l.status <> 'Ditolak'
                           WHERE b.stok > 0 AND b.id NOT IN (SELECT book_id FROM loans WHERE user_id = ?)
                           GROUP BY b.id ORDER BY COUNT(l.id) DESC, b.judul LIMIT 4");
        $s->bind_param('i', $uid);
        $s->execute();
        $rekomendasi = $s->get_result()->fetch_all(MYSQLI_ASSOC);
        $alasan = 'Buku populer di perpustakaan';
    }
}

require __DIR__ . '/../includes/header.php';
?>
<div class="container mt-4">
  <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
      <h1 class="h2 mb-1">Katalog buku</h1>
      <p class="text-secondary mb-0">Halo, <?= e($_SESSION['user']['nama']) ?>. Pilih buku yang ingin dipinjam.</p>
    </div>
  </div>
  <?php show_flash(); ?>

  <form class="panel mb-4" method="get">
    <div class="row g-2 align-items-end">
      <div class="col-lg-4">
        <label class="form-label small mb-1" for="q">Cari</label>
        <input class="form-control" id="q" name="q" placeholder="Judul atau penulis" value="<?= e($q) ?>">
      </div>
      <div class="col-lg-3">
        <label class="form-label small mb-1" for="kategori">Kategori</label>
        <select class="form-select" id="kategori" name="kategori">
          <option value="">Semua kategori</option>
          <?php foreach ($daftar_kategori as $k): ?>
            <option value="<?= e($k['kategori']) ?>" <?= $kat === $k['kategori'] ? 'selected' : '' ?>><?= e($k['kategori']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-lg-3">
        <label class="form-label small mb-1" for="urut">Urutkan</label>
        <select class="form-select" id="urut" name="urut">
          <?php foreach ($pilihan_urut as $kunci => $opsi): ?>
            <option value="<?= e($kunci) ?>" <?= $urut === $kunci ? 'selected' : '' ?>><?= e($opsi['label']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-lg-2 d-flex gap-2">
        <button class="btn btn-forest flex-fill"><i class="bi bi-funnel me-1"></i>Terapkan</button>
        <?php if ($filter_aktif): ?><a class="btn btn-outline-secondary" href="/anggota/katalog.php" title="Reset filter"><i class="bi bi-x-lg"></i></a><?php endif; ?>
      </div>
      <div class="col-12">
        <div class="form-check mt-1">
          <input class="form-check-input" type="checkbox" id="tersedia" name="tersedia" value="1" <?= $tersedia ? 'checked' : '' ?>>
          <label class="form-check-label small" for="tersedia">Hanya yang tersedia (stok lebih dari 0)</label>
        </div>
      </div>
    </div>
  </form>

  <?php foreach ($pengingat as $p):
      $sisa = (int)$p['sisa'];
      if ($sisa < 0)      { $tipe = 'danger';  $teks = 'terlambat ' . abs($sisa) . ' hari. Denda berjalan sekitar ' . rupiah(abs($sisa) * DENDA_PER_HARI) . '.'; }
      elseif ($sisa === 0){ $tipe = 'danger';  $teks = 'jatuh tempo hari ini.'; }
      else                { $tipe = 'warning'; $teks = 'jatuh tempo ' . $sisa . ' hari lagi (H-' . $sisa . ').'; } ?>
    <div class="alert alert-<?= $tipe ?> d-flex justify-content-between align-items-center">
      <span><i class="bi bi-bell me-2"></i><strong><?= e($p['judul']) ?></strong> <?= e($teks) ?></span>
      <a class="btn btn-sm btn-outline-dark" href="/anggota/riwayat.php">Lihat</a>
    </div>
  <?php endforeach; ?>

  <?php if ($rekomendasi): ?>
    <div class="mb-2 d-flex align-items-baseline gap-2">
      <h2 class="h4 mb-0">Untuk kamu</h2><span class="text-secondary small"><?= e($alasan) ?></span>
    </div>
    <div class="row g-4 mb-5">
      <?php foreach ($rekomendasi as $b) kartu_buku($b, $warna); ?>
    </div>
    <h2 class="h4 mb-3">Semua buku</h2>
  <?php endif; ?>

  <p class="text-secondary small mb-3">Menampilkan <?= (int)$jumlah ?> buku, diurutkan menurut: <?= e($pilihan_urut[$urut]['label']) ?><?= $tersedia ? ', hanya yang tersedia' : '' ?>.</p>

  <div class="row g-4">
    <?php if ($buku->num_rows === 0): ?>
      <div class="col-12"><div class="panel text-center">Tidak ada buku yang cocok dengan filter. Coba ubah kata kunci atau kategori.</div></div>
    <?php endif; ?>
    <?php while ($b = $buku->fetch_assoc()) kartu_buku($b, $warna); ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
