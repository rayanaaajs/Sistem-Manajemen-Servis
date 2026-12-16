<?php
require_once __DIR__ . '/session.php';
header('Cache-Control: no-store');

// Heartbeat memakai respons JSON, halaman biasa tetap diarahkan ke login.
function sipasti_auth_gagal(string $pesan, int $kode = 401): void
{
    if (defined('SIPASTI_SESSION_JSON') && SIPASTI_SESSION_JSON) {
        http_response_code($kode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => false, 'message' => $pesan]);
        exit;
    }
    if ($kode === 503) {
        http_response_code(503);
        exit($pesan);
    }
    header('Location: /login', true, 303);
    exit;
}

if (!isset($_SESSION['user_id'])) {
    sipasti_auth_gagal('Sesi login tidak tersedia. Silakan masuk kembali.');
}

if (sipasti_sisa_sesi() <= 0) {
    $pesan = 'Sesi berakhir karena tidak aktif. Silakan masuk lagi.';
    sipasti_akhiri_sesi($pesan);
    sipasti_auth_gagal($pesan);
}

// Identifikasi role dan halaman
$__role = strtolower((string) ($_SESSION['role'] ?? ''));
$__folder = basename(dirname($_SERVER['SCRIPT_FILENAME']));
$__file = basename($_SERVER['SCRIPT_FILENAME']);

// Halaman bersama yang dapat diakses admin dan teknisi
$__halaman_bersama = [
    'admin/riwayat.php'
];

$__halaman_aktif = $__folder . '/' . $__file;

$__akses_bersama =
    in_array($__halaman_aktif, $__halaman_bersama, true) &&
    in_array($__role, ['admin', 'teknisi'], true);

// Pembatasan akses berdasarkan folder
if (
    in_array($__folder, ['admin', 'teknisi'], true) &&
    $__role !== $__folder &&
    !$__akses_bersama
) {
    http_response_code(403);
    exit('403 - Anda tidak punya akses ke halaman ini.');
}

// Cek status aktual agar sesi lama teknisi yang dinonaktifkan tidak tetap bisa digunakan.
require_once __DIR__ . '/koneksi.php';
try {
    $stmtAuth = $pdo->prepare('SELECT peran, status FROM karyawan WHERE id_karyawan = :id');
    $stmtAuth->execute(['id'=>(int)$_SESSION['user_id']]);
    $akunAuth = $stmtAuth->fetch(PDO::FETCH_ASSOC);
    if (!$akunAuth || strtolower(trim((string)($akunAuth['status'] ?? 'Aktif'))) !== 'aktif' || strtolower((string)$akunAuth['peran']) !== $__role) {
        $pesan = 'Akun tidak aktif atau hak akses berubah. Silakan masuk kembali.';
        sipasti_akhiri_sesi($pesan);
        sipasti_auth_gagal($pesan);
    }
} catch (PDOException $e) {
    error_log('auth.php: '.$e->getMessage());
    sipasti_auth_gagal('Layanan sementara tidak tersedia.', 503);
}

// Perpanjang hanya sesudah akun dan hak akses berhasil diverifikasi.
$_SESSION['aktif_terakhir'] = time();
