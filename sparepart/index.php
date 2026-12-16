<?php
// Folder sparepart sudah memiliki index bisnis. Teruskan request fallback
// ke router; lanjutkan halaman hanya setelah router memilih handler ini.
if (!defined('SIPASTI_ROUTE_DISPATCHED')) {
  require_once dirname(__DIR__) . '/router.php';
  return;
}
if (defined('SIPASTI_SPAREPART_INDEX_LOADED')) {
  return;
}
define('SIPASTI_SPAREPART_INDEX_LOADED', true);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/koneksi.php';

$isAdmin = isset($_SESSION['role']) && strtolower((string) $_SESSION['role']) === 'admin';
$batasMenipis = defined('BATAS_MENIPIS') ? max(0, (int) BATAS_MENIPIS) : 5;

if (empty($_SESSION['csrf_sparepart'])) {
  $_SESSION['csrf_sparepart'] = bin2hex(random_bytes(32));
}

// ==============================================================================
// HELPER VALIDASI & TIPE SPAREPART (AMAN DARI DOUBLE-INCLUDE ROUTER)
// ==============================================================================
if (!function_exists('validasiInputSparepartAjax')) {
  function validasiInputSparepartAjax(array $post): array
  {
    $nama = trim(is_string($post['nama'] ?? null) ? $post['nama'] : '');
    $tipe = $post['id_tipe'] ?? null;
    if (!is_string($tipe)) {
      throw new InvalidArgumentException('Pilihan tipe tidak valid. Muat ulang formulir.');
    }
    $tipe = trim($tipe);
    $stokRaw = trim(is_string($post['stok'] ?? null) ? $post['stok'] : '');
    $hargaRaw = trim(is_string($post['harga'] ?? null) ? $post['harga'] : '');

    if ($nama === '' || (function_exists('mb_strlen') ? mb_strlen($nama) : strlen($nama)) > 100) {
      throw new InvalidArgumentException('Nama sparepart wajib diisi (maksimal 100 karakter).');
    }

    if ($tipe !== '' && filter_var($tipe, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) === false) {
      throw new InvalidArgumentException('Pilih tipe sparepart yang tersedia.');
    }

    if (!preg_match('/^\d{1,10}$/D', $stokRaw) || (float) $stokRaw > 2147483647) {
      throw new InvalidArgumentException('Stok harus berupa bilangan bulat dari 0 sampai 2147483647.');
    }

    // Terima format 285000, 285.000, Rp 285.000, dan 285000,50
    $hargaBersih = preg_replace('/^Rp\.?\s*/iu', '', $hargaRaw);
    $hargaBersih = preg_replace('/\s+/u', '', $hargaBersih ?? '');

    if (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/D', $hargaBersih)) {
      $hargaBersih = str_replace('.', '', $hargaBersih);
      $hargaBersih = str_replace(',', '.', $hargaBersih);
    } elseif (preg_match('/^\d+(?:[,.]\d{1,2})?$/D', $hargaBersih)) {
      $hargaBersih = str_replace(',', '.', $hargaBersih);
    } else {
      throw new InvalidArgumentException('Harga tidak valid. Contoh: 285000 atau Rp 285.000.');
    }

    $bagianHarga = explode('.', $hargaBersih, 2);
    $angkaUtuh = ltrim($bagianHarga[0], '0');
    $angkaUtuh = $angkaUtuh === '' ? '0' : $angkaUtuh;
    if (strlen($angkaUtuh) > 10) {
      throw new InvalidArgumentException('Harga terlalu besar.');
    }
    $hargaNormal = $angkaUtuh . '.' . str_pad($bagianHarga[1] ?? '0', 2, '0');

    return [$nama, $tipe, (int) $stokRaw, $hargaNormal];
  }
}

