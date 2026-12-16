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
// ADM-067: token acak untuk satu formulir, terpisah dari token CSRF.
function sipIdempotencyKey(): string
{
    return bin2hex(random_bytes(32));
}

function sipValidIdempotencyKey(string $key): bool
{
    return preg_match('/^[0-9a-f]{64}$/D', $key) === 1;
}

// Token mentah dipakai untuk HMAC, tetapi tidak disimpan di tabel idempotensi.
function sipAntreanRequestHash(string $token): string
{
    $fields = [
        'id_pelanggan',
        'pelanggan',
        'nomor',
        'alamat',
        'jenis_barang',
        'merek_spesifikasi',
        'kelengkapan',
        'kondisi_unit',
        'password_perangkat',
        'keluhan',
        'catatan_awal',
        'id_karyawan',
        'jenis_layanan',
        'biaya_urgent',
        'tgl_estimasi',
        'persetujuan_bongkar'
    ];
    $payload = [];
    foreach ($fields as $field) {
        $payload[$field] = sipPost($field);
    }
    return hash_hmac('sha256', serialize($payload), $token);
}

// Wajib dipanggil dalam transaksi yang sama dengan penyimpanan servis.
// null berarti key baru; string berarti nota lama dari replay yang sah.
function sipReservasiAntrean(PDO $pdo, string $key, int $idAdmin, string $requestHash): ?string
{
    if (!$pdo->inTransaction()) throw new LogicException('Reservasi submission memerlukan transaksi aktif.');

    $stmt = $pdo->prepare("
        INSERT INTO public.servis_idempotensi (idempotency_key, id_admin, request_hash)
        VALUES (:key, :admin, :hash)
        ON CONFLICT (idempotency_key) DO NOTHING
        RETURNING idempotency_key
    ");
    $stmt->execute(['key' => $key, 'admin' => $idAdmin, 'hash' => $requestHash]);
    $reserved = $stmt->fetchColumn();
    $stmt->closeCursor();

    if ($reserved !== false) return null;

    $stmt = $pdo->prepare("
        SELECT id_admin, request_hash, no_nota
        FROM public.servis_idempotensi
        WHERE idempotency_key = :key
    ");
    $stmt->execute(['key' => $key]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    if (!$existing) throw new RuntimeException('Data submission tidak ditemukan.');
    if ((int)$existing['id_admin'] !== $idAdmin || !hash_equals((string)$existing['request_hash'], $requestHash)) {
        throw new DomainException('Formulir sudah digunakan atau datanya berubah. Silakan buka formulir baru.');
    }
    if ($existing['no_nota'] === null || $existing['no_nota'] === '') {
        throw new RuntimeException('Submission belum memiliki nomor nota.');
    }
    return (string)$existing['no_nota'];
}

// Hubungkan key dengan nota sebelum COMMIT. Jika gagal, rollback semuanya.
function sipSelesaikanAntrean(PDO $pdo, string $key, string $noNota): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Pencatatan submission memerlukan transaksi aktif.');

    $stmt = $pdo->prepare("
        UPDATE public.servis_idempotensi
        SET no_nota = :nota
        WHERE idempotency_key = :key AND no_nota IS NULL
    ");
    $stmt->execute(['nota' => $noNota, 'key' => $key]);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('Gagal mencatat hasil submission.');
}

function sipSnapshot(array $s): string
{
    $keys = ['no_nota', 'status_pengerjaan', 'persetujuan_pelanggan', 'id_pelanggan', 'id_karyawan', 'tanggal_masuk', 'estimasi_pengambilan', 'jenis_layanan', 'biaya_jasa', 'biaya_urgent', 'status_pembayaran', 'status_pengambilan', 'tanggal_diambil', 'jenis_barang', 'merek_dan_spesifikasi', 'kelengkapan_barang', 'kondisi_awal_unit', 'password_perangkat', 'keluhan_kerusakan', 'catatan_cek_fisik', 'persetujuan_bongkar', 'nama_pelanggan', 'no_hp', 'alamat', 'snapshot_sparepart'];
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
// Biaya tambahan layanan dalam rupiah bulat, sesuai NUMERIC(12,2).
function sipBiayaExpress(string $value): int
{
    if (!preg_match('/^[0-9]{1,10}$/D', $value)) throw new DomainException('Biaya Express wajib diisi dengan angka bulat nonnegatif, maksimal 10 digit.');
    return (int) $value;
}
function sipBolehHapus(array $s): bool
{
    // Kompatibilitas fail-closed untuk pemanggil lama. Nota tidak boleh dihapus.
    return false;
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

// Fingerprint detail pemakaian: perubahan ID, jumlah atau harga mewajibkan muat ulang.
// Nama master sparepart tidak memengaruhi transaksi historis.
function sipSnapshotSparepart(array $rows): string
{
    $detail = [];
    foreach ($rows as $r) {
        $detail[(int)$r['id_detail']] = [(int)$r['id_sparepart'], (int)$r['jumlah_dipakai'], (string)$r['harga_satuan'], (string)$r['subtotal_harga']];
    }
    ksort($detail, SORT_NUMERIC);
    return hash('sha256', serialize($detail));
}
function sipAmbilDetailSparepart(PDO $pdo, string $nota): array
{
    $stmt = $pdo->prepare('SELECT id_detail,id_sparepart,jumlah_dipakai,harga_satuan,subtotal_harga FROM public.detail_servis WHERE no_nota=:nota ORDER BY id_detail');
    $stmt->execute(['nota' => $nota]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Koreksi pemakaian oleh Admin hanya pada Finalisasi yang belum lunas/diambil.
function sipBolehKoreksiSparepart(array $s): bool
{
    return sipTerminal($s) && !sipLunas($s) && !sipDiambil($s);
}
function sipSnapshotKoreksi(array $s, array $detail): string
{
    $nilai = [];
    foreach (['no_nota', 'status_pengerjaan', 'status_pembayaran', 'status_pengambilan', 'biaya_jasa', 'biaya_urgent'] as $key) {
        $nilai[$key] = isset($s[$key]) ? (string)$s[$key] : null;
    }
    $nilai['detail'] = sipSnapshotSparepart($detail);
    return hash_hmac('sha256', serialize($nilai), sipCsrf());
}
function sipDataKoreksi(PDO $pdo, string $nota): ?array
{
    $stmt = $pdo->prepare('SELECT s.no_nota,s.status_pengerjaan,s.biaya_jasa,s.biaya_urgent,v.status_pembayaran,v.status_pengambilan FROM public.servis s LEFT JOIN public.validasi v ON v.no_nota=s.no_nota WHERE s.no_nota=:nota');
    $stmt->execute(['nota' => $nota]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}
function sipVerifikasiKoreksi(PDO $pdo, string $nota): void
{
    // Pemanggil sudah membuka transaksi. Lock yang sama dengan finalisasi/FIFO.
    sipLock($pdo);
    $data = sipDataKoreksi($pdo, $nota);
    if (!$data || !sipBolehKoreksiSparepart($data)) throw new DomainException('Koreksi hanya untuk Finalisasi yang belum lunas dan belum diambil.');
    if (!hash_equals(sipSnapshotKoreksi($data, sipAmbilDetailSparepart($pdo, $nota)), sipPost('snapshot_koreksi'))) throw new DomainException('Data nota berubah. Muat ulang halaman sebelum melakukan koreksi.');
    if (sipPost('konfirmasi_koreksi') !== '1') throw new DomainException('Konfirmasi kondisi fisik dan pencatatan sparepart wajib diisi.');
}
function sipParameterFinalisasi(array $source): array
{
    $params = ['from' => 'dashboard'];
    foreach (['range', 'start_date', 'end_date'] as $key) {
        if (is_string($source[$key] ?? null) && strlen($source[$key]) <= 40) $params[$key] = $source[$key];
    }
    return $params;
}
function sipUrlFinalisasi(string $nota, array $source, string $path = '/admin/edit-antrean'): string
{
    return $path . '?' . http_build_query(['nota' => $nota] + sipParameterFinalisasi($source));
}
