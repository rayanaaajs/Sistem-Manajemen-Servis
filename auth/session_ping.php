<?php
// Endpoint session saja; status tidak memperpanjang waktu idle.
require_once __DIR__ . '/../includes/session.php';
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=UTF-8');

function hasilSesi(int $kode, array $data): void
{
    http_response_code($kode);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    hasilSesi(405, ['ok' => false]);
}
if (!isset($_SESSION['user_id'])) {
    hasilSesi(401, ['ok' => false, 'message' => 'Sesi login tidak tersedia. Silakan masuk kembali.']);
}
$token = $_POST['token'] ?? null;
$tokenSesi = $_SESSION['session_ping_token'] ?? null;
if (!is_string($token) || !is_string($tokenSesi) || $tokenSesi === '' || !hash_equals($tokenSesi, $token)) {
    hasilSesi(403, ['ok' => false, 'message' => 'Sesi halaman telah berubah. Muat ulang atau masuk kembali.']);
}
$aksi = $_POST['action'] ?? null;
if (!in_array($aksi, ['status', 'touch'], true)) hasilSesi(400, ['ok' => false]);
if (sipasti_sisa_sesi() <= 0) {
    $pesan = 'Sesi berakhir karena tidak aktif. Silakan masuk lagi.';
    sipasti_akhiri_sesi($pesan);
    hasilSesi(401, ['ok' => false, 'message' => $pesan]);
}
if ($aksi === 'touch') {
    // Gunakan validasi akun yang sama dengan halaman terproteksi.
    define('SIPASTI_SESSION_JSON', true);
    require_once __DIR__ . '/../includes/auth.php';
}
hasilSesi(200, ['ok' => true, 'remaining' => sipasti_sisa_sesi()]);
