<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/antrean_rules.php';
if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'admin') {
  http_response_code(403);
  exit('Akses ditolak.');
}

$dariDashboard = ($_GET['from'] ?? '') === 'dashboard';
$parameterDashboard = [];
foreach (['range', 'start_date', 'end_date'] as $key) {
  if (is_string($_GET[$key] ?? null)) $parameterDashboard[$key] = $_GET[$key];
}
$urlDashboard = '/admin/dashboard' . ($parameterDashboard ? '?' . http_build_query($parameterDashboard) : '');
$urlKembali = $dariDashboard ? $urlDashboard : '/admin/antrean';
$urlKembaliJs = json_encode($urlKembali, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

$notaInput = $_GET['nota'] ?? $_POST['no_nota'] ?? '';
$no_nota = is_string($notaInput) ? trim($notaInput) : '';

if ($no_nota === '' || strlen($no_nota) > 10) {
  echo "<script>alert('Nomor nota tidak ditemukan di URL!'); window.location.href=$urlKembaliJs;</script>";
  exit;
}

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

function jsAlertBackEdit($pesan)
{
  $jsonPesan = json_encode((string)$pesan, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE);
  echo "<script>alert($jsonPesan); window.history.back();</script>";
  exit;
}

// ==============================================================================
// 1. PROSES SIMPAN PERUBAHAN DATA ANTREAN + VALIDASI + SINKRONISASI TABEL VALIDASI
// ==============================================================================
$formError = '';
$oldInput = [];
$oldSnapshot = '';
// Validasi dan simpan dalam satu transaksi, setelah status terkunci.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  sipVerifyCsrf();
  try {
    $pdo->beginTransaction();
    sipLock($pdo);
    $stmt = $pdo->prepare('SELECT * FROM servis WHERE no_nota=:nota FOR UPDATE');
    $stmt->execute(['nota' => $no_nota]);
    $old = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$old) throw new DomainException('Nota tidak ditemukan.');
    $stmt = $pdo->prepare('SELECT nama_pelanggan,no_hp,alamat FROM pelanggan WHERE id_pelanggan=:id FOR UPDATE');
    $stmt->execute(['id' => $old['id_pelanggan']]);
    $pel = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pel) throw new DomainException('Pelanggan tidak ditemukan.');
    $old += $pel;
    $stmt = $pdo->prepare('SELECT status_pembayaran,status_pengambilan,tanggal_diambil FROM validasi WHERE no_nota=:nota FOR UPDATE');
    $stmt->execute(['nota' => $no_nota]);
    $old += $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $detailTerkunci = sipAmbilDetailSparepart($pdo, $no_nota);
    $old['sparepart_total'] = (float)array_sum(array_column($detailTerkunci, 'subtotal_harga'));
    $old['snapshot_sparepart'] = sipSnapshotSparepart($detailTerkunci);
    if (sipTutup($old)) throw new DomainException('Transaksi sudah masuk Riwayat dan tidak dapat diubah.');
    if (!hash_equals(sipSnapshot($old), sipPost('snapshot'))) throw new DomainException('Data telah berubah. Muat ulang halaman sebelum menyimpan.');
    if (sipPost('no_nota') !== $no_nota || sipPost('id_pelanggan') !== (string)$old['id_pelanggan']) throw new DomainException('Identitas nota atau pelanggan tidak valid.');
    $aksi = sipPost('aksi', 'simpan');
    if (!in_array($aksi, ['simpan', 'batalkan'], true)) throw new DomainException('Aksi tidak valid.');
    if ($aksi === 'batalkan') {
      if (!in_array($old['status_pengerjaan'], ['Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan'], true)) throw new DomainException('Servis sudah berakhir atau status tidak valid.');
      $alasan = sipPost('alasan_pembatalan');
      if (preg_match('//u', $alasan) !== 1 || !preg_match('/\S/u', $alasan) || preg_match_all('/./us', $alasan) > 255 || str_contains($alasan, "\0")) throw new DomainException('Alasan pembatalan wajib diisi, maksimal 255 karakter.');
      if (sipPost('konfirmasi_sparepart') !== '1') throw new DomainException('Konfirmasi kondisi sparepart sebelum membatalkan servis.');
      $stmt = $pdo->prepare("SELECT public.fn_update_status(CAST(:nota AS varchar), 'Dibatalkan', CAST(:alasan AS varchar), CAST(:aktor AS integer))");
      $stmt->execute(['nota' => $no_nota, 'alasan' => $alasan, 'aktor' => (int)$_SESSION['user_id']]);
      $stmt->closeCursor();
      $pdo->commit();
      $_SESSION['flash_dashboard'] = ['tipe' => 'success', 'pesan' => 'Servis dibatalkan. Pemakaian sparepart tetap tercatat. Lanjutkan finalisasi.'];
      header('Location: ' . $urlDashboard, true, 303);
      exit;
    }
    $terminal = sipTerminal($old);
    $bayarLama = sipLunas($old) ? 'Lunas' : 'Belum Lunas';
    $ambilLama = sipDiambil($old) ? 'Sudah Diambil' : 'Belum Diambil';
    $bayar = sipPost('status_pembayaran', $bayarLama);
    $ambil = sipPost('status_pengambilan', $ambilLama);
    $biaya = sipBiaya(sipPost('biaya_jasa', (string)(int)$old['biaya_jasa']));
    if (!in_array($bayar, ['Lunas', 'Belum Lunas'], true) || !in_array($ambil, ['Sudah Diambil', 'Belum Diambil'], true)) throw new DomainException('Status transaksi tidak valid.');
    $urgentFinal = (float)$old['biaya_urgent'];
    $kunciExpressLama = sipLunas($old) || sipDiambil($old);
    $layananBiaya = $terminal ? (string)$old['jenis_layanan'] : sipPost('jenis_layanan', (string)$old['jenis_layanan']);
    if ($kunciExpressLama) {
      if (array_key_exists('biaya_urgent', $_POST) && sipBiayaExpress(sipPost('biaya_urgent')) != $urgentFinal) throw new DomainException('Biaya Express terkunci setelah lunas atau barang diambil.');
    } else {
      $urgentFinal = $layananBiaya === 'Express' ? sipBiayaExpress(sipPost('biaya_urgent')) : 0;
    }
    if (sipLunas($old) && ($bayar !== 'Lunas' || $biaya != (float)$old['biaya_jasa'])) throw new DomainException('Pembayaran dan biaya yang sudah lunas tidak boleh diubah.');
    if (sipDiambil($old) && $ambil !== 'Sudah Diambil') throw new DomainException('Pengambilan yang tercatat tidak boleh dibatalkan.');
    if (!$terminal) {
      if ($bayar !== $bayarLama || $ambil !== $ambilLama || $ambil === 'Sudah Diambil') throw new DomainException('Pembayaran dan pengambilan hanya dapat difinalisasi setelah pengerjaan berakhir.');
      $nama = sipPost('pelanggan');
      $hp = sipPhone(sipPost('nomor'));
      $alamat = sipPost('alamat');
      $jenis = sipPost('jenis_barang');
      $merek = sipPost('merek_spesifikasi');
      $keluhan = sipPost('keluhan');
      if (sipLength($jenis) > 30 || sipLength(sipPost('kelengkapan')) > 255 || sipLength($keluhan) > 255) throw new DomainException('Jenis barang maksimal 30 karakter; kelengkapan dan keluhan maksimal 255 karakter.');
      // Catatan dan kondisi awal hanya boleh dikoreksi saat Menunggu.
      $ubahAwal = $old['status_pengerjaan'] === 'Menunggu' && !sipLunas($old);
      $kondisi = $ubahAwal ? sipPost('kondisi_unit') : $old['kondisi_awal_unit'];
      $catatanLama = str_replace(["\r\n", "\r"], "\n", (string) ($old['catatan_cek_fisik'] ?? ''));
      $catatanBaru = $ubahAwal ? str_replace(["\r\n", "\r"], "\n", sipPost('catatan_cek_fisik')) : $catatanLama;
      $catatanBerubah = $ubahAwal && trim($catatanBaru) !== trim($catatanLama);
      // Nota lama yang tidak lengkap tetap dapat diproses tanpa mengarang hasil cek.
      if ($catatanBerubah) validasiCatatanAwal($catatanBaru);
      if ($ubahAwal && $kondisi === '' && $old['kondisi_awal_unit'] === null) $kondisi = null;
      $pemeriksaanBerubah = $ubahAwal && ($kondisi !== $old['kondisi_awal_unit'] || $catatanBerubah);
      $izin = sipPost('persetujuan_bongkar');
      $layanan = sipPost('jenis_layanan', (string)$old['jenis_layanan']);
      $idTek = filter_var(sipPost('id_karyawan', (string)$old['id_karyawan']), FILTER_VALIDATE_INT);
      // Tanggal masuk bersifat tetap; gunakan data yang sudah dikunci di database.
      $tglMasuk = sipTanggal(substr((string)$old['tanggal_masuk'], 0, 10));
      $estimasi = sipTanggal(sipPost('tgl_estimasi'));
      if (sipLength($nama) < 2 || $alamat === '' || $jenis === '' || $merek === '' || $keluhan === '') throw new DomainException('Data pelanggan dan perangkat wajib dilengkapi.');
      if (($ubahAwal && $kondisi !== $old['kondisi_awal_unit'] && !in_array($kondisi, ['Hidup', 'Mati', 'Blank'], true)) || !in_array($izin, ['setuju', 'tidak_setuju'], true) || !in_array($layanan, ['Reguler', 'Express'], true) || !$idTek || $idTek < 1) throw new DomainException('Data penanganan tidak valid.');
      if ($estimasi < $tglMasuk) throw new DomainException('Tanggal estimasi tidak boleh sebelum tanggal masuk servis.');
      $ubahPenugasan = $old['status_pengerjaan'] === 'Menunggu' && !sipLunas($old);
      if (!$ubahPenugasan && ($idTek != (int)$old['id_karyawan'] || $layanan !== $old['jenis_layanan'])) throw new DomainException('Penugasan dan layanan terkunci setelah pengerjaan dimulai.');
      sipTeknisi($pdo, $idTek, $idTek != (int)$old['id_karyawan'] || $ubahPenugasan);
      $stmt = $pdo->prepare('UPDATE pelanggan SET nama_pelanggan=:nama,no_hp=:hp,alamat=:alamat WHERE id_pelanggan=:id');
      $stmt->execute(['nama' => $nama, 'hp' => $hp, 'alamat' => $alamat, 'id' => $old['id_pelanggan']]);
      $tanggalEstimasi = $estimasi . ' ' . (!empty($old['estimasi_pengambilan']) ? date('H:i:s', strtotime($old['estimasi_pengambilan'])) : '00:00:00');
      $urgent = $urgentFinal;
      $setAwal = $pemeriksaanBerubah ? ',kondisi_awal_unit=:kondisi,catatan_cek_fisik=:catatan' : '';
      $stmt = $pdo->prepare('UPDATE servis SET jenis_barang=:jenis,merek_dan_spesifikasi=:merek,kelengkapan_barang=:kelengkapan,password_perangkat=:password,keluhan_kerusakan=:keluhan,persetujuan_bongkar=:izin,biaya_jasa=:biaya,id_karyawan=:teknisi,estimasi_pengambilan=:estimasi,jenis_layanan=:layanan,biaya_urgent=:urgent' . $setAwal . ' WHERE no_nota=:nota');
      $params = ['jenis' => $jenis, 'merek' => $merek, 'kelengkapan' => sipPost('kelengkapan'), 'password' => sipPost('password_perangkat'), 'keluhan' => $keluhan, 'izin' => sipIzinBongkar($pdo, $izin, (string)$old['persetujuan_bongkar']), 'biaya' => $biaya, 'teknisi' => $idTek, 'estimasi' => $tanggalEstimasi, 'layanan' => $layanan, 'urgent' => $urgent, 'nota' => $no_nota];
      if ($pemeriksaanBerubah) {
        $params['kondisi'] = $kondisi;
        $params['catatan'] = $catatanBerubah ? $catatanBaru : $old['catatan_cek_fisik'];
      }
      $stmt->execute($params);
      if ($pemeriksaanBerubah) {
        $stmt = $pdo->prepare('INSERT INTO tracking_servis (no_nota,keterangan,waktu_update,status_pengerjaan,id_karyawan) VALUES (:nota,:ket,NOW(),:status,:aktor)');
        $stmt->execute(['nota' => $no_nota, 'ket' => 'Pemeriksaan kondisi awal diperbarui.', 'status' => $old['status_pengerjaan'], 'aktor' => (int)$_SESSION['user_id']]);
      }
      if (empty($old['estimasi_pengambilan']) || $estimasi !== substr($old['estimasi_pengambilan'], 0, 10)) {
        $stmt = $pdo->prepare('INSERT INTO tracking_servis (no_nota,keterangan,waktu_update,status_pengerjaan,id_karyawan) VALUES (:nota,:ket,NOW(),:status,:aktor)');
        $stmt->execute(['nota' => $no_nota, 'ket' => 'Estimasi pengambilan diubah menjadi ' . date('d M Y', strtotime($estimasi)) . '.', 'status' => $old['status_pengerjaan'], 'aktor' => (int)$_SESSION['user_id']]);
      }
    } else {
      $total = $biaya + $urgentFinal + (float)$old['sparepart_total'];
      $tanpaTagihan = $old['status_pengerjaan'] === 'Dibatalkan' && $total == 0;
      if ($ambil === 'Sudah Diambil' && $bayar !== 'Lunas' && !$tanpaTagihan) throw new DomainException('Barang hanya dapat diambil setelah tagihan dilunasi.');
      $stmt = $pdo->prepare('UPDATE servis SET biaya_jasa=:biaya, biaya_urgent=:urgent WHERE no_nota=:nota');
      $stmt->execute(['biaya' => $biaya, 'urgent' => $urgentFinal, 'nota' => $no_nota]);
      // Gunakan label belum bayar yang sudah ada pada skema aplikasi.
      $unpaid = 'Belum Dibayar';
      $def = $pdo->query("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid='public.validasi'::regclass AND contype='c'")->fetchAll(PDO::FETCH_COLUMN);
      foreach ($def as $check) if (stripos($check, 'status_pembayaran') !== false && preg_match_all("/'([^']+)'/", $check, $m)) foreach ($m[1] as $option) if (in_array(strtolower($option), ['belum dibayar', 'belum lunas', 'belum bayar'], true)) $unpaid = $option;
      // ADM-108: catat waktu saat pertama kali menjadi Lunas, bukan saat barang diambil.
      // Nota lama yang sudah Lunas tanpa tanggal tetap NULL; jangan mengarang waktu historis.
      $stmt = $pdo->prepare(<<<'SQL'
        INSERT INTO public.validasi (no_nota, status_pembayaran, status_pengambilan, tanggal_diambil, tanggal_pembayaran)
        VALUES (:nota, :bayar, :ambil,
                CASE WHEN :diambil = 'Sudah Diambil' THEN NOW() ELSE NULL END,
                CASE WHEN :bayar_waktu = 'Lunas' THEN clock_timestamp() ELSE NULL END)
        ON CONFLICT (no_nota) DO UPDATE SET
            status_pembayaran = EXCLUDED.status_pembayaran,
            status_pengambilan = EXCLUDED.status_pengambilan,
            tanggal_diambil = CASE WHEN EXCLUDED.status_pengambilan = 'Sudah Diambil'
                THEN COALESCE(validasi.tanggal_diambil, EXCLUDED.tanggal_diambil) ELSE NULL END,
            tanggal_pembayaran = CASE
                WHEN validasi.status_pembayaran = 'Lunas' THEN validasi.tanggal_pembayaran
                WHEN EXCLUDED.status_pembayaran = 'Lunas' THEN EXCLUDED.tanggal_pembayaran
                ELSE NULL END
      SQL);
      $stmt->execute(['nota' => $no_nota, 'bayar' => $bayar === 'Lunas' ? 'Lunas' : $unpaid, 'ambil' => $ambil, 'diambil' => $ambil, 'bayar_waktu' => $bayar]);
    }
    $pdo->commit();
    $_SESSION[$terminal || $dariDashboard ? 'flash_dashboard' : 'flash_antrean'] = ['tipe' => 'success', 'pesan' => 'Perubahan data servis berhasil disimpan.'];
    header('Location: ' . ($terminal ? $urlDashboard : $urlKembali), true, 303);
    exit;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('edit_antrean.php: ' . $e->getMessage());
    $formError = $e instanceof DomainException ? $e->getMessage() : 'Gagal memperbarui data servis. Silakan coba lagi.';
    $oldSnapshot = is_string($_POST['snapshot'] ?? null) ? $_POST['snapshot'] : '';
    foreach (['pelanggan', 'nomor', 'alamat', 'jenis_barang', 'merek_spesifikasi', 'kelengkapan', 'kondisi_unit', 'password_perangkat', 'keluhan', 'catatan_cek_fisik', 'id_karyawan', 'tgl_estimasi', 'jenis_layanan', 'persetujuan_bongkar', 'biaya_jasa', 'biaya_urgent', 'status_pembayaran', 'status_pengambilan'] as $key) {
      if (is_string($_POST[$key] ?? null)) $oldInput[$key] = $_POST[$key];
    }
    http_response_code($e instanceof DomainException ? 422 : 500);
  }
}

