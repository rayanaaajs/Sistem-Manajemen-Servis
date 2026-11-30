<?php
// Aturan lifecycle yang dipakai bersama oleh halaman admin.
function sipTerminal(array $s): bool
{
    return in_array($s['status_pengerjaan'] ?? '', ['Selesai', 'Dibatalkan'], true);
}
function sipLunas(array $s): bool
{
    return ($s['status_pembayaran'] ?? '') === 'Lunas';
}
function sipDiambil(array $s): bool
{
    return ($s['status_pengambilan'] ?? '') === 'Sudah Diambil';
}
function sipBebasTagihan(array $s): bool
{
    return ($s['status_pengerjaan'] ?? '') === 'Dibatalkan'
        && (float) ($s['biaya_jasa'] ?? 0) + (float) ($s['biaya_urgent'] ?? 0) + (float) ($s['sparepart_total'] ?? 0) == 0.0;
}
function sipTutup(array $s): bool
{
    return sipTerminal($s) && sipDiambil($s) && (sipLunas($s) || sipBebasTagihan($s));
}
function sipSqlTerminal(): string
{
    return "s.status_pengerjaan IN ('Selesai', 'Dibatalkan')";
}
function sipSqlBebasTagihan(): string
{
    return "(s.status_pengerjaan = 'Dibatalkan' AND COALESCE(s.biaya_jasa, 0) + COALESCE(s.biaya_urgent, 0)
            + COALESCE((SELECT SUM(ds.subtotal_harga) FROM detail_servis ds WHERE ds.no_nota = s.no_nota), 0) = 0)";
}
function sipSqlTutup(): string
{
    return "(" . sipSqlTerminal() . " AND COALESCE(v.status_pengambilan, '') = 'Sudah Diambil'
        AND (COALESCE(v.status_pembayaran, '') = 'Lunas' OR " . sipSqlBebasTagihan() . "))";
}
function sipPost(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $default;
    if (!is_string($value)) throw new DomainException('Format input tidak valid.');
    return trim($value);
}
function sipCsrf(): string
{
    if (empty($_SESSION['csrf_admin_antrean'])) $_SESSION['csrf_admin_antrean'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_admin_antrean'];
}
function sipVerifyCsrf(): void
{
    $token = $_POST['csrf_admin_antrean'] ?? null;
    if (!is_string($token) || empty($_SESSION['csrf_admin_antrean']) || !hash_equals($_SESSION['csrf_admin_antrean'], $token)) {
        http_response_code(403);
        exit('Token CSRF tidak valid. Muat ulang halaman.');
    }
}
function sipTanggal(string $value): string
{
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) throw new DomainException('Tanggal tidak valid.');
    return $value;
}
function sipTeknisi(PDO $pdo, int $id, bool $aktif = true): void
{
    $sql = "SELECT id_karyawan FROM karyawan WHERE id_karyawan = :id AND LOWER(peran) = 'teknisi'";
    if ($aktif) $sql .= " AND LOWER(COALESCE(status, 'aktif')) = 'aktif'";
    $stmt = $pdo->prepare($sql . ' FOR SHARE');
    $stmt->execute(['id' => $id]);
    if (!$stmt->fetchColumn()) throw new DomainException('Teknisi tidak valid atau tidak aktif.');
}
function sipLock(PDO $pdo): void
{
    $pdo->query('SELECT pg_advisory_xact_lock(731503, 1)')->closeCursor();
}
function sipSnapshot(array $s): string
{
    $keys = ['no_nota', 'status_pengerjaan', 'persetujuan_pelanggan', 'id_pelanggan', 'id_karyawan', 'tanggal_masuk', 'estimasi_pengambilan', 'jenis_layanan', 'biaya_jasa', 'biaya_urgent', 'status_pembayaran', 'status_pengambilan', 'tanggal_diambil', 'jenis_barang', 'merek_dan_spesifikasi', 'kelengkapan_barang', 'kondisi_awal_unit', 'password_perangkat', 'keluhan_kerusakan', 'catatan_cek_fisik', 'persetujuan_bongkar', 'nama_pelanggan', 'no_hp', 'alamat'];
    $values = [];
    foreach ($keys as $k) $values[$k] = $s[$k] ?? null;
    return hash_hmac('sha256', serialize($values), sipCsrf());
}
function sipLength(string $s): int
{
    return function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
}
function sipPhone(string $value): string
{
    $value = preg_replace('/[\s\-()+]/', '', $value);
    if (!preg_match('/^(08|62)[0-9]{8,13}$/D', $value)) throw new DomainException('Nomor WhatsApp tidak valid.');
    return $value;
}
function sipBiaya(string $value): int
{
    if (!preg_match('/^[0-9]{1,10}$/D', $value)) throw new DomainException('Biaya jasa harus angka bulat nonnegatif, maksimal 10 digit.');
    return (int) $value;
}
function sipBolehHapus(array $s): bool
{
    return ($s['status_pengerjaan'] ?? '') === 'Menunggu' && !sipLunas($s) && !sipDiambil($s)
        && (float) ($s['biaya_jasa'] ?? 0) == 0.0 && (int) ($s['jumlah_detail'] ?? 0) === 0
        && (int) ($s['jumlah_tracking'] ?? 0) <= 1;
}

function sipIzinBongkar(PDO $pdo, string $izin, string $sebelumnya = ''): string
{
    $tolak = $izin === 'tidak_setuju';
    $isTolak = static fn(string $v): bool => str_contains(strtolower($v), 'tidak') || str_contains(strtolower($v), 'tolak') || strtolower($v) === 'no';
    if ($sebelumnya !== '' && $isTolak($sebelumnya) === $tolak) return $sebelumnya;
    $stmt = $pdo->query("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid='public.servis'::regclass AND contype='c' AND conname IN ('servis_persetujuan_barang_check','servis_persetujuan_bongkar_check')");
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $def) {
        if (preg_match_all("/'([^']+)'/", $def, $matches)) {
            foreach ($matches[1] as $value) if ($isTolak($value) === $tolak) return $value;
        }
    }
    return $tolak ? 'Tidak' : 'Ya';
}
