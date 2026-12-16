<?php

require_once __DIR__ . '/../includes/auth.php';
$role = strtolower((string)($_SESSION['role'] ?? ''));
$isAdminKoreksi = $role === 'admin';
if (!in_array($role, ['admin','teknisi'], true)) {
    http_response_code(403);
    exit('Akses ditolak.');
}

require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/antrean_rules.php';

// Hanya menerima request POST.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . ($isAdminKoreksi ? '/admin/dashboard' : '/teknisi/dashboard'));
    exit;
}

// ========================================
// ========================================

$nota = (is_string($_POST['nota'] ?? null) ? trim($_POST['nota']) : '');
$idKaryawan = (int) ($_SESSION['user_id'] ?? 0);

$idDetail = filter_var(
    $_POST['id_detail'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

$tokenForm = is_string($_POST['csrf_edit_servis'] ?? null) ? $_POST['csrf_edit_servis'] : '';
$tokenSesi = (string) ($_SESSION['csrf_edit_servis'] ?? '');

// Jalur Admin terpisah dari pemakaian teknisi. Identitas selalu dari sesi.
if ($isAdminKoreksi) {
    sipVerifyCsrf();
    try {
        if ($nota === '' || strlen($nota)>10 || $idKaryawan<=0 || $idDetail === false) throw new DomainException('Data koreksi atau token tidak valid.');
        $pdo->beginTransaction();
        sipVerifikasiKoreksi($pdo, $nota);
        $stmt = $pdo->prepare("CALL public.sp_koreksi_sparepart_finalisasi(CAST(:nota AS varchar), CAST(:aktor AS integer), 'Hapus', CAST(:id AS integer), CAST(:jumlah AS integer), CAST(NULL AS varchar))");
        $stmt->execute(['nota'=>$nota,'aktor'=>$idKaryawan,'id'=>$idDetail,'jumlah'=>0]);
        $stmt->closeCursor();
        $pdo->commit();
        $_SESSION['flash_koreksi_sparepart'] = ['tipe'=>'success','pesan'=>'Pemakaian sparepart berhasil dihapus. Stok dan tagihan telah diperbarui.'];
        header('Location: ' . sipUrlFinalisasi($nota, $_POST), true, 303);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pesan = 'Gagal menyimpan koreksi sparepart. Silakan coba lagi.';
        if ($e instanceof DomainException) $pesan = $e->getMessage();
        elseif ($e instanceof PDOException && ($e->errorInfo[0] ?? '') === 'PZ001' && preg_match('/SIPASTI: ([^\r\n]+)/', (string)($e->errorInfo[2] ?? ''), $match)) $pesan = $match[1];
        else error_log('Koreksi sparepart: ' . $e->getMessage());
        $_SESSION['flash_koreksi_sparepart'] = ['tipe'=>'error','pesan'=>$pesan];
        header('Location: ' . sipUrlFinalisasi($nota, $_POST), true, 303);
        exit;
    }
}

// ========================================
// HELPER REDIRECT
// ========================================

function redirectEditServis(
    string $nota,
    string $tipe,
    string $pesan
): never {
    $_SESSION['flash_servis'] = [
        'tipe' => $tipe,
        'pesan' => $pesan
    ];

    header(
        'Location: /teknisi/edit-servis?nota=' .
            urlencode($nota)
    );
    exit;
}

// ========================================
// VALIDASI AWAL
// ========================================

if ($nota === '' || strlen($nota) > 10 || $idKaryawan <= 0) {
    redirectEditServis(
        $nota,
        'error',
        'Nomor nota atau sesi login tidak valid.'
    );
}

if (
    $tokenForm === '' ||
    $tokenSesi === '' ||
    !hash_equals($tokenSesi, $tokenForm)
) {
    redirectEditServis(
        $nota,
        'error',
        'Token keamanan tidak valid. Muat ulang halaman.'
    );
}

if ($idDetail === false) {
    redirectEditServis(
        $nota,
        'error',
        'ID pemakaian sparepart tidak valid.'
    );
}

// ========================================
// PROSES HAPUS SPAREPART
// ========================================

try {
    $pdo->beginTransaction();

    // Procedure mengunci dan memvalidasi servis, lalu mengubah stok dan detail secara atomik.
    $stmt = $pdo->prepare('CALL public.sp_hapus_pemakaian_sparepart(CAST(:nota AS varchar), CAST(:karyawan AS integer), CAST(:detail AS integer))');
    $stmt->execute(['nota' => $nota, 'karyawan' => $idKaryawan, 'detail' => $idDetail]);
    $stmt->closeCursor();

    $pdo->commit();

    redirectEditServis(
        $nota,
        'success',
        'Sparepart berhasil dihapus dan stok telah dikembalikan.'
    );
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $pesan = 'Gagal memproses pemakaian sparepart. Silakan coba lagi.';
    if (($e->errorInfo[0] ?? '') === 'PZ001'
        && preg_match('/SIPASTI: ([^\r\n]+)/', (string) ($e->errorInfo[2] ?? ''), $match)
    ) {
        $pesan = $match[1];
    } else {
        error_log('hapus_pakai.php: ' . $e->getMessage());
    }
    redirectEditServis($nota, 'error', $pesan);
} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'hapus_pakai.php: ' . $e->getMessage()
    );

    redirectEditServis(
        $nota,
        'error',
        'Terjadi kesalahan saat menghapus sparepart.'
    );
}
