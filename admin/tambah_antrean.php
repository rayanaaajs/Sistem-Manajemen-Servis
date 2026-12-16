<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/antrean_rules.php';
if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'admin') {
  http_response_code(403);
  exit('Akses ditolak.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  sipVerifyCsrf();
  foreach ($_POST as $value) if (!is_string($value)) {
    http_response_code(400);
    exit('Format input tidak valid.');
  }
}
$formError = '';
$oldInput = [];

// ADM-067: pertahankan token yang sama bila POST gagal atau perlu diulang.
$idempotencyToken = $_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['ajax_action'])
  ? sipPost('idempotency_key')
  : sipIdempotencyKey();

// Validasi ringkasan checklist yang disimpan pada kolom catatan_cek_fisik.
function validasiCatatanAwal(string $catatan): void
{
  if (preg_match('//u', $catatan) !== 1 || str_contains($catatan, "\0") || preg_match_all('/./us', $catatan) > 255) {
    throw new DomainException('Catatan awal maksimal 255 karakter dan harus berupa teks yang valid.');
  }
  $komponen = ['Casing', 'Mur / Baut', 'Baterai', 'Port', 'Engsel', 'Keyboard', 'Layar', 'Charger / Adaptor', 'Touchpad', 'Storage', 'Speaker', 'WiFi', 'Segel'];
  $terisi = [];
  foreach (preg_split('/\r\n|\r|\n/', $catatan) as $baris) {
    if (!preg_match('/^(Baik|Cacat|Tidak Berlaku): (.+)$/u', $baris, $m)) continue;
    $items = explode(', ', $m[2]);
    // Catatan bebas yang kebetulan berawalan label tetap dipertahankan.
    if (array_diff($items, $komponen)) continue;
    foreach ($items as $item) {
      if (isset($terisi[$item])) throw new DomainException('Setiap komponen checklist hanya boleh memiliki satu kondisi.');
      $terisi[$item] = true;
    }
  }
  if (count($terisi) !== count($komponen)) {
    throw new DomainException('Catatan awal wajib diisi. Lengkapi 13 kondisi fisik (Baik, Cacat, atau Tidak Berlaku).');
  }
}

function oldAntrean(string $field): string
{
  global $oldInput;
  return $oldInput[$field] ?? '';
}