// ==============================================================================
// 2. AMBIL DATA ANTREAN, SPAREPART OTOMATIS, & TEKNISI AKTIF
// ==============================================================================
$data = null;
$total_sparepart = 0;
$daftar_sparepart_terpakai = [];
$teknisi_aktif_list = [];

try {
  $stmt = $pdo->prepare("
        SELECT 
            s.*,
            p.nama_pelanggan,
            p.no_hp,
            p.alamat,
            v.status_pembayaran,
            v.status_pengambilan, v.tanggal_diambil
        FROM servis s
        LEFT JOIN pelanggan p ON s.id_pelanggan = p.id_pelanggan
        LEFT JOIN validasi v ON s.no_nota = v.no_nota
        WHERE s.no_nota = :nota
        LIMIT 1
    ");
  $stmt->execute(['nota' => $no_nota]);
  $data = $stmt->fetch(PDO::FETCH_ASSOC);

  if (!$data) {
    echo "<script>alert('Data nota tidak ditemukan di database!'); window.location.href=$urlKembaliJs;</script>";
    exit;
  }

  $stmtSp = $pdo->prepare("
        SELECT ds.id_detail, ds.id_sparepart, ds.jumlah_dipakai, ds.harga_satuan, ds.subtotal_harga, sp.nama_sparepart
        FROM detail_servis ds
        LEFT JOIN sparepart sp ON ds.id_sparepart = sp.id_sparepart
        WHERE ds.no_nota = :nota
    ");
  $stmtSp->execute(['nota' => $no_nota]);
  $rawSp = $stmtSp->fetchAll(PDO::FETCH_ASSOC);

  foreach ($rawSp as $sp) {
    $qty   = (int)($sp['jumlah_dipakai'] ?? $sp['jumlah'] ?? $sp['qty'] ?? 1);
    $harga = (int)($sp['harga_satuan'] ?? $sp['harga_jual'] ?? $sp['harga'] ?? 0);
    $sub   = (float)($sp['subtotal_harga'] ?? $sp['subtotal'] ?? ($qty * $harga));
    $namaSp = $sp['nama_sparepart'] ?? $sp['nama_barang'] ?? 'Sparepart';

    $daftar_sparepart_terpakai[] = [
      'id_detail' => (int)$sp['id_detail'],
      'nama_sparepart' => $namaSp,
      'jumlah'         => $qty,
      'subtotal'       => $sub
    ];
    $total_sparepart += $sub;
  }

  $data['sparepart_total'] = (float)$total_sparepart;
  $data['snapshot_sparepart'] = sipSnapshotSparepart($rawSp);
  if (sipTutup($data)) {
    header('Location: /admin/detail-antrean?' . http_build_query(['nota' => $no_nota, 'from' => 'riwayat']), true, 303);
    exit;
  }
  $stmtTek = $pdo->prepare("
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
            WHERE s.id_karyawan IS NOT NULL AND s.no_nota <> :nota_beban
            GROUP BY s.id_karyawan
        ) b ON b.id_karyawan = k.id_karyawan
        WHERE (LOWER(k.peran) = 'teknisi' AND LOWER(COALESCE(k.status, 'aktif')) = 'aktif')
           OR k.id_karyawan = :current_id
        ORDER BY aktif DESC, sedang_dikerjakan ASC, express_siap ASC, aktif_total ASC, k.nama_karyawan ASC, k.id_karyawan ASC
    ");
  $stmtTek->execute(['current_id' => (int)($data['id_karyawan'] ?? 0), 'nota_beban' => $no_nota]);
  $teknisi_aktif_list = $stmtTek->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
  error_log("edit_antrean.php: " . $e->getMessage());
  jsAlertBackEdit("Gagal memuat halaman Edit Antrean.");
}

// Ambil riwayat yang sama dengan halaman teknisi, berdasarkan nomor nota.
$riwayat = [];
$errorRiwayat = '';

try {
  $stmtRiwayat = $pdo->prepare("
        SELECT
            t.status_pengerjaan,
            t.keterangan,
            t.waktu_update,
            COALESCE(k.nama_karyawan, 'Sistem') AS nama_karyawan
        FROM tracking_servis AS t
        LEFT JOIN karyawan AS k ON k.id_karyawan = t.id_karyawan
        WHERE t.no_nota = :nota
        ORDER BY t.waktu_update ASC, t.id_tracking ASC
    ");
  $stmtRiwayat->execute(['nota' => $no_nota]);
  $riwayat = $stmtRiwayat->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
  error_log('edit_antrean.php (tracking): ' . $e->getMessage());
  $errorRiwayat = 'Gagal memuat riwayat perubahan.';
}

// Jangan memulihkan nilai form lama ke snapshot baru bila data berubah saat diedit.
if ($formError !== '' && !hash_equals(sipSnapshot($data), $oldSnapshot)) {
  $oldInput = [];
  $formError .= ' Data terbaru dimuat karena kondisi nota berubah. Periksa kembali sebelum menyimpan.';
}
$kondisi_val        = (string) ($data['kondisi_awal_unit'] ?? '');
$layanan_val        = $data['jenis_layanan'] ?: 'Reguler';
$status_val         = $data['status_pengerjaan'] ?: 'Menunggu';
$is_selesai = sipTerminal($data);
$kunciPenugasan = $status_val !== 'Menunggu' || sipLunas($data);
$kunciCatatanAwal = $kunciPenugasan;
$kunciBiaya = sipLunas($data);
$bisaKoreksiSparepart = sipBolehKoreksiSparepart($data);
$koreksiSnapshot = $bisaKoreksiSparepart ? sipSnapshotKoreksi($data, $rawSp) : '';
$flashKoreksi = $_SESSION['flash_koreksi_sparepart'] ?? null;
unset($_SESSION['flash_koreksi_sparepart']);

$bisaBatal = in_array($status_val, ['Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan'], true);
$kunciExpress = sipLunas($data) || sipDiambil($data);
$bisaEditExpress = !$kunciExpress && $layanan_val === 'Express';
if ($is_selesai) {
  $dariDashboard = true;
  $urlKembali = $urlDashboard;
}

$status_bayar_val   = (strtolower(trim((string)($data['status_pembayaran'] ?? ''))) === 'lunas') ? 'Lunas' : 'Belum Lunas';
$status_ambil_val   = (strtolower(trim((string)($data['status_pengambilan'] ?? ''))) === 'sudah diambil') ? 'Sudah Diambil' : 'Belum Diambil';
$persetujuan_val    = (stripos((string)($data['persetujuan_bongkar'] ?? ''), 'tidak') !== false) ? 'tidak_setuju' : 'setuju';
$biaya_jasa_val     = (int)($data['biaya_jasa'] ?? 0);
$biaya_exp_val      = (int)($data['biaya_urgent'] ?? 0);
$total_biaya_val    = $biaya_jasa_val + $biaya_exp_val + $total_sparepart;

$tgl_masuk_val    = !empty($data['tanggal_masuk']) ? date('Y-m-d', strtotime($data['tanggal_masuk'])) : date('Y-m-d');
$tgl_estimasi_val = !empty($data['estimasi_pengambilan']) ? date('Y-m-d', strtotime($data['estimasi_pengambilan'])) : date('Y-m-d', strtotime($tgl_masuk_val . ' +3 days'));

// Helper atribut & class untuk field yang dikunci saat status = Selesai
$lockedInputAttr  = $is_selesai ? 'readonly tabindex="-1"' : '';
$lockedInputClass = $is_selesai
  ? 'w-full px-4 py-3.5 rounded-2xl border border-white-hover bg-white-light-hover text-sm font-medium text-white-dark-hover cursor-not-allowed select-none focus:outline-none'
  : 'w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light-hover text-sm font-medium text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition';

$page_title = 'Edit Antrean';
$active_menu = $dariDashboard ? 'dashboard' : 'antrean';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/helpers.php';

$status_tampil_edit = match (strtolower(trim($status_val))) {
  'proses servis' => 'Dikerjakan',
  'sedang dicek'  => 'Diterima',
  default         => trim($status_val),
};
?>

<?php if ($flashKoreksi): ?>
  <div role="alert" class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium <?= ($flashKoreksi['tipe'] ?? '') === 'success' ? 'text-success-dark' : 'text-danger-dark' ?>"><?= e($flashKoreksi['pesan'] ?? '') ?></div>
<?php endif; ?>
<?php if ($formError !== ''): ?>
  <div role="alert" class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium text-danger-dark"><?= e($formError) ?></div>
<?php endif; ?>
<!-- HEADER INFO NOTA (STATUS PENGERJAAN READ-ONLY DARI TEKNISI) -->
<div class="mb-4 flex flex-wrap items-center justify-between gap-2 bg-white-light px-6 py-4 rounded-2xl border border-white-hover/60">
  <div class="flex items-center gap-3">
    <span class="text-xs font-semibold text-white-dark-hover uppercase tracking-wider">Nomor Nota</span>
    <span class="px-3.5 py-1 rounded-full bg-tosca-light text-tosca-dark text-sm font-bold"><?= e($data['no_nota']) ?></span>
  </div>
  <div class="flex items-center gap-2 text-xs font-medium text-white-dark-hover">
    <span>Status Pengerjaan:</span>
    <?= badgeStatus($status_tampil_edit) ?>
  </div>
</div>

<!-- BANNER KUNCI DATA SAAT STATUS = SELESAI -->
<?php if ($is_selesai): ?>
  <div class="mb-4 flex items-center gap-3 bg-success-light/60 border border-success/30 text-success-dark px-5 py-3.5 rounded-2xl text-xs sm:text-sm font-medium">
    <svg class="w-5 h-5 shrink-0 text-success-dark" fill="none" stroke="currentColor" viewBox="0 0 24 24">
      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
    </svg>
    <span>
      Servis telah berstatus <strong><?= e($status_val) ?></strong>. Data pelanggan, perangkat, dan penanganan dikunci—Anda hanya dapat mengubah <strong>Biaya Jasa Servis</strong><?= $bisaEditExpress ? ", <strong>Biaya Express</strong>" : "" ?>, <strong>Status Pembayaran</strong>, dan <strong>Status Pengambilan</strong><?= $bisaKoreksiSparepart ? ", serta <strong>tambah atau hapus pemakaian sparepart</strong> sebelum lunas dan diambil" : "" ?>.
    </span>
  </div>
<?php endif; ?>

<!-- FORM 3 KOLOM -->
<form
  action="<?= e('/admin/edit-antrean?' . http_build_query(['nota' => $data['no_nota']] + ($dariDashboard ? ['from' => 'dashboard'] + $parameterDashboard : []))) ?>"
  method="POST"
  id="formEditAntrean"
  class="grid grid-cols-1 lg:grid-cols-3 gap-4 items-start">
  <input type="hidden" name="csrf_admin_antrean" value="<?= e(sipCsrf()) ?>" />
  <input type="hidden" name="snapshot" value="<?= e(sipSnapshot($data)) ?>" />
  <input type="hidden" name="no_nota" id="hiddenNoNota" value="<?= e($data['no_nota']) ?>" />
  <input type="hidden" name="id_pelanggan" value="<?= (int)($data['id_pelanggan'] ?? 0) ?>" />
  <input type="hidden" name="estimasi_lama" value="<?= e($tgl_estimasi_val) ?>" />

  <!-- KOLOM 1: DATA PELANGGAN + RIWAYAT PERUBAHAN -->
  <div class="flex min-w-0 flex-col gap-4">
    <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60 flex flex-col justify-between">
      <div>
        <div class="flex items-center justify-between mb-6">
          <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight">
            Data Pelanggan
          </h2>
          <?php if ($is_selesai): ?>
            <span class="px-2.5 py-1 rounded-full bg-white-hover text-white-dark-hover text-[11px] font-semibold">Terkunci</span>
          <?php endif; ?>
        </div>

        <div class="space-y-5 lg:space-y-6">
          <div>
            <label class="block text-sm font-bold text-blue-darker mb-2">Pelanggan</label>
            <input
              type="text"
              name="pelanggan"
              id="inputPelangganEdit"
              value="<?= e($data['nama_pelanggan'] ?? '') ?>"
              required
              minlength="2"
              <?= $lockedInputAttr ?>
              class="<?= $lockedInputClass ?>" />
          </div>

          <div>
            <label class="block text-sm font-bold text-blue-darker mb-2">Nomor</label>
            <input
              type="tel"
              name="nomor"
              id="inputNomorEdit"
              value="<?= e($data['no_hp'] ?? '') ?>"
              required
              <?= $lockedInputAttr ?>
              class="<?= $lockedInputClass ?>" />
          </div>

          <div>
            <label class="block text-sm font-bold text-blue-darker mb-2">Alamat</label>
            <input
              type="text"
              name="alamat"
              id="inputAlamatEdit"
              value="<?= e($data['alamat'] ?? '') ?>"
              required
              <?= $lockedInputAttr ?>
              class="<?= $lockedInputClass ?>" />
          </div>
        </div>
      </div>
    </div>

    <!-- RIWAYAT PERUBAHAN -->
    <section class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60">
      <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight mb-6">
        Riwayat Perubahan
      </h2>
      <?php if ($errorRiwayat !== ''): ?>
        <p class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-gray-500">
          <?= e($errorRiwayat) ?>
        </p>
      <?php elseif (empty($riwayat)): ?>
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
                <p class="mt-1 break-words text-xs leading-relaxed text-gray-500">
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

  <!-- KOLOM 2: DATA PERANGKAT + RINCIAN BIAYA DI BAWAHNYA -->
  <div class="flex flex-col gap-4">
    <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60">
      <div class="flex items-center justify-between mb-6">
        <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight">
          Data Perangkat
        </h2>
        <?php if ($is_selesai): ?>
          <span class="px-2.5 py-1 rounded-full bg-white-hover text-white-dark-hover text-[11px] font-semibold">Terkunci</span>
        <?php endif; ?>
      </div>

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
            id="inputJenisBarangEdit"
            value="<?= e($data['jenis_barang'] ?? '') ?>"
            required
            <?= $lockedInputAttr ?>
            class="<?= $lockedInputClass ?>" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Merek dan Spesifikasi</label>
          <input
            type="text"
            name="merek_spesifikasi"
            id="inputMerekEdit"
            value="<?= e($data['merek_dan_spesifikasi'] ?? '') ?>"
            required
            <?= $lockedInputAttr ?>
            class="<?= $lockedInputClass ?>" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Kelengkapan</label>
          <div id="pilihanKelengkapan" hidden class="flex flex-wrap gap-2 mb-2" aria-label="Pilihan kelengkapan">
            <button type="button" data-kelengkapan="Charger" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Charger</button><button type="button" data-kelengkapan="Tas" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Tas</button><button type="button" data-kelengkapan="Box" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Box</button><button type="button" data-kelengkapan="Kabel Power" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Kabel Power</button><button type="button" data-kelengkapan="Mouse" aria-pressed="false" class="px-3 py-2 rounded-xl border border-white-active bg-white-light-hover text-blue-darker text-xs font-medium transition cursor-pointer">Mouse</button>
          </div>
          <input
            type="text" maxlength="255"
            name="kelengkapan"
            value="<?= e($data['kelengkapan_barang'] ?? '') ?>"
            <?= $lockedInputAttr ?>
            class="<?= $lockedInputClass ?>" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Kondisi Awal Unit</label>
          <div class="grid grid-cols-3 gap-2.5" id="groupKondisiUnit">
            <?php foreach (['Hidup', 'Mati', 'Blank'] as $optKondisi): ?>
              <?php $isAktif = (strcasecmp($kondisi_val, $optKondisi) === 0); ?>
              <button
                type="button"
                data-val="<?= $optKondisi ?>"
                <?= $kunciCatatanAwal ? 'disabled' : '' ?>
                class="kondisi-btn py-3 px-4 rounded-2xl text-sm transition text-center <?= $kunciCatatanAwal ? 'cursor-not-allowed opacity-75' : 'cursor-pointer' ?> <?= $isAktif ? 'bg-tosca-dark text-white-light font-semibold shadow-xs' : 'border border-white-active bg-white-light-hover text-blue-darker font-medium ' . ($kunciCatatanAwal ? '' : 'hover:bg-white-hover') ?>">
                <?= $optKondisi ?>
              </button>
            <?php endforeach; ?>
          </div>
          <input type="hidden" name="kondisi_unit" id="inputKondisiUnit" value="<?= e($kondisi_val) ?>" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Password Perangkat</label>
          <div class="relative">
            <input
              type="password"
              id="passwordPerangkat"
              name="password_perangkat"
              value="<?= e($data['password_perangkat'] ?? '') ?>"
              <?= $lockedInputAttr ?>
              class="<?= $is_selesai ? 'w-full pl-4 pr-11 py-3.5 rounded-2xl border border-white-hover bg-white-light-hover text-sm text-white-dark-hover cursor-not-allowed focus:outline-none' : 'w-full pl-4 pr-11 py-3.5 rounded-2xl border border-white-active bg-white-light-hover text-sm text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition' ?>" />
            <button
              type="button"
              id="togglePasswordBtn"
              class="absolute inset-y-0 right-0 pr-4 flex items-center text-white-dark-hover hover:text-blue-darker cursor-pointer">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- KARTU RINCIAN BIAYA DI BAWAH DATA PERANGKAT (TETAP AKTIF) -->
    <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60">
      <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight mb-5">
        Rincian Biaya
      </h2>

      <div class="space-y-4">
        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Biaya Jasa Servis (Rp)</label>
          <input
            type="number"
            min="0"
            step="1"
            name="biaya_jasa"
            id="inputBiayaJasa"
            <?= $kunciBiaya ? 'readonly tabindex="-1"' : '' ?>
            value="<?= $biaya_jasa_val ?>"
            class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light-hover text-sm font-semibold text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
        </div>

        <?php if (!$kunciExpress): ?>
          <div id="wrapperBiayaExpress" <?= $layanan_val === 'Express' ? '' : 'hidden' ?>>
            <label for="inputBiayaExpress" class="block text-sm font-bold text-blue-darker mb-2">Biaya Layanan Express (Rp)</label>
            <input type="text" inputmode="numeric" pattern="[0-9]{1,10}" maxlength="10"
              name="biaya_urgent" id="inputBiayaExpress"
              value="<?= $layanan_val === 'Express' ? $biaya_exp_val : '' ?>"
              placeholder="Masukkan biaya Express"
              <?= $layanan_val === 'Express' ? 'required' : 'disabled' ?>
              class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light-hover text-sm font-semibold text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
            <p class="mt-1.5 text-xs text-white-dark-hover"><?= $status_val === 'Dibatalkan' ? 'Isi 0 jika biaya Express dibebaskan.' : 'Sesuai perangkat dan kesepakatan pelanggan.' ?></p>
          </div>
        <?php endif; ?>

        <div class="rounded-2xl bg-white-light-hover border border-white-hover p-4 space-y-2.5 text-sm">
          <div class="flex items-center justify-between">
            <span class="text-white-dark-hover font-medium">Biaya Layanan Express</span>
            <span id="displayBiayaExpress" class="font-semibold text-blue-darker">
              Rp <?= number_format($biaya_exp_val, 0, ',', '.') ?>
            </span>
          </div>

          <div class="flex items-center justify-between">
            <span class="text-white-dark-hover font-medium">
              Sparepart Terpakai (<?= count($daftar_sparepart_terpakai) ?> item)
            </span>
            <span id="displayBiayaSparepart" data-sparepart="<?= $total_sparepart ?>" class="font-semibold text-blue-darker">
              Rp <?= number_format($total_sparepart, 0, ',', '.') ?>
            </span>
          </div>

          <?php if (!empty($daftar_sparepart_terpakai)): ?>
            <div class="pt-1 pl-2 border-l-2 border-tosca-light-active space-y-1 text-xs text-white-dark-hover">
              <?php foreach ($daftar_sparepart_terpakai as $sp): ?>
                <div class="flex justify-between">
                  <span><?= e($sp['nama_sparepart']) ?> (x<?= (int)$sp['jumlah'] ?>)</span>
                  <div class="flex items-center gap-2">
                    <span>Rp <?= number_format((int)$sp['subtotal'], 0, ',', '.') ?></span>
                    <?php if ($bisaKoreksiSparepart): ?>
                      <button type="button" data-koreksi-hapus="<?= (int)$sp['id_detail'] ?>" data-nama="<?= e($sp['nama_sparepart']) ?>" data-jumlah="<?= (int)$sp['jumlah'] ?>" class="text-danger font-semibold hover:underline cursor-pointer">Hapus</button>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <?php if ($bisaKoreksiSparepart): ?>
            <a href="<?= e(sipUrlFinalisasi($no_nota, $parameterDashboard, '/sparepart/pakai')) ?>" class="inline-block px-4 py-2 rounded-full border border-tosca-dark text-tosca-dark text-xs font-semibold hover:bg-tosca-dark hover:text-white-light transition">+ Tambah Sparepart</a>
            <p class="text-xs text-white-dark-hover">Penambahan atau penghapusan sparepart langsung memperbarui stok dan total biaya. Perubahan formulir yang belum disimpan tidak ikut disimpan.</p>
          <?php endif; ?>
          <div class="border-t border-white-hover pt-2.5 flex items-center justify-between">
            <span class="font-bold text-blue-darker">Total Biaya</span>
            <span id="displayTotalBiaya" class="text-base font-bold text-orange-active">
              Rp <?= number_format($total_biaya_val, 0, ',', '.') ?>
            </span>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- KOLOM 3: KELUHAN DAN PENANGANAN -->
  <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-white-hover/60 flex flex-col justify-between">
    <div class="space-y-5 lg:space-y-6">
      <div class="flex items-center justify-between mb-6">
        <h2 class="text-lg lg:text-xl font-bold text-blue-darker tracking-tight">
          Keluhan dan Penanganan
        </h2>
        <?php if ($is_selesai): ?>
          <span class="px-2.5 py-1 rounded-full bg-white-hover text-white-dark-hover text-[11px] font-semibold">Sebagian Terkunci</span>
        <?php endif; ?>
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Keluhan Kerusakan</label>

        <textarea
          rows="3" maxlength="255"
          name="keluhan"
          id="inputKeluhanEdit"
          required
          <?= $lockedInputAttr ?>
          class="<?= $lockedInputClass ?>"><?= e($data['keluhan_kerusakan'] ?? '') ?></textarea>
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Catatan Cek Fisik</label>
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
          name="catatan_cek_fisik"
          <?= $kunciCatatanAwal ? 'readonly' : '' ?>
          class="<?= $kunciCatatanAwal ? 'w-full px-4 py-3.5 rounded-2xl border border-white-hover bg-white-light-hover text-sm font-medium text-white-dark-hover focus:outline-none' : $lockedInputClass ?>"><?= e($data['catatan_cek_fisik'] ?? '') ?></textarea>
        <?php if ($kunciCatatanAwal): ?><p class="mt-1 text-xs text-gray-500">Catatan awal terkunci setelah servis diterima teknisi.</p><?php endif; ?>
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Pilih Teknisi Aktif</label>
        <div class="relative">
          <select
            name="id_karyawan"
            id="selectTeknisiAktif"
            required
            <?= $kunciPenugasan ? 'disabled' : '' ?>
            class="w-full pl-9 pr-8 py-3 rounded-2xl border text-sm font-medium appearance-none transition <?= $kunciPenugasan ? 'border-white-hover bg-white-light-hover text-white-dark-hover cursor-not-allowed' : 'border-white-active bg-white-light-hover text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 cursor-pointer' ?>">
            <?php foreach ($teknisi_aktif_list as $idxTek => $tek): ?>
              <option
                value="<?= (int)$tek['id_karyawan'] ?>"
                data-nama="<?= htmlspecialchars($tek['nama_karyawan']) ?>"
                <?= ((int)$tek['id_karyawan'] === (int)($data['id_karyawan'] ?? 0)) ? 'selected' : '' ?>>
                <?= htmlspecialchars($tek['nama_karyawan']) ?> (<?= (int)$tek['aktif_total'] ?> aktif, <?= (int)$tek['express_siap'] ?> Express, <?= (int)$tek['sedang_dikerjakan'] ?> dikerjakan)<?= $idxTek === 0 && (int)$tek['aktif'] === 1 ? ' - Rekomendasi' : '' ?>
              </option>
            <?php endforeach; ?>
          </select>
          <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
            <div
              id="teknisiAvatarInitial"
              class="w-5 h-5 rounded-full bg-orange-light-active text-orange text-[9px] font-bold flex items-center justify-center uppercase">
              TK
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
            id="inputTglMasuk"
            value="<?= e($tgl_masuk_val) ?>"
            readonly
            tabindex="-1"
            class="w-full px-4 py-3 rounded-2xl border border-white-hover bg-white-light-hover text-sm font-medium text-white-dark-hover cursor-not-allowed pointer-events-none" />
        </div>

        <div>
          <label class="block text-sm font-bold text-blue-darker mb-2">Estimasi Selesai</label>
          <input
            type="date"
            name="tgl_estimasi"
            id="inputTglEstimasi"
            value="<?= e($tgl_estimasi_val) ?>"
            min="<?= e($tgl_masuk_val) ?>"
            required
            <?= $lockedInputAttr ?>
            class="w-full px-4 py-3 rounded-2xl border text-sm font-medium transition <?= $is_selesai ? 'border-white-hover bg-white-light-hover text-white-dark-hover cursor-not-allowed pointer-events-none' : 'border-white-active bg-white-light-hover text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 cursor-pointer' ?>" />
        </div>
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Jenis Layanan</label>
        <div class="grid grid-cols-2 gap-3" id="groupLayanan">
          <?php foreach (['Reguler', 'Express'] as $optLayanan): ?>
            <?php $isLayAktif = (strcasecmp($layanan_val, $optLayanan) === 0); ?>
            <button
              type="button"
              data-val="<?= $optLayanan ?>"
              <?= $kunciPenugasan ? 'disabled' : '' ?>
              class="layanan-btn py-3 px-4 rounded-2xl text-sm transition text-center <?= $kunciPenugasan ? 'cursor-not-allowed opacity-75' : 'cursor-pointer' ?> <?= $isLayAktif ? 'bg-tosca-dark text-white-light font-semibold shadow-xs' : 'border border-white-active bg-white-light-hover text-blue-darker font-medium ' . ($kunciPenugasan ? '' : 'hover:bg-white-hover') ?>">
              <?= $optLayanan ?>
            </button>
          <?php endforeach; ?>
        </div>
        <input type="hidden" name="jenis_layanan" id="inputJenisLayanan" value="<?= e($layanan_val) ?>" />
      </div>

      <div>
        <label class="block text-sm font-bold text-blue-darker mb-2">Persetujuan Bongkar</label>
        <div class="grid grid-cols-2 gap-3" id="groupPersetujuan">
          <label
            class="persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border transition select-none <?= $is_selesai ? 'pointer-events-none opacity-75 bg-white-light-hover' : 'bg-white-light-hover cursor-pointer' ?> <?= $persetujuan_val === 'setuju' ? 'border-blue-darker/60' : 'border-white-active ' . ($is_selesai ? '' : 'hover:bg-white-hover') ?>">
            <input type="radio" name="persetujuan_bongkar" value="setuju" <?= $persetujuan_val === 'setuju' ? 'checked' : '' ?> <?= $is_selesai ? 'disabled' : '' ?> class="sr-only" />
            <div class="check-box-icon w-5 h-5 rounded-md flex items-center justify-center text-xs font-bold transition <?= $persetujuan_val === 'setuju' ? 'bg-tosca-dark text-white-light' : 'border border-white-active bg-white-light-hover text-transparent' ?>">
              ✓
            </div>
            <span class="text-sm text-blue-darker <?= $persetujuan_val === 'setuju' ? 'font-semibold' : 'font-medium' ?>">Setuju Dibongkar</span>
          </label>

          <label
            class="persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border transition select-none <?= $is_selesai ? 'pointer-events-none opacity-75 bg-white-light-hover' : 'bg-white-light-hover cursor-pointer' ?> <?= $persetujuan_val === 'tidak_setuju' ? 'border-blue-darker/60' : 'border-white-active ' . ($is_selesai ? '' : 'hover:bg-white-hover') ?>">
            <input type="radio" name="persetujuan_bongkar" value="tidak_setuju" <?= $persetujuan_val === 'tidak_setuju' ? 'checked' : '' ?> <?= $is_selesai ? 'disabled' : '' ?> class="sr-only" />
            <div class="check-box-icon w-5 h-5 rounded-md flex items-center justify-center text-xs font-bold transition <?= $persetujuan_val === 'tidak_setuju' ? 'bg-tosca-dark text-white-light' : 'border border-white-active bg-white-light-hover text-transparent' ?>">
              ✓
            </div>
            <span class="text-sm text-blue-darker <?= $persetujuan_val === 'tidak_setuju' ? 'font-semibold' : 'font-medium' ?>">Tidak Setuju</span>
          </label>
        </div>
      </div>

      <!-- DROPDOWN MANUAL PEMBAYARAN & PENGAMBILAN (TETAP AKTIF) -->
      <div class="grid grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-bold text-blue-darker mb-1.5">Status Pembayaran</label>
          <div class="relative">
            <select
              name="status_pembayaran"
              id="selectStatusPembayaran"
              <?= (!$is_selesai || sipLunas($data)) ? 'disabled' : '' ?>
              class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light-hover text-sm font-medium text-blue-darker appearance-none focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition cursor-pointer">
              <option value="Belum Lunas" <?= $status_bayar_val === 'Belum Lunas' ? 'selected' : '' ?>>Belum Lunas</option>
              <option value="Lunas" <?= $status_bayar_val === 'Lunas' ? 'selected' : '' ?>>Lunas</option>
            </select>
            <div class="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-white-dark-hover">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
              </svg>
            </div>
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-blue-darker mb-1.5">Status Pengambilan</label>
          <div class="relative">
            <select
              name="status_pengambilan"
              id="selectStatusPengambilan"
              <?= (!$is_selesai || sipDiambil($data)) ? 'disabled' : '' ?>
              class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light-hover text-sm font-medium text-blue-darker appearance-none focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition cursor-pointer">
              <option value="Belum Diambil" <?= $status_ambil_val === 'Belum Diambil' ? 'selected' : '' ?>>Belum Diambil</option>
              <option value="Sudah Diambil" <?= $status_ambil_val === 'Sudah Diambil' ? 'selected' : '' ?> <?= (!$is_selesai || ($status_bayar_val !== 'Lunas' && !sipBebasTagihan($data))) && $status_ambil_val !== 'Sudah Diambil' ? 'disabled' : '' ?>>Sudah Diambil</option>
            </select>
            <div class="absolute inset-y-0 right-0 pr-3 flex items-center pointer-events-none text-white-dark-hover">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
              </svg>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="mt-10 pt-4 flex flex-wrap items-center justify-end gap-3.5">
      <?php if ($bisaBatal): ?>
        <button type="button" id="btnBatalkanServis" class="px-8 py-3 rounded-full border border-danger text-danger hover:bg-danger hover:text-white-light text-sm font-semibold transition cursor-pointer">Batalkan Servis</button>
      <?php endif; ?>
      <a
        href="<?= e($urlKembali) ?>"
        class="px-8 py-3 rounded-full border border-tosca-dark hover:bg-tosca-dark-hover text-tosca-dark hover:text-white-light text-sm font-semibold transition text-center cursor-pointer">
        Batal
      </a>
      <button
        type="button"
        id="btnBukaModalSimpan"
        class="px-8 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer">
        Simpan Perubahan
      </button>
    </div>
  </div>
</form>

<?php if ($bisaKoreksiSparepart): ?>
<div id="modalKoreksiHapus" role="dialog" aria-modal="true" aria-labelledby="judulKoreksiHapus" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.4);backdrop-filter:blur(4px);align-items:center;justify-content:center;padding:1rem;">
  <div class="bg-white-light w-full max-w-md rounded-3xl p-6 shadow-2xl border border-gray-200" style="max-height:90vh;overflow:auto">
    <h3 id="judulKoreksiHapus" class="text-xl font-bold text-blue-darker mb-3">Hapus Pemakaian Sparepart?</h3>
    <p class="text-sm text-white-dark-hover mb-3">Hapus <strong id="namaKoreksiHapus"></strong> dari nota? Stok akan dikembalikan dan tagihan berkurang. Perubahan form edit yang belum disimpan tidak ikut disimpan.</p>
    <form action="/sparepart/hapus-pakai" method="POST" id="formKoreksiHapus">
      <input type="hidden" name="nota" value="<?= e($no_nota) ?>">
      <input type="hidden" name="id_detail" id="idKoreksiHapus">
      <input type="hidden" name="csrf_admin_antrean" value="<?= e(sipCsrf()) ?>">
      <input type="hidden" name="snapshot_koreksi" value="<?= e($koreksiSnapshot) ?>">
      <?php foreach (sipParameterFinalisasi($parameterDashboard) as $key => $val): ?>
        <input type="hidden" name="<?= e($key) ?>" value="<?= e($val) ?>">
      <?php endforeach; ?>
      <label class="flex items-start gap-2 text-sm text-blue-darker mt-3"><input type="checkbox" name="konfirmasi_koreksi" value="1" required> Sparepart sudah dikembalikan secara fisik dan layak masuk stok, atau pemakaian sebelumnya salah dicatat.</label>
      <div class="flex gap-3 mt-6">
        <button type="button" id="tutupKoreksiHapus" class="w-full rounded-full border border-gray-300 py-3 text-sm font-semibold text-blue-darker">Kembali</button>
        <button type="submit" class="w-full rounded-full bg-danger hover:bg-danger-hover py-3 text-sm font-semibold text-white-light">Ya, Hapus</button>
      </div>
    </form>
  </div>
</div>
<script>
(() => {
  const modal = document.getElementById('modalKoreksiHapus');
  const form = document.getElementById('formKoreksiHapus');
  let pemicu = null;
  const close = () => { modal.style.display = 'none'; pemicu?.focus(); };
  document.querySelectorAll('[data-koreksi-hapus]').forEach(btn => btn.addEventListener('click', () => {
    pemicu = btn;
    form.reset();
    document.getElementById('idKoreksiHapus').value = btn.dataset.koreksiHapus;
    document.getElementById('namaKoreksiHapus').textContent = btn.dataset.nama + ' (x' + btn.dataset.jumlah + ')';
    modal.style.display = 'flex';
    form.querySelector('[name=konfirmasi_koreksi]').focus();
  }));
  document.getElementById('tutupKoreksiHapus').addEventListener('click', close);
  modal.addEventListener('click', e => { if (e.target === modal) close(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.style.display === 'flex') close(); });
})();
</script>
<?php endif; ?>

<?php if ($bisaBatal): ?>
<div id="modalBatalkanServis" role="dialog" aria-modal="true" aria-labelledby="judulBatalkanServis" onclick="if(event.target === this) this.style.display='none'" style="display:none;position:fixed;inset:0;z-index:99999;background:rgba(0,0,0,.4);backdrop-filter:blur(4px);align-items:center;justify-content:center;padding:1rem;">
  <div class="bg-white-light w-full max-w-md rounded-3xl p-6 shadow-2xl border border-gray-200" style="max-height:90vh;overflow:auto">
    <h3 id="judulBatalkanServis" class="text-xl font-bold text-blue-darker mb-3">Batalkan Servis?</h3>
    <p class="text-sm text-white-dark-hover mb-3">Nota <?= e($no_nota) ?> akan masuk Finalisasi. Status tidak dapat dikembalikan. Perubahan form edit yang belum disimpan tidak ikut disimpan.</p>
    <p class="text-sm font-medium text-danger mb-4">Sparepart yang masih tercatat (<?= count($daftar_sparepart_terpakai) ?> detail, Rp <?= number_format($total_sparepart, 0, ',', '.') ?>) tetap mengurangi stok dan masuk tagihan. Minta teknisi mengembalikan pemakaian yang layak dikembalikan sebelum membatalkan.</p>
    <form method="POST" id="formBatalkanServis" action="<?= e('/admin/edit-antrean?' . http_build_query(['nota' => $data['no_nota']] + ($dariDashboard ? ['from' => 'dashboard'] + $parameterDashboard : []))) ?>">
      <input type="hidden" name="aksi" value="batalkan">
      <input type="hidden" name="csrf_admin_antrean" value="<?= e(sipCsrf()) ?>">
      <input type="hidden" name="snapshot" value="<?= e(sipSnapshot($data)) ?>">
      <input type="hidden" name="no_nota" value="<?= e($data['no_nota']) ?>">
      <input type="hidden" name="id_pelanggan" value="<?= (int)$data['id_pelanggan'] ?>">
      <label for="alasanPembatalan" class="block text-sm font-bold text-blue-darker mb-2">Alasan Pembatalan (Wajib)</label>
      <textarea id="alasanPembatalan" name="alasan_pembatalan" required maxlength="255" rows="3" class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light-hover text-sm text-blue-darker" placeholder="Tuliskan alasan pembatalan..."></textarea>
      <label class="flex items-start gap-2 text-sm text-blue-darker mt-3"><input type="checkbox" name="konfirmasi_sparepart" value="1" required> Saya memastikan pemakaian sparepart pada nota sudah sesuai kondisi fisik.</label>
      <div class="flex gap-3 mt-6">
        <button type="button" id="btnTutupBatalkan" class="w-full rounded-full border border-gray-300 py-3 text-sm font-semibold text-blue-darker">Kembali</button>
        <button type="submit" class="w-full rounded-full bg-danger hover:bg-danger-hover py-3 text-sm font-semibold text-white-light">Ya, Batalkan</button>
      </div>
    </form>
  </div>
</div>
<script>
  (() => {
    const modal = document.getElementById('modalBatalkanServis');
    const open = document.getElementById('btnBatalkanServis');
    const close = () => { modal.style.display = 'none'; open.focus(); };
    open.addEventListener('click', () => { modal.style.display = 'flex'; document.getElementById('alasanPembatalan').focus(); });
    document.getElementById('btnTutupBatalkan').addEventListener('click', close);
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.style.display === 'flex') close(); });
    document.getElementById('formBatalkanServis').addEventListener('submit', e => {
      const reason = document.getElementById('alasanPembatalan');
      if (!reason.value.trim()) { e.preventDefault(); reason.focus(); alert('Alasan pembatalan wajib diisi.'); return; }
      e.currentTarget.querySelector('button[type="submit"]').disabled = true;
    });
  })();
