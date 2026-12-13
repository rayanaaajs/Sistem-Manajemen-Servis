<?php
// Session hanya menyimpan flash/tampilan; batas percobaan ada di database.
require_once __DIR__ . '/../includes/session.php';

// Jangan cache halaman yang memuat hasil verifikasi atau status penguncian.
header('Cache-Control: no-store');
header('X-SIPASTI-Lacak: dual-lock-v3');

// Muat helper secara eksplisit sebelum view digunakan.
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/koneksi.php';

define('SIPASTI_LACAK_VIEW', true);

$data_servis = null;
$riwayat_list = [];
$pesan_error = '';
$nota_input = '';

$maks_percobaan = 5;
$sisa_detik = 0;
$sisa_percobaan = $maks_percobaan;

// Nomor nota dinormalisasi agar perubahan kapital/spasi tidak membuat bucket baru.
function lacakNota($nilai): string
{
    if (!is_string($nilai)) return '';
    $nota = strtoupper(trim($nilai));
    return preg_match('/^[A-Z0-9-]{1,10}$/D', $nota) === 1 ? $nota : '';
}

// Gunakan alamat koneksi server, bukan header yang bisa dipalsukan klien.
// Jika hosting memakai reverse proxy, REMOTE_ADDR perlu diverifikasi saat deployment.
function lacakIp(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!is_string($ip) || !filter_var($ip, FILTER_VALIDATE_IP)) return 'unknown';
    $bin = inet_pton($ip);
    if ($bin === false) return 'unknown';
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        $bin = substr($bin, 12);
    }
    return inet_ntop($bin) ?: 'unknown';
}

