BEGIN;

ALTER TABLE public.validasi
ADD COLUMN tanggal_pembayaran TIMESTAMPTZ;

COMMENT ON COLUMN public.validasi.tanggal_pembayaran
IS 'Waktu pertama kali pembayaran servis dinyatakan lunas.';

COMMIT;