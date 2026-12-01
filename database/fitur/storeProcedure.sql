-- SIPASTI | Basis Data Lanjut
-- Jalankan sekali, seluruh file, di Supabase SQL Editor (PostgreSQL 15+).
-- Tidak menambah tabel/kolom, tidak mengubah data, tidak mengubah function/trigger FIFO.
-- Setelah berhasil, pasang PHP pendamping. Jangan aktifkan trigger stok lama.
BEGIN;

-- Mencegah pengurangan/pengembalian stok ganda akibat trigger tambahan.
-- Jika muncul error ini, periksa definisi trigger terkait sebelum melanjutkan.
DO $preflight$
BEGIN
    IF EXISTS (
        SELECT 1 FROM pg_catalog.pg_trigger t
        WHERE t.tgrelid IN ('public.detail_servis'::regclass, 'public.sparepart'::regclass)
          AND NOT t.tgisinternal AND t.tgenabled IN ('O', 'A')
    ) THEN
        RAISE EXCEPTION 'Ada trigger aktif pada detail_servis atau sparepart. Periksa kemungkinan perubahan stok ganda sebelum memasang procedure.';
    END IF;
END;
$preflight$;



-- PROCEDURE: operasi stok terpusat, dijalankan dalam transaksi pemanggil.
-- Tidak ada COMMIT internal: bila INSERT/DELETE gagal, seluruh operasi dibatalkan.
-- Lock global sama dengan FIFO sebelum lock servis dan sparepart.
-- SQLSTATE PZ001 khusus pesan validasi yang aman diteruskan ke antarmuka.
CREATE OR REPLACE PROCEDURE public.sp_pakai_sparepart(
    IN p_no_nota varchar, IN p_id_karyawan integer,
    IN p_id_sparepart integer, IN p_jumlah integer
)
LANGUAGE plpgsql
SECURITY INVOKER
SET search_path = pg_catalog, public
AS $pakai$
DECLARE
    v_status varchar;
    v_stok integer;
    v_harga numeric;
BEGIN
    IF p_no_nota IS NULL OR btrim(p_no_nota) = '' OR length(p_no_nota) > 10
        OR p_id_karyawan IS NULL OR p_id_karyawan <= 0
        OR p_id_sparepart IS NULL OR p_id_sparepart <= 0
        OR p_jumlah IS NULL OR p_jumlah <= 0 THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Data pemakaian sparepart tidak valid.';
    END IF;

    PERFORM pg_advisory_xact_lock(731503, 1);
    SELECT s.status_pengerjaan INTO v_status
    FROM public.servis s JOIN public.karyawan k ON k.id_karyawan = s.id_karyawan
    WHERE s.no_nota = p_no_nota AND s.id_karyawan = p_id_karyawan
      AND lower(k.peran) = 'teknisi' AND lower(coalesce(k.status, 'aktif')) = 'aktif'
    FOR UPDATE OF s;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Servis tidak ditemukan atau bukan tugas Anda.';
    END IF;
    IF v_status IS NULL OR v_status NOT IN ('Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan') THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Status servis tidak mengizinkan penambahan sparepart.';
    END IF;

    SELECT stok_tersedia, harga_satuan INTO v_stok, v_harga
    FROM public.sparepart WHERE id_sparepart = p_id_sparepart FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Sparepart tidak ditemukan.';
    END IF;
    IF v_stok IS NULL OR v_harga IS NULL OR v_harga < 0 THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Data stok atau harga sparepart tidak valid.';
    END IF;
    IF p_jumlah > v_stok THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = format('SIPASTI: Stok tidak cukup. Stok tersedia: %s unit.', v_stok);
    END IF;

    UPDATE public.sparepart SET stok_tersedia = stok_tersedia - p_jumlah
    WHERE id_sparepart = p_id_sparepart AND stok_tersedia >= p_jumlah;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Stok berubah. Silakan muat ulang halaman.';
    END IF;
    INSERT INTO public.detail_servis (no_nota, id_sparepart, jumlah_dipakai, harga_satuan, subtotal_harga)
    VALUES (p_no_nota, p_id_sparepart, p_jumlah, v_harga, v_harga * p_jumlah);
END;
$pakai$;

CREATE OR REPLACE PROCEDURE public.sp_hapus_pemakaian_sparepart(
    IN p_no_nota varchar, IN p_id_karyawan integer, IN p_id_detail integer
)
LANGUAGE plpgsql
SECURITY INVOKER
SET search_path = pg_catalog, public
AS $hapus$
DECLARE
    v_status varchar;
    v_id_sparepart integer;
    v_jumlah integer;
BEGIN
    IF p_no_nota IS NULL OR btrim(p_no_nota) = '' OR length(p_no_nota) > 10
       OR p_id_karyawan IS NULL OR p_id_karyawan <= 0 OR p_id_detail IS NULL OR p_id_detail <= 0 THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Data penghapusan pemakaian tidak valid.';
    END IF;
    PERFORM pg_advisory_xact_lock(731503, 1);
    SELECT s.status_pengerjaan INTO v_status
    FROM public.servis s JOIN public.karyawan k ON k.id_karyawan = s.id_karyawan
    WHERE s.no_nota = p_no_nota AND s.id_karyawan = p_id_karyawan
      AND lower(k.peran) = 'teknisi' AND lower(coalesce(k.status, 'aktif')) = 'aktif'
    FOR UPDATE OF s;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Servis tidak ditemukan atau bukan tugas Anda.';
    END IF;
    IF v_status IS NULL OR v_status NOT IN ('Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan') THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Status servis tidak mengizinkan penghapusan sparepart.';
    END IF;
    SELECT id_sparepart, jumlah_dipakai INTO v_id_sparepart, v_jumlah
    FROM public.detail_servis WHERE id_detail = p_id_detail AND no_nota = p_no_nota FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Data pemakaian sparepart tidak ditemukan.';
    END IF;
    IF v_jumlah IS NULL OR v_jumlah <= 0 THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Jumlah pemakaian tersimpan tidak valid.';
    END IF;
    UPDATE public.sparepart SET stok_tersedia = stok_tersedia + v_jumlah
    WHERE id_sparepart = v_id_sparepart AND stok_tersedia IS NOT NULL;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Gagal mengembalikan stok sparepart.';
    END IF;
    DELETE FROM public.detail_servis WHERE id_detail = p_id_detail AND no_nota = p_no_nota;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE = 'PZ001', MESSAGE = 'SIPASTI: Gagal menghapus pemakaian sparepart.';
    END IF;
END;
$hapus$;

-- Aplikasi menggunakan PDO server-side dan ID dari sesi PHP, bukan RPC publik.
-- Jangan beri EXECUTE ke anon/authenticated: caller bisa memalsukan ID teknisi.
REVOKE ALL ON public.vw_ringkasan_servis FROM PUBLIC, anon, authenticated, service_role;
REVOKE ALL ON PROCEDURE public.sp_pakai_sparepart(varchar, integer, integer, integer) FROM PUBLIC, anon, authenticated, service_role;
REVOKE ALL ON PROCEDURE public.sp_hapus_pemakaian_sparepart(varchar, integer, integer) FROM PUBLIC, anon, authenticated, service_role;
-- Pemilik objek (biasanya postgres) tetap dapat mengakses.
-- Jika PDO memakai role database privat berbeda, GRANT SELECT/EXECUTE hanya ke role itu.

COMMIT;