</script>
<?php endif; ?>

<!-- ==============================================================================
           MODAL KONFIRMASI SIMPAN PERUBAHAN
           ============================================================================== -->
<div id="modalKonfirmasiSimpan" onclick="if(event.target === this) tutupModalSimpan()" style="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; z-index: 99999; background-color: rgba(0, 0, 0, 0.4); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem;">
  <div class="bg-white-light w-full max-w-md rounded-3xl p-6 sm:p-7 shadow-2xl border border-gray-200">
    <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-orange-light mb-4">
      <svg class="h-7 w-7 text-orange" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
      </svg>
    </div>

    <h3 class="text-xl font-bold text-blue-darker text-center mb-1.5">Simpan Perubahan?</h3>
    <p class="text-xs text-white-dark-hover text-center mb-5 leading-relaxed">
      Apakah Anda yakin ingin menyimpan perubahan pada nota <strong id="previewNotaSimpan" class="text-blue-darker"></strong>?
    </p>

    <div class="rounded-2xl bg-white-light-active border border-white-hover p-4 space-y-2.5 text-xs mb-6">
      <div class="flex justify-between gap-3">
        <span class="text-white-dark-hover font-medium">Status Pembayaran</span>
        <span id="previewBayarSimpan" class="font-bold text-blue-darker text-right">-</span>
      </div>
      <div class="flex justify-between gap-3 border-t border-white-hover pt-2.5">
        <span class="text-white-dark-hover font-medium">Status Pengambilan</span>
        <span id="previewAmbilSimpan" class="font-bold text-blue-darker text-right">-</span>
      </div>
      <div class="flex justify-between gap-3 border-t border-white-hover pt-2.5">
        <span class="text-white-dark-hover font-medium">Jenis Layanan</span>
        <span id="previewLayananSimpan" class="font-bold text-blue-darker text-right">-</span>
      </div>
      <div class="flex justify-between gap-3 border-t border-white-hover pt-2.5">
        <span class="text-white-dark-hover font-medium">Total Biaya</span>
        <span id="previewTotalSimpan" class="font-bold text-orange text-right">-</span>
      </div>
    </div>

    <div class="flex items-center justify-center gap-3">
      <button
        type="button"
        onclick="tutupModalSimpan()"
        class="w-full rounded-full border border-gray-300 py-3 text-sm font-semibold text-blue-darker hover:bg-gray-50 transition cursor-pointer">
        Periksa Lagi
      </button>
      <button
        type="button"
        id="btnConfirmSimpan"
        class="w-full rounded-full bg-orange hover:bg-orange-hover py-3 text-sm font-semibold text-white-light transition cursor-pointer">
        Ya, Simpan
      </button>
    </div>
  </div>
