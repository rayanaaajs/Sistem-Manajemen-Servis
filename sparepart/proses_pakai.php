<?php
require_once __DIR__ . '/../includes/auth.php';
if (strtolower((string)($_SESSION['role'] ?? '')) !== 'teknisi') {
    http_response_code(403);
    exit('Akses hanya untuk teknisi.');
}

require_once __DIR__ . '/../includes/koneksi.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /teknisi/dashboard.php');
    exit;
}

$nota = trim((string) ($_POST['nota'] ?? ''));
$idKaryawan = (int) ($_SESSION['user_id'] ?? 0);
$idSparepart = filter_var($_POST['id_sparepart'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$jumlah = filter_var($_POST['jumlah'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$tokenForm = (string) ($_POST['csrf_pakai_sparepart'] ?? '');
$tokenSesi = (string) ($_SESSION['csrf_pakai_sparepart'] ?? '');

function redirectPakai(string $nota, string $pesan): never
{
    $_SESSION['flash_pakai'] = ['tipe' => 'error', 'pesan' => $pesan];
    header('Location: /sparepart/pakai.php?nota=' . urlencode($nota));
    exit;
}

if ($nota === '' || strlen($nota) > 10 || $idKaryawan <= 0) {
    redirectPakai($nota, 'Nomor nota atau sesi login tidak valid.');
}
if ($tokenForm === '' || $tokenSesi === '' || !hash_equals($tokenSesi, $tokenForm)) {
    redirectPakai($nota, 'Token keamanan tidak valid. Muat ulang halaman dan coba lagi.');
}
if ($idSparepart === false || $jumlah === false) {
    redirectPakai($nota, 'Sparepart atau jumlah pemakaian tidak valid.');
}

try {
    $pdo->beginTransaction();

    // Procedure mengunci dan memvalidasi servis, lalu mengubah stok dan detail secara atomik.
    $stmt = $pdo->prepare('CALL public.sp_pakai_sparepart(CAST(:nota AS varchar), CAST(:karyawan AS integer), CAST(:sparepart AS integer), CAST(:jumlah AS integer))');
    $stmt->execute(['nota' => $nota, 'karyawan' => $idKaryawan, 'sparepart' => $idSparepart, 'jumlah' => $jumlah]);
    $stmt->closeCursor();

    $pdo->commit();
    $_SESSION['flash_servis'] = ['tipe' => 'success', 'pesan' => 'Sparepart berhasil ditambahkan. Stok otomatis berkurang.'];
    header('Location: /teknisi/edit_servis.php?nota=' . urlencode($nota));
    exit;
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pesan = 'Gagal memproses pemakaian sparepart. Silakan coba lagi.';
    if (($e->errorInfo[0] ?? '') === 'PZ001'
        && preg_match('/SIPASTI: ([^\r\n]+)/', (string) ($e->errorInfo[2] ?? ''), $match)
    ) {
        $pesan = $match[1];
    } else {
        error_log('proses_pakai.php: ' . $e->getMessage());
    }
    redirectPakai($nota, $pesan);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('proses_pakai.php: ' . $e->getMessage());
    redirectPakai($nota, 'Gagal menyimpan penggunaan sparepart. Silakan coba lagi.');
}