function oldAntreanHtml(string $field): string
{
  return htmlspecialchars(oldAntrean($field), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function jsAlertRedirect($pesan, $tujuan)
{
  $flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE;
  echo '<script>alert(' . json_encode((string)$pesan, $flags) . '); window.location.href=' . json_encode($tujuan, $flags) . ';</script>';
  exit;
}

// ==============================================================================
// 1. ENDPOINT AJAX: SIMPAN PELANGGAN BARU DARI MODAL KONFIRMASI (TANPA RELOAD)
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax_action'] ?? '') === 'tambah_pelanggan') {
  header('Content-Type: application/json; charset=utf-8');

  $nama_pelanggan = trim($_POST['nama_pelanggan'] ?? '');
  $no_hp          = trim($_POST['no_hp'] ?? '');
  $alamat         = trim($_POST['alamat'] ?? '');

  if ($nama_pelanggan === '' || $no_hp === '' || $alamat === '') {
    echo json_encode([
      'success' => false,
      'message' => 'Nama pelanggan, nomor WhatsApp, dan alamat wajib diisi!'
    ]);
    exit;
  }

  try {
    $no_hp = sipPhone($no_hp);
    if (sipLength($nama_pelanggan) < 2) throw new DomainException('Nama pelanggan minimal 2 karakter.');
    $pdo->beginTransaction();
    sipLock($pdo);
    $cekStmt = $pdo->prepare("
            SELECT id_pelanggan, nama_pelanggan, no_hp, alamat 
            FROM pelanggan 
            WHERE LOWER(TRIM(nama_pelanggan)) = LOWER(:nama)
               AND TRIM(no_hp) = :no_hp
            LIMIT 1
        ");
    $cekStmt->execute([
      'nama'  => $nama_pelanggan,
      'no_hp' => $no_hp
    ]);
    $existing = $cekStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
      $pdo->commit();
      echo json_encode([
        'success'        => true,
        'message'        => 'Data pelanggan sudah terdaftar atas nama ' . $existing['nama_pelanggan'] . '.',
        'id_pelanggan'   => (int)$existing['id_pelanggan'],
        'nama_pelanggan' => $existing['nama_pelanggan'],
        'no_hp'          => $existing['no_hp'],
        'alamat'         => $existing['alamat']
      ]);
      exit;
    }

    $insertStmt = $pdo->prepare("
            INSERT INTO pelanggan (nama_pelanggan, no_hp, alamat)
            VALUES (:nama, :no_hp, :alamat)
            RETURNING id_pelanggan
        ");
    $insertStmt->execute([
      'nama'   => $nama_pelanggan,
      'no_hp'  => $no_hp,
      'alamat' => $alamat
    ]);
    $newId = $insertStmt->fetchColumn();
    $pdo->commit();

    echo json_encode([
      'success'        => true,
      'message'        => 'Data pelanggan baru berhasil disimpan!',
      'id_pelanggan'   => (int)$newId,
      'nama_pelanggan' => $nama_pelanggan,
      'no_hp'          => $no_hp,
      'alamat'         => $alamat
    ]);
    exit;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[tambah_antrean.php - AJAX] ' . $e->getMessage());
    echo json_encode([
      'success' => false,
      'message' => $e instanceof DomainException ? $e->getMessage() : 'Gagal menyimpan pelanggan.'
    ]);
    exit;
  }
}

// ==============================================================================
// 2. PROSES SIMPAN ANTREAN SERVIS BARU KE DATABASE
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['ajax_action'])) {
  $id_pelanggan       = trim($_POST['id_pelanggan'] ?? '');
  $nama_pelanggan     = trim($_POST['pelanggan'] ?? '');
  $no_hp              = trim($_POST['nomor'] ?? '');
  $alamat             = trim($_POST['alamat'] ?? '');

  $jenis_barang       = trim($_POST['jenis_barang'] ?? '');
  $merek_spesifikasi  = trim($_POST['merek_spesifikasi'] ?? '');
  $kelengkapan        = trim($_POST['kelengkapan'] ?? '');
  $kondisi_unit       = trim($_POST['kondisi_unit'] ?? '');
  $password_perangkat = trim($_POST['password_perangkat'] ?? '');

  $keluhan            = trim($_POST['keluhan'] ?? '');
  $catatan_awal       = trim($_POST['catatan_awal'] ?? '');
  $id_karyawan        = (int)($_POST['id_karyawan'] ?? 0);
  $jenis_layanan      = trim($_POST['jenis_layanan'] ?? '');
  $persetujuan_raw    = trim($_POST['persetujuan_bongkar'] ?? '');

  try {
    if (!sipValidIdempotencyKey($idempotencyToken)) {
      throw new DomainException('Token formulir tidak valid. Muat ulang halaman.');
    }
    $idAdmin = (int)($_SESSION['user_id'] ?? 0);
    if ($idAdmin <= 0) throw new DomainException('Sesi Admin tidak valid.');

    // Simpan hash token, bukan token mentah; cek replay sebelum validasi bisnis.
    $idempotencyKey = hash('sha256', $idempotencyToken);
    $requestHash = sipAntreanRequestHash($idempotencyToken);
    $pdo->beginTransaction();
    sipLock($pdo);
    $existingNota = sipReservasiAntrean($pdo, $idempotencyKey, $idAdmin, $requestHash);
    if ($existingNota !== null) {
      $pdo->commit();
      jsAlertRedirect('Antrean sudah tersimpan! Nomor Nota: ' . $existingNota, '/admin/antrean');
    }

    if ($nama_pelanggan === '' || $no_hp === '' || $alamat === '') {
      throw new DomainException('Data pelanggan (Nama, Nomor WA, Alamat) wajib diisi!');
    }
    if ($jenis_barang === '' || $merek_spesifikasi === '' || $kondisi_unit === '') {
      throw new DomainException('Jenis barang, merek & spesifikasi, serta kondisi awal unit wajib diisi!');
    }
    if ($keluhan === '' || $id_karyawan <= 0 || $jenis_layanan === '' || $persetujuan_raw === '') {
      throw new DomainException('Lengkapi keluhan, teknisi aktif, jenis layanan, dan persetujuan bongkar!');
    }

    validasiCatatanAwal($catatan_awal);

    // Nilai default sesuai check constraint servis_persetujuan_barang_check ('Ya' / 'Tidak')
    $persetujuan_bongkar = ($persetujuan_raw === 'tidak_setuju') ? 'Tidak' : 'Ya';
    $jenis_layanan_clean = ($jenis_layanan === 'Express') ? 'Express' : 'Reguler';

    if (sipLength($jenis_barang) > 30 || sipLength($kelengkapan) > 255 || sipLength($keluhan) > 255 || sipLength($catatan_awal) > 255) throw new DomainException('Jenis barang maksimal 30 karakter; kelengkapan, keluhan dan catatan fisik maksimal 255 karakter.');
    $no_hp = sipPhone($no_hp);
    if (sipLength($nama_pelanggan) < 2 || !in_array($kondisi_unit, ['Hidup', 'Mati', 'Blank'], true) || !in_array($jenis_layanan, ['Reguler', 'Express'], true) || !in_array($persetujuan_raw, ['setuju', 'tidak_setuju'], true)) throw new DomainException('Data antrean tidak valid.');
    $biaya_urgent = $jenis_layanan_clean === 'Express' ? sipBiayaExpress(sipPost('biaya_urgent')) : 0;
    $tglEstimasi = sipTanggal(sipPost('tgl_estimasi'));
    if ($tglEstimasi < (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d')) {
      throw new DomainException('Tanggal estimasi tidak boleh sebelum tanggal masuk servis.');
    }
    if ($id_pelanggan !== '' && !preg_match('/^[0-9]+$/D', $id_pelanggan)) throw new DomainException('ID pelanggan tidak valid.');
    if (!preg_match('/^[1-9][0-9]*$/D', sipPost('id_karyawan'))) throw new DomainException('ID teknisi tidak valid.');
    // Baca definisi check constraint servis_persetujuan_barang_check agar 100% cocok dengan kapitalisasi di Supabase
    $stmtCheck = $pdo->query("
            SELECT pg_get_constraintdef(oid) 
            FROM pg_constraint 
            WHERE conname = 'servis_persetujuan_barang_check' 
            LIMIT 1
        ");
    $checkDef = (string)$stmtCheck->fetchColumn();
    if ($checkDef !== '' && preg_match_all("/'([^']+)'/", $checkDef, $matches) && !empty($matches[1])) {
      $allowedVals = $matches[1];
      if ($persetujuan_raw === 'tidak_setuju') {
        foreach ($allowedVals as $val) {
          if (stripos($val, 'tidak') !== false || stripos($val, 'tolak') !== false || strtolower($val) === 'no') {
            $persetujuan_bongkar = $val;
            break;
          }
        }
      } else {
        foreach ($allowedVals as $val) {
          if (stripos($val, 'tidak') === false && stripos($val, 'tolak') === false && strtolower($val) !== 'no') {
            $persetujuan_bongkar = $val;
            break;
          }
        }
      }
    }

    sipTeknisi($pdo, $id_karyawan);

    if ($id_pelanggan === '' || (int)$id_pelanggan <= 0) {
      $cekPel = $pdo->prepare("
                SELECT id_pelanggan FROM pelanggan 
                WHERE LOWER(TRIM(nama_pelanggan)) = LOWER(:nama) AND TRIM(no_hp) = :no_hp 
                LIMIT 1
            ");
      $cekPel->execute([
        'nama'  => $nama_pelanggan,
        'no_hp' => $no_hp
      ]);
      $foundId = $cekPel->fetchColumn();

      if ($foundId) {
        $id_pelanggan = (int)$foundId;
      } else {
        $insPel = $pdo->prepare("
                    INSERT INTO pelanggan (nama_pelanggan, no_hp, alamat)
                    VALUES (:nama, :no_hp, :alamat)
                    RETURNING id_pelanggan
                ");
        $insPel->execute([
          'nama'   => $nama_pelanggan,
          'no_hp'  => $no_hp,
          'alamat' => $alamat
        ]);
        $id_pelanggan = (int)$insPel->fetchColumn();
      }
    } else {
      $id_pelanggan = (int)$id_pelanggan;
      $check = $pdo->prepare('SELECT nama_pelanggan,no_hp,alamat FROM pelanggan WHERE id_pelanggan=:id FOR SHARE');
      $check->execute(['id' => $id_pelanggan]);
      $pel = $check->fetch(PDO::FETCH_ASSOC);
      if (!$pel || strcasecmp(trim($pel['nama_pelanggan']), $nama_pelanggan) !== 0 || sipPhone($pel['no_hp']) !== $no_hp || trim($pel['alamat']) !== $alamat) throw new DomainException('Data pelanggan tidak sesuai pilihan. Pilih kembali pelanggan.');
    }

    // Generate Nomor Nota Permanen: SC-0001, SC-0002, dst.
    $nextNumber = (int)$pdo->query("SELECT nextval('public.sipasti_no_nota_seq')")->fetchColumn();
    $no_nota = 'SC-' . str_pad((string)$nextNumber, 4, '0', STR_PAD_LEFT);

    // Waktu masuk dibuat oleh server saat nota disimpan, bukan dari input Admin.
    $waktuMasuk = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
    $tanggal_masuk = $waktuMasuk->format('Y-m-d H:i:s');
    // Periksa ulang tanggal aktual saat menyimpan (termasuk jika hari berganti).
    if ($tglEstimasi < $waktuMasuk->format('Y-m-d')) {
      throw new DomainException('Tanggal estimasi tidak boleh sebelum tanggal masuk servis.');
    }
    $estimasi_pengambilan = $tglEstimasi . ' ' . $waktuMasuk->format('H:i:s');

    $biaya_jasa   = 0;
    $status_awal  = 'Menunggu';

    // 1. Insert ke tabel servis
    $stmtServis = $pdo->prepare("
            INSERT INTO servis (
                no_nota,
                tanggal_masuk,
                jenis_barang,
                merek_dan_spesifikasi,
                kelengkapan_barang,
                kondisi_awal_unit,
                password_perangkat,
                keluhan_kerusakan,
                catatan_cek_fisik,
                persetujuan_bongkar,
                biaya_jasa,
                status_pengerjaan,
                id_pelanggan,
                id_karyawan,
                estimasi_pengambilan,
                jenis_layanan,
                biaya_urgent
            ) VALUES (
                :no_nota,
                :tanggal_masuk,
                :jenis_barang,
                :merek_spesifikasi,
                :kelengkapan,
                :kondisi_unit,
                :password_perangkat,
                :keluhan,
                :catatan_cek_fisik,
                :persetujuan_bongkar,
                :biaya_jasa,
                :status_pengerjaan,
                :id_pelanggan,
                :id_karyawan,
                :estimasi_pengambilan,
                :jenis_layanan,
                :biaya_urgent
            )
        ");
    $stmtServis->execute([
      'no_nota'              => $no_nota,
      'tanggal_masuk'        => $tanggal_masuk,
      'jenis_barang'         => $jenis_barang,
      'merek_spesifikasi'    => $merek_spesifikasi,
      'kelengkapan'          => $kelengkapan,
      'kondisi_unit'         => $kondisi_unit,
      'password_perangkat'   => $password_perangkat,
      'keluhan'              => $keluhan,
      'catatan_cek_fisik'    => $catatan_awal,
      'persetujuan_bongkar'  => $persetujuan_bongkar,
      'biaya_jasa'           => $biaya_jasa,
      'status_pengerjaan'    => $status_awal,
      'id_pelanggan'         => $id_pelanggan,
      'id_karyawan'          => $id_karyawan,
      'estimasi_pengambilan' => $estimasi_pengambilan,
      'jenis_layanan'        => $jenis_layanan_clean,
      'biaya_urgent'         => $biaya_urgent
    ]);

    // 2. Insert ke tabel validasi
    $stmtValidasi = $pdo->prepare("
            INSERT INTO validasi (no_nota, status_pembayaran, status_pengambilan)
            VALUES (:no_nota, 'Belum Dibayar', 'Belum Diambil')
        ");
    $stmtValidasi->execute(['no_nota' => $no_nota]);

    // 3. Insert riwayat pertama ke tabel tracking_servis
    $stmtTracking = $pdo->prepare("
            INSERT INTO tracking_servis (no_nota, keterangan, waktu_update, status_pengerjaan, id_karyawan)
            VALUES (:no_nota, :keterangan, :waktu_update, :status_pengerjaan, :id_karyawan)
        ");
    $stmtTracking->execute([
      'no_nota'           => $no_nota,
      'keterangan'        => 'Unit diterima oleh admin dan masuk antrean servis (' . $jenis_layanan_clean . ').',
      'waktu_update'      => $tanggal_masuk,
      'status_pengerjaan' => $status_awal,
      'id_karyawan'       => (int)$_SESSION['user_id']
    ]);

    // ADM-067: relasi key dan nota harus tersimpan secara atomik.
    sipSelesaikanAntrean($pdo, $idempotencyKey, $no_nota);
    $pdo->commit();

    jsAlertRedirect('Antrean berhasil ditambahkan! Nomor Nota: ' . $no_nota, '/admin/antrean');
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    error_log('[tambah_antrean.php - INSERT] ' . $e->getMessage());
    $formError = $e instanceof DomainException ? $e->getMessage() : 'Gagal menyimpan antrean. Silakan coba lagi.';
    // Nilai hanya digunakan pada respons ini, tidak disimpan ke session/localStorage.
    foreach (
      [
        'id_pelanggan',
        'pelanggan',
        'nomor',
        'alamat',
        'jenis_barang',
        'merek_spesifikasi',
        'kelengkapan',
        'kondisi_unit',
        'password_perangkat',
        'keluhan',
        'catatan_awal',
        'id_karyawan',
        'jenis_layanan',
        'biaya_urgent',
        'tgl_estimasi',
        'persetujuan_bongkar'
      ] as $field
    ) {
      $oldInput[$field] = $_POST[$field] ?? '';
    }
    http_response_code($e instanceof DomainException ? 422 : 500);
  }
}

// ==============================================================================
// 3. AMBIL DATA PELANGGAN & TEKNISI AKTIF DARI DATABASE
// ==============================================================================
$pelanggan_list = [];
$teknisi_aktif_list = [];

try {
  $stmtPel = $pdo->query("SELECT id_pelanggan, nama_pelanggan, no_hp, alamat FROM pelanggan ORDER BY nama_pelanggan ASC");
  $pelanggan_list = $stmtPel->fetchAll(PDO::FETCH_ASSOC);

  $stmtTek = $pdo->query("
        SELECT k.id_karyawan, k.nama_karyawan,
               CASE WHEN LOWER(k.peran) = 'teknisi' AND LOWER(COALESCE(k.status, 'aktif')) = 'aktif' THEN 1 ELSE 0 END AS aktif,
               COALESCE(b.aktif_total, 0) AS aktif_total,
               COALESCE(b.sedang_dikerjakan, 0) AS sedang_dikerjakan,
               COALESCE(b.express_siap, 0) AS express_siap
        FROM karyawan k
        LEFT JOIN (
            SELECT s.id_karyawan,
                   COUNT(*) FILTER (WHERE s.status_pengerjaan NOT IN ('Selesai', 'Dibatalkan')) AS aktif_total,
                   COUNT(*) FILTER (WHERE s.status_pengerjaan = 'Dikerjakan') AS sedang_dikerjakan,
                   COUNT(*) FILTER (WHERE s.jenis_layanan = 'Express' AND (
                       s.status_pengerjaan IN ('Menunggu', 'Diterima', 'Dikerjakan')
                       OR (s.status_pengerjaan = 'Menunggu Persetujuan' AND s.persetujuan_pelanggan IN ('Ya', 'Tidak'))
                   )) AS express_siap
            FROM servis s
            WHERE s.id_karyawan IS NOT NULL
            GROUP BY s.id_karyawan
        ) b ON b.id_karyawan = k.id_karyawan
        WHERE LOWER(k.peran) = 'teknisi' AND LOWER(COALESCE(k.status, 'aktif')) = 'aktif'
        ORDER BY aktif DESC, sedang_dikerjakan ASC, express_siap ASC, aktif_total ASC, k.nama_karyawan ASC, k.id_karyawan ASC
    ");
  $teknisi_aktif_list = $stmtTek->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
  error_log('[tambah_antrean.php - SELECT] ' . $e->getMessage());
  $msgLoad = json_encode('Gagal memuat data referensi.', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
  echo "<script>alert($msgLoad);</script>";
}

$waktuForm = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
$tglMasukForm = $waktuForm->format('Y-m-d');
$tglEstimasiForm = array_key_exists('tgl_estimasi', $oldInput)
  ? oldAntrean('tgl_estimasi')
  : $waktuForm->modify('+3 days')->format('Y-m-d');

$page_title = 'Tambah Antrean';
$active_menu = 'antrean';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/helpers.php';
?>

<style>
  #passwordPerangkat::-ms-reveal,
  #passwordPerangkat::-ms-clear {
    display: none;
  }
</style>

<?php if ($formError !== ''): ?>
  <div role="alert" class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium text-danger-dark">
    <?= e($formError) ?> Data yang sudah diisi tetap tersedia. Periksa kembali input yang perlu diperbaiki.
  </div>
<?php endif; ?>

<!-- FORM 3 KOLOM -->
<form
  action="/admin/tambah-antrean"
  method="POST"
  autocomplete="off"
  id="formTambahAntrean"
  class="grid grid-cols-1 lg:grid-cols-3 gap-4 items-stretch">
  <input type="hidden" name="csrf_admin_antrean" value="<?= e(sipCsrf()) ?>">
  <input type="hidden" name="idempotency_key" value="<?= e($idempotencyToken) ?>">
  <input type="text" name="fake_user" style="display:none" tabindex="-1" autocomplete="username" />
  <input type="password" name="fake_pass" style="display:none" tabindex="-1" autocomplete="new-password" />

  <!-- KOLOM 1: DATA PELANGGAN -->
  <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60 flex flex-col justify-between">
    <div>
      <div class="flex items-center justify-between gap-2 mb-6">
        <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight">
          Data Pelanggan
        </h2>
        <span id="badgePelangganTerdaftar" class="hidden px-3 py-1 rounded-full bg-success-light text-success-dark text-[11px] font-semibold">
          Pelanggan Terdaftar
        </span>
      </div>

      <input type="hidden" name="id_pelanggan" id="idPelangganInput" value="<?= oldAntreanHtml('id_pelanggan') ?>" />

      <div class="space-y-5 lg:space-y-6">
        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Pelanggan</label>
          <input
            type="text"
            name="pelanggan"
            id="inputNamaPelanggan"
            value="<?= oldAntreanHtml('pelanggan') ?>"
            autocomplete="off"
            required
            placeholder="Masukkan nama pelanggan"
            class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Nomor</label>
          <input
            type="tel"
            name="nomor"
            id="inputNomorPelanggan"
            value="<?= oldAntreanHtml('nomor') ?>"
            autocomplete="off"
            required
            placeholder="Masukkan Nomor Whatsapp"
            class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
        </div>

        <div id="saranPelanggan" hidden class="rounded-2xl border border-white-active bg-white-light-hover max-h-48 overflow-y-auto" aria-label="Saran pelanggan"></div>
        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Alamat</label>
          <input
            type="text"
            name="alamat"
            id="inputAlamatPelanggan"
            value="<?= oldAntreanHtml('alamat') ?>"
            autocomplete="off"
            required
            placeholder="Masukkan Alamat Pelanggan"
            class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
        </div>
      </div>
    </div>

    <div id="wrapperBtnTambahPelanggan" class="hidden mt-10 pt-4 flex flex-col items-center gap-2">
      <button
        type="button"
        id="btnBukaModalPelanggan"
        class="w-full sm:w-auto px-10 py-3.5 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer">
        Tambah Pelanggan
      </button>
    </div>
  </div>

  <!-- KOLOM 2: DATA PERANGKAT -->
  <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60 flex flex-col justify-between">
    <div>
      <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight mb-6">
        Data Perangkat
      </h2>

      <div class="space-y-5 lg:space-y-6">
        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Jenis Barang</label>
          <select id="pilihanJenisBarang" hidden aria-label="Pilih jenis barang" class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
            <option value="">Pilih jenis barang</option>
            <option value="CPU / PC">CPU / PC</option>
            <option value="Toner">Toner</option>
            <option value="Laptop">Laptop</option>
            <option value="Printer">Printer</option>
            <option value="Proyektor">Proyektor</option>
            <option value="__lainnya">Lainnya</option>
          </select>
          <input
            type="text" maxlength="30"
            name="jenis_barang"
            value="<?= oldAntreanHtml('jenis_barang') ?>"
            autocomplete="off"
            required
            placeholder="Masukkan jenis barang"
            class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Merek dan Spesifikasi</label>
          <input
            type="text"
            name="merek_spesifikasi"
            value="<?= oldAntreanHtml('merek_spesifikasi') ?>"
            autocomplete="off"
            required
            placeholder="Masukkan merek dan spesifikasi"
            class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Kelengkapan</label>
          <div id="pilihanKelengkapan" hidden class="flex flex-wrap gap-2 mb-2" aria-label="Pilihan kelengkapan">
            <button type="button" data-kelengkapan="Charger" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Charger</button><button type="button" data-kelengkapan="Tas" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Tas</button><button type="button" data-kelengkapan="Box" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Box</button><button type="button" data-kelengkapan="Kabel Power" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Kabel Power</button><button type="button" data-kelengkapan="Mouse" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Mouse</button>
          </div>
          <input
            type="text" maxlength="255"
            name="kelengkapan"
            value="<?= oldAntreanHtml('kelengkapan') ?>"
            autocomplete="off"
            placeholder="Masukkan kelengkapan barang"
            class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Kondisi Awal Unit</label>
          <div class="grid grid-cols-3 gap-2.5" id="groupKondisiUnit">
            <button
              type="button"
              data-val="Hidup"
              class="kondisi-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer">
              Hidup
            </button>
            <button
              type="button"
              data-val="Mati"
              class="kondisi-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer">
              Mati
            </button>
            <button
              type="button"
              data-val="Blank"
              class="kondisi-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer">
              Blank
            </button>
          </div>
          <input
            type="hidden"
            name="kondisi_unit"
            id="inputKondisiUnit"
            value="<?= oldAntreanHtml('kondisi_unit') ?>" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Password Perangkat</label>
          <div class="relative">
            <input
              type="password"
              id="passwordPerangkat"
              name="password_perangkat"
              value="<?= oldAntreanHtml('password_perangkat') ?>"
              autocomplete="new-password"
              placeholder="Masukkan password perangkat (opsional)"
              class="w-full pl-4 pr-12 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
            <button
              type="button"
              id="togglePasswordPerangkatBtn"
              aria-label="Lihat atau sembunyikan password"
              style="position: absolute; top: 0; right: 0; bottom: 0; z-index: 20;"
              class="px-4 flex items-center justify-center text-gray-500 hover:text-blue-darker transition cursor-pointer">
              <svg id="iconEyeOpen" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
              <svg id="iconEyeClosed" class="w-5 h-5 hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21" />
              </svg>
            </button>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- KOLOM 3: KELUHAN DAN PENANGANAN -->
  <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60 flex flex-col justify-between">
    <div class="space-y-5 lg:space-y-6">
      <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight mb-6">
        Keluhan dan Penanganan
      </h2>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Keluhan Kerusakan</label>

        <textarea
          rows="3" maxlength="255"
          name="keluhan"
          autocomplete="off"
          required
          placeholder="Masukkan keluhan kerusakan"
          class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition"><?= oldAntreanHtml('keluhan') ?></textarea>
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Catatan Awal <span class="text-danger">*</span></label>
        <button type="button" id="bukaCekFisik" hidden aria-haspopup="dialog" aria-controls="cekFisikCepat" class="w-full flex items-center justify-between gap-2 rounded-2xl border border-white-active bg-white-light-hover px-4 py-3.5 mb-2 text-sm text-blue-darker hover:border-tosca-dark transition cursor-pointer">
          <span class="inline-flex items-center gap-2 font-semibold">
            <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <rect x="5" y="4" width="14" height="17" rx="2" />
              <path d="M9 4V2h6v2M8 12l2 2 5-5M8 17h8" />
            </svg>
            Checklist kondisi fisik
          </span>
          <span id="jumlahCekFisik" class="text-xs font-normal text-gray-500"></span>
        </button>
        <dialog id="cekFisikCepat" aria-labelledby="judulCekFisik" class="rounded-3xl border border-white-hover bg-white-light text-blue-darker shadow-2xl">
          <div class="shrink-0 px-6 pt-6 pb-4 border-b border-white-hover">
            <div class="flex items-center justify-between gap-3">
              <h3 id="judulCekFisik" class="text-lg font-bold text-blue-darker">Checklist Kondisi Fisik</h3>
              <button type="button" id="tutupCekFisik" aria-label="Tutup checklist" class="rounded-full p-2 text-gray-500 hover:text-blue-darker cursor-pointer" autofocus>
                <svg class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path d="m6 6 12 12M18 6 6 18" />
                </svg>
              </button>
            </div>
            <p class="mt-1 text-xs text-gray-500">Isi semua 13 komponen. Pilih Tidak Berlaku jika komponen tidak terdapat pada perangkat.</p>
          </div>
          <div class="cek-fisik-body px-6 py-4">
            <div class="cek-fisik-grid">
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Casing</span><select data-cek="Casing" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Casing">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Mur / Baut</span><select data-cek="Mur / Baut" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Mur / Baut">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Baterai</span><select data-cek="Baterai" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Baterai">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Port</span><select data-cek="Port" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Port">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Engsel</span><select data-cek="Engsel" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Engsel">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Keyboard</span><select data-cek="Keyboard" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Keyboard">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Layar</span><select data-cek="Layar" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Layar">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Charger / Adaptor</span><select data-cek="Charger / Adaptor" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Charger / Adaptor">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Touchpad</span><select data-cek="Touchpad" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Touchpad">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Storage</span><select data-cek="Storage" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Storage">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Speaker</span><select data-cek="Speaker" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Speaker">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>WiFi</span><select data-cek="WiFi" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi WiFi">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Segel</span><select data-cek="Segel" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker" aria-label="Kondisi Segel">
                  <option value="">Belum dicek</option>
                  <option value="B">Baik</option>
                  <option value="C">Cacat</option>
                  <option value="N">Tidak Berlaku</option>
                </select></label>
              <label class="flex items-center justify-between gap-2 text-xs text-blue-darker"><span>Pernah dibongkar</span><select id="cekPernahBongkar" class="rounded-xl border border-white-active bg-white-light px-2 py-2 text-xs text-blue-darker">
                  <option value="">Belum dicek</option>
                  <option value="Ya">Ya</option>
                  <option value="Tidak">Tidak</option>
                </select></label>
            </div>
            <label for="catatanTambahanCek" class="block mt-4 mb-2 text-sm font-bold text-blue-darker">Catatan tambahan</label>
            <textarea id="catatanTambahanCek" rows="2" maxlength="255" placeholder="Kondisi lainnya (opsional)" class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light-hover text-sm text-blue-darker focus:outline-none focus:border-tosca-dark"></textarea>
          </div>
          <div class="shrink-0 px-6 py-4 border-t border-white-hover">
            <p id="cekFisikPesan" role="status" aria-live="polite" class="mb-2 text-xs text-danger-dark" hidden></p>
            <div class="flex items-center justify-between gap-3 flex-wrap">
              <span id="cekFisikPanjang" class="text-xs text-gray-500"></span>
              <div class="flex items-center gap-2">
                <button type="button" id="batalCekFisik" class="rounded-full border border-tosca-dark px-5 py-2.5 text-xs font-semibold text-tosca-dark cursor-pointer">Batal</button>
                <button type="button" id="simpanCekFisik" class="rounded-full bg-tosca-dark px-5 py-2.5 text-xs font-semibold text-white-light hover:bg-tosca-dark-hover transition cursor-pointer">Terapkan</button>
              </div>
            </div>
          </div>
        </dialog>
        <textarea
          rows="3" maxlength="255"
          name="catatan_awal"
          required
          autocomplete="off"
          placeholder="Kondisi barang sebelum di servis"
          class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition"><?= oldAntreanHtml('catatan_awal') ?></textarea>
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Pilih Teknisi Aktif</label>
        <div class="relative">
          <select
            name="id_karyawan"
            id="selectTeknisiAktif"
            required
            class="w-full pl-9 pr-8 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker appearance-none focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition cursor-pointer">
            <option value="" <?= oldAntrean('id_karyawan') === '' ? 'selected' : '' ?>>Pilih Teknisi</option>
            <?php foreach ($teknisi_aktif_list as $idxTek => $tek): ?>
              <option value="<?= (int)$tek['id_karyawan'] ?>" data-nama="<?= htmlspecialchars($tek['nama_karyawan']) ?>" <?= oldAntrean('id_karyawan') === (string) $tek['id_karyawan'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($tek['nama_karyawan']) ?> (<?= (int)$tek['aktif_total'] ?> aktif, <?= (int)$tek['express_siap'] ?> Express, <?= (int)$tek['sedang_dikerjakan'] ?> dikerjakan)<?= $idxTek === 0 && (int)$tek['aktif'] === 1 ? ' - Rekomendasi' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
          <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
            <div
              id="teknisiAvatarInitial"
              class="w-5 h-5 rounded-full bg-orange-light-active text-orange text-[9px] font-bold flex items-center justify-center uppercase">
              ?
            </div>
          </div>
          <div class="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-white-dark-hover">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
            </svg>
          </div>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Servis Masuk</label>
          <input
            type="date"
            value="<?= e($tglMasukForm) ?>"
            readonly
            tabindex="-1"
            class="w-full px-4 py-3 rounded-2xl border border-white-hover bg-white-light-hover text-sm font-medium text-white-dark-hover cursor-not-allowed pointer-events-none" />
        </div>
        <div>
          <label for="inputTglEstimasi" class="block text-sm font-bold text-blue-darker mb-2">Estimasi Selesai</label>
          <input
            type="date"
            name="tgl_estimasi"
            id="inputTglEstimasi"
            value="<?= e($tglEstimasiForm) ?>"
            min="<?= e($tglMasukForm) ?>"
            required
            class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition cursor-pointer" />
        </div>
      </div>

      <div>
        <div class="flex items-center justify-between mb-2">
          <label class="block text-sm font-bold text-blue-darker">Jenis Layanan</label>
          <span id="infoBiayaLayanan" class="text-[11px] font-semibold text-white-dark-hover">
            Pilih layanan
          </span>
        </div>
        <div class="grid grid-cols-2 gap-3" id="groupLayanan">
          <button
            type="button"
            data-val="Reguler"
            class="layanan-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer">
            Reguler
          </button>
          <button
            type="button"
            data-val="Express"
            class="layanan-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer">
            Express
          </button>
        </div>
        <input
          type="hidden"
          name="jenis_layanan"
          id="inputJenisLayanan"
          value="<?= oldAntreanHtml('jenis_layanan') ?>" />
        <div id="wrapperBiayaExpress" class="mt-3" <?= oldAntrean('jenis_layanan') === 'Express' ? '' : 'hidden' ?>>
          <label for="inputBiayaExpress" class="block text-sm font-bold text-blue-darker mb-2">Biaya Layanan Express (Rp)</label>
          <input type="text" inputmode="numeric" pattern="[0-9]{1,10}"
            title="Biaya Express harus berupa angka bulat nonnegatif, maksimal 10 digit."
            name="biaya_urgent" id="inputBiayaExpress"
            value="<?= oldAntreanHtml('biaya_urgent') ?>" placeholder="Masukkan biaya Express"
            <?= oldAntrean('jenis_layanan') === 'Express' ? 'required' : 'disabled' ?>
            class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
          <p class="mt-1.5 text-xs text-white-dark-hover">Sesuai perangkat dan kesepakatan pelanggan.</p>
        </div>
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Persetujuan Bongkar</label>
        <div class="grid grid-cols-2 gap-3" id="groupPersetujuan">
          <label
            class="persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border border-white-active bg-white-light cursor-pointer hover:bg-white-hover transition select-none">
            <input
              type="radio"
              name="persetujuan_bongkar"
              value="setuju"
              <?= oldAntrean('persetujuan_bongkar') === 'setuju' ? 'checked' : '' ?>
              class="sr-only" />
            <div
              class="check-box-icon w-5 h-5 rounded-md border border-white-active bg-white-light flex items-center justify-center text-xs font-bold text-transparent transition">
              ✓
            </div>
            <span class="text-sm font-medium text-blue-darker">Setuju Dibongkar</span>
          </label>
          <label
            class="persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border border-white-active bg-white-light cursor-pointer hover:bg-white-hover transition select-none">
            <input
              type="radio"
              name="persetujuan_bongkar"
              value="tidak_setuju"
              <?= oldAntrean('persetujuan_bongkar') === 'tidak_setuju' ? 'checked' : '' ?>
              class="sr-only" />
            <div
              class="check-box-icon w-5 h-5 rounded-md border border-white-active bg-white-light flex items-center justify-center text-xs font-bold text-transparent transition">
              ✓
            </div>
            <span class="text-sm font-medium text-blue-darker">Tidak Setuju</span>
          </label>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-3">
        <div class="relative">
          <select
            disabled
            class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light-active text-sm font-medium text-white-darker appearance-none cursor-not-allowed">
            <option value="Belum Dibayar" selected>Belum Dibayar</option>
          </select>
        </div>

        <div class="relative">
          <select
            disabled
            class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light-active text-sm font-medium text-white-darker appearance-none cursor-not-allowed">
            <option value="Belum Diambil" selected>Belum Diambil</option>
          </select>
        </div>
      </div>
    </div>

    <div class="mt-10 pt-4 flex items-center justify-end gap-3.5">
      <a
        href="/admin/antrean"
        class="px-8 py-3 rounded-full border border-tosca-dark hover:bg-tosca-dark-hover text-tosca-dark hover:text-white-light text-sm font-semibold transition text-center cursor-pointer">
        Batal
      </a>
      <button
        type="submit"
        id="btnTambahAntrean"
        class="px-8 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer disabled:opacity-60 disabled:cursor-not-allowed">
        Tambah Antrean
      </button>
    </div>
  </div>
</form>

<!-- MODAL KONFIRMASI TAMBAH PELANGGAN -->
<div id="modalKonfirmasiPelanggan" style="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; z-index: 99999; background-color: rgba(0, 0, 0, 0.4); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem;">
  <div class="bg-white-light w-full max-w-md rounded-3xl p-6 sm:p-7 shadow-2xl border border-gray-200">
    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-orange-light mb-4">
      <svg class="h-7 w-7 text-orange" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z" />
      </svg>
    </div>

    <h3 class="text-xl font-bold text-blue-darker text-center mb-1.5">Konfirmasi Data Pelanggan</h3>
    <p class="text-xs text-white-dark-hover text-center mb-5 leading-relaxed">
      Pastikan data pelanggan berikut sudah benar sebelum disimpan.
    </p>

    <div class="rounded-2xl bg-white-light-active border border-white-hover p-4 space-y-2.5 text-xs mb-6">
      <div class="flex justify-between gap-3">
        <span class="text-white-dark-hover font-medium">Nama Pelanggan</span>
        <span id="previewNamaPelanggan" class="font-bold text-blue-darker text-right">-</span>
      </div>
      <div class="flex justify-between gap-3 border-t border-white-hover pt-2.5">
        <span class="text-white-dark-hover font-medium">Nomor WhatsApp</span>
        <span id="previewNomorPelanggan" class="font-bold text-blue-darker text-right">-</span>
      </div>
      <div class="flex justify-between gap-3 border-t border-white-hover pt-2.5">
        <span class="text-white-dark-hover font-medium shrink-0">Alamat</span>
        <span id="previewAlamatPelanggan" class="font-bold text-blue-darker text-right">-</span>
      </div>
    </div>

    <div class="flex items-center justify-center gap-3">
      <button
        type="button"
        id="btnBatalModalPelanggan"
        class="w-full rounded-full border border-gray-300 py-3 text-sm font-semibold text-blue-darker hover:bg-gray-50 transition cursor-pointer">
        Periksa Lagi
      </button>
      <button
        type="button"
        id="btnSimpanPelangganAjax"
        class="w-full rounded-full bg-orange hover:bg-orange-hover py-3 text-sm font-semibold text-white-light transition cursor-pointer">
        Ya, Simpan
      </button>
    </div>
  </div>
</div>

<!-- JAVASCRIPT INTERAKTIF -->
<script>
  document.addEventListener("DOMContentLoaded", function() {
    let daftarPelanggan = <?= json_encode($pelanggan_list, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE) ?>;

    const formTambah = document.getElementById("formTambahAntrean");
    const idPelangganInput = document.getElementById("idPelangganInput");
    const namaInput = document.getElementById("inputNamaPelanggan");
    const nomorInput = document.getElementById("inputNomorPelanggan");
    const alamatInput = document.getElementById("inputAlamatPelanggan");
    const badgeTerdaftar = document.getElementById("badgePelangganTerdaftar");
    const wrapperBtnPelanggan = document.getElementById("wrapperBtnTambahPelanggan");

    let isAutoFilled = daftarPelanggan.some(
      p => String(p.id_pelanggan) === idPelangganInput.value
    );
    badgeTerdaftar.classList.toggle("hidden", !isAutoFilled);

    // Validasi awal mengikuti aturan sipPhone() pada backend.
    function validasiNomor() {
      const nomor = nomorInput.value.replace(/[\s\-()+]/g, "");
      const valid = /^(08|62)[0-9]{8,13}$/.test(nomor);
      nomorInput.setCustomValidity(valid ? "" : "Nomor WhatsApp tidak valid. Gunakan awalan 08 atau 62 (10–15 digit angka).");
      return valid;
    }
    nomorInput.addEventListener("input", () => nomorInput.setCustomValidity(""));
    const btnTambahAntrean = document.getElementById("btnTambahAntrean");
    const teksTombolAwal = btnTambahAntrean.textContent.trim();
    let isSubmitting = false;

    function resetSubmitAntrean() {
      isSubmitting = false;
      btnTambahAntrean.disabled = false;
      btnTambahAntrean.textContent = teksTombolAwal;
      formTambah.removeAttribute("aria-busy");
    }

    formTambah.addEventListener("submit", (event) => {
      // Mencegah double submission.
      if (isSubmitting) {
        event.preventDefault();
        return;
      }

      // Pertahankan validasi nomor WhatsApp.
      if (!validasiNomor()) {
        event.preventDefault();
        nomorInput.reportValidity();
        nomorInput.focus();
        return;
      }
      if (event.defaultPrevented) return;

      isSubmitting = true;
      btnTambahAntrean.disabled = true;
      btnTambahAntrean.textContent = "Menyimpan...";
      formTambah.setAttribute("aria-busy", "true");
    });

    // Pulihkan tombol saat kembali melalui browser Back (bfcache).
    window.addEventListener("pageshow", (event) => {
      if (event.persisted) resetSubmitAntrean();
    });

    function updateTombolTambahPelanggan() {
      const nama = namaInput.value.trim();
      const nomor = nomorInput.value.trim();
      const alamat = alamatInput.value.trim();
      const sudahAdaDiDb = idPelangganInput.value !== "";

      if (!sudahAdaDiDb && nama !== "" && nomor !== "" && alamat !== "") {
        wrapperBtnPelanggan.classList.remove("hidden");
      } else {
        wrapperBtnPelanggan.classList.add("hidden");
      }
    }

    const hasilCari = document.getElementById('saranPelanggan');
    const normalNomor = value => String(value || '').replace(/\D/g, '').replace(/^0/, '62');

    function tampilSaran(input) {
      hasilCari.replaceChildren();
      const q = input.value.trim().toLowerCase();
      if (q.length < 2) {
        hasilCari.hidden = true;
        return;
      }
      const hasil = daftarPelanggan.filter(p => input === namaInput ?
        String(p.nama_pelanggan || '').toLowerCase().includes(q) :
        normalNomor(q).length >= 2 && normalNomor(p.no_hp).includes(normalNomor(q))).slice(0, 8);
      hasil.forEach(p => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'block w-full text-left px-4 py-3 text-xs text-blue-darker hover:bg-white-hover rounded-xl';
        btn.textContent = `${p.nama_pelanggan} · ${p.no_hp} · ${p.alamat || '-'}`;
        btn.addEventListener('click', () => {
          idPelangganInput.value = p.id_pelanggan;
          namaInput.value = p.nama_pelanggan || '';
          nomorInput.value = p.no_hp || '';
          nomorInput.setCustomValidity('');
          alamatInput.value = p.alamat || '';
          isAutoFilled = true;
          badgeTerdaftar.classList.remove('hidden');
          hasilCari.hidden = true;
          updateTombolTambahPelanggan();
        });
        hasilCari.append(btn);
      });
      hasilCari.hidden = hasil.length === 0;
    }
    [namaInput, nomorInput, alamatInput].forEach(input => {
      input.addEventListener('input', () => {
        idPelangganInput.value = '';
        isAutoFilled = false;
        badgeTerdaftar.classList.add('hidden');
        updateTombolTambahPelanggan();
        if (input === alamatInput) hasilCari.hidden = true;
        else tampilSaran(input);
      });
    });
    document.addEventListener('click', event => {
      if (!hasilCari.contains(event.target) && event.target !== namaInput && event.target !== nomorInput) hasilCari.hidden = true;
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') hasilCari.hidden = true;
    });
    updateTombolTambahPelanggan();

    const btnBukaModalPelanggan = document.getElementById("btnBukaModalPelanggan");
    const modalPelanggan = document.getElementById("modalKonfirmasiPelanggan");
    const btnBatalModalPelanggan = document.getElementById("btnBatalModalPelanggan");
    const btnSimpanPelangganAjax = document.getElementById("btnSimpanPelangganAjax");

    if (btnBukaModalPelanggan) {
      btnBukaModalPelanggan.addEventListener("click", function() {
        const nama = namaInput.value.trim();
        const nomor = nomorInput.value.trim();
        const alamat = alamatInput.value.trim();

        if (!nama || !nomor || !alamat) {
          alert("Isi Nama Pelanggan, Nomor WhatsApp, dan Alamat terlebih dahulu!");
          return;
        }

        if (!validasiNomor()) {
          nomorInput.reportValidity();
          nomorInput.focus();
          return;
        }

        document.getElementById("previewNamaPelanggan").textContent = nama;
        document.getElementById("previewNomorPelanggan").textContent = nomor;
        document.getElementById("previewAlamatPelanggan").textContent = alamat;
        modalPelanggan.style.display = "flex";
      });
    }

    if (btnBatalModalPelanggan) {
      btnBatalModalPelanggan.addEventListener("click", function() {
        modalPelanggan.style.display = "none";
      });
    }

    if (btnSimpanPelangganAjax) {
      btnSimpanPelangganAjax.addEventListener("click", async function() {
        const nama = namaInput.value.trim();
        const nomor = nomorInput.value.trim();
        const alamat = alamatInput.value.trim();

        btnSimpanPelangganAjax.disabled = true;
        btnSimpanPelangganAjax.textContent = "Menyimpan...";

        try {
          const formData = new FormData();
          formData.append("ajax_action", "tambah_pelanggan");
          formData.append("csrf_admin_antrean", document.querySelector('input[name="csrf_admin_antrean"]').value);
          formData.append("nama_pelanggan", nama);
          formData.append("no_hp", nomor);
          formData.append("alamat", alamat);

          const response = await fetch("/admin/tambah-antrean", {
            method: "POST",
            body: formData
          });
          const result = await response.json();

          if (result.success) {
            const sudahAda = daftarPelanggan.some(p => String(p.id_pelanggan) === String(result.id_pelanggan));
            if (!sudahAda) {
              daftarPelanggan.push({
                id_pelanggan: result.id_pelanggan,
                nama_pelanggan: result.nama_pelanggan,
                no_hp: result.no_hp,
                alamat: result.alamat
              });
            }

            idPelangganInput.value = result.id_pelanggan;
            namaInput.value = result.nama_pelanggan;
            nomorInput.value = result.no_hp;
            alamatInput.value = result.alamat;
            isAutoFilled = true;

            badgeTerdaftar.classList.remove("hidden");
            wrapperBtnPelanggan.classList.add("hidden");
            modalPelanggan.style.display = "none";
            alert(result.message);
          } else {
            alert(result.message);
          }
        } catch (err) {
          alert("Terjadi kesalahan saat menyimpan data pelanggan.");
        } finally {
          btnSimpanPelangganAjax.disabled = false;
          btnSimpanPelangganAjax.textContent = "Ya, Simpan";
        }
      });
    }

    // Toggle Intip Password Perangkat
    const togglePasswordBtn = document.getElementById("togglePasswordPerangkatBtn");
    const passwordInput = document.getElementById("passwordPerangkat");
    const iconEyeOpen = document.getElementById("iconEyeOpen");
    const iconEyeClosed = document.getElementById("iconEyeClosed");

    if (togglePasswordBtn && passwordInput) {
      togglePasswordBtn.addEventListener("click", function(e) {
        e.preventDefault();
        const isHidden = passwordInput.type === "password";
        passwordInput.type = isHidden ? "text" : "password";

        if (iconEyeOpen && iconEyeClosed) {
          iconEyeOpen.classList.toggle("hidden", isHidden);
          iconEyeClosed.classList.toggle("hidden", !isHidden);
        }
      });
    }

    // Pilihan Kondisi Awal Unit
    const kondisiBtns = document.querySelectorAll("#groupKondisiUnit .kondisi-btn");
    const inputKondisi = document.getElementById("inputKondisiUnit");
    kondisiBtns.forEach(btn => {
      btn.addEventListener("click", function() {
        kondisiBtns.forEach(b => {
          b.className = "kondisi-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer";
        });
        this.className = "kondisi-btn py-3 px-4 rounded-2xl bg-tosca-dark text-white-light text-sm font-semibold shadow-xs transition text-center cursor-pointer";
        if (inputKondisi) inputKondisi.value = this.getAttribute("data-val");
      });
    });

    // Avatar Inisial Teknisi
    const selectTeknisi = document.getElementById("selectTeknisiAktif");
    const teknisiAvatar = document.getElementById("teknisiAvatarInitial");
    if (selectTeknisi && teknisiAvatar) {
      selectTeknisi.addEventListener("change", function() {
        if (!this.value) {
          teknisiAvatar.textContent = "?";
          return;
        }
        const opt = this.options[this.selectedIndex];
        const nama = (opt.getAttribute("data-nama") || opt.textContent).trim();
        const parts = nama.split(/\s+/);
        let initials = parts[0] ? parts[0].substring(0, 2) : "TK";
        if (parts.length > 1 && parts[1]) {
          initials = parts[0][0] + parts[1][0];
        }
        teknisiAvatar.textContent = initials.toUpperCase();
      });
    }

    // Pilihan Jenis Layanan
    const layananBtns = document.querySelectorAll("#groupLayanan .layanan-btn");
    const inputLayanan = document.getElementById("inputJenisLayanan");
    const infoBiayaLayanan = document.getElementById("infoBiayaLayanan");
    const inputBiayaExpress = document.getElementById("inputBiayaExpress");
    const wrapperBiayaExpress = document.getElementById("wrapperBiayaExpress");

    function sinkronBiayaExpress() {
      const express = inputLayanan.value === "Express";
      wrapperBiayaExpress.hidden = !express;
      inputBiayaExpress.disabled = !express;
      inputBiayaExpress.required = express;
      if (!express) inputBiayaExpress.value = "";
    }
    sinkronBiayaExpress();
    layananBtns.forEach(btn => {
      btn.addEventListener("click", function() {
        layananBtns.forEach(b => {
          b.className = "layanan-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer";
        });
        this.className = "layanan-btn py-3 px-4 rounded-2xl bg-tosca-dark text-white-light text-sm font-semibold shadow-xs transition text-center cursor-pointer";
        const val = this.getAttribute("data-val");
        if (inputLayanan) inputLayanan.value = val;
        sinkronBiayaExpress();

        if (infoBiayaLayanan) {
          if (val === "Express") {
            infoBiayaLayanan.textContent = "Express";
            infoBiayaLayanan.className = "text-[11px] font-semibold text-danger-hover";
          } else {
            infoBiayaLayanan.textContent = "Reguler (Rp 0)";
            infoBiayaLayanan.className = "text-[11px] font-semibold text-white-dark-hover";
          }
        }
      });
    });

    // Persetujuan Bongkar
    const persetujuanCards = document.querySelectorAll("#groupPersetujuan .persetujuan-card");
    persetujuanCards.forEach(card => {
      card.addEventListener("click", function() {
        persetujuanCards.forEach(c => {
          c.className = "persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border border-white-active bg-white-light cursor-pointer hover:bg-white-hover transition select-none";
          const icon = c.querySelector(".check-box-icon");
          if (icon) icon.className = "check-box-icon w-5 h-5 rounded-md border border-white-active bg-white-light flex items-center justify-center text-xs font-bold text-transparent transition";
          const span = c.querySelector("span");
          if (span) span.className = "text-sm font-medium text-blue-darker";
          const radio = c.querySelector('input[type="radio"]');
          if (radio) radio.checked = false;
        });

        this.className = "persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border border-blue-darker/60 bg-white-light cursor-pointer transition select-none";
        const activeIcon = this.querySelector(".check-box-icon");
        if (activeIcon) activeIcon.className = "check-box-icon w-5 h-5 rounded-md bg-tosca-dark text-white-light flex items-center justify-center text-xs font-bold transition";
        const activeSpan = this.querySelector("span");
        if (activeSpan) activeSpan.className = "text-sm font-semibold text-blue-darker";
        const currentRadio = this.querySelector('input[type="radio"]');
        if (currentRadio) currentRadio.checked = true;
      });
    });

    // Pulihkan tampilan pilihan dari nilai form yang dirender PHP.
    Array.from(kondisiBtns).find(btn => btn.dataset.val === inputKondisi.value)?.click();
    Array.from(layananBtns).find(btn => btn.dataset.val === inputLayanan.value)?.click();
    Array.from(persetujuanCards).find(card => card.querySelector('input[type="radio"]')?.checked)?.click();
    if (selectTeknisi) selectTeknisi.dispatchEvent(new Event("change"));
    <?php if ($formError === 'Nomor WhatsApp tidak valid.'): ?>
      nomorInput.focus();
    <?php endif; ?>
  });
</script>

<style>
  #pilihanJenisBarang[hidden],
  #pilihanKelengkapan[hidden],
  input[name="jenis_barang"][hidden] {
    display: none !important;
  }
</style>

<style>
  #cekFisikCepat:not([open]) {
    display: none !important;
  }

  #cekFisikCepat {
    position: fixed;
    inset: 0;
    margin: auto;
    padding: 0;
    box-sizing: border-box;
    width: min(42rem, calc(100% - 2rem));
    max-width: none;
    max-height: 85vh;
    max-height: 85dvh;
    overflow: hidden;
  }

  #cekFisikCepat::backdrop {
    background: rgba(0, 0, 0, .45);
    backdrop-filter: blur(4px);
  }

  #cekFisikCepat[open] {
    display: flex;
    flex-direction: column;
  }

  #cekFisikCepat .cek-fisik-body {
    overflow-y: auto;
    min-height: 0;
    overscroll-behavior: contain;
  }

  #cekFisikCepat .cek-fisik-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: .65rem 1.25rem;
  }

  #cekFisikCepat .cek-fisik-grid select {
    flex: 0 0 7.5rem;
    width: 7.5rem;
  }

  @media (min-width: 640px) {
    #cekFisikCepat .cek-fisik-grid {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  #bukaCekFisik[hidden] {
    display: none !important;
  }
</style>
<script>
  document.addEventListener('DOMContentLoaded', () => {
    const jenis = document.querySelector('[name="jenis_barang"]');
    const pilihan = document.getElementById('pilihanJenisBarang');
    if (jenis && pilihan && !jenis.readOnly) {
      const standar = [...pilihan.options].map(o => o.value).filter(v => v && v !== '__lainnya');
      const cocok = standar.find(v => v === jenis.value);
      pilihan.value = cocok || (jenis.value ? '__lainnya' : '');
      pilihan.hidden = false;
      jenis.hidden = Boolean(cocok) || !jenis.value;
      // Keep the original named input as the only submitted value.
      // A visible required select prevents an empty hidden input from trapping focus.
      pilihan.required = true;
      jenis.required = !jenis.hidden;
      pilihan.addEventListener('change', () => {
        const bebas = pilihan.value === '__lainnya';
        jenis.hidden = !bebas;
        jenis.required = bebas;
        jenis.value = bebas ? '' : pilihan.value;
        if (bebas) jenis.focus();
      });
    }
    const kelengkapan = document.querySelector('[name="kelengkapan"]');
    const chipWrap = document.getElementById('pilihanKelengkapan');
    if (kelengkapan && chipWrap && !kelengkapan.readOnly) {
      chipWrap.hidden = false;
      const buttons = [...chipWrap.querySelectorAll('[data-kelengkapan]')];
      const tokens = () => kelengkapan.value.split(',').map(t => t.trim()).filter(Boolean);
      const sync = () => buttons.forEach(btn => {
        const aktif = tokens().some(t => t.toLowerCase() === btn.dataset.kelengkapan.toLowerCase());
        btn.setAttribute('aria-pressed', String(aktif));
        btn.classList.toggle('bg-tosca-dark', aktif);
        btn.classList.toggle('text-white-light', aktif);
        btn.classList.toggle('bg-white-light-hover', !aktif);
        btn.classList.toggle('text-blue-darker', !aktif);
      });
      buttons.forEach(btn => btn.addEventListener('click', () => {
        const token = btn.dataset.kelengkapan;
        const isi = tokens();
        const ada = isi.some(t => t.toLowerCase() === token.toLowerCase());
        const baru = (ada ? isi.filter(t => t.toLowerCase() !== token.toLowerCase()) : [...isi, token]).join(', ');
        if (baru.length > 255) {
          alert('Kelengkapan maksimal 255 karakter.');
          return;
        }
        kelengkapan.value = baru;
        sync();
      }));
      kelengkapan.addEventListener('input', sync);
      sync();
    }
    const catatan = document.querySelector('[name="catatan_awal"], [name="catatan_cek_fisik"]');
    const panel = document.getElementById('cekFisikCepat');
    if (!catatan || !panel || catatan.readOnly) return;
    const buka = document.getElementById('bukaCekFisik');
    if (typeof panel.showModal !== 'function') return;
    buka.hidden = false;
    const fields = [...panel.querySelectorAll('[data-cek]')];
    const names = fields.map(el => el.dataset.cek);
    const bongkar = document.getElementById('cekPernahBongkar');
    const pesan = document.getElementById('cekFisikPesan');
    const count = document.getElementById('jumlahCekFisik');
    const tambahan = document.getElementById('catatanTambahanCek');
    const panjang = document.getElementById('cekFisikPanjang');
    const terapkan = document.getElementById('simpanCekFisik');
    // Recognize only our own compact summary; keep old free-form notes intact.
    function baca() {
      const state = new Map();
      let duplikat = false;
      let pernah = '';
      const notes = [];
      for (const line of catatan.value.replace(/\r\n?/g, '\n').split('\n')) {
        const match = line.match(/^(Baik|Cacat|Tidak Berlaku): (.+)$/);
        const items = match ? match[2].split(', ') : [];
        if (match && items.every(n => names.includes(n))) {
          items.forEach(n => {
            if (state.has(n)) duplikat = true;
            state.set(n, match[1] === 'Baik' ? 'B' : (match[1] === 'Cacat' ? 'C' : 'N'));
          });
        } else if (/^Pernah dibongkar: (Ya|Tidak)$/.test(line)) {
          pernah = line.split(': ')[1];
        } else {
          notes.push(line);
        }
      }
      return {
        state,
        duplikat,
        pernah,
        notes: notes.join('\n')
      };
    }

    function syncCek() {
      const data = baca();
      count.textContent = `${data.state.size}/${fields.length} diisi`;
      const wajib = true;
      catatan.setCustomValidity(wajib && (data.state.size !== fields.length || data.duplikat) ?
        'Lengkapi 13 kondisi fisik tanpa duplikasi melalui checklist.' : '');
    }

    function isiDraft() {
      const data = baca();
      fields.forEach(el => {
        el.value = data.state.get(el.dataset.cek) || '';
      });
      bongkar.value = data.pernah;
      tambahan.value = data.notes;
    }

    function ringkasanDraft() {
      const baik = fields.filter(el => el.value === 'B').map(el => el.dataset.cek);
      const cacat = fields.filter(el => el.value === 'C').map(el => el.dataset.cek);
      const tidakBerlaku = fields.filter(el => el.value === 'N').map(el => el.dataset.cek);
      return [baik.length ? `Baik: ${baik.join(', ')}` : '', cacat.length ? `Cacat: ${cacat.join(', ')}` : '', tidakBerlaku.length ? `Tidak Berlaku: ${tidakBerlaku.join(', ')}` : '', bongkar.value ? `Pernah dibongkar: ${bongkar.value}` : '', tambahan.value].filter(Boolean).join('\n');
    }

    function validasiDraft() {
      const jumlah = Array.from(ringkasanDraft()).length;
      const lengkap = fields.every(el => el.value !== '');
      panjang.textContent = `${jumlah}/255 karakter`;
      const error = jumlah > 255 ? 'Maksimal 255 karakter. Ringkas catatan tambahan terlebih dahulu.' :
        (!lengkap ? 'Lengkapi seluruh 13 kondisi fisik.' : '');
      pesan.textContent = error;
      pesan.hidden = !error;
      return !error;
    }
    buka.addEventListener('click', () => {
      isiDraft();
      validasiDraft();
      panel.showModal();
    });
    // Perubahan masih berupa draft sampai admin memilih Terapkan.
    [...fields, bongkar].forEach(el => el.addEventListener('change', validasiDraft));
    tambahan.addEventListener('input', validasiDraft);
    terapkan.addEventListener('click', () => {
      if (!validasiDraft()) return;
      catatan.value = ringkasanDraft();
      catatan.dispatchEvent(new Event('input', {
        bubbles: true
      }));
      panel.close();
    });
    document.getElementById('batalCekFisik').addEventListener('click', () => panel.close());
    document.getElementById('tutupCekFisik').addEventListener('click', () => panel.close());
    panel.addEventListener('close', () => buka.focus());
    // Escape menggunakan perilaku native dialog; tidak menyimpan draft.
    catatan.addEventListener('input', syncCek);
    syncCek();
  });
</script>

<?php
require_once __DIR__ . '/../includes/footer.php';
?>