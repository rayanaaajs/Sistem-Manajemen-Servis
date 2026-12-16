<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/antrean_rules.php';

if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'teknisi') {
  http_response_code(403);
  exit('Akses ditolak.');
}

$nota = trim((string) ($_GET['nota'] ?? ''));
$idKaryawan = (int) ($_SESSION['user_id'] ?? 0);

$errorPage = '';
$servis = null;
$riwayat = [];
$sparepartTerpakai = [];
$totalBiayaSparepart = 0;
$nilaiKeterangan = '';

$flash = $_SESSION['flash_servis'] ?? null;
unset($_SESSION['flash_servis']);

$opsiStatus = [
  'Menunggu',
  'Diterima',
  'Menunggu Persetujuan',
  'Dikerjakan',
  'Selesai',
  'Dibatalkan',
];

if (empty($_SESSION['csrf_edit_servis'])) {
  $_SESSION['csrf_edit_servis'] = bin2hex(random_bytes(32));
}

// Snapshot mencegah formulir lama menimpa pemeriksaan atau status terbaru.
function snapshotPemeriksaanTeknisi(array $data): string
{
  $nilai = [];
  foreach (
    [
      'no_nota',
      'id_karyawan',
      'status_pengerjaan',
      'jenis_layanan',
      'persetujuan_pelanggan',
      'tanggal_masuk',
      'estimasi_pengambilan',
      'kondisi_awal_unit',
      'catatan_cek_fisik',
      'tracking_terakhir'
    ] as $key
  ) {
    $nilai[$key] = isset($data[$key]) ? (string) $data[$key] : null;
  }
  return hash_hmac('sha256', serialize($nilai), $_SESSION['csrf_edit_servis']);
}

// Express aktif milik teknisi yang sama harus diselesaikan/dibatalkan dahulu.
// Pemeriksaan saat POST dilakukan di bawah advisory lock antrean yang sudah ada.
function adaExpressAktifTeknisi(PDO $pdo, int $idKaryawan): bool
{
  $stmt = $pdo->prepare("SELECT CASE WHEN EXISTS (
    SELECT 1 FROM public.servis s
    WHERE s.id_karyawan = :karyawan
      AND s.jenis_layanan = 'Express'
      AND s.status_pengerjaan IN ('Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan')
  ) THEN 1 ELSE 0 END");
  $stmt->execute(['karyawan' => $idKaryawan]);
  return (int) $stmt->fetchColumn() === 1;
}

// Satu sumber prioritas untuk dropdown dan validasi POST; function SQL juga
// dipakai oleh fn_update_status serta trigger FIFO yang sudah ada.
function notaPrioritasTeknisi(PDO $pdo, int $idKaryawan): ?string
{
  $stmt = $pdo->prepare('SELECT public.fn_get_prioritas_servis(CAST(:k AS integer))');
  $stmt->execute(['k' => $idKaryawan]);
  $notaPrioritas = $stmt->fetchColumn();
  return is_string($notaPrioritas) && $notaPrioritas !== '' ? $notaPrioritas : null;
}

// ========================================
// AMBIL DATA SERVIS
// ========================================

if ($nota === '' || strlen($nota) > 10 || $idKaryawan <= 0) {
  $errorPage = 'Nomor nota tidak valid atau sesi login telah berakhir.';
} else {
  try {
    $stmt = $pdo->prepare("
            SELECT
                s.*,
                p.nama_pelanggan,
                p.no_hp,
                p.alamat,
                k.nama_karyawan AS nama_teknisi,
                (SELECT COALESCE(MAX(t.id_tracking), 0) FROM public.tracking_servis t WHERE t.no_nota = s.no_nota) AS tracking_terakhir
            FROM servis AS s
            JOIN pelanggan AS p
                ON p.id_pelanggan = s.id_pelanggan
            LEFT JOIN karyawan AS k
                ON k.id_karyawan = s.id_karyawan
            WHERE s.no_nota = :nota
              AND s.id_karyawan = :karyawan
            LIMIT 1
        ");

    $stmt->execute([
      'nota' => $nota,
      'karyawan' => $idKaryawan
    ]);

    $servis = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($servis === null) {
      $errorPage = 'Data servis tidak ditemukan atau bukan tugas Anda.';
    } else {

      // AMBIL SPAREPART TERPAKAI
      $stmtSp = $pdo->prepare("
                SELECT
                    ds.id_detail,
                    ds.id_sparepart,
                    ds.jumlah_dipakai,
                    ds.harga_satuan,
                    ds.subtotal_harga,
                    sp.nama_sparepart
                FROM detail_servis AS ds
                JOIN sparepart AS sp
                    ON sp.id_sparepart = ds.id_sparepart
                WHERE ds.no_nota = :nota
                ORDER BY ds.id_detail ASC
            ");

      $stmtSp->execute(['nota' => $nota]);

      $sparepartTerpakai = $stmtSp->fetchAll(PDO::FETCH_ASSOC);

      foreach ($sparepartTerpakai as $sp) {
        $totalBiayaSparepart += (float) $sp['subtotal_harga'];
      }

      // AMBIL RIWAYAT PERUBAHAN
      $stmtRiwayat = $pdo->prepare("
                SELECT
                    t.status_pengerjaan,
                    t.keterangan,
                    t.waktu_update,
                    k.nama_karyawan
                FROM tracking_servis AS t
                JOIN karyawan AS k
                    ON k.id_karyawan = t.id_karyawan
                WHERE t.no_nota = :nota
                ORDER BY
                    t.waktu_update ASC,
                    t.id_tracking ASC
            ");

      $stmtRiwayat->execute(['nota' => $nota]);

      $riwayat = $stmtRiwayat->fetchAll(PDO::FETCH_ASSOC);
    }
  } catch (PDOException $e) {
    error_log('edit_servis.php (load): ' . $e->getMessage());

    $errorPage = 'Terjadi kesalahan saat mengambil data servis.';
  }
}


$snapshotForm = $servis !== null ? snapshotPemeriksaanTeknisi($servis) : '';
$nilaiCatatanFisik = (string) ($servis['catatan_cek_fisik'] ?? '');
$nilaiStatusForm = (string) ($servis['status_pengerjaan'] ?? '');

// PROSES SIMPAN PERUBAHAN
if (
  $_SERVER['REQUEST_METHOD'] === 'POST' &&
  $servis !== null &&
  $errorPage === ''
) {
  $tokenForm = is_string($_POST['csrf_edit_servis'] ?? null) ? $_POST['csrf_edit_servis'] : '';
  $tokenSesi = (string) ($_SESSION['csrf_edit_servis'] ?? '');

  if (
    $tokenForm === '' ||
    $tokenSesi === '' ||
    !hash_equals($tokenSesi, $tokenForm)
  ) {
    $flash = [
      'tipe' => 'error',
      'pesan' => 'Sesi formulir tidak valid. Muat ulang halaman.'
    ];
  } else {
    foreach (['keterangan', 'estimasi_selesai', 'status_pengerjaan', 'snapshot_pemeriksaan'] as $field) {
      if (!is_string($_POST[$field] ?? null)) {
        http_response_code(400);
        exit('Format formulir tidak valid. Muat ulang halaman.');
      }
    }
    // Tolak perubahan berdasarkan form yang sudah tidak sesuai saat request tiba.
    if (!hash_equals($snapshotForm, $_POST['snapshot_pemeriksaan'])) {
      $_SESSION['flash_servis'] = ['tipe' => 'error', 'pesan' => 'Data servis telah berubah. Data terbaru dimuat; periksa kembali pemeriksaan sebelum menyimpan.'];
      header('Location: /teknisi/edit-servis?nota=' . urlencode($nota), true, 303);
      exit;
    }
    $keteranganInput = trim((string) ($_POST['keterangan'] ?? ''));
    $estimasiInput = trim((string) ($_POST['estimasi_selesai'] ?? ''));
    $statusInput = trim((string) ($_POST['status_pengerjaan'] ?? ''));
    $nilaiStatusForm = $statusInput;

    // Simpan status awal sebelum nilai form diperbarui.
    $statusSebelumnya = (string) $servis['status_pengerjaan'];

    $nilaiKeterangan = $keteranganInput;
    $servis['estimasi_pengambilan'] = $estimasiInput !== '' ? $estimasiInput : null;
    $tanggalValid = true;

    if ($estimasiInput !== '') {
      $tanggal = DateTimeImmutable::createFromFormat('!Y-m-d', $estimasiInput);
      $tanggalValid = $tanggal !== false
        && $tanggal->format('Y-m-d') === $estimasiInput;
    }

    $panjangKeterangan = function_exists('mb_strlen')
      ? mb_strlen($keteranganInput)
      : strlen($keteranganInput);

    if ($statusInput === 'Dibatalkan' && ($keteranganInput === '' || !preg_match('/\S/u', $keteranganInput))) {
      $flash = ['tipe' => 'error', 'pesan' => 'Alasan pembatalan wajib diisi.'];
    } elseif ($panjangKeterangan > 255 || preg_match('//u', $keteranganInput) !== 1 || str_contains($keteranganInput, "\0")) {
      $flash = [
        'tipe' => 'error',
        'pesan' => 'Keterangan maksimal 255 karakter.'
      ];
    } elseif (!in_array($statusInput, $opsiStatus, true)) {
      $flash = [
        'tipe' => 'error',
        'pesan' => 'Status pengerjaan tidak valid.'
      ];
    } elseif (!$tanggalValid) {
      $flash = [
        'tipe' => 'error',
        'pesan' => 'Tanggal estimasi tidak valid.'
      ];
    } else {
      try {
        $pdo->beginTransaction();
        // Kunci antrean sebelum mengunci baris servis (urutan sama dengan SQL).
        $pdo->query("SELECT pg_advisory_xact_lock(731503, 1)")->closeCursor();

        // Kunci dan verifikasi servis serta role teknisi.
        $cek = $pdo->prepare("
                    SELECT
                        s.no_nota,
                        s.id_karyawan,
                        s.status_pengerjaan,
                        s.jenis_layanan,
                        s.persetujuan_pelanggan,
                        s.tanggal_masuk,
                        s.estimasi_pengambilan,
                        s.kondisi_awal_unit,
                        s.catatan_cek_fisik,
                        k.peran,
                        (SELECT COALESCE(MAX(t.id_tracking), 0) FROM public.tracking_servis t WHERE t.no_nota = s.no_nota) AS tracking_terakhir
                    FROM servis AS s
                    JOIN karyawan AS k
                        ON k.id_karyawan = s.id_karyawan
                    WHERE s.no_nota = :nota
                      AND s.id_karyawan = :karyawan
                    FOR UPDATE OF s
                ");

        $cek->execute([
          'nota' => $nota,
          'karyawan' => $idKaryawan
        ]);

        $dataTerkunci = $cek->fetch(PDO::FETCH_ASSOC);

        if (!$dataTerkunci || $dataTerkunci['peran'] !== 'Teknisi') {
          throw new RuntimeException(
            'Servis tidak ditemukan atau bukan tugas teknisi ini.'
          );
        }

        // Gunakan status terbaru dari database, bukan data halaman yang mungkin sudah lama.
        $statusSebelumnya = (string) $dataTerkunci['status_pengerjaan'];

        if (!hash_equals(snapshotPemeriksaanTeknisi($dataTerkunci), $_POST['snapshot_pemeriksaan'])) {
          $pdo->rollBack();
          $_SESSION['flash_servis'] = ['tipe' => 'error', 'pesan' => 'Data servis telah berubah. Data terbaru dimuat; periksa kembali pemeriksaan sebelum menyimpan.'];
          header('Location: /teknisi/edit-servis?nota=' . urlencode($nota), true, 303);
          exit;
        }
        if (!in_array($statusSebelumnya, ['Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan'], true)) {
          throw new RuntimeException('Servis sudah berakhir. Pemeriksaan dan data servis terkunci.');
        }
        // Reguler boleh diperiksa atau dibatalkan, tetapi tidak boleh maju melewati Diterima
        // selama masih ada Express aktif. Status yang sudah berjalan tidak dipaksa mundur.
        if ($statusInput !== $statusSebelumnya
          && $dataTerkunci['jenis_layanan'] === 'Reguler'
          && in_array($statusInput, ['Menunggu Persetujuan', 'Dikerjakan'], true)
          && adaExpressAktifTeknisi($pdo, $idKaryawan)) {
          throw new RuntimeException('Prioritas Express: selesaikan atau batalkan servis Express aktif terlebih dahulu.');
        }
        // Express berikutnya tidak boleh meminta persetujuan atau mulai pengerjaan
        // sebelum nota prioritas selesai/dibatalkan. Dikerjakan tetap memakai FIFO lama
        // untuk Reguler. Periksa lagi setelah lock, bukan berdasarkan dropdown.
        if ($statusInput !== $statusSebelumnya
          && ($statusInput === 'Dikerjakan'
            || ($dataTerkunci['jenis_layanan'] === 'Express' && $statusInput === 'Menunggu Persetujuan'))) {
          $notaPrioritas = notaPrioritasTeknisi($pdo, $idKaryawan);
          if ($notaPrioritas !== $nota) {
            throw new RuntimeException($notaPrioritas !== null
              ? 'Prioritas antrean: nota ' . $notaPrioritas . ' harus didahulukan.'
              : 'Prioritas antrean: tidak ada servis siap dikerjakan.');
          }
        }
        // Validasi tanggal terhadap data terbaru yang sudah dikunci, bukan input klien.
        if ($estimasiInput !== '') {
          $tanggalMasuk = substr((string) ($dataTerkunci['tanggal_masuk'] ?? ''), 0, 10);
          $masuk = DateTimeImmutable::createFromFormat('!Y-m-d', $tanggalMasuk);
          if ($masuk === false || $masuk->format('Y-m-d') !== $tanggalMasuk) {
            throw new RuntimeException('Tanggal masuk servis tidak valid. Hubungi admin.');
          }
          if ($estimasiInput < $tanggalMasuk) {
            throw new RuntimeException('Tanggal estimasi tidak boleh sebelum tanggal masuk servis.');
          }
        }
        if ($statusInput === 'Dibatalkan') {
          $snapshotPemakaian = $_POST['snapshot_pemakaian'] ?? null;
          $detailTerkunci = sipAmbilDetailSparepart($pdo, $nota);
          if (!is_string($snapshotPemakaian) || !hash_equals(sipSnapshotSparepart($detailTerkunci), $snapshotPemakaian)) {
            throw new RuntimeException('Pemakaian sparepart berubah. Muat ulang halaman dan periksa kembali sebelum membatalkan.');
          }
          if (($_POST['konfirmasi_sparepart'] ?? null) !== '1') {
            throw new RuntimeException('Konfirmasi kondisi sparepart sebelum membatalkan servis.');
          }
        }
        // Keputusan pelanggan dan izin bongkar hanya dapat diubah oleh admin.
        // Perubahan status ditangani fn_update_status(); catatan progres tidak mengubah status.
        if (
          $statusSebelumnya === 'Menunggu Persetujuan' &&
          $statusInput === 'Dikerjakan' &&
          !in_array($dataTerkunci['persetujuan_pelanggan'], ['Ya', 'Tidak'], true)
        ) {
          throw new RuntimeException(
            'Tunggu keputusan pelanggan dicatat oleh admin sebelum melanjutkan servis.'
          );
        }

        $update = $pdo->prepare("
          UPDATE servis
          SET estimasi_pengambilan = :estimasi
          WHERE no_nota = :nota
            AND id_karyawan = :karyawan
        ");

        $update->execute([
          // Jangan hilangkan jam estimasi lama jika tanggalnya tidak diubah.
          'estimasi' => $estimasiInput === substr((string) $dataTerkunci['estimasi_pengambilan'], 0, 10)
            ? $dataTerkunci['estimasi_pengambilan'] : ($estimasiInput !== '' ? $estimasiInput : null),
          'nota' => $nota,
          'karyawan' => $idKaryawan
        ]);

        if ($update->rowCount() < 1) {
          throw new RuntimeException(
            'Servis tidak ditemukan atau bukan tugas Anda.'
          );
        }

        // Panggil function database hanya ketika status benar-benar berubah.

        if ($statusInput !== $statusSebelumnya) {
          $fnStatus = $pdo->prepare("
            SELECT public.fn_update_status(
              :nota,
              :status,
              :keterangan,
              :karyawan
            )
          ");

          $fnStatus->execute([
            'nota' => $nota,
            'status' => $statusInput,
            'keterangan' => $keteranganInput !== ''
              ? $keteranganInput
              : null,
            'karyawan' => $idKaryawan
          ]);

          $fnStatus->fetchColumn();
        } elseif ($keteranganInput !== '' && preg_match('/\S/u', $keteranganInput) === 1) {
          // Tambahkan catatan baru, tanpa UPDATE status atau memanggil function FIFO.
          // Status aktif dan kepemilikan nota sudah diverifikasi di bawah lock.
          $logProgres = $pdo->prepare("INSERT INTO public.tracking_servis
            (no_nota, keterangan, waktu_update, status_pengerjaan, id_karyawan)
            VALUES (:nota, :keterangan, NOW(), :status, :karyawan)");
          $logProgres->execute([
            'nota' => $nota,
            'keterangan' => $keteranganInput,
            'status' => $statusSebelumnya,
            'karyawan' => $idKaryawan,
          ]);
        }

        $pdo->commit();

        $_SESSION['flash_servis'] = [
          'tipe' => 'success',
          'pesan' => 'Data servis berhasil diperbarui.'
        ];

        header(
          'Location: /teknisi/edit-servis?nota=' . urlencode($nota), true, 303
        );
        exit;
      } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }

        error_log('edit_servis.php (save): ' . $e->getMessage());

        // Kembalikan badge ke status database jika penyimpanan gagal.
        if (isset($statusSebelumnya)) {
          $servis['status_pengerjaan'] = $statusSebelumnya;
        }

        $flash = [
          'tipe' => 'error',
          'pesan' => $e instanceof RuntimeException && !($e instanceof PDOException)
            ? $e->getMessage()
            : (($e instanceof PDOException && ($e->errorInfo[0] ?? '') === 'P0001'
              && preg_match(
                '/Prioritas antrean: (nota [A-Za-z0-9-]{1,10} harus didahulukan|tidak ada servis siap dikerjakan)/',
                (string) ($e->errorInfo[2] ?? ''),
                $pesanPrioritas
              ))
              ? $pesanPrioritas[0] . '.'
              : 'Gagal menyimpan perubahan. Periksa status servis dan coba lagi.')
        ];
      }
    }
  }
}


$alurStatus = [
  'Menunggu' => ['Diterima', 'Dibatalkan'],
  'Diterima' => [
    'Menunggu Persetujuan',
    'Dikerjakan',
    'Dibatalkan'
  ],
  'Menunggu Persetujuan' => [
    'Dikerjakan',
    'Dibatalkan'
  ],
  'Dikerjakan' => ['Selesai', 'Dibatalkan'],
  'Selesai' => [],
  'Dibatalkan' => []
];

$opsiStatusTersedia = [];
$infoPrioritas = '';

if ($servis !== null) {
  $statusAktif = (string) $servis['status_pengerjaan'];

  $statusBerikutnya = $alurStatus[$statusAktif] ?? [];

  // Keputusan Ya atau Tidak memungkinkan servis awal dilanjutkan.
  if (
    $statusAktif === 'Menunggu Persetujuan' &&
    !in_array($servis['persetujuan_pelanggan'] ?? null, ['Ya', 'Tidak'], true)
  ) {
    $statusBerikutnya = array_values(array_diff($statusBerikutnya, ['Dikerjakan']));
  }

  // Reguler tidak dapat meminta persetujuan atau mulai dikerjakan jika ada Express aktif.
  // Jangan mengubah status lama, dan tetap izinkan pengecekan awal serta pembatalan.
  if (($servis['jenis_layanan'] ?? '') === 'Reguler'
    && array_intersect($statusBerikutnya, ['Menunggu Persetujuan', 'Dikerjakan'])) {
    try {
      if (adaExpressAktifTeknisi($pdo, $idKaryawan)) {
        $statusBerikutnya = array_values(array_diff($statusBerikutnya, ['Menunggu Persetujuan', 'Dikerjakan']));
        $infoPrioritas = 'Prioritas Express: selesaikan atau batalkan servis Express aktif terlebih dahulu.';
      }
    } catch (PDOException $e) {
      error_log('edit_servis.php (prioritas Express): ' . $e->getMessage());
      $statusBerikutnya = array_values(array_diff($statusBerikutnya, ['Menunggu Persetujuan', 'Dikerjakan']));
      $infoPrioritas = 'Prioritas antrean belum dapat diperiksa. Muat ulang halaman.';
    }
  }

  // Untuk Express, FIFO juga membatasi permintaan persetujuan. Express terawal
  // yang belum mendapat keputusan tetap menjadi prioritas dan tidak boleh dilewati.
  $statusPerluPrioritas = ($servis['jenis_layanan'] ?? '') === 'Express'
    ? ['Menunggu Persetujuan', 'Dikerjakan'] : ['Dikerjakan'];
  if (array_intersect($statusBerikutnya, $statusPerluPrioritas)) {
    try {
      $notaPrioritas = notaPrioritasTeknisi($pdo, $idKaryawan);
      if ($notaPrioritas !== $nota) {
        $statusBerikutnya = array_values(array_diff($statusBerikutnya, $statusPerluPrioritas));
        $infoPrioritas = $notaPrioritas !== null
          ? 'Prioritas antrean: selesaikan atau proses nota ' . $notaPrioritas . ' terlebih dahulu.'
          : 'Belum ada servis yang siap dikerjakan.';
      }
    } catch (PDOException $e) {
      error_log('edit_servis.php (prioritas): ' . $e->getMessage());
      $statusBerikutnya = array_values(array_diff($statusBerikutnya, $statusPerluPrioritas));
      $infoPrioritas = 'Prioritas antrean belum dapat diperiksa. Muat ulang halaman.';
    }
  }

  $opsiStatusTersedia = array_merge([$statusAktif], $statusBerikutnya);
}


$bisaUbahSparepart = $servis !== null && !in_array(
  $servis['status_pengerjaan'],
  ['Selesai', 'Dibatalkan'],
  true
);

$bisaUbahPemeriksaan = $servis !== null && in_array($servis['status_pengerjaan'], ['Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan'], true);

$page_title = 'Edit Servis';
$active_menu = 'dashboard';

require_once __DIR__ . '/../includes/header.php';
?>
<!-- NOTIFIKASI -->
<?php if ($flash): ?>
  <div
    role="alert"
    class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium <?= $flash['tipe'] === 'success' ? 'text-success-dark' : 'text-danger-dark' ?>">
    <?= e($flash['pesan']) ?>
  </div>
<?php endif; ?>
<?php if ($errorPage !== ''): ?>
  <div class="mx-auto mt-8 max-w-xl rounded-3xl border border-gray-200 bg-white-light p-8 text-center">
    <p class="mb-5 text-sm text-blue-darker">
      <?= e($errorPage) ?>
    </p>
    <a
      href="/teknisi/dashboard"
      class="inline-flex rounded-full border border-blue-darker px-7 py-3 text-sm font-semibold text-blue-darker">
      Kembali ke Dashboard
    </a>
  </div>
<?php else: ?>
  <form
    method="POST"
    action="/teknisi/edit-servis?nota=<?= urlencode($nota) ?>"
    id="formEditServis"
    data-nota="<?= e($servis['no_nota']) ?>"
    data-status-awal="<?= e($servis['status_pengerjaan']) ?>">
    <input
      type="hidden"
      name="csrf_edit_servis"
      value="<?= e($_SESSION['csrf_edit_servis']) ?>">
    <input type="hidden" name="snapshot_pemeriksaan" value="<?= e($snapshotForm) ?>">
    <input type="hidden" name="snapshot_pemakaian" value="<?= e(sipSnapshotSparepart($sparepartTerpakai)) ?>">
    <!-- GRID UTAMA -->
    <div class="grid grid-cols-1 gap-5 xl:grid-cols-3 xl:items-stretch">
      <!-- KOLOM 1: PELANGGAN DAN RIWAYAT -->
      <div class="flex min-w-0 flex-col gap-5">
        <!-- DATA PELANGGAN -->
        <section class="rounded-[30px] border border-[#D9D1C5] bg-white-light p-6">
          <h2 class="mb-5 text-xl font-bold text-blue-darker">
            Data Pelanggan
          </h2>
          <div class="space-y-4">
            <div>
              <label class="mb-1.5 block text-sm font-bold text-blue-darker">
                Pelanggan
              </label>
              <input
                type="text"
                value="<?= e((string) $servis['nama_pelanggan']) ?>"
                readonly
                class="w-full rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none">
            </div>
            <div>
              <label class="mb-1.5 block text-sm font-bold text-blue-darker">
                Nomor
              </label>
              <input
                type="text"
                value="<?= e((string) $servis['no_hp']) ?>"
                readonly
                class="w-full rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none">
            </div>
            <div>
              <label class="mb-1.5 block text-sm font-bold text-blue-darker">
                Alamat
              </label>
              <textarea
                rows="2"
                readonly
                class="w-full resize-none rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none"><?= e((string) $servis['alamat']) ?></textarea>
            </div>
          </div>
        </section>
        <!-- RIWAYAT PERUBAHAN -->
        <section class="flex-1 rounded-[30px] border border-[#D9D1C5] bg-white-light p-6">
          <h2 class="mb-6 text-xl font-bold text-blue-darker">
            Riwayat Perubahan
          </h2>
          <?php if (empty($riwayat)): ?>
            <p class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-500">
              Belum ada riwayat perubahan status.
            </p>
          <?php else: ?>
            <ol class="space-y-0">
              <?php foreach ($riwayat as $i => $item): ?>
                <?php
                $terakhir = $i === array_key_last($riwayat);
                ?>
                <li class="relative flex gap-4 pb-7 last:pb-0">
                  <!-- GARIS TIMELINE -->
                  <?php if (!$terakhir): ?>
                    <span
                      class="absolute left-3 top-7 bottom-0 w-px bg-tosca-dark"
                      aria-hidden="true"></span>
                  <?php endif; ?>
                  <!-- ICON TIMELINE -->
                  <span
                    class="relative z-10 flex h-6 w-6 shrink-0 items-center justify-center rounded-full <?= $terakhir ? 'bg-orange text-white-light ring-4 ring-orange/20' : 'bg-[#167D88] text-white-light' ?>">
                    <?php if ($terakhir): ?>
                      <span class="h-2 w-2 rounded-full bg-white-light"></span>
                    <?php else: ?>
                      <svg
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="3"
                        class="h-4 w-4"
                        aria-hidden="true">
                        <path
                          d="m5 12 4 4L19 6"
                          stroke-linecap="round"
                          stroke-linejoin="round" />
                      </svg>
                    <?php endif; ?>
                  </span>
                  <!-- INFORMASI TRACKING -->
                  <div class="min-w-0 flex-1">
                    <p class="text-sm font-bold text-blue-darker">
                      <?= e((string) $item['status_pengerjaan']) ?>
                    </p>
                    <p class="mt-1 text-xs leading-relaxed text-gray-500">
                      <?= e((string) (
                        $item['keterangan']
                        ?: 'Pembaruan status servis'
                      )) ?>
                    </p>
                    <p class="mt-1 text-[11px] text-gray-400">
                      <?= e(date(
                        'd M Y, H:i',
                        strtotime($item['waktu_update'])
                      )) ?>
                      · <?= e((string) $item['nama_karyawan']) ?>
                    </p>
                  </div>
                </li>
              <?php endforeach; ?>
            </ol>
          <?php endif; ?>
        </section>
      </div>
      <!--KOLOM 2: DATA SERVIS -->
      <section class="min-w-0 rounded-[30px] border border-[#D9D1C5] bg-white-light p-6">
        <h2 class="mb-5 text-xl font-bold text-blue-darker">
          Data Perangkat
        </h2>
        <div class="space-y-4">
          <!-- JENIS BARANG & KONDISI AWAL -->
          <div class="grid grid-cols-2 gap-4">
            <div class="min-w-0">
              <label class="mb-1.5 block text-sm font-bold text-blue-darker">
                Jenis Barang
              </label>
              <input
                type="text"
                value="<?= e((string) $servis['jenis_barang']) ?>"
                readonly
                class="w-full rounded-xl border border-[#B8B0A6] bg-white-light px-3 py-3 text-sm text-gray-600 focus:outline-none">
            </div>
            <div class="min-w-0">
              <label class="mb-1.5 block text-sm font-bold text-blue-darker">
                Kondisi Awal Unit
              </label>
                <input
                  type="text"
                  value="<?= e((string) $servis['kondisi_awal_unit']) ?>"
                  readonly
                  class="w-full rounded-xl border border-gray-200 bg-tosca-dark px-3 py-3 text-center text-xs font-semibold text-white-light focus:outline-none">
            </div>
          </div>
          <!-- MEREK DAN SPESIFIKASI -->
          <div>
            <label class="mb-1.5 block text-sm font-bold text-blue-darker">
              Merek dan Spesifikasi
            </label>
            <input
              type="text"
              value="<?= e((string) $servis['merek_dan_spesifikasi']) ?>"
              readonly
              class="w-full rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none">
          </div>
          <!-- KELENGKAPAN -->
          <div>
            <label class="mb-1.5 block text-sm font-bold text-blue-darker">
              Kelengkapan
            </label>
            <input
              type="text"
              value="<?= e((string) $servis['kelengkapan_barang']) ?>"
              readonly
              class="w-full rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none">
          </div>
          <!-- PASSWORD PERANGKAT -->
          <div>
            <label class="mb-1.5 block text-sm font-bold text-blue-darker">
              Password Perangkat
            </label>
            <input
              type="password"
              value="<?= e((string) $servis['password_perangkat']) ?>"
              readonly
              autocomplete="off"
              class="w-full rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none">
          </div>
          <!-- TEKNISI & PERSETUJUAN BONGKAR -->
          <div class="grid grid-cols-2 gap-4">
            <div class="min-w-0">
              <label class="mb-1.5 block text-sm font-bold text-blue-darker">
                Teknisi
              </label>
              <div class="flex min-h-12 items-center gap-2 rounded-xl border border-[#B8B0A6] px-3 py-2.5 text-sm text-blue-darker">
                <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-orange-light text-orange-dark text-xs font-bold">
                  <?= e(strtoupper(substr(
                    (string) ($servis['nama_teknisi'] ?? 'T'),
                    0,
                    1
                  ))) ?>
                </span>
                <span class="truncate">
                  <?= e((string) ($servis['nama_teknisi'] ?? '-')) ?>
                </span>
              </div>
            </div>
            <div class="min-w-0">
              <label class="mb-1.5 block text-sm font-bold text-blue-darker">
                Persetujuan Bongkar
              </label>
              <div class="flex min-h-12 items-center justify-center rounded-xl border bg-tosca-dark border-gray-200 px-2 py-2 text-center text-xs font-semibold text-white-light">
                <?= e(match ($servis['persetujuan_bongkar'] ?? null) {
                  'Ya' => 'Setuju Dibongkar',
                  'Tidak' => 'Tidak Setuju',
                  default => 'Belum Disetujui',
                }) ?>
              </div>
            </div>
          </div>
          <!-- KELUHAN KERUSAKAN -->
          <div>
            <label class="mb-1.5 block text-sm font-bold text-blue-darker">
              Keluhan Kerusakan
            </label>
            <textarea
              rows="2"
              readonly
              class="w-full resize-none rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none"><?= e((string) $servis['keluhan_kerusakan']) ?></textarea>
          </div>
          <!-- CATATAN CEK FISIK -->
          <div>
            <label class="mb-1.5 block text-sm font-bold text-blue-darker">
              Catatan Cek Fisik
            </label>
            <button type="button" id="bukaCekFisik" hidden aria-haspopup="dialog" aria-controls="cekFisikCepat" class="w-full flex items-center justify-between gap-2 rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 mb-2 text-sm text-blue-darker hover:border-tosca-dark transition cursor-pointer">
              <span class="inline-flex items-center gap-2 font-semibold">
                <svg class="w-4 h-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <rect x="5" y="4" width="14" height="17" rx="2" />
                  <path d="M9 4V2h6v2M8 12l2 2 5-5M8 17h8" />
                </svg>
                <span id="labelCekFisik">Checklist kondisi fisik</span>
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
                <p class="mt-1 text-xs text-gray-500">Hasil pemeriksaan awal dari Admin. Tidak dapat diubah oleh Teknisi.</p>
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
            <textarea id="catatanCekFisik" rows="2" maxlength="255"
              readonly
              placeholder="Catatan awal dari Admin"
              class="w-full resize-none rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-gray-600 focus:outline-none focus:border-tosca-dark"><?= e($nilaiCatatanFisik) ?></textarea>
            <p class="mt-1 text-xs text-gray-500">Catatan awal dari Admin bersifat read-only. Tambahkan temuan baru melalui Keterangan progres servis.</p>
          </div>
        </div>
      </section>
      <!-- KOLOM 3: EDIT TRACKING -->
      <section class="min-w-0 rounded-[30px] border border-[#D9D1C5] bg-white-light p-6">
        <!-- HEADER TRACKING -->
        <div class="mb-5 flex flex-wrap items-center justify-between gap-2">
          <h2 class="text-xl font-bold text-blue-darker">
            Edit Tracking
          </h2>
          <div class="flex items-center gap-2">
            <?= badgeStatus(
              (string) ($servis['jenis_layanan'] ?: 'Reguler')
            ) ?>
            <?= badgeStatus(
              (string) $servis['status_pengerjaan']
            ) ?>
          </div>
        </div>
        <div class="space-y-4">
          <!-- KETERANGAN TRACKING -->
          <div>
            <label
              for="keterangan"
              class="mb-1.5 block text-sm font-bold text-blue-darker">
              Keterangan
              <span id="labelKeteranganStatus" class="text-xs font-normal text-gray-400">(Opsional)</span>
            </label>
            <textarea
              id="keterangan"
              name="keterangan"
              <?= $bisaUbahPemeriksaan ? '' : 'readonly' ?>
              maxlength="255"
              rows="2"
              placeholder="Tambahkan keterangan progres servis..."
              class="w-full resize-none rounded-xl border border-[#B8B0A6] bg-white-light px-4 py-3 text-sm text-blue-darker focus:border-tosca-dark focus:outline-none"><?= e($nilaiKeterangan ?? '') ?></textarea>
            <?php if ($bisaUbahPemeriksaan): ?>
              <p class="mt-1.5 text-xs text-gray-500">Keterangan baru dapat disimpan tanpa mengubah status servis.</p>
            <?php endif; ?>
          </div>
          <div id="peringatanPembatalan" hidden class="rounded-xl border border-danger p-3 text-sm text-blue-darker" style="margin-bottom:0">
            <p class="mb-2 font-medium text-danger">Pembatalan bersifat final. Sparepart yang masih tercatat (<?= count($sparepartTerpakai) ?> detail, Rp <?= number_format($totalBiayaSparepart, 0, ',', '.') ?>) tetap mengurangi stok dan masuk tagihan. Hapus pemakaian terlebih dahulu hanya jika barang benar-benar dikembalikan ke stok.</p>
            <label class="flex items-start gap-2 text-xs font-medium"><input type="checkbox" id="konfirmasiSparepartBatal" name="konfirmasi_sparepart" value="1" disabled> Saya memastikan pemakaian sparepart sudah sesuai kondisi fisik.</label>
          </div>
          <!-- ESTIMASI DAN STATUS -->
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
              <label
                for="estimasi_selesai"
                class="mb-1.5 block text-sm font-bold text-blue-darker">
                Estimasi
              </label>
              <input
                id="estimasi_selesai"
                name="estimasi_selesai"
                <?= $bisaUbahPemeriksaan ? '' : 'readonly' ?>
                type="date"
                min="<?= e(substr((string) ($servis['tanggal_masuk'] ?? ''), 0, 10)) ?>"
                value="<?= e(
                          $servis['estimasi_pengambilan']
                            ? substr(
                              (string) $servis['estimasi_pengambilan'],
                              0,
                              10
                            )
                            : ''
                        ) ?>"
                class="w-full min-w-0 rounded-xl border border-[#B8B0A6] bg-white-light px-3 py-3 text-sm text-blue-darker focus:border-tosca-dark focus:outline-none">
            </div>
            <div>
              <label
                for="status_pengerjaan"
                class="mb-1.5 block text-sm font-bold text-blue-darker">
                Ubah Status
              </label>
              <select
                id="status_pengerjaan"
                name="status_pengerjaan"
                <?= $bisaUbahPemeriksaan ? '' : 'disabled' ?>
                required
                class="w-full min-w-0 rounded-xl border border-[#B8B0A6] bg-white-light px-3 py-3 text-sm font-semibold text-blue-darker focus:border-tosca-dark focus:outline-none">
                <?php foreach ($opsiStatusTersedia as $opsi): ?>
                  <option
                    value="<?= e($opsi) ?>"
                    <?= (in_array($nilaiStatusForm, $opsiStatusTersedia, true) ? $nilaiStatusForm : $servis['status_pengerjaan']) === $opsi
                      ? 'selected'
                      : '' ?>>
                    <?= e($opsi) ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <?php if ($infoPrioritas !== ''): ?>
                <p class="mt-2 text-xs font-medium text-warning-dark" role="status"><?= e($infoPrioritas) ?></p>
              <?php endif; ?>
            </div>
          </div>

          <?php
          $persetujuanPelanggan = $servis['persetujuan_pelanggan'] ?? null;

          $kelasSetuju = $persetujuanPelanggan === 'Ya'
            ? 'border-success bg-success-light text-success-dark'
            : 'border-white-dark bg-white-light text-white-darker';

          $kelasTidakSetuju = $persetujuanPelanggan === 'Tidak'
            ? 'border-danger bg-danger-light text-danger-dark'
            : 'border-white-dark bg-white-light text-white-darker';
          ?>

          <!-- PERSETUJUAN PELANGGAN -->
          <fieldset>
            <legend class="mb-2 text-sm font-bold text-blue-darker">
              Persetujuan Pekerjaan Tambahan
            </legend>

            <div class="grid grid-cols-2 gap-3">
              <!-- SETUJU -->
              <div class="flex min-h-12 items-center justify-center rounded-xl border px-2 py-2 text-center text-xs font-semibold <?= $kelasSetuju ?>">
                Setuju
              </div>

              <!-- TIDAK SETUJU -->
              <div class="flex min-h-12 items-center justify-center rounded-xl border px-2 py-2 text-center text-xs font-semibold <?= $kelasTidakSetuju ?>">
                Tidak Setuju
              </div>
            </div>

            <p class="mt-2 text-xs text-tosca">
              <?= match ($persetujuanPelanggan) {
                'Ya' => 'Pekerjaan tambahan disetujui pelanggan.',
                'Tidak' => 'Pekerjaan tambahan ditolak. Lanjutkan servis awal tanpa pekerjaan tambahan.',
                default => 'Belum ada keputusan pekerjaan tambahan dari pelanggan.',
              } ?>
            </p>
          </fieldset>
          <!-- Penggunaan sparepart hanya dapat dilakukan jika status servis belum selesai atau dibatalkan. -->
          <div class="pt-2">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
              <h3 class="text-sm font-bold text-blue-darker">
                Penggunaan Sparepart
              </h3>
              <?php if ($bisaUbahSparepart): ?>
                <a
                  href="/sparepart/pakai?nota=<?= urlencode($nota) ?>"
                  class="inline-flex items-center justify-center rounded-xl border border-[#29365F] px-4 py-2.5 text-xs font-semibold text-blue-darker transition hover:bg-gray-50">
                  + Tambah Sparepart
                </a>
              <?php endif; ?>
            </div>
            <!-- LIST SPAREPART -->
            <div class="flex max-h-60 flex-col gap-2.5 overflow-y-auto pr-1">
              <?php if (empty($sparepartTerpakai)): ?>
                <p class="rounded-xl border border-dashed border-gray-300 px-4 py-6 text-center text-xs text-gray-500">
                  Belum ada sparepart digunakan.
                </p>
              <?php else: ?>
                <?php foreach ($sparepartTerpakai as $sp): ?>
                  <div class="flex items-center gap-2">
                    <!-- DATA SPAREPART -->
                    <div class="grid min-w-0 flex-1 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 gap-y-1 rounded-xl border border-[#B8B0A6] px-3 py-2.5 text-xs sm:grid-cols-[minmax(0,1fr)_auto_auto]">
                      <!-- NAMA -->
                      <span
                        class="truncate text-blue-darker"
                        title="<?= e((string) $sp['nama_sparepart']) ?>">
                        <?= e((string) $sp['nama_sparepart']) ?>
                      </span>
                      <!-- JUMLAH -->
                      <span class="whitespace-nowrap text-gray-600">
                        <?= (int) $sp['jumlah_dipakai'] ?> unit
                      </span>
                      <!-- SUBTOTAL -->
                      <span class="col-span-2 whitespace-nowrap text-right text-gray-600 sm:col-span-1">
                        Rp<?= number_format(
                            (float) $sp['subtotal_harga'],
                            0,
                            ',',
                            '.'
                          ) ?>
                      </span>
                    </div>
                    <!-- TOMBOL HAPUS -->
                    <?php if ($bisaUbahSparepart): ?>
                      <button
                        type="submit"
                        form="formHapusSparepart"
                        name="id_detail"
                        value="<?= (int) $sp['id_detail'] ?>"
                        class="rounded-full border border-danger px-3 py-2 text-xs font-semibold text-danger transition hover:bg-danger-light">
                        Hapus
                      </button>
                    <?php endif; ?>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
            <!-- TOTAL BIAYA SPAREPART -->
            <div class="mt-5 flex items-center justify-between gap-3 rounded-xl border border-[#B8B0A6] px-4 py-3 text-xs">
              <span class="text-gray-600">
                Total Biaya:
              </span>
              <strong class="font-semibold text-gray-700">
                Rp <?= number_format(
                      $totalBiayaSparepart,
                      0,
                      ',',
                      '.'
                    ) ?>
              </strong>
            </div>
          </div>
        </div>
      </section>
    </div>


    <!-- TOMBOL BATAL DAN SIMPAN -->
    <div class="mt-5 flex flex-wrap justify-end gap-3">

      <a
        href="/teknisi/dashboard"
        class="inline-flex min-w-28 items-center justify-center rounded-full border border-[#29365F] bg-white-light px-8 py-3 text-sm font-semibold text-blue-darker transition hover:bg-gray-50">
        Kembali
      </a>

      <?php if ($bisaUbahPemeriksaan): ?>
        <button
          type="submit"
          class="inline-flex min-w-48 items-center justify-center rounded-full bg-orange px-8 py-3 text-sm font-semibold text-white-light transition hover:bg-orange-hover">
          Simpan Perubahan
        </button>
      <?php endif; ?>

    </div>

  </form>
  <div
    id="modalKonfirmasiStatus"
    class="fixed inset-0 z-100 hidden items-center justify-center p-4"
    role="dialog"
    aria-modal="true"
    aria-labelledby="judulKonfirmasiStatus">
    <div
      id="backdropKonfirmasiStatus"
      class="absolute inset-0 bg-black/40 backdrop-blur-sm">
    </div>
    <div class="relative w-full max-w-md rounded-[30px] bg-white-light p-7 text-center shadow-xl">
      <div class="mx-auto mb-5 flex h-16 w-16 items-center justify-center rounded-full bg-orange-light text-orange">
        <svg
          class="h-8 w-8"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          viewBox="0 0 24 24">
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            d="M12 9v4m0 4h.01M10.3 3.9 2.4 17.5A2 2 0 0 0 4.1 20h15.8a2 2 0 0 0 1.7-2.5L13.7 3.9a2 2 0 0 0-3.4 0Z" />
        </svg>
      </div>
      <h3
        id="judulKonfirmasiStatus"
        class="mb-3 text-xl font-bold text-blue-darker">
        Konfirmasi Perubahan Status
      </h3>
      <p
        id="pesanKonfirmasiStatus"
        class="mb-3 text-sm leading-relaxed text-gray-600">
      </p>
      <p id="pesanStokKonfirmasi" hidden class="mb-3 text-sm font-medium text-danger">Sparepart yang masih tercatat tidak dikembalikan otomatis. Pastikan seluruh pengembalian sudah dilakukan.</p>
      <p class="mb-7 text-xs font-medium text-orange-dark">
        Pastikan status sudah benar. Perubahan tidak dapat dikembalikan ke status sebelumnya.
      </p>
      <div class="flex flex-col-reverse gap-3 sm:flex-row">
        <button
          type="button"
          id="btnBatalStatus"
          class="flex-1 rounded-full border border-[#29365F] px-5 py-3 text-sm font-semibold text-blue-darker transition hover:bg-gray-50">
          Batal
        </button>
        <button
          type="button"
          id="btnYakinStatus"
          class="flex-1 rounded-full bg-orange px-5 py-3 text-sm font-semibold text-white-light transition hover:bg-orange-hover">
          Ya, Simpan
        </button>
      </div>
    </div>
  </div>



  <!-- =====================================
     FORM HAPUS SPAREPART
     Harus berada di luar form edit.
====================================== -->

  <?php if ($bisaUbahSparepart): ?>

    <form
      id="formHapusSparepart"
      action="/sparepart/hapus-pakai"
      method="POST">
      <input
        type="hidden"
        name="csrf_edit_servis"
        value="<?= e($_SESSION['csrf_edit_servis']) ?>">
      <input
        type="hidden"
        name="nota"
        value="<?= e($nota) ?>">
    </form>

  <?php endif; ?>

<?php endif; ?>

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

  #simpanCekFisik[hidden],
  #bukaCekFisik[hidden] {
    display: none !important;
  }
</style>
<script>
  document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('formEditServis');
    const status = document.getElementById('status_pengerjaan');
    const reason = document.getElementById('keterangan');
    if (!form || !status || !reason || status.disabled) return;
    const warning = document.getElementById('peringatanPembatalan');
    const confirm = document.getElementById('konfirmasiSparepartBatal');
    const label = document.getElementById('labelKeteranganStatus');
    const modalWarning = document.getElementById('pesanStokKonfirmasi');
    function sync() {
      const cancel = status.value === 'Dibatalkan' && status.value !== form.dataset.statusAwal;
      warning.hidden = !cancel;
      modalWarning.hidden = !cancel;
      confirm.disabled = !cancel;
      confirm.required = cancel;
      if (!cancel) confirm.checked = false;
      reason.required = cancel;
      reason.setCustomValidity(cancel && !reason.value.trim() ? 'Alasan pembatalan wajib diisi.' : '');
      label.textContent = cancel ? '(Wajib untuk pembatalan)' : '(Opsional)';
    }
    status.addEventListener('change', sync);
    reason.addEventListener('input', sync);
    sync();
  });
  document.addEventListener("DOMContentLoaded", () => {
    const catatan = document.getElementById("catatanCekFisik");
    const panel = document.getElementById('cekFisikCepat');
    if (!catatan || !panel) return;
    const editable = !catatan.readOnly;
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
    if (!editable) {
      document.getElementById('labelCekFisik').textContent = 'Lihat hasil pemeriksaan';
      fields.forEach(el => {
        el.disabled = true;
      });
      bongkar.disabled = true;
      tambahan.readOnly = true;
      terapkan.hidden = true;
      terapkan.disabled = true;
      document.getElementById('batalCekFisik').textContent = 'Tutup';
    }
    // Format ringkasan sama dengan Admin; catatan bebas tetap dipertahankan.
    function baca() {
      const state = new Map();
      let pernah = '';
      const notes = [];
      for (const line of catatan.value.replace(/\r\n?/g, '\n').split('\n')) {
        const match = line.match(/^(Baik|Cacat|Tidak Berlaku): (.+)$/);
        const items = match ? match[2].split(', ') : [];
        if (match && items.every(n => names.includes(n))) {
          items.forEach(n => state.set(n, match[1] === 'Baik' ? 'B' : (match[1] === 'Cacat' ? 'C' : 'N')));
        } else if (/^Pernah dibongkar: (Ya|Tidak)$/.test(line)) {
          pernah = line.split(': ')[1];
        } else {
          notes.push(line);
        }
      }
      return {
        state,
        pernah,
        notes: notes.join('\n')
      };
    }

    function syncCek() {
      const data = baca();
      count.textContent = `${data.state.size}/${fields.length} diisi`;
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
      panjang.textContent = `${jumlah}/255 karakter`;
      pesan.hidden = !editable || jumlah <= 255;
      pesan.textContent = jumlah > 255 ? 'Maksimal 255 karakter. Ringkas catatan tambahan terlebih dahulu.' : '';
      return jumlah <= 255;
    }
    buka.addEventListener('click', () => {
      isiDraft();
      validasiDraft();
      panel.showModal();
    });
    // Perubahan masih berupa draft sampai pengguna memilih Terapkan.
    [...fields, bongkar].forEach(el => el.addEventListener('change', validasiDraft));
    tambahan.addEventListener('input', validasiDraft);
    terapkan.addEventListener('click', () => {
      if (!editable || !validasiDraft()) return;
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

<?php require_once __DIR__ . '/../includes/footer.php'; ?>