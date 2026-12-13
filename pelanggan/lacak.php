<?php
// Session hanya menyimpan flash/tampilan; batas percobaan ada di database.
require_once __DIR__ . '/../includes/session.php';

// Jangan cache halaman yang memuat hasil verifikasi atau status penguncian.
header('Cache-Control: no-store');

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

// Waktu dihitung oleh database, bukan browser atau jam instance PHP.
function lacakBatas(PDO $pdo, string $nota, bool $kunci = false): array
{
    $sql = "SELECT jumlah_gagal,
        GREATEST(0, CEIL(EXTRACT(EPOCH FROM kunci_sampai - clock_timestamp())))::integer AS sisa_detik,
        CASE WHEN kunci_sampai IS NOT NULL THEN 1 ELSE 0 END AS pernah_kunci
        FROM public.lacak_rate_limit WHERE no_nota = :nota";
    if ($kunci) $sql .= ' FOR UPDATE';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['nota' => $nota]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    return $row ?: ['jumlah_gagal' => 0, 'sisa_detik' => 0, 'pernah_kunci' => 0];
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $flashLacak = $_SESSION['flash_lacak'] ?? [];
    unset($_SESSION['flash_lacak']);
    $pesan_error = (string) ($flashLacak['pesan'] ?? '');
    $nota_input = lacakNota($flashLacak['nota'] ?? $_SESSION['lacak_nota_terakhir'] ?? '');
    if ($nota_input !== '') {
        try {
            $batas = lacakBatas($pdo, $nota_input);
            $sisa_detik = max(0, (int) $batas['sisa_detik']);
            $sisa_percobaan = $sisa_detik > 0 ? 0 : ((int) $batas['pernah_kunci'] === 1 ? $maks_percobaan : max(0, $maks_percobaan - (int) $batas['jumlah_gagal']));
            if ($sisa_detik === 0 && $pesan_error === 'Terlalu banyak percobaan.') $pesan_error = '';
        } catch (Throwable $e) {
            error_log('lacak_batas GET: ' . $e->getMessage());
            $pesan_error = 'Verifikasi sementara tidak tersedia. Silakan coba lagi.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nota_input = lacakNota($_POST['nota'] ?? null);
    $pin_input = is_string($_POST['pin_verifikasi'] ?? null) ? trim($_POST['pin_verifikasi']) : '';
    $_SESSION['lacak_nota_terakhir'] = $nota_input;

    // Format nota yang tidak mungkin valid tidak menyentuh data servis.
    if ($nota_input === '') {
        $pesan_error = 'Nomor nota atau PIN tidak sesuai.';
    } else {
        try {
            $pdo->beginTransaction();
            // Satu baris per nota (termasuk nota yang tidak ditemukan agar pesan tetap seragam).
            // INSERT + FOR UPDATE dalam satu transaksi menghindari race antar browser/instance.
            $stmt = $pdo->prepare('INSERT INTO public.lacak_rate_limit (no_nota) VALUES (:nota) ON CONFLICT (no_nota) DO NOTHING');
            $stmt->execute(['nota' => $nota_input]);
            $batas = lacakBatas($pdo, $nota_input, true);

            if ((int) $batas['sisa_detik'] > 0) {
                // PIN benar pun tidak boleh membuka kunci sebelum waktunya.
                // Percobaan tambahan tidak memperpanjang masa kunci.
                $pesan_error = 'Terlalu banyak percobaan.';
                $pdo->commit();
            } else {
                $jumlah_gagal = (int) $batas['pernah_kunci'] === 1 ? 0 : (int) $batas['jumlah_gagal'];
                $servis = null;
                $valid = false;
                if (preg_match('/^[0-9]{4}$/D', $pin_input) === 1) {
                    $stmt = $pdo->prepare("
                        SELECT s.no_nota AS nota, p.nama_pelanggan AS pelanggan,
                               p.no_hp AS no_hp,
                               CONCAT_WS(' ', s.jenis_barang, s.merek_dan_spesifikasi) AS perangkat,
                               s.keluhan_kerusakan AS keluhan, s.tanggal_masuk AS tanggal_masuk,
                               s.estimasi_pengambilan AS estimasi, s.status_pengerjaan AS status,
                               s.jenis_layanan AS layanan
                        FROM public.servis s
                        JOIN public.pelanggan p ON p.id_pelanggan = s.id_pelanggan
                        WHERE s.no_nota = :nota LIMIT 1
                    ");
                    $stmt->execute(['nota' => $nota_input]);
                    $servis = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($servis) {
                        $digits = preg_replace('/\D/', '', (string) $servis['no_hp']);
                        $pin_database = strlen($digits) >= 4 ? substr($digits, -4) : '';
                        $valid = $pin_database !== '' && hash_equals($pin_database, $pin_input);
                    }
                }

                if ($valid) {
                    unset($servis['no_hp']);
                    $stmt = $pdo->prepare("
                        SELECT status_pengerjaan AS status, keterangan AS deskripsi, waktu_update AS waktu
                        FROM public.tracking_servis WHERE no_nota = :nota
                        ORDER BY waktu_update ASC, id_tracking ASC
                    ");
                    $stmt->execute(['nota' => $servis['nota']]);
                    $riwayat = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $stmt = $pdo->prepare('UPDATE public.lacak_rate_limit SET jumlah_gagal = 0, kunci_sampai = NULL, diperbarui_pada = clock_timestamp() WHERE no_nota = :nota');
                    $stmt->execute(['nota' => $nota_input]);
                    $pdo->commit();
                    $data_servis = $servis;
                    $riwayat_list = $riwayat;
                    unset($_SESSION['lacak_nota_terakhir']);
                } else {
                    $jumlah_gagal++;
                    if ($jumlah_gagal >= $maks_percobaan) {
                        $stmt = $pdo->prepare("UPDATE public.lacak_rate_limit
                            SET jumlah_gagal = 5, kunci_sampai = clock_timestamp() + interval '5 minutes', diperbarui_pada = clock_timestamp()
                            WHERE no_nota = :nota");
                        $stmt->execute(['nota' => $nota_input]);
                        $pesan_error = 'Terlalu banyak percobaan.';
                    } else {
                        $stmt = $pdo->prepare('UPDATE public.lacak_rate_limit SET jumlah_gagal = :jumlah, kunci_sampai = NULL, diperbarui_pada = clock_timestamp() WHERE no_nota = :nota');
                        $stmt->execute(['jumlah' => $jumlah_gagal, 'nota' => $nota_input]);
                        $pesan_error = 'Nomor nota atau PIN tidak sesuai.';
                    }
                    $pdo->commit();
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            // Fail closed: jangan izinkan verifikasi jika penghitung tidak tersedia.
            error_log('lacak_servis: ' . $e->getMessage());
            $data_servis = null;
            $riwayat_list = [];
            $pesan_error = 'Verifikasi sementara tidak tersedia. Silakan coba lagi.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$data_servis) {
    $_SESSION['flash_lacak'] = ['pesan' => $pesan_error, 'nota' => $nota_input];
    header('Location: /lacak', true, 303);
    exit;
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
