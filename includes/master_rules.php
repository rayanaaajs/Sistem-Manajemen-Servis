<?php
require_once __DIR__ . '/antrean_rules.php';

function masterAdmin(): void {
    if (strtolower((string)($_SESSION['role'] ?? '')) !== 'admin') {
        http_response_code(403); exit('Akses ditolak.');
    }
}
function masterCsrf(): string {
    if (empty($_SESSION['csrf_admin_master'])) $_SESSION['csrf_admin_master'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_admin_master'];
}
function masterVerify(): void {
    masterAdmin();
    $token = $_POST['csrf_admin_master'] ?? null;
    if (!is_string($token) || !hash_equals(masterCsrf(), $token)) {
        http_response_code(403); exit('Token CSRF tidak valid. Muat ulang halaman.');
    }
}
function masterPost(string $key, string $default = ''): string {
    return sipPost($key, $default);
}
function masterId($value): int {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($id === false) throw new DomainException('ID tidak valid.');
    return $id;
}
function masterHtml(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function masterJson($value): string {
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}
function masterRedirect(string $message, string $url): void {
    echo '<script>alert('.masterJson($message).'); window.location.replace('.masterJson($url).');</script>'; exit;
}
function masterAktifSql(): string {
    return "LOWER(TRIM(COALESCE(status_pengerjaan,''))) NOT IN ('selesai','dibatalkan')";
}
function masterUnitAktif(PDO $pdo, int $id): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM servis WHERE id_karyawan=:id AND '.masterAktifSql());
    $stmt->execute(['id'=>$id]); return (int)$stmt->fetchColumn();
}
function masterCanDeleteKaryawan(array $row): bool {
    return strtolower((string)($row['peran'] ?? '')) === 'teknisi' && (int)($row['pernah'] ?? 1) === 0 && (int)($row['unit_aktif'] ?? 0) === 0;
}

// Dipakai modal dan halaman Tambah/Edit Pelanggan agar validasi tidak berbeda.
function masterSavePelanggan(PDO $pdo, int $id, string $nama, string $hp, string $alamat): void {
    $nama=trim($nama); $hp=sipPhone($hp); $alamat=trim($alamat);
    if (sipLength($nama)<2 || $alamat==='') throw new DomainException('Nama minimal 2 karakter dan alamat wajib diisi.');
    $pdo->beginTransaction(); sipLock($pdo);
    if ($id>0) {
        $stmt=$pdo->prepare('SELECT id_pelanggan FROM pelanggan WHERE id_pelanggan=:id FOR UPDATE');
        $stmt->execute(['id'=>$id]);
        if (!$stmt->fetchColumn()) throw new DomainException('Pelanggan tidak ditemukan.');
    }
    $stmt=$pdo->prepare('SELECT 1 FROM pelanggan WHERE no_hp=:hp AND id_pelanggan<>:id LIMIT 1');
    $stmt->execute(['hp'=>$hp,'id'=>$id]);
    if ($stmt->fetchColumn()) throw new DomainException('Nomor WhatsApp sudah terdaftar pada pelanggan lain.');
    $params=['nama'=>$nama,'hp'=>$hp,'alamat'=>$alamat];
    if ($id===0) $stmt=$pdo->prepare('INSERT INTO pelanggan(nama_pelanggan,no_hp,alamat) VALUES (:nama,:hp,:alamat)');
    else { $stmt=$pdo->prepare('UPDATE pelanggan SET nama_pelanggan=:nama,no_hp=:hp,alamat=:alamat WHERE id_pelanggan=:id'); $params['id']=$id; }
    $stmt->execute($params); $pdo->commit();
}
