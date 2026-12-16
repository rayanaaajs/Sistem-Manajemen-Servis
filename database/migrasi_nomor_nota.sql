-- Jalankan sekali di Supabase SQL Editor saat aplikasi tidak menerima transaksi.
-- Aman dijalankan ulang: sequence tidak diturunkan.
BEGIN;
SELECT pg_advisory_xact_lock(731503, 1);
CREATE SEQUENCE IF NOT EXISTS public.sipasti_no_nota_seq AS bigint MINVALUE 1 MAXVALUE 9999999 NO CYCLE;
SELECT setval('public.sipasti_no_nota_seq', GREATEST(
  COALESCE((SELECT MAX(substring(no_nota from 4)::bigint) FROM public.servis WHERE no_nota ~ '^SC-[0-9]{1,7}$'), 0) + 1,
  (SELECT last_value + CASE WHEN is_called THEN 1 ELSE 0 END FROM public.sipasti_no_nota_seq)
), false);
COMMIT;
-- Jika role PDO berbeda dari pemilik sequence, berikan USAGE hanya ke role PDO yang sesuai.