</div>

<script>
  function tutupModalSimpan() {
    const modal = document.getElementById("modalKonfirmasiSimpan");
    if (modal) modal.style.display = "none";
  }

  document.addEventListener("DOMContentLoaded", function() {
    const isSelesai = <?= $is_selesai ? 'true' : 'false' ?>;
    const dibatalkan = <?= $status_val === 'Dibatalkan' ? 'true' : 'false' ?>;
    const biayaExpressAwal = <?= (int)$biaya_exp_val ?>;

    function formatRupiah(angka) {
      return "Rp " + (Number(angka) || 0).toLocaleString("id-ID");
    }

    const formEdit = document.getElementById("formEditAntrean");
    const inputPelangganEdit = document.getElementById("inputPelangganEdit");
    const inputNomorEdit = document.getElementById("inputNomorEdit");
    const inputAlamatEdit = document.getElementById("inputAlamatEdit");
    const inputJenisBarang = document.getElementById("inputJenisBarangEdit");
    const inputMerek = document.getElementById("inputMerekEdit");
    const inputKeluhan = document.getElementById("inputKeluhanEdit");
    const inputTglMasuk = document.getElementById("inputTglMasuk");
    const inputTglEstimasi = document.getElementById("inputTglEstimasi");
    const inputBiayaJasa = document.getElementById("inputBiayaJasa");
    const inputLayanan = document.getElementById("inputJenisLayanan");
    const displayBiayaExpress = document.getElementById("displayBiayaExpress");
    const inputBiayaExpress = document.getElementById("inputBiayaExpress");
    const wrapperBiayaExpress = document.getElementById("wrapperBiayaExpress");
    const biayaExpressFinal = () => !inputBiayaExpress ? biayaExpressAwal : (inputLayanan.value === "Express" ? Number(inputBiayaExpress.value) || 0 : 0);
    function sinkronBiayaExpress() {
      if (!inputBiayaExpress) return;
      const express = inputLayanan.value === "Express";
      wrapperBiayaExpress.hidden = !express;
      inputBiayaExpress.disabled = !express;
      inputBiayaExpress.required = express;
      if (!express) inputBiayaExpress.value = "";
    }
    const displaySparepart = document.getElementById("displayBiayaSparepart");
    const displayTotalBiaya = document.getElementById("displayTotalBiaya");

    const btnBukaModalSimpan = document.getElementById("btnBukaModalSimpan");
    const btnConfirmSimpan = document.getElementById("btnConfirmSimpan");
    const modalSimpan = document.getElementById("modalKonfirmasiSimpan");

    const statusBayar = document.getElementById("selectStatusPembayaran");
    const statusAmbil = document.getElementById("selectStatusPengambilan");

    const bolehAmbil = () => isSelesai && (statusBayar.value === 'Lunas' || (dibatalkan && (Number(inputBiayaJasa.value) || 0) + biayaExpressFinal() + (Number(displaySparepart.dataset.sparepart) || 0) === 0));

    function sinkronStatusPengambilan(resetPilihan = false) {
      const opsiSudahDiambil = statusAmbil.querySelector('option[value="Sudah Diambil"]');
      const lunas = bolehAmbil();

      if (resetPilihan && !lunas && statusAmbil.value === "Sudah Diambil") {
        statusAmbil.value = "Belum Diambil";
        alert("Status pengambilan dikembalikan ke Belum Diambil karena pembayaran belum lunas.");
      }

      opsiSudahDiambil.disabled = !lunas && statusAmbil.value !== "Sudah Diambil";
    }

    formEdit.addEventListener("submit", function(event) {
      if (!validasiFormEdit()) {
        event.preventDefault();
        return;
      }
      if (statusAmbil.value === "Sudah Diambil" && !bolehAmbil()) {
        event.preventDefault();
        alert("Barang hanya dapat diambil setelah pembayaran lunas!");
        statusBayar.focus();
      }
    });

    statusBayar.addEventListener("change", () => sinkronStatusPengambilan(true));
    statusAmbil.addEventListener("change", () => sinkronStatusPengambilan());
    sinkronStatusPengambilan();

    function validasiFormEdit() {
      if (statusAmbil.value === "Sudah Diambil" && !bolehAmbil()) {
        alert("Barang hanya dapat diambil setelah pembayaran lunas!");
        statusBayar.focus();
        return false;
      }
      if ((parseInt(inputBiayaJasa?.value || "0", 10) || 0) < 0) {
        alert("Biaya jasa servis tidak boleh kurang dari 0!");
        inputBiayaJasa?.focus();
        return false;
      }

      if (inputBiayaExpress && !inputBiayaExpress.disabled && !/^[0-9]{1,10}$/.test(inputBiayaExpress.value)) {
        alert("Biaya Express wajib diisi dengan angka bulat nonnegatif, maksimal 10 digit.");
        inputBiayaExpress.focus();
        return false;
      }
      if (isSelesai) {
        return true;
      }

      if (!inputPelangganEdit || inputPelangganEdit.value.trim().length < 2) {
        alert("Nama pelanggan wajib diisi (minimal 2 karakter)!");
        inputPelangganEdit?.focus();
        return false;
      }
      const hpClean = (inputNomorEdit?.value || "").replace(/[\s\-\(\)\+]/g, "").trim();
      if (!/^(08|62)[0-9]{8,13}$/.test(hpClean)) {
        alert("Nomor WhatsApp tidak valid! Gunakan awalan 08 atau 62 (10–15 digit angka).");
        inputNomorEdit?.focus();
        return false;
      }
      if (!inputAlamatEdit || inputAlamatEdit.value.trim() === "") {
        alert("Alamat pelanggan wajib diisi!");
        inputAlamatEdit?.focus();
        return false;
      }
      if (!inputJenisBarang || inputJenisBarang.value.trim() === "") {
        alert("Jenis barang wajib diisi!");
        inputJenisBarang?.focus();
        return false;
      }
      if (!inputMerek || inputMerek.value.trim() === "") {
        alert("Merek dan spesifikasi wajib diisi!");
        inputMerek?.focus();
        return false;
      }
      if (!inputKeluhan || inputKeluhan.value.trim() === "") {
        alert("Keluhan kerusakan wajib diisi!");
        inputKeluhan?.focus();
        return false;
      }
      if (!inputTglMasuk?.value || !inputTglEstimasi?.value) {
        alert("Tanggal Servis Masuk dan Estimasi Selesai wajib diisi!");
        return false;
      }
      if (inputTglEstimasi.value < inputTglMasuk.value) {
        alert("Tanggal Estimasi Selesai tidak boleh lebih awal dari tanggal Servis Masuk!");
        inputTglEstimasi.focus();
        return false;
      }
      return true;
    }

    if (btnBukaModalSimpan && modalSimpan) {
      btnBukaModalSimpan.addEventListener("click", function() {
        if (!validasiFormEdit() || !formEdit.reportValidity()) return;

        const selectBayar = document.getElementById("selectStatusPembayaran");
        const selectAmbil = document.getElementById("selectStatusPengambilan");
        const noNotaVal = document.getElementById("hiddenNoNota")?.value || "-";
        const layananText = inputLayanan?.value || "Reguler";

        const labelBayar = selectBayar ? selectBayar.options[selectBayar.selectedIndex].text.trim() : "-";
        const labelAmbil = selectAmbil ? selectAmbil.options[selectAmbil.selectedIndex].text.trim() : "-";
        const totalText = displayTotalBiaya ? displayTotalBiaya.textContent.trim() : "Rp 0";

        document.getElementById("previewNotaSimpan").textContent = noNotaVal;
        document.getElementById("previewBayarSimpan").textContent = labelBayar;
        document.getElementById("previewAmbilSimpan").textContent = labelAmbil;
        document.getElementById("previewLayananSimpan").textContent = layananText;
        document.getElementById("previewTotalSimpan").textContent = totalText;

        modalSimpan.style.display = "flex";
      });
    }

    if (btnConfirmSimpan && formEdit) {
      btnConfirmSimpan.addEventListener("click", function() {
        if (!validasiFormEdit() || !formEdit.reportValidity()) return;
        btnConfirmSimpan.disabled = true;
        btnConfirmSimpan.textContent = "Menyimpan...";
        formEdit.submit();
      });
    }

    function hitungTotalBiaya() {
      const jasa = parseInt(inputBiayaJasa?.value || "0", 10) || 0;
      const express = biayaExpressFinal();
      const sparepart = Number(displaySparepart?.getAttribute("data-sparepart") || "0") || 0;

      if (displayBiayaExpress) displayBiayaExpress.textContent = formatRupiah(express);
      if (displayTotalBiaya) displayTotalBiaya.textContent = formatRupiah(jasa + express + sparepart);
    }

    if (inputBiayaJasa) {
      inputBiayaJasa.addEventListener("input", () => {
        hitungTotalBiaya();
        sinkronStatusPengambilan(true);
      });
    }

    inputBiayaExpress?.addEventListener("input", () => { hitungTotalBiaya(); sinkronStatusPengambilan(true); });

    const togglePasswordBtn = document.getElementById("togglePasswordBtn");
    const passwordInput = document.getElementById("passwordPerangkat");
    if (togglePasswordBtn && passwordInput) {
      togglePasswordBtn.addEventListener("click", function() {
        passwordInput.type = passwordInput.type === "password" ? "text" : "password";
      });
    }

    const selectTeknisi = document.getElementById("selectTeknisiAktif");
    const teknisiAvatar = document.getElementById("teknisiAvatarInitial");

    function updateAvatar() {
      if (!selectTeknisi || !teknisiAvatar) return;
      const opt = selectTeknisi.options[selectTeknisi.selectedIndex];
      const nama = opt ? (opt.getAttribute("data-nama") || opt.textContent).trim() : "TK";
      const parts = nama.split(/\s+/);
      let initials = parts[0] ? parts[0].substring(0, 2) : "TK";
      if (parts.length > 1 && parts[1]) initials = parts[0][0] + parts[1][0];
      teknisiAvatar.textContent = initials.toUpperCase();
    }
    if (selectTeknisi) {
      selectTeknisi.addEventListener("change", updateAvatar);
      updateAvatar();
    }

    if (!isSelesai) {
      const kondisiBtns = document.querySelectorAll("#groupKondisiUnit .kondisi-btn");
      const inputKondisi = document.getElementById("inputKondisiUnit");
      kondisiBtns.forEach(btn => {
        btn.addEventListener("click", function() {
          if (this.disabled) return;
          kondisiBtns.forEach(b => {
            b.className = "kondisi-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light-hover text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer";
          });
          this.className = "kondisi-btn py-3 px-4 rounded-2xl bg-tosca-dark text-white-light text-sm font-semibold shadow-xs transition text-center cursor-pointer";
          if (inputKondisi) inputKondisi.value = this.getAttribute("data-val");
        });
      });

      const layananBtns = document.querySelectorAll("#groupLayanan .layanan-btn");
      layananBtns.forEach(btn => {
        btn.addEventListener("click", function() {
          layananBtns.forEach(b => {
            b.className = "layanan-btn py-3 px-4 rounded-2xl border border-white-active bg-white-light-hover text-blue-darker hover:bg-white-hover text-sm font-medium transition text-center cursor-pointer";
          });
          this.className = "layanan-btn py-3 px-4 rounded-2xl bg-tosca-dark text-white-light text-sm font-semibold shadow-xs transition text-center cursor-pointer";
          if (inputLayanan) inputLayanan.value = this.getAttribute("data-val");
          sinkronBiayaExpress();
          hitungTotalBiaya();
        });
      });

      const persetujuanCards = document.querySelectorAll("#groupPersetujuan .persetujuan-card");
      persetujuanCards.forEach(card => {
        card.addEventListener("click", function() {
          persetujuanCards.forEach(c => {
            c.className = "persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border border-white-active bg-white-light-hover cursor-pointer hover:bg-white-hover transition select-none";
            const icon = c.querySelector(".check-box-icon");
            if (icon) icon.className = "check-box-icon w-5 h-5 rounded-md border border-white-active bg-white-light-hover flex items-center justify-center text-xs font-bold text-transparent transition";
            const span = c.querySelector("span");
            if (span) span.className = "text-sm font-medium text-blue-darker";
            const radio = c.querySelector('input[type="radio"]');
            if (radio) radio.checked = false;
          });

          this.className = "persetujuan-card flex items-center gap-2.5 px-4 py-3 rounded-2xl border border-blue-darker/60 bg-white-light-hover cursor-pointer transition select-none";
          const activeIcon = this.querySelector(".check-box-icon");
          if (activeIcon) activeIcon.className = "check-box-icon w-5 h-5 rounded-md bg-tosca-dark text-white-light flex items-center justify-center text-xs font-bold transition";
          const activeSpan = this.querySelector("span");
          if (activeSpan) activeSpan.className = "text-sm font-semibold text-blue-darker";
          const currentRadio = this.querySelector('input[type="radio"]');
          if (currentRadio) currentRadio.checked = true;
        });
      });
    }
    const old = <?= json_encode($oldInput, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    const chipFields = {
      kondisi_unit: '#groupKondisiUnit .kondisi-btn',
      jenis_layanan: '#groupLayanan .layanan-btn'
    };
    Object.entries(old).forEach(([key, value]) => {
      const el = formEdit.elements.namedItem(key);
      if (!el) return;
      if (chipFields[key]) {
        [...document.querySelectorAll(chipFields[key])].find(btn => btn.dataset.val === value && !btn.disabled)?.click();
      } else if (key === 'persetujuan_bongkar') {
        [...formEdit.querySelectorAll('input[name="persetujuan_bongkar"]')].find(r => r.value === value && !r.disabled)?.closest('label')?.click();
      } else if (!el.disabled && !el.readOnly && (el.tagName !== 'SELECT' || [...el.options].some(o => o.value === value && !o.disabled))) {
        el.value = value;
      }
    });
    updateAvatar();
    sinkronBiayaExpress();
    hitungTotalBiaya();
    sinkronStatusPengambilan();
    if (<?= json_encode(str_contains($formError, 'WhatsApp')) ?>) inputNomorEdit?.focus();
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

  #simpanCekFisik[hidden],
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
      fields.forEach(el => el.disabled = true);
      bongkar.disabled = true;
      tambahan.readOnly = true;
      terapkan.hidden = true;
      terapkan.disabled = true;
      document.getElementById('batalCekFisik').textContent = 'Tutup';
      document.getElementById('judulCekFisik').textContent = 'Hasil Checklist Kondisi Fisik';
    }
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
      const wajib = editable && catatan.value.replace(/\r\n?/g, '\n').trim() !== catatan.defaultValue.replace(/\r\n?/g, '\n').trim();
      catatan.setCustomValidity(wajib && (data.state.size !== fields.length || data.duplikat)
        ? 'Lengkapi 13 kondisi fisik tanpa duplikasi melalui checklist.' : '');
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
      const error = jumlah > 255 ? 'Maksimal 255 karakter. Ringkas catatan tambahan terlebih dahulu.'
        : (!lengkap ? 'Lengkapi seluruh 13 kondisi fisik.' : '');
      pesan.textContent = error;
      pesan.hidden = !editable || !error;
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


<?php
require_once __DIR__ . '/../includes/footer.php';
?>

<!-- test -->