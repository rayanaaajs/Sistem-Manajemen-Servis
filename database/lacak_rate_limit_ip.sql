-- Jalankan setelah lacak_rate_limit.sql lama; data kunci nota tetap dipertahankan.
BEGIN;
CREATE TABLE IF NOT EXISTS public.lacak_rate_limit_ip (
    ip varchar(45) PRIMARY KEY,
    jumlah_gagal smallint NOT NULL DEFAULT 0 CHECK (jumlah_gagal BETWEEN 0 AND 5),
    kunci_sampai timestamptz,
    diperbarui_pada timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK ((jumlah_gagal = 5 AND kunci_sampai IS NOT NULL)
        OR (jumlah_gagal < 5 AND kunci_sampai IS NULL))
);
ALTER TABLE public.lacak_rate_limit_ip ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON TABLE public.lacak_rate_limit_ip FROM PUBLIC, anon, authenticated;
-- Role backend pemilik tabel tetap dapat mengakses. Jangan buka tabel ke browser.
COMMIT;