// Scope ditentukan kode, bukan input pengguna. Waktu menggunakan jam database.
function lacakBatas(PDO $pdo, string $scope, string $key, bool $lock = false): array
{
    if ($scope === 'ip') {
        $table = 'public.lacak_rate_limit_ip'; $column = 'ip';
        // IP: kegagalan dalam jendela 5 menit sejak kegagalan terakhir.
        $stale = "OR (kunci_sampai IS NULL AND diperbarui_pada <= clock_timestamp() - interval '5 minutes')";
    } else {
        $table = 'public.lacak_rate_limit'; $column = 'no_nota'; $stale = '';
    }
    $sql = "SELECT CASE WHEN (kunci_sampai IS NOT NULL AND kunci_sampai <= clock_timestamp()) $stale
                THEN 0 ELSE jumlah_gagal END AS jumlah_gagal,
            GREATEST(0, CEIL(EXTRACT(EPOCH FROM kunci_sampai - clock_timestamp())))::integer AS sisa_detik
            FROM $table WHERE $column = :key";
    if ($lock) $sql .= ' FOR UPDATE';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['key' => $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    return $row ?: ['jumlah_gagal' => 0, 'sisa_detik' => 0];
}

function lacakBuatBucket(PDO $pdo, string $scope, string $key): void
{
    [$table, $column] = $scope === 'ip'
        ? ['public.lacak_rate_limit_ip', 'ip'] : ['public.lacak_rate_limit', 'no_nota'];
    $stmt = $pdo->prepare("INSERT INTO $table ($column) VALUES (:key) ON CONFLICT ($column) DO NOTHING");
    $stmt->execute(['key' => $key]);
}

function lacakGagal(PDO $pdo, string $scope, string $key, array $batas): bool
{
    [$table, $column] = $scope === 'ip'
        ? ['public.lacak_rate_limit_ip', 'ip'] : ['public.lacak_rate_limit', 'no_nota'];
    $jumlah = min(5, (int)$batas['jumlah_gagal'] + 1);
    $until = $jumlah === 5 ? "clock_timestamp() + interval '5 minutes'" : 'NULL';
    $stmt = $pdo->prepare("UPDATE $table SET jumlah_gagal = :jumlah, kunci_sampai = $until,
        diperbarui_pada = clock_timestamp() WHERE $column = :key");
    $stmt->execute(['jumlah' => $jumlah, 'key' => $key]);
    return $jumlah === 5;
}

function lacakStatus(PDO $pdo, string $ip, string $nota): array
{
    $batasIp = lacakBatas($pdo, 'ip', $ip);
    $batasNota = $nota !== '' ? lacakBatas($pdo, 'nota', $nota) : ['jumlah_gagal' => 0, 'sisa_detik' => 0];
    $sisaIp = max(0, (int)$batasIp['sisa_detik']);
    $sisa = max($sisaIp, (int)$batasNota['sisa_detik']);
    return ['ok' => true, 'sisa_detik' => $sisa, 'sisa_detik_ip' => $sisaIp,
        'sisa_percobaan' => $sisa > 0 ? 0 : max(0, 5 - max((int)$batasIp['jumlah_gagal'], (int)$batasNota['jumlah_gagal']))];
}

$ipLacak = lacakIp();
$sisa_detik_ip = 0;

// Status hanya membaca penghitung; tidak memperpanjang waktu dan tidak memeriksa PIN.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['aksi_lacak'] ?? null) === 'status') {
    header('Content-Type: application/json; charset=UTF-8');
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    try {
        echo json_encode(lacakStatus($pdo, $ipLacak, lacakNota($_POST['nota'] ?? null)));
    } catch (Throwable $e) {
        error_log('lacak status: ' . $e->getMessage());
        http_response_code(503);
        echo json_encode(['ok' => false, 'message' => 'Verifikasi sementara tidak tersedia. Silakan coba lagi.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $flashLacak = $_SESSION['flash_lacak'] ?? [];
    unset($_SESSION['flash_lacak']);
    $pesan_error = (string)($flashLacak['pesan'] ?? '');
    $nota_input = lacakNota($flashLacak['nota'] ?? $_SESSION['lacak_nota_terakhir'] ?? '');
    try {
        $status = lacakStatus($pdo, $ipLacak, $nota_input);
        $sisa_detik = $status['sisa_detik'];
        $sisa_detik_ip = $status['sisa_detik_ip'];
        $sisa_percobaan = $status['sisa_percobaan'];
        if ($sisa_detik > 0) $pesan_error = 'Terlalu banyak percobaan.';
        elseif ($pesan_error === 'Terlalu banyak percobaan.') $pesan_error = '';
    } catch (Throwable $e) {
        error_log('lacak GET: ' . $e->getMessage());
        $pesan_error = 'Verifikasi sementara tidak tersedia. Silakan coba lagi.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nota_input = lacakNota($_POST['nota'] ?? null);
    $pin_input = is_string($_POST['pin_verifikasi'] ?? null) ? trim($_POST['pin_verifikasi']) : '';
    $_SESSION['lacak_nota_terakhir'] = $nota_input;
    try {
        $pdo->beginTransaction();
        // Selalu lock IP terlebih dahulu, lalu nota. Jangan percaya hasil precheck browser.
        lacakBuatBucket($pdo, 'ip', $ipLacak);
        $batasIp = lacakBatas($pdo, 'ip', $ipLacak, true);
        $batasNota = ['jumlah_gagal' => 0, 'sisa_detik' => 0];
        if ((int)$batasIp['sisa_detik'] === 0 && $nota_input !== '') {
            lacakBuatBucket($pdo, 'nota', $nota_input);
            $batasNota = lacakBatas($pdo, 'nota', $nota_input, true);
        }
        if ((int)$batasIp['sisa_detik'] > 0 || (int)$batasNota['sisa_detik'] > 0) {
            // Tidak menghitung ulang atau memperpanjang kunci yang sedang aktif.
            $pesan_error = 'Terlalu banyak percobaan.';
            $pdo->commit();
        } else {
            $servis = null;
            $valid = false;
            if ($nota_input !== '' && preg_match('/^[0-9]{4}$/D', $pin_input) === 1) {
                $stmt = $pdo->prepare("
                    SELECT s.no_nota AS nota, p.nama_pelanggan AS pelanggan,
                           p.no_hp AS no_hp,
                           CONCAT_WS(' ', s.jenis_barang, s.merek_dan_spesifikasi) AS perangkat,
                           s.keluhan_kerusakan AS keluhan, s.tanggal_masuk AS tanggal_masuk,
                           s.estimasi_pengambilan AS estimasi, s.status_pengerjaan AS status,
                           s.jenis_layanan AS layanan
                    FROM public.servis s JOIN public.pelanggan p ON p.id_pelanggan = s.id_pelanggan
                    WHERE s.no_nota = :nota LIMIT 1
                ");
                $stmt->execute(['nota' => $nota_input]);
                $servis = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($servis) {
                    $digits = preg_replace('/\D/', '', (string)$servis['no_hp']);
                    $pin_database = strlen($digits) >= 4 ? substr($digits, -4) : '';
                    $valid = $pin_database !== '' && hash_equals($pin_database, $pin_input);
                }
            }
            if ($valid) {
                unset($servis['no_hp']);
                $stmt = $pdo->prepare("
                    SELECT status_pengerjaan AS status, keterangan AS deskripsi, waktu_update AS waktu
                    FROM public.tracking_servis WHERE no_nota = :nota ORDER BY waktu_update ASC, id_tracking ASC
                ");
                $stmt->execute(['nota' => $servis['nota']]);
                $riwayat = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $stmt = $pdo->prepare('UPDATE public.lacak_rate_limit SET jumlah_gagal = 0, kunci_sampai = NULL, diperbarui_pada = clock_timestamp() WHERE no_nota = :nota');
                $stmt->execute(['nota' => $nota_input]);
                // PIN benar mereset nota, bukan kegagalan gabungan IP; cegah reset dengan nota lain.
                $pdo->commit();
                $data_servis = $servis;
                $riwayat_list = $riwayat;
                unset($_SESSION['lacak_nota_terakhir']);
            } else {
                // Termasuk format salah dan nota tidak ditemukan: selalu dihitung di IP.
                $kunciIp = lacakGagal($pdo, 'ip', $ipLacak, $batasIp);
                $kunciNota = $nota_input !== '' && lacakGagal($pdo, 'nota', $nota_input, $batasNota);
                $pesan_error = ($kunciIp || $kunciNota) ? 'Terlalu banyak percobaan.' : 'Nomor nota atau PIN tidak sesuai.';
                $pdo->commit();
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('lacak_servis: ' . $e->getMessage());
        $data_servis = null;
        $riwayat_list = [];
        $pesan_error = 'Verifikasi sementara tidak tersedia. Silakan coba lagi.';
    }
    if (!$data_servis) {
        $_SESSION['flash_lacak'] = ['pesan' => $pesan_error, 'nota' => $nota_input];
        header('Location: /lacak', true, 303);
        exit;
    }
}

// ======================================================
// AMBIL KONTEN WEBSITE DARI DATABASE
// ======================================================

require_once __DIR__ . '/../includes/konten_icons.php';

$konten_informasi = [];
$konten_langkah = [];
$konten_error = false;

// Konten hanya diperlukan pada halaman utama pencarian.
if (!$data_servis) {
    try {
        $stmtKonten = $pdo->query("
            SELECT
                kategori,
                judul,
                deskripsi,
                icon
            FROM public.konten_website
            WHERE is_active = TRUE
            ORDER BY kategori, urutan, id_konten
        ");

        foreach (
            $stmtKonten->fetchAll(PDO::FETCH_ASSOC) as $card
        ) {
            if ($card['kategori'] === 'informasi') {
                $konten_informasi[] = $card;

            } elseif ($card['kategori'] === 'cara_kerja') {
                $konten_langkah[] = $card;
            }
        }

    } catch (PDOException $e) {
        error_log(
            'konten_website publik: ' . $e->getMessage()
        );

        $konten_error = true;
    }
}

// Semua markup halaman berada di file view.
require_once __DIR__ . '/../includes/header_pelanggan.php';
require __DIR__ . '/lacak_view.php';