if (!function_exists('resolveTipeSparepartAjax')) {
  function resolveTipeSparepartAjax(PDO $pdo, string $idTipe): ?array
  {
    if ($idTipe === '') {
      return null;
    }

    // Hanya pilih tipe terdaftar. Lock ini juga melindungi dari penghapusan
    // tipe ketika transaksi tambah/edit sparepart masih berlangsung.
    $cek = $pdo->prepare("
      SELECT id_tipe, nama_tipe
      FROM public.tipe_sparepart
      WHERE id_tipe = :id
      FOR KEY SHARE
    ");
    $cek->execute(['id' => (int) $idTipe]);
    $existing = $cek->fetch(PDO::FETCH_ASSOC);
    if (!$existing) {
      throw new InvalidArgumentException('Tipe tidak ditemukan. Muat ulang halaman dan pilih tipe yang tersedia.');
    }
    return [
      'id_tipe' => (int) $existing['id_tipe'],
      'nama_tipe' => (string) $existing['nama_tipe'],
    ];
  }
}

// Pembuatan tipe hanya dilakukan jika Admin memilih mode "Tambah tipe baru".
// Dipanggil di dalam transaksi tambah/edit sparepart yang sudah berjalan.
if (!function_exists('resolveTipeFormSparepartAjax')) {
  function resolveTipeFormSparepartAjax(PDO $pdo, string $idTipe, array $post): ?array
  {
    $mode = $post['tipe_mode'] ?? 'pilih';
    if ($mode === 'pilih') {
      return resolveTipeSparepartAjax($pdo, $idTipe);
    }
    if ($mode !== 'baru' || $idTipe !== '') {
      throw new InvalidArgumentException('Pilihan mode tipe tidak valid.');
    }

    $raw = $post['nama_tipe_baru'] ?? null;
    $nama = is_string($raw) ? trim($raw, ' ') : '';
    // Aturan sama seperti menu master Tipe Sparepart.
    if (
      !preg_match('/\A[\p{L}\p{N} .-]{1,100}\z/u', $nama)
      || !preg_match('/[\p{L}\p{N}]/u', $nama)
    ) {
      throw new InvalidArgumentException('Nama tipe maksimal 100 karakter, harus mengandung huruf atau angka, dan hanya boleh memakai huruf, angka, spasi, titik, serta tanda hubung.');
    }

    // Unique index LOWER(BTRIM(nama_tipe)) mencegah duplikasi, termasuk
    // ketika dua Admin membuat tipe yang sama secara bersamaan.
    $stmt = $pdo->prepare("
      INSERT INTO public.tipe_sparepart (nama_tipe)
      VALUES (:nama)
      ON CONFLICT (LOWER(BTRIM(nama_tipe))) DO NOTHING
      RETURNING id_tipe, nama_tipe
    ");
    $stmt->execute(['nama' => $nama]);
    $created = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$created) {
      throw new InvalidArgumentException('Nama tipe sudah terdaftar. Pilih tipe yang tersedia.');
    }
    return [
      'id_tipe' => (int) $created['id_tipe'],
      'nama_tipe' => (string) $created['nama_tipe'],
    ];
  }
}

if (!function_exists('ambilDaftarTipeSparepart')) {
  function ambilDaftarTipeSparepart(PDO $pdo): array
  {
    $stmt = $pdo->query("
      SELECT id_tipe, nama_tipe
      FROM public.tipe_sparepart
      ORDER BY nama_tipe ASC, id_tipe ASC
    ");
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
  }
}

// ==============================================================================
// ENDPOINT AJAX: TAMBAH, EDIT, & HAPUS TANPA RELOAD
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
  header('Content-Type: application/json; charset=utf-8');
  $flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE;
  $action = (string) $_POST['ajax_action'];

  if (!$isAdmin) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses hanya untuk admin.'], $flags);
    exit;
  }

  $token = is_string($_POST['csrf_sparepart'] ?? null) ? $_POST['csrf_sparepart'] : '';
  if ($token === '' || !hash_equals((string) $_SESSION['csrf_sparepart'], $token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Sesi formulir tidak valid. Muat ulang halaman.'], $flags);
    exit;
  }

  try {
    if ($action === 'tambah') {
      [$nama, $tipe, $stok, $harga] = validasiInputSparepartAjax($_POST);

      $pdo->beginTransaction();
      $resolvedTipe = resolveTipeFormSparepartAjax($pdo, $tipe, $_POST);
      $idTipe = $resolvedTipe['id_tipe'] ?? null;

      $stmt = $pdo->prepare("
        INSERT INTO public.sparepart (nama_sparepart, id_tipe, stok_tersedia, harga_satuan)
        VALUES (:nama, :id_tipe, :stok, :harga)
        RETURNING id_sparepart
      ");
      $stmt->bindValue(':nama', $nama, PDO::PARAM_STR);
      if ($idTipe === null) {
        $stmt->bindValue(':id_tipe', null, PDO::PARAM_NULL);
      } else {
        $stmt->bindValue(':id_tipe', $idTipe, PDO::PARAM_INT);
      }
      $stmt->bindValue(':stok', $stok, PDO::PARAM_INT);
      $stmt->bindValue(':harga', $harga, PDO::PARAM_STR);
      $stmt->execute();

      $newId = (int) $stmt->fetchColumn();
      $pdo->commit();

      $status = $stok <= 0 ? 'Habis' : ($stok <= $batasMenipis ? 'Menipis' : 'Aman');
      $item = [
        'id' => $newId,
        'nama' => $nama,
        'id_tipe' => $idTipe,
        'tipe' => $resolvedTipe['nama_tipe'] ?? '',
        'stok' => $stok,
        'min_stok' => $batasMenipis,
        'status' => $status,
        'harga' => (float) $harga,
        'terpakai' => '0 item',
        'boleh_hapus' => true,
        'inisial' => function_exists('inisialNama')
          ? inisialNama($nama)
          : strtoupper(substr($nama, 0, 2)),
      ];

      echo json_encode([
        'success' => true,
        'message' => 'Sparepart berhasil ditambahkan.',
        'item' => $item,
        'tipe_list' => ambilDaftarTipeSparepart($pdo),
      ], $flags);
      exit;
    }

    if ($action === 'edit') {
      $idRaw = $_POST['id_sparepart'] ?? null;
      $idSparepart = is_scalar($idRaw)
        ? filter_var($idRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;

      if ($idSparepart === false) {
        throw new InvalidArgumentException('ID sparepart tidak valid.');
      }

      [$nama, $tipe, $stok, $harga] = validasiInputSparepartAjax($_POST);

      $pdo->beginTransaction();
      $resolvedTipe = resolveTipeFormSparepartAjax($pdo, $tipe, $_POST);
      $idTipe = $resolvedTipe['id_tipe'] ?? null;

      $stmt = $pdo->prepare("
        UPDATE public.sparepart
        SET nama_sparepart = :nama,
            id_tipe = :id_tipe,
            stok_tersedia = :stok,
            harga_satuan = :harga
        WHERE id_sparepart = :id
      ");
      $stmt->bindValue(':nama', $nama, PDO::PARAM_STR);
      if ($idTipe === null) {
        $stmt->bindValue(':id_tipe', null, PDO::PARAM_NULL);
      } else {
        $stmt->bindValue(':id_tipe', $idTipe, PDO::PARAM_INT);
      }
      $stmt->bindValue(':stok', $stok, PDO::PARAM_INT);
      $stmt->bindValue(':harga', $harga, PDO::PARAM_STR);
      $stmt->bindValue(':id', (int) $idSparepart, PDO::PARAM_INT);
      $stmt->execute();

      if ($stmt->rowCount() < 1) {
        throw new RuntimeException('Sparepart tidak ditemukan atau sudah dihapus.');
      }

      $stmtPakai = $pdo->prepare("
        SELECT COALESCE(SUM(jumlah_dipakai), 0) AS total_dipakai,
               COUNT(*) AS jumlah_baris
        FROM public.detail_servis
        WHERE id_sparepart = :id
      ");
      $stmtPakai->execute(['id' => (int) $idSparepart]);
      $pakai = $stmtPakai->fetch(PDO::FETCH_ASSOC);
      $totalDipakai = (int) ($pakai['total_dipakai'] ?? 0);
      $pernahDipakai = (int) ($pakai['jumlah_baris'] ?? 0) > 0;

      $pdo->commit();

      $status = $stok <= 0 ? 'Habis' : ($stok <= $batasMenipis ? 'Menipis' : 'Aman');
      $item = [
        'id' => (int) $idSparepart,
        'nama' => $nama,
        'id_tipe' => $idTipe,
        'tipe' => $resolvedTipe['nama_tipe'] ?? '',
        'stok' => $stok,
        'min_stok' => $batasMenipis,
        'status' => $status,
        'harga' => (float) $harga,
        'terpakai' => $totalDipakai . ' item',
        'boleh_hapus' => !$pernahDipakai,
        'inisial' => function_exists('inisialNama')
          ? inisialNama($nama)
          : strtoupper(substr($nama, 0, 2)),
      ];

      echo json_encode([
        'success' => true,
        'message' => 'Sparepart berhasil diperbarui.',
        'item' => $item,
        'tipe_list' => ambilDaftarTipeSparepart($pdo),
      ], $flags);
      exit;
    }

    if ($action === 'hapus') {
      $idRaw = $_POST['id_sparepart'] ?? null;
      $idSparepart = is_scalar($idRaw)
        ? filter_var($idRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;

      if ($idSparepart === false) {
        throw new InvalidArgumentException('ID sparepart tidak valid.');
      }

      $pdo->beginTransaction();

      $cekAda = $pdo->prepare("SELECT id_sparepart FROM public.sparepart WHERE id_sparepart = :id FOR UPDATE");
      $cekAda->execute(['id' => (int) $idSparepart]);
      if (!$cekAda->fetchColumn()) {
        throw new RuntimeException('Sparepart tidak ditemukan atau sudah dihapus.');
      }

      $cekPakai = $pdo->prepare("SELECT 1 FROM public.detail_servis WHERE id_sparepart = :id LIMIT 1");
      $cekPakai->execute(['id' => (int) $idSparepart]);
      if ($cekPakai->fetchColumn()) {
        throw new RuntimeException('Sparepart sudah pernah digunakan pada servis sehingga tidak dapat dihapus.');
      }

      $del = $pdo->prepare("DELETE FROM public.sparepart WHERE id_sparepart = :id");
      $del->execute(['id' => (int) $idSparepart]);

      $pdo->commit();

      echo json_encode([
        'success' => true,
        'message' => 'Sparepart berhasil dihapus.',
        'id' => (int) $idSparepart,
      ], $flags);
      exit;
    }

    throw new InvalidArgumentException('Aksi tidak dikenali.');
  } catch (PDOException $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    error_log('sparepart/index.php (ajax ' . $action . '): ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Terjadi kesalahan database. Periksa data dan coba lagi.'], $flags);
    exit;
  } catch (InvalidArgumentException | RuntimeException $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    http_response_code(422);
    $result = ['success' => false, 'message' => $e->getMessage()];
    if ($e->getMessage() === 'Nama tipe sudah terdaftar. Pilih tipe yang tersedia.') {
      try {
        $result['tipe_list'] = ambilDaftarTipeSparepart($pdo);
      } catch (PDOException $readError) {
        error_log('sparepart/index.php (refresh tipe): ' . $readError->getMessage());
      }
    }
    echo json_encode($result, $flags);
    exit;
  }
}

// ==============================================================================
// LOAD DATA AWAL DAFTAR SPAREPART (1X QUERY SAAT BUKA HALAMAN)
// ==============================================================================
$page_title = 'Sparepart';
$active_menu = 'sparepart';
$search_placeholder = 'Cari nama atau tipe sparepart...';

$sparepart_list = [];
$tipe_list = [];
$errorPage = '';

try {
  $stmt = $pdo->query("
    SELECT
      sp.id_sparepart,
      sp.nama_sparepart,
      sp.id_tipe,
      tp.nama_tipe,
      sp.stok_tersedia,
      sp.harga_satuan,
      COALESCE(pemakaian.total_dipakai, 0) AS total_dipakai,
      CASE WHEN pemakaian.id_sparepart IS NOT NULL THEN 1 ELSE 0 END AS pernah
    FROM public.sparepart AS sp
    LEFT JOIN public.tipe_sparepart AS tp
      ON tp.id_tipe = sp.id_tipe
    LEFT JOIN (
      SELECT
        id_sparepart,
        SUM(jumlah_dipakai) AS total_dipakai
      FROM public.detail_servis
      GROUP BY id_sparepart
    ) AS pemakaian
      ON pemakaian.id_sparepart = sp.id_sparepart
    ORDER BY sp.nama_sparepart ASC, tp.nama_tipe ASC NULLS FIRST, sp.id_sparepart ASC
  ");

  foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $sp) {
    $nama = (string) $sp['nama_sparepart'];
    $tipe = trim((string) ($sp['nama_tipe'] ?? ''));
    $stok = (int) $sp['stok_tersedia'];
    $status = $stok <= 0 ? 'Habis' : ($stok <= $batasMenipis ? 'Menipis' : 'Aman');

    $sparepart_list[] = [
      'id'       => (int) $sp['id_sparepart'],
      'nama'     => $nama,
      'id_tipe'  => $sp['id_tipe'] !== null ? (int) $sp['id_tipe'] : null,
      'tipe'     => $tipe,
      'stok'     => $stok,
      'min_stok' => $batasMenipis,
      'status'   => $status,
      'harga'    => (float) $sp['harga_satuan'],
      'terpakai' => (int) $sp['total_dipakai'] . ' item',
      'boleh_hapus' => (int) $sp['pernah'] === 0,
      'inisial'  => function_exists('inisialNama')
        ? inisialNama($nama)
        : strtoupper(substr($nama, 0, 2)),
    ];
  }

  if ($isAdmin) {
    $tipe_list = ambilDaftarTipeSparepart($pdo);
  }
} catch (PDOException $e) {
  error_log('sparepart/index.php: ' . $e->getMessage());
  $errorPage = 'Gagal mengambil data sparepart. Silakan coba lagi.';
}

$flashSparepart = $_SESSION['flash_sparepart'] ?? null;
unset($_SESSION['flash_sparepart']);

$jumlahSparepart = count($sparepart_list);

require_once __DIR__ . '/../includes/header.php';
?>

<!-- NOTIFIKASI DINAMIS (AJAX & FLASH SESSION) -->
<div id="ajaxFlashSparepart" role="alert" class="<?= $flashSparepart ? '' : 'hidden' ?> mb-5 rounded-2xl border px-5 py-4 text-sm font-medium <?= ($flashSparepart['tipe'] ?? '') === 'success' ? 'border-success bg-success-light text-success-dark' : 'border-danger bg-danger-light text-danger-dark' ?>">
  <?= e((string) ($flashSparepart['pesan'] ?? '')) ?>
</div>

<?php if ($errorPage !== ''): ?>
  <div role="alert" class="mb-5 rounded-2xl border border-danger bg-danger-light px-5 py-4 text-sm font-medium text-danger-dark">
    <?= e($errorPage) ?>
  </div>
<?php endif; ?>

<!-- AREA AKSI: FILTER (KIRI) & TOMBOL TAMBAH (KANAN) -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-5">

  <!-- Kiri: Kelompok Filter Kategori Status -->
  <div class="flex items-center gap-2 overflow-x-auto pb-1 sm:pb-0" id="filterStatusSparepart">
    <button type="button" data-filter="all" id="btnFilterSemuaSparepart" class="filter-sparepart-btn px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold shadow-xs transition cursor-pointer whitespace-nowrap">
      Semua <?= $jumlahSparepart ?>
    </button>
    <button type="button" data-filter="Aman" class="filter-sparepart-btn px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap">
      Aman
    </button>
    <button type="button" data-filter="Menipis" class="filter-sparepart-btn px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap">
      Menipis
    </button>
    <button type="button" data-filter="Habis" class="filter-sparepart-btn px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap">
      Habis
    </button>
  </div>

  <!-- Kanan: Tombol + Tambah Sparepart (POP-UP INSTAN UNTUK ADMIN) -->
  <?php if ($isAdmin): ?>
    <button type="button" id="btnBukaModalTambahSparepart" class="inline-flex items-center justify-center gap-1.5 px-12 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold transition-all whitespace-nowrap self-start sm:self-auto cursor-pointer">
      <span class="text-sm font-bold">+</span>
      <span>Tambah Sparepart</span>
    </button>
  <?php endif; ?>

</div>

<!-- KARTU TABEL DAFTAR SPAREPART -->
<div class="bg-white-light rounded-2xl p-6 lg:p-8 border border-gray-200">
  <div class="flex items-center justify-between mb-5">
    <h2 class="text-lg font-bold text-blue-darker tracking-tight">Daftar Sparepart</h2>
    <span id="headerTotalSparepart" class="text-sm text-white-dark-hover font-medium"><?= $jumlahSparepart ?> sparepart</span>
  </div>

  <div class="overflow-x-auto">
    <table class="w-full text-left border-collapse text-sm" id="tableInventarisSparepart">
      <thead>
        <tr class="border-b border-white-hover text-white-darker font-bold text-[13px] tracking-wider">
          <th class="py-4 px-5">Nama Sparepart</th>
          <th class="py-4 px-5 text-center">Stok</th>
          <th class="py-4 px-5 text-center">Status</th>
          <th class="py-4 px-5">Harga Satuan</th>
          <th class="py-4 px-5">Terpakai</th>
          <th class="py-4 px-5 text-center">Aksi</th>
        </tr>
      </thead>
      <tbody id="tableBody" class="divide-y divide-white-hover text-white-darker font-medium">
        <?php foreach ($sparepart_list as $row): ?>
          <tr class="hover:bg-warning-light/40 transition-colors row-sparepart"
            data-id="<?= (int) $row['id'] ?>"
            data-status="<?= e($row['status']) ?>"
            data-search="<?= e($row['nama'] . ' ' . $row['tipe']) ?>">

            <!-- Nama Sparepart & Tipe -->
            <td class="py-4 px-5">
              <div class="flex items-center gap-3.5">
                <div class="w-10 h-10 rounded-full bg-orange-light text-orange font-bold text-xs flex items-center justify-center shrink-0">
                  <?= htmlspecialchars($row['inisial']) ?>
                </div>
                <div>
                  <h3 class="font-semibold text-blue-darker text-sm"><?= htmlspecialchars($row['nama']) ?></h3>
                  <?php if ($row['tipe'] !== ''): ?>
                    <span class="inline-block mt-1 px-2.5 py-0.5 rounded-full bg-white-hover text-white-darker text-[11px] font-medium">
                      <?= htmlspecialchars($row['tipe']) ?>
                    </span>
                  <?php endif; ?>
                </div>
              </div>
            </td>

            <!-- Stok -->
            <td class="py-4 px-5 text-center">
              <p class="font-semibold text-blue-darker text-sm"><?= (int) $row['stok'] ?> pcs</p>
              <p class="text-[11px] text-white-dark-hover font-medium">min. <?= (int) $row['min_stok'] ?></p>
            </td>

            <!-- Status Badge -->
            <td class="py-4 px-5 text-center">
              <?php if ($row['status'] === 'Aman'): ?>
                <span class="inline-block w-28 py-2 rounded-full text-xs font-semibold bg-success-light text-success-dark tracking-wide">
                  Aman
                </span>
              <?php elseif ($row['status'] === 'Menipis'): ?>
                <span class="inline-block w-28 py-2 rounded-full text-xs font-semibold bg-warning-light text-warning-dark tracking-wide">
                  Menipis
                </span>
              <?php else: ?>
                <span class="inline-block w-28 py-2 rounded-full text-xs font-semibold bg-danger-light text-danger-dark tracking-wide">
                  Habis
                </span>
              <?php endif; ?>
            </td>

            <!-- Harga Satuan -->
            <td class="py-4 px-5 text-blue-darker text-sm font-semibold">
              Rp <?= number_format($row['harga'], 0, ',', '.') ?>
            </td>

            <!-- Terpakai -->
            <td class="py-4 px-5 text-blue-darker text-sm font-medium">
              <?= e($row['terpakai']) ?>
            </td>

            <!-- Aksi -->
            <td class="py-4 px-5 text-center">
              <div class="inline-flex items-center gap-2">
                <?php if ($isAdmin): ?>
                  <button type="button"
                    data-edit-id="<?= (int) $row['id'] ?>"
                    class="px-3.5 py-2 rounded-full border border-tosca-darker text-tosca-darker hover:bg-tosca-darker hover:text-white-light text-xs font-semibold transition cursor-pointer">
                    Edit
                  </button>
                <?php endif; ?>

                <button type="button"
                  data-detail-id="<?= (int) $row['id'] ?>"
                  class="px-3.5 py-2 rounded-full bg-tosca-dark hover:bg-tosca-dark-hover text-white-light text-xs font-semibold transition cursor-pointer">
                  Detail
                </button>

                <?php if ($isAdmin && $row['boleh_hapus']): ?>
                  <button type="button"
                    data-hapus-id="<?= (int) $row['id'] ?>"
                    data-hapus-nama="<?= e($row['nama']) ?>"
                    class="px-3.5 py-2 rounded-full border border-danger text-danger hover:bg-danger hover:text-white-light text-xs font-semibold transition cursor-pointer">
                    Hapus
                  </button>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div id="emptySparepart" class="hidden text-center py-12 text-white-dark-hover">
    Tidak ada sparepart yang cocok.
  </div>

  <!-- Footer Pagination (client-side) -->
  <div class="flex flex-col sm:flex-row items-center justify-between gap-3 text-sm text-white-dark-hover mt-8 pt-4 border-t border-gray-100">
    <p id="infoSparepart">Menampilkan <?= $jumlahSparepart ? 1 : 0 ?>-<?= $jumlahSparepart ?> dari <?= $jumlahSparepart ?> sparepart</p>
    <div id="pagerSparepart" class="flex items-center gap-1.5"></div>
  </div>
</div>

<!-- ==============================================================================
     MODAL DETAIL SPAREPART (POP-UP INSTAN, TANPA ID & TANPA RIWAYAT SERVIS)
     ============================================================================== -->
<div id="modalDetailSparepart" class="fixed inset-0 z-100 hidden items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="judulModalDetailSparepart">
  <div id="backdropDetailSparepart" class="absolute inset-0 bg-black/40 backdrop-blur-sm"></div>
  <div class="relative w-full max-w-lg rounded-3xl bg-white-light p-6 sm:p-8 shadow-2xl border border-gray-200 max-h-[90vh] overflow-y-auto">
    <div class="flex items-center justify-between gap-3 mb-5">
      <h3 id="judulModalDetailSparepart" class="text-xl font-bold text-blue-darker tracking-tight">Detail Sparepart</h3>
      <button type="button" id="btnCloseModalDetailSparepart" aria-label="Tutup modal detail" class="rounded-full p-2 text-gray-500 hover:bg-white-hover hover:text-blue-darker transition cursor-pointer">
        <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
        </svg>
      </button>
    </div>

    <!-- Identitas Sparepart -->
    <div class="flex items-center gap-4 rounded-2xl bg-white-light-hover border border-white-hover p-4 mb-5">
      <div id="detailInisialSparepart" class="w-12 h-12 rounded-full bg-orange-light text-orange font-bold text-sm flex items-center justify-center shrink-0">
        SP
      </div>
      <div class="min-w-0 flex-1">
        <h4 id="detailNamaSparepart" class="text-base font-bold text-blue-darker truncate">-</h4>
        <div class="mt-1 flex items-center gap-2 flex-wrap">
          <span id="detailTipeBadge" class="hidden px-2.5 py-0.5 rounded-full bg-white-hover text-white-darker text-[11px] font-medium"></span>
          <span id="detailTanpaTipe" class="text-xs text-white-dark-hover">Tanpa tipe spesifik</span>
        </div>
      </div>
    </div>

    <!-- Grid Informasi Utama -->
    <div class="grid grid-cols-2 gap-3.5">
      <div class="rounded-2xl border border-white-hover bg-white-light p-4">
        <p class="text-xs text-white-dark-hover font-medium mb-1.5">Status</p>
        <span id="detailStatusBadge" class="inline-block px-3.5 py-1 rounded-full text-xs font-semibold bg-success-light text-success-dark">
          Aman
        </span>
      </div>

      <div class="rounded-2xl border border-white-hover bg-white-light p-4">
        <p class="text-xs text-white-dark-hover font-medium mb-1">Stok</p>
        <p id="detailStokSparepart" class="text-base font-bold text-blue-darker">0 pcs</p>
        <p id="detailMinStokSparepart" class="text-[11px] text-white-dark-hover mt-0.5">min. <?= (int) $batasMenipis ?> pcs</p>
      </div>

      <div class="rounded-2xl border border-white-hover bg-white-light p-4">
        <p class="text-xs text-white-dark-hover font-medium mb-1">Harga Satuan</p>
        <p id="detailHargaSparepart" class="text-base font-bold text-blue-darker">Rp 0</p>
      </div>

      <div class="rounded-2xl border border-white-hover bg-white-light p-4">
        <p class="text-xs text-white-dark-hover font-medium mb-1">Terpakai</p>
        <p id="detailTerpakaiSparepart" class="text-base font-bold text-blue-darker">0 item</p>
      </div>
    </div>

    <!-- Tombol Aksi Bawah -->
    <div class="mt-6 pt-4 border-t border-gray-100 flex flex-col-reverse sm:flex-row items-center justify-end gap-3">
      <button type="button" id="btnTutupDetailSparepart" class="w-full sm:w-auto px-7 py-2.5 rounded-full border border-tosca-dark text-tosca-dark hover:bg-white-hover text-sm font-semibold transition cursor-pointer">
        Tutup
      </button>
      <?php if ($isAdmin): ?>
        <button type="button" id="btnEditDariDetailSparepart" class="w-full sm:w-auto px-7 py-2.5 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer">
          Edit Sparepart
        </button>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if ($isAdmin): ?>
  <!-- ==============================================================================
       MODAL TAMBAH / EDIT SPAREPART (POP-UP INSTAN, TANPA RINGKASAN SPAREPART)
       ============================================================================== -->
  <div id="modalFormSparepart" class="fixed inset-0 z-100 hidden items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="judulModalFormSparepart">
    <div id="backdropFormSparepart" class="absolute inset-0 bg-black/40 backdrop-blur-sm"></div>
    <div class="relative w-full max-w-lg rounded-3xl bg-white-light p-6 sm:p-8 shadow-2xl border border-gray-200 max-h-[90vh] overflow-y-auto" style="max-height:90vh;overflow-y:auto">
      <div class="flex items-center justify-between gap-3 mb-5">
        <h3 id="judulModalFormSparepart" class="text-xl font-bold text-blue-darker tracking-tight">Tambah Sparepart</h3>
        <button type="button" id="btnCloseModalFormSparepart" aria-label="Tutup modal" class="rounded-full p-2 text-gray-500 hover:bg-white-hover hover:text-blue-darker transition cursor-pointer">
          <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>

      <div id="modalFormError" role="alert" class="hidden mb-4 rounded-2xl border border-danger bg-danger-light px-4 py-3 text-xs font-medium text-danger-dark"></div>

      <form id="formCrudSparepart" autocomplete="off" class="space-y-4">
        <input type="hidden" name="csrf_sparepart" value="<?= e($_SESSION['csrf_sparepart']) ?>">
        <input type="hidden" name="ajax_action" id="modalAjaxAction" value="tambah">
        <input type="hidden" name="id_sparepart" id="modalIdSparepart" value="">

        <!-- Nama Sparepart -->
        <div>
          <label for="modalNamaSparepart" class="block text-sm font-bold text-blue-darker mb-1.5">Nama Sparepart</label>
          <input type="text"
            name="nama"
            id="modalNamaSparepart"
            maxlength="100"
            required
            placeholder="Masukkan Nama Sparepart"
            class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
        </div>

        <!-- Tipe Sparepart: pilih tipe terdaftar atau buat tipe baru secara eksplisit -->
        <div>
          <div class="flex items-center justify-between gap-2 mb-1.5">
            <label for="modalTipeSparepart" class="block text-sm font-bold text-blue-darker">
              Tipe <span class="text-xs font-normal text-white-dark-hover">(opsional)</span>
            </label>
            <button type="button" id="btnModeTipeBaru" aria-expanded="false" aria-controls="panelTipeBaru"
              class="text-xs font-semibold text-tosca-dark cursor-pointer" style="white-space:nowrap">+ Tipe Baru</button>
          </div>
          <input type="hidden" name="id_tipe" id="modalIdTipeSparepart" value="">
          <input type="hidden" name="tipe_mode" id="modalModeTipe" value="pilih">
          <div id="panelPilihTipe">
            <button type="button" id="modalTipeSparepart" aria-expanded="false" aria-controls="modalSaranTipeSparepart"
              class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition flex items-center justify-between gap-2 cursor-pointer">
              <span id="modalLabelTipeSparepart" class="text-left" style="overflow-wrap:anywhere">Tanpa tipe</span>
              <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
              </svg>
            </button>
            <div id="modalSaranTipeSparepart" hidden class="mt-2 rounded-2xl border border-white-active bg-white-light-hover p-1">
              <input type="search" id="modalCariTipeSparepart" autocomplete="off" placeholder="Cari tipe sparepart..." aria-label="Cari tipe sparepart"
                class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker focus:outline-none focus:border-tosca-dark transition">
              <div id="modalOpsiTipeSparepart" class="max-h-40 overflow-y-auto" style="max-height:10rem;overflow-y:auto" aria-label="Pilihan tipe sparepart"></div>
            </div>
            <p class="mt-2 text-xs text-white-dark-hover">Pilih tipe yang tersedia atau klik + Tipe Baru.</p>
          </div>
          <div id="panelTipeBaru" hidden>
            <label for="modalNamaTipeBaru" class="block text-xs font-semibold text-blue-darker mb-1.5">Nama Tipe Baru</label>
            <input type="text" name="nama_tipe_baru" id="modalNamaTipeBaru" disabled maxlength="100" placeholder="Contoh: USB Type-C"
              class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
            <p class="mt-2 text-xs text-white-dark-hover">Huruf, angka, spasi, titik, dan tanda hubung. Tipe baru disimpan bersama sparepart dan otomatis masuk ke menu Tipe Sparepart.</p>
          </div>
        </div>

        <!-- Stok & Harga Satuan -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label for="modalStokSparepart" class="block text-sm font-bold text-blue-darker mb-1.5">Stok</label>
            <input type="text"
              inputmode="numeric"
              name="stok"
              id="modalStokSparepart"
              required
              placeholder="0"
              class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
          </div>

          <div>
            <label for="modalHargaSparepart" class="block text-sm font-bold text-blue-darker mb-1.5">Harga Satuan</label>
            <input type="text"
              name="harga"
              id="modalHargaSparepart"
              required
              placeholder="Contoh: 285000"
              class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
          </div>
        </div>

        <!-- Preview Status Otomatis -->
        <div class="flex items-center justify-between rounded-2xl bg-white-light-hover border border-white-hover px-4 py-3">
          <div>
            <p class="text-xs font-bold text-blue-darker">Status Stok Otomatis</p>
            <p class="text-[11px] text-white-dark-hover">Menipis jika stok &le; <?= (int) $batasMenipis ?> pcs</p>
          </div>
          <span id="modalStatusBadge" class="inline-block w-28 py-1.5 rounded-full text-xs font-semibold text-center bg-danger-light text-danger-dark transition-all">
            Habis
          </span>
        </div>

        <!-- Tombol Aksi -->
        <div class="pt-4 flex flex-col-reverse sm:flex-row items-center justify-end gap-3">
          <button type="button" id="btnBatalModalFormSparepart" class="w-full sm:w-auto px-7 py-2.5 rounded-full border border-tosca-dark text-tosca-dark hover:bg-white-hover text-sm font-semibold transition cursor-pointer">
            Batal
          </button>
          <button type="submit" id="btnSubmitModalFormSparepart" class="w-full sm:w-auto px-7 py-2.5 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer">
            Tambah Sparepart
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- ==============================================================================
       MODAL KONFIRMASI HAPUS SPAREPART (AJAX)
       ============================================================================== -->
  <div id="modalHapusSparepart" class="fixed inset-0 z-100 hidden items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="judulModalHapusSparepart">
    <div id="backdropHapusSparepart" class="absolute inset-0 bg-black/40 backdrop-blur-sm"></div>
    <div class="relative w-full max-w-md rounded-[30px] bg-white-light p-7 text-center shadow-xl">
      <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-full bg-danger-light text-danger">
        <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round" d="M3 6h18m-2 0-.9 14H5.9L5 6m3 0V4h8v2M10 10v7m4-7v7" />
        </svg>
      </div>
      <h3 id="judulModalHapusSparepart" class="mb-3 text-xl font-bold text-blue-darker">Hapus Sparepart?</h3>
      <p class="mb-7 text-sm leading-relaxed text-gray-600">
        Yakin ingin menghapus <strong id="namaHapusSparepart" class="text-blue-darker"></strong>?
        Tindakan ini tidak dapat dibatalkan.
      </p>
      <form id="formHapusSparepart" class="flex flex-col-reverse gap-3 sm:flex-row">
        <input type="hidden" name="csrf_sparepart" value="<?= e($_SESSION['csrf_sparepart']) ?>">
        <input type="hidden" name="ajax_action" value="hapus">
        <input type="hidden" name="id_sparepart" id="idHapusSparepart" value="">
        <button type="button" id="batalHapusSparepart" class="flex-1 rounded-full border border-tosca-dark px-5 py-3 text-sm font-semibold text-tosca-dark transition hover:bg-white-hover cursor-pointer">Batal</button>
        <button type="submit" id="btnKonfirmasiHapusSparepart" class="flex-1 rounded-full bg-danger px-5 py-3 text-sm font-semibold text-white-light transition hover:bg-danger-hover cursor-pointer">Ya, Hapus</button>
      </form>
    </div>
  </div>
<?php endif; ?>

<!-- ==============================================================================
     JAVASCRIPT: CLIENT-SIDE TABLE + POP-UP DETAIL & CRUD AJAX
     ============================================================================== -->
<script>
  document.addEventListener("DOMContentLoaded", () => {
    const table = document.getElementById("tableInventarisSparepart");
    const tableBody = document.getElementById("tableBody");
    if (!table || !tableBody) return;

    const IS_ADMIN = <?= json_encode($isAdmin) ?>;
    const BATAS_MENIPIS = <?= (int) $batasMenipis ?>;
    const ENDPOINT_URL = window.location.pathname || "/sparepart/daftar";
    const PER_PAGE = 7;

    const initialItems = <?= json_encode($sparepart_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    let daftarTipe = <?= json_encode($tipe_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;

    const rowMap = new Map();
    document.querySelectorAll("#tableBody .row-sparepart").forEach(row => {
      rowMap.set(Number(row.dataset.id), row);
    });

    let entries = initialItems.map(item => ({
      item,
      row: rowMap.get(Number(item.id)),
      search: `${item.nama} ${item.tipe}`.toLocaleLowerCase("id-ID"),
      status: item.status,
    })).filter(entry => Boolean(entry.row));

    const flashBox = document.getElementById("ajaxFlashSparepart");
    const btnFilterSemua = document.getElementById("btnFilterSemuaSparepart");
    const headerTotalEl = document.getElementById("headerTotalSparepart");
    const searchInput = document.getElementById("searchNotaInput") ??
      document.querySelector('input[placeholder*="Cari"]');
    const filterButtons = [...document.querySelectorAll(".filter-sparepart-btn")];
    const emptyEl = document.getElementById("emptySparepart");
    const infoEl = document.getElementById("infoSparepart");
    const pagerEl = document.getElementById("pagerSparepart");

    const FILTER_INACTIVE = "filter-sparepart-btn px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap";
    const FILTER_ACTIVE = "filter-sparepart-btn px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold transition cursor-pointer whitespace-nowrap";
    const PAGE_INACTIVE = "w-8 h-8 rounded-full text-blue-darker hover:bg-white-hover font-medium text-xs flex items-center justify-center transition cursor-pointer";
    const PAGE_ACTIVE = "w-8 h-8 rounded-full bg-orange text-white-light font-bold text-xs flex items-center justify-center cursor-pointer shadow-xs";
    const PAGE_ARROW = "text-xs text-blue-darker hover:text-orange font-bold transition px-2 cursor-pointer";

    const STATUS_STYLE = {
      Aman: "bg-success-light text-success-dark",
      Menipis: "bg-warning-light text-warning-dark",
      Habis: "bg-danger-light text-danger-dark",
    };

    let activeFilter = "all";
    let searchQuery = "";
    let currentPage = 1;
    let triggerTerakhir = null;

    const escapeHtml = str => String(str ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");

    const formatRupiah = angka => new Intl.NumberFormat("id-ID").format(Math.round(Number(angka) || 0));

    const showFlash = (tipe, pesan) => {
      if (!flashBox) return;
      flashBox.textContent = pesan;
      flashBox.className = `mb-5 rounded-2xl border px-5 py-4 text-sm font-medium ${
        tipe === "success"
          ? "border-success bg-success-light text-success-dark"
          : "border-danger bg-danger-light text-danger-dark"
      }`;
    };

    const buildRowElement = item => {
      const tr = document.createElement("tr");
      tr.className = "hover:bg-warning-light/40 transition-colors row-sparepart";
      tr.dataset.id = String(item.id);
      tr.dataset.status = item.status;
      tr.dataset.search = `${item.nama} ${item.tipe || ""}`;

      const badgeStatusHtml = item.status === "Aman" ?
        '<span class="inline-block w-28 py-2 rounded-full text-xs font-semibold bg-success-light text-success-dark tracking-wide">Aman</span>' :
        item.status === "Menipis" ?
        '<span class="inline-block w-28 py-2 rounded-full text-xs font-semibold bg-warning-light text-warning-dark tracking-wide">Menipis</span>' :
        '<span class="inline-block w-28 py-2 rounded-full text-xs font-semibold bg-danger-light text-danger-dark tracking-wide">Habis</span>';

      const tipeBadgeHtml = item.tipe ?
        `<span class="inline-block mt-1 px-2.5 py-0.5 rounded-full bg-white-hover text-white-darker text-[11px] font-medium">${escapeHtml(item.tipe)}</span>` :
        "";

      const editBtnHtml = IS_ADMIN ?
        `<button type="button" data-edit-id="${Number(item.id)}" class="px-3.5 py-2 rounded-full border border-tosca-darker text-tosca-darker hover:bg-tosca-darker hover:text-white-light text-xs font-semibold transition cursor-pointer">Edit</button>` :
        "";

      const hapusBtnHtml = (IS_ADMIN && item.boleh_hapus) ?
        `<button type="button" data-hapus-id="${Number(item.id)}" data-hapus-nama="${escapeHtml(item.nama)}" class="px-3.5 py-2 rounded-full border border-danger text-danger hover:bg-danger hover:text-white-light text-xs font-semibold transition cursor-pointer">Hapus</button>` :
        "";

      tr.innerHTML = `
        <td class="py-4 px-5">
          <div class="flex items-center gap-3.5">
            <div class="w-10 h-10 rounded-full bg-orange-light text-orange font-bold text-xs flex items-center justify-center shrink-0">
              ${escapeHtml(item.inisial)}
            </div>
            <div>
              <h3 class="font-semibold text-blue-darker text-sm">${escapeHtml(item.nama)}</h3>
              ${tipeBadgeHtml}
            </div>
          </div>
        </td>
        <td class="py-4 px-5 text-center">
          <p class="font-semibold text-blue-darker text-sm">${Number(item.stok)} pcs</p>
          <p class="text-[11px] text-white-dark-hover font-medium">min. ${Number(item.min_stok)}</p>
        </td>
        <td class="py-4 px-5 text-center">
          ${badgeStatusHtml}
        </td>
        <td class="py-4 px-5 text-blue-darker text-sm font-semibold">
          Rp ${formatRupiah(item.harga)}
        </td>
        <td class="py-4 px-5 text-blue-darker text-sm font-medium">
          ${escapeHtml(item.terpakai)}
        </td>
        <td class="py-4 px-5 text-center">
          <div class="inline-flex items-center gap-2">
            ${editBtnHtml}
            <button type="button" data-detail-id="${Number(item.id)}" class="px-3.5 py-2 rounded-full bg-tosca-dark hover:bg-tosca-dark-hover text-white-light text-xs font-semibold transition cursor-pointer">
              Detail
            </button>
            ${hapusBtnHtml}
          </div>
        </td>
      `;
      return tr;
    };

    const syncMasterOrderAndCounts = () => {
      entries.sort((a, b) => {
        const cmpNama = String(a.item.nama).localeCompare(String(b.item.nama), "id-ID", {
          sensitivity: "base"
        });
        if (cmpNama !== 0) return cmpNama;
        const cmpTipe = String(a.item.tipe || "").localeCompare(String(b.item.tipe || ""), "id-ID", {
          sensitivity: "base"
        });
        if (cmpTipe !== 0) return cmpTipe;
        return Number(a.item.id) - Number(b.item.id);
      });

      const fragment = document.createDocumentFragment();
      entries.forEach(entry => fragment.appendChild(entry.row));
      tableBody.replaceChildren(fragment);

      if (btnFilterSemua) btnFilterSemua.textContent = `Semua ${entries.length}`;
      if (headerTotalEl) headerTotalEl.textContent = `${entries.length} sparepart`;
    };

    const render = () => {
      const filtered = entries.filter(({
          search,
          status
        }) =>
        search.includes(searchQuery) &&
        (activeFilter === "all" || status === activeFilter)
      );
      const total = filtered.length;
      const pageCount = Math.max(1, Math.ceil(total / PER_PAGE));
      currentPage = Math.min(Math.max(1, currentPage), pageCount);

      entries.forEach(({
        row
      }) => {
        row.style.display = "none";
      });
      filtered
        .slice((currentPage - 1) * PER_PAGE, currentPage * PER_PAGE)
        .forEach(({
          row
        }) => {
          row.style.display = "";
        });

      emptyEl.classList.toggle("hidden", total !== 0);
      const start = total ? (currentPage - 1) * PER_PAGE + 1 : 0;
      const end = Math.min(currentPage * PER_PAGE, total);
      infoEl.textContent = `Menampilkan ${start}-${end} dari ${total} sparepart`;

      pagerEl.replaceChildren();
      const addPage = (label, destination, active, disabled = false, arrow = false) => {
        const button = document.createElement("button");
        button.type = "button";
        button.textContent = label;
        button.className = active ? PAGE_ACTIVE : (arrow ? PAGE_ARROW : PAGE_INACTIVE);
        button.disabled = disabled;
        if (disabled) button.classList.add("opacity-40", "cursor-default");
        if (!active && !disabled) {
          button.addEventListener("click", () => {
            currentPage = destination;
            render();
          });
        }
        pagerEl.appendChild(button);
      };

      if (pageCount > 1) addPage("‹", currentPage - 1, false, currentPage === 1, true);
      for (let i = 1; i <= pageCount; i++) {
        addPage(String(i), i, i === currentPage);
      }
      if (pageCount > 1) addPage(">", currentPage + 1, false, currentPage === pageCount, true);
    };

    if (searchInput) {
      searchQuery = searchInput.value.toLocaleLowerCase("id-ID").trim();
      searchInput.addEventListener("input", () => {
        searchQuery = searchInput.value.toLocaleLowerCase("id-ID").trim();
        currentPage = 1;
        render();
      });

      searchInput.closest("form")?.addEventListener("submit", event => {
        event.preventDefault();
      });
    }

    filterButtons.forEach(button => {
      button.addEventListener("click", () => {
        filterButtons.forEach(item => {
          item.className = FILTER_INACTIVE;
        });
        button.className = FILTER_ACTIVE;
        activeFilter = button.dataset.filter ?? "all";
        currentPage = 1;
        render();
      });
    });

    render();

    // =========================================================================
    // POP-UP MODAL DETAIL SPAREPART (SEMUA ROLE - 100% INSTAN TANPA REQUEST)
    // =========================================================================
    const modalDetail = document.getElementById("modalDetailSparepart");
    const backdropDetail = document.getElementById("backdropDetailSparepart");
    const btnCloseDetail = document.getElementById("btnCloseModalDetailSparepart");
    const btnTutupDetail = document.getElementById("btnTutupDetailSparepart");
    const btnEditDariDetail = document.getElementById("btnEditDariDetailSparepart");

    const detailInisial = document.getElementById("detailInisialSparepart");
    const detailNama = document.getElementById("detailNamaSparepart");
    const detailTipeBadge = document.getElementById("detailTipeBadge");
    const detailTanpaTipe = document.getElementById("detailTanpaTipe");
    const detailStatusBadge = document.getElementById("detailStatusBadge");
    const detailStok = document.getElementById("detailStokSparepart");
    const detailMinStok = document.getElementById("detailMinStokSparepart");
    const detailHarga = document.getElementById("detailHargaSparepart");
    const detailTerpakai = document.getElementById("detailTerpakaiSparepart");

    let currentDetailItem = null;

    const bukaModalDetail = (item, triggerEl) => {
      triggerTerakhir = triggerEl;
      currentDetailItem = item;

      detailInisial.textContent = item.inisial || "SP";
      detailNama.textContent = item.nama || "-";

      if (item.tipe) {
        detailTipeBadge.textContent = item.tipe;
        detailTipeBadge.classList.remove("hidden");
        detailTanpaTipe.classList.add("hidden");
      } else {
        detailTipeBadge.classList.add("hidden");
        detailTanpaTipe.classList.remove("hidden");
      }

      const status = item.status || "Habis";
      detailStatusBadge.className = `inline-block px-3.5 py-1 rounded-full text-xs font-semibold ${STATUS_STYLE[status] || STATUS_STYLE.Habis}`;
      detailStatusBadge.textContent = status;

      detailStok.textContent = `${Number(item.stok)} pcs`;
      detailMinStok.textContent = `min. ${Number(item.min_stok ?? BATAS_MENIPIS)} pcs`;
      detailHarga.textContent = `Rp ${formatRupiah(item.harga)}`;
      detailTerpakai.textContent = item.terpakai || "0 item";

      modalDetail.classList.remove("hidden");
      modalDetail.classList.add("flex");
      btnTutupDetail.focus();
    };

    const tutupModalDetail = () => {
      modalDetail.classList.add("hidden");
      modalDetail.classList.remove("flex");
      triggerTerakhir?.focus();
    };

    btnCloseDetail?.addEventListener("click", tutupModalDetail);
    btnTutupDetail?.addEventListener("click", tutupModalDetail);
    backdropDetail?.addEventListener("click", tutupModalDetail);

    // =========================================================================
    // LOGIKA POP-UP MODAL TAMBAH, EDIT & HAPUS (KHUSUS ADMIN)
    // =========================================================================
    const modalForm = document.getElementById("modalFormSparepart");
    const backdropForm = document.getElementById("backdropFormSparepart");
    const formCrud = document.getElementById("formCrudSparepart");
    const judulModalForm = document.getElementById("judulModalFormSparepart");
    const modalFormError = document.getElementById("modalFormError");
    const modalAjaxAction = document.getElementById("modalAjaxAction");
    const modalIdSparepart = document.getElementById("modalIdSparepart");
    const modalNama = document.getElementById("modalNamaSparepart");
    const modalIdTipe = document.getElementById("modalIdTipeSparepart");
    const modalTipe = document.getElementById("modalTipeSparepart");
    const modalSaranTipe = document.getElementById("modalSaranTipeSparepart");
    const modalLabelTipe = document.getElementById("modalLabelTipeSparepart");
    const modalCariTipe = document.getElementById("modalCariTipeSparepart");
    const modalOpsiTipe = document.getElementById("modalOpsiTipeSparepart");
    const modalModeTipe = document.getElementById("modalModeTipe");
    const btnModeTipeBaru = document.getElementById("btnModeTipeBaru");
    const panelPilihTipe = document.getElementById("panelPilihTipe");
    const panelTipeBaru = document.getElementById("panelTipeBaru");
    const modalNamaTipeBaru = document.getElementById("modalNamaTipeBaru");
    const modalStok = document.getElementById("modalStokSparepart");
    const modalHarga = document.getElementById("modalHargaSparepart");
    const modalStatusBadge = document.getElementById("modalStatusBadge");
    const btnSubmitModal = document.getElementById("btnSubmitModalFormSparepart");
    const btnBatalModal = document.getElementById("btnBatalModalFormSparepart");
    const btnCloseModal = document.getElementById("btnCloseModalFormSparepart");
    const btnBukaTambah = document.getElementById("btnBukaModalTambahSparepart");

    const modalHapus = document.getElementById("modalHapusSparepart");
    const backdropHapus = document.getElementById("backdropHapusSparepart");
    const formHapus = document.getElementById("formHapusSparepart");
    const btnBatalHapus = document.getElementById("batalHapusSparepart");
    const btnKonfirmasiHapus = document.getElementById("btnKonfirmasiHapusSparepart");
    const inputIdHapus = document.getElementById("idHapusSparepart");
    const namaHapusEl = document.getElementById("namaHapusSparepart");

    const updatePreviewStatusModal = () => {
      if (!modalStok || !modalStatusBadge) return;

      const nilai = modalStok.value;

      const valid = /^\d{1,10}$/.test(nilai) &&
        Number(nilai) <= 2147483647;

      modalStok.setCustomValidity(
        nilai === "" || valid ?
        "" :
        "Stok harus berupa bilangan bulat nonnegatif."
      );

      if (nilai !== "" && !valid) {
        modalStatusBadge.className = `inline-block w-28 py-1.5 rounded-full text-xs font-semibold text-center transition-all ${STATUS_STYLE.Habis}`;
        modalStatusBadge.textContent = "Tidak Valid";
        return;
      }

      const stok = Number(nilai) || 0;

      const status = stok <= 0 ?
        "Habis" :
        (stok <= BATAS_MENIPIS ? "Menipis" : "Aman");

      modalStatusBadge.className = `inline-block w-28 py-1.5 rounded-full text-xs font-semibold text-center transition-all ${STATUS_STYLE[status]}`;

      modalStatusBadge.textContent = status;
    };

    const tutupSaranTipeModal = (focus = false) => {
      if (!modalSaranTipe) return;
      modalSaranTipe.hidden = true;
      modalTipe.setAttribute("aria-expanded", "false");
      if (focus) modalTipe.focus();
    };

    const pilihTipeModal = (id = "", nama = "") => {
      modalIdTipe.value = String(id ?? "");
      modalLabelTipe.textContent = id ? (nama || "Tipe tidak tersedia") : "Tanpa tipe";
      modalCariTipe.value = "";
      tutupSaranTipeModal();
    };

    // Kolom pencarian tetap hanya untuk mencari. Pembuatan tipe memerlukan
    // pilihan mode terpisah, dan belum menyimpan apa pun sebelum form dikirim.
    let tipeSebelumModeBaru = {
      id: "",
      nama: ""
    };
    const setModeTipeModal = (baru) => {
      if (baru) {
        tipeSebelumModeBaru = {
          id: modalIdTipe.value,
          nama: modalIdTipe.value ? modalLabelTipe.textContent : ""
        };
        pilihTipeModal();
      } else {
        pilihTipeModal(tipeSebelumModeBaru.id, tipeSebelumModeBaru.nama);
      }
      modalModeTipe.value = baru ? "baru" : "pilih";
      panelPilihTipe.hidden = baru;
      panelTipeBaru.hidden = !baru;
      modalNamaTipeBaru.disabled = !baru;
      modalNamaTipeBaru.required = baru;
      modalNamaTipeBaru.value = "";
      modalNamaTipeBaru.setCustomValidity("");
      btnModeTipeBaru.textContent = baru ? "Pilih tipe terdaftar" : "+ Tipe Baru";
      btnModeTipeBaru.setAttribute("aria-expanded", String(baru));
    };

    const resetModeTipeModal = () => {
      tipeSebelumModeBaru = {
        id: "",
        nama: ""
      };
      setModeTipeModal(false);
    };

    const validasiNamaTipeBaruModal = () => {
      const nama = modalNamaTipeBaru.value.replace(/^ +| +$/g, "");
      const valid = /^[\p{L}\p{N} .-]{1,100}$/u.test(nama) && /[\p{L}\p{N}]/u.test(nama) && !/[\r\n]/.test(nama);
      const duplikat = daftarTipe.some(t => String(t.nama_tipe ?? "").replace(/^ +| +$/g, "").toLowerCase() === nama.toLowerCase());
      modalNamaTipeBaru.setCustomValidity(!valid ? "Gunakan huruf, angka, spasi, titik, dan tanda hubung (maks. 100 karakter)." : duplikat ? "Nama tipe sudah terdaftar. Pilih tipe yang tersedia." : "");
    };

    const tampilSaranTipeModal = () => {
      modalOpsiTipe.replaceChildren();
      const q = modalCariTipe.value.trim().toLocaleLowerCase("id-ID");
      const hasil = daftarTipe.filter(t => String(t.nama_tipe ?? "").toLocaleLowerCase("id-ID").includes(q));
      const tambahOpsi = (id, nama) => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "block w-full text-left px-3.5 py-2.5 text-xs text-blue-darker hover:bg-white-hover rounded-xl cursor-pointer";
        const selected = String(id) === modalIdTipe.value;
        btn.textContent = (selected ? "✓ " : "") + (nama || "(Nama tipe kosong)");
        btn.addEventListener("click", () => {
          pilihTipeModal(id, nama);
          modalTipe.focus();
        });
        modalOpsiTipe.append(btn);
      };
      tambahOpsi("", "Tanpa tipe");
      hasil.forEach(t => tambahOpsi(t.id_tipe, t.nama_tipe));
      if (!hasil.length) {
        const info = document.createElement("p");
        info.className = "px-3.5 py-2.5 text-xs text-white-dark-hover";
        info.textContent = "Tipe tidak ditemukan. Klik + Tipe Baru jika ingin menambah tipe.";
        modalOpsiTipe.append(info);
      }
    };

    const bukaModalTambah = () => {
      if (!modalForm) return;
      triggerTerakhir = btnBukaTambah;
      modalFormError.classList.add("hidden");
      modalFormError.textContent = "";
      modalSaranTipe.hidden = true;

      judulModalForm.textContent = "Tambah Sparepart";
      modalAjaxAction.value = "tambah";
      modalIdSparepart.value = "";
      modalNama.value = "";
      resetModeTipeModal();
      modalStok.value = "";
      modalHarga.value = "";
      btnSubmitModal.textContent = "Tambah Sparepart";

      updatePreviewStatusModal();

      modalForm.classList.remove("hidden");
      modalForm.classList.add("flex");
      modalNama.focus();
    };

    const bukaModalEdit = (item, triggerEl) => {
      if (!modalForm) return;
      triggerTerakhir = triggerEl;
      modalFormError.classList.add("hidden");
      modalFormError.textContent = "";
      modalSaranTipe.hidden = true;

      judulModalForm.textContent = "Edit Sparepart";
      modalAjaxAction.value = "edit";
      modalIdSparepart.value = String(item.id);
      modalNama.value = item.nama || "";
      resetModeTipeModal();
      const tipeAktual = daftarTipe.find(t => String(t.id_tipe) === String(item.id_tipe));
      pilihTipeModal(item.id_tipe, tipeAktual?.nama_tipe ?? item.tipe);
      modalStok.value = String(item.stok ?? 0);
      modalHarga.value = String(Math.round(Number(item.harga) || 0));
      btnSubmitModal.textContent = "Simpan Perubahan";

      updatePreviewStatusModal();

      modalForm.classList.remove("hidden");
      modalForm.classList.add("flex");
      modalNama.focus();
    };

    const tutupModalForm = () => {
      if (!modalForm) return;
      modalForm.classList.add("hidden");
      modalForm.classList.remove("flex");
      tutupSaranTipeModal();
      triggerTerakhir?.focus();
    };

    const tutupModalHapus = () => {
      if (!modalHapus) return;
      modalHapus.classList.add("hidden");
      modalHapus.classList.remove("flex");
      triggerTerakhir?.focus();
    };

    btnEditDariDetail?.addEventListener("click", () => {
      if (!currentDetailItem) return;
      modalDetail.classList.add("hidden");
      modalDetail.classList.remove("flex");
      bukaModalEdit(currentDetailItem, triggerTerakhir);
    });

    tableBody.addEventListener("click", event => {
      const detailBtn = event.target.closest("button[data-detail-id]");
      if (detailBtn) {
        const id = Number(detailBtn.dataset.detailId);
        const found = entries.find(e => Number(e.item.id) === id);
        if (found) bukaModalDetail(found.item, detailBtn);
        return;
      }

      if (!IS_ADMIN) return;

      const editBtn = event.target.closest("button[data-edit-id]");
      if (editBtn) {
        const id = Number(editBtn.dataset.editId);
        const found = entries.find(e => Number(e.item.id) === id);
        if (found) bukaModalEdit(found.item, editBtn);
        return;
      }

      const hapusBtn = event.target.closest("button[data-hapus-id]");
      if (hapusBtn) {
        const id = Number(hapusBtn.dataset.hapusId);
        if (!id) return;
        triggerTerakhir = hapusBtn;
        inputIdHapus.value = String(id);
        namaHapusEl.textContent = hapusBtn.dataset.hapusNama ?? "sparepart ini";
        modalHapus.classList.remove("hidden");
        modalHapus.classList.add("flex");
        btnBatalHapus.focus();
      }
    });

    document.addEventListener("keydown", event => {
      if (event.key !== "Escape") return;
      if (modalSaranTipe && !modalSaranTipe.hidden) {
        tutupSaranTipeModal(true);
        return;
      }
      if (modalDetail && !modalDetail.classList.contains("hidden")) {
        tutupModalDetail();
      }
      if (modalForm && !modalForm.classList.contains("hidden")) {
        tutupModalForm();
      }
      if (modalHapus && !modalHapus.classList.contains("hidden")) {
        tutupModalHapus();
      }
    });

    if (!IS_ADMIN) return;

    btnBukaTambah?.addEventListener("click", bukaModalTambah);
    modalStok?.addEventListener("input", updatePreviewStatusModal);
    btnModeTipeBaru?.addEventListener("click", () => {
      const baru = modalModeTipe.value !== "baru";
      setModeTipeModal(baru);
      if (baru) modalNamaTipeBaru.focus();
      else modalTipe.focus();
    });
    modalNamaTipeBaru?.addEventListener("input", validasiNamaTipeBaruModal);
    modalTipe?.addEventListener("click", () => {
      if (!modalSaranTipe.hidden) {
        tutupSaranTipeModal();
        return;
      }
      modalCariTipe.value = "";
      tampilSaranTipeModal();
      modalSaranTipe.hidden = false;
      modalTipe.setAttribute("aria-expanded", "true");
      modalCariTipe.focus();
    });
    modalCariTipe?.addEventListener("input", tampilSaranTipeModal);
    modalCariTipe?.addEventListener("keydown", event => {
      if (event.key === "Enter") event.preventDefault();
    });

    modalForm?.addEventListener("click", event => {
      if (!modalSaranTipe.contains(event.target) && !modalTipe.contains(event.target)) {
        tutupSaranTipeModal();
      }
    });

    btnBatalModal?.addEventListener("click", tutupModalForm);
    btnCloseModal?.addEventListener("click", tutupModalForm);
    backdropForm?.addEventListener("click", tutupModalForm);

    btnBatalHapus?.addEventListener("click", tutupModalHapus);
    backdropHapus?.addEventListener("click", tutupModalHapus);

    // Submit AJAX Tambah / Edit
    formCrud?.addEventListener("submit", async event => {
      event.preventDefault();
      modalFormError.classList.add("hidden");

      const isEdit = modalAjaxAction.value === "edit";
      const labelAsli = isEdit ? "Simpan Perubahan" : "Tambah Sparepart";
      btnSubmitModal.disabled = true;
      btnSubmitModal.textContent = "Menyimpan...";

      try {
        const formData = new FormData(formCrud);
        const response = await fetch(ENDPOINT_URL, {
          method: "POST",
          body: formData,
        });
        const result = await response.json();

        if (Array.isArray(result.tipe_list)) {
          daftarTipe = result.tipe_list;
        }

        if (!response.ok || !result.success) {
          modalFormError.textContent = result.message || "Gagal menyimpan data sparepart.";
          modalFormError.classList.remove("hidden");
          return;
        }

        const itemBaru = result.item;
        const rowBaru = buildRowElement(itemBaru);
        const entryBaru = {
          item: itemBaru,
          row: rowBaru,
          search: `${itemBaru.nama} ${itemBaru.tipe || ""}`.toLocaleLowerCase("id-ID"),
          status: itemBaru.status,
        };

        if (isEdit) {
          const idx = entries.findIndex(e => Number(e.item.id) === Number(itemBaru.id));
          if (idx !== -1) {
            entries[idx] = entryBaru;
          } else {
            entries.push(entryBaru);
          }
        } else {
          entries.push(entryBaru);
        }

        syncMasterOrderAndCounts();
        render();
        tutupModalForm();
        showFlash("success", result.message);
      } catch (err) {
        modalFormError.textContent = "Koneksi bermasalah saat menyimpan sparepart. Coba lagi.";
        modalFormError.classList.remove("hidden");
      } finally {
        btnSubmitModal.disabled = false;
        btnSubmitModal.textContent = labelAsli;
      }
    });

    // Submit AJAX Hapus
    formHapus?.addEventListener("submit", async event => {
      event.preventDefault();
      btnKonfirmasiHapus.disabled = true;
      btnKonfirmasiHapus.textContent = "Menghapus...";

      try {
        const formData = new FormData(formHapus);
        const response = await fetch(ENDPOINT_URL, {
          method: "POST",
          body: formData,
        });
        const result = await response.json();

        if (!response.ok || !result.success) {
          tutupModalHapus();
          showFlash("error", result.message || "Gagal menghapus sparepart.");
          return;
        }

        const deletedId = Number(result.id);
        entries = entries.filter(e => Number(e.item.id) !== deletedId);

        syncMasterOrderAndCounts();
        render();
        tutupModalHapus();
        showFlash("success", result.message);
      } catch (err) {
        tutupModalHapus();
        showFlash("error", "Koneksi bermasalah saat menghapus sparepart. Coba lagi.");
      } finally {
        btnKonfirmasiHapus.disabled = false;
        btnKonfirmasiHapus.textContent = "Ya, Hapus";
      }
    });
  });
</script>

<?php
require_once __DIR__ . '/../includes/footer.php';
?>