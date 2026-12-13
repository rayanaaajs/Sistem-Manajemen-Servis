-- SIPASTI | rate limit verifikasi nota, berlaku lintas browser dan instance.
-- Jalankan sekali melalui Supabase SQL Editor sebelum memasang lacak.php.
-- Tidak mengubah tabel servis/pelanggan/tracking yang sudah ada.
BEGIN;
CREATE TABLE IF NOT EXISTS public.lacak_rate_limit (
    no_nota varchar(10) PRIMARY KEY CHECK (no_nota ~ '^[A-Z0-9-]{1,10}$'),
    jumlah_gagal smallint NOT NULL DEFAULT 0 CHECK (jumlah_gagal BETWEEN 0 AND 5),
    kunci_sampai timestamptz,
    diperbarui_pada timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK ((jumlah_gagal = 5 AND kunci_sampai IS NOT NULL)
        OR (jumlah_gagal < 5 AND kunci_sampai IS NULL))
);
ALTER TABLE public.lacak_rate_limit ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON TABLE public.lacak_rate_limit FROM PUBLIC, anon, authenticated;
-- Koneksi PHP server harus memakai role pemilik tabel atau role backend yang
-- memang berwenang melewati RLS; jangan memberi akses tabel ini ke browser.
COMMIT;
