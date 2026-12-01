<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/master_rules.php';
masterAdmin();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); http_response_code(405); exit('Gunakan POST.'); }
masterVerify();
try {
    $id = masterId($_POST['id'] ?? null);
    if ($id === (int)$_SESSION['user_id']) throw new DomainException('Akun sendiri tidak dapat dihapus.');
    $pdo->beginTransaction(); sipLock($pdo);
    $stmt = $pdo->prepare('SELECT peran FROM karyawan WHERE id_karyawan=:id FOR UPDATE');
    $stmt->execute(['id'=>$id]); $row=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || strtolower((string)$row['peran']) !== 'teknisi') throw new DomainException('Karyawan tidak dapat dihapus: akun admin atau pernah memiliki servis.');
    foreach (['servis','tracking_servis'] as $table) {
        $stmt=$pdo->prepare("SELECT 1 FROM $table WHERE id_karyawan=:id LIMIT 1");
        $stmt->execute(['id'=>$id]); if ($stmt->fetchColumn()) throw new DomainException('Karyawan memiliki riwayat servis.');
    }
    $stmt=$pdo->prepare('DELETE FROM karyawan WHERE id_karyawan=:id'); $stmt->execute(['id'=>$id]);
    if ($stmt->rowCount()!==1) throw new DomainException('Karyawan tidak ditemukan.');
    $pdo->commit(); masterRedirect('Karyawan berhasil dihapus.','/admin/karyawan');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('hapus_karyawan.php: '.$e->getMessage());
    masterRedirect($e instanceof DomainException ? $e->getMessage() : 'Gagal menghapus karyawan.','/admin/karyawan');
}
