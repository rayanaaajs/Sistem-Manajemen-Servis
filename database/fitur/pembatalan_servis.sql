-- SIPASTI: perubahan fn_update_status berdasarkan definisi Supabase aktual.
-- Procedure pemakaian Admin saat Finalisasi tanpa tabel audit; tidak mengubah data lama, procedure stok teknisi, atau trigger FIFO.
BEGIN;

-- Sama dengan preflight storeProcedure.sql: jangan jalankan bila trigger stok lama aktif.
DO $preflight$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_catalog.pg_trigger t
        WHERE t.tgrelid IN ('public.detail_servis'::regclass,'public.sparepart'::regclass)
        AND NOT t.tgisinternal AND t.tgenabled IN ('O','A')) THEN
        RAISE EXCEPTION 'Ada trigger aktif pada detail_servis/sparepart. Periksa agar stok tidak berubah dua kali.';
    END IF;
END;
$preflight$;

CREATE OR REPLACE FUNCTION public.fn_update_status(p_no_nota character varying, p_status_baru character varying, p_keterangan character varying, p_id_karyawan integer)
 RETURNS text
 LANGUAGE plpgsql
 SECURITY INVOKER
 SET search_path = pg_catalog, public
AS $function$DECLARE
    v_status_lama VARCHAR(50);
    v_peran text;
    v_persetujuan VARCHAR(50);
    v_transisi_valid BOOLEAN;
    v_keterangan VARCHAR(255);

BEGIN
    -- Identitas aktor dipercaya dari backend PHP, bukan dari payload RPC publik.
    IF current_user IN ('anon', 'authenticated') THEN
        RAISE EXCEPTION 'Operasi status harus melalui backend SIPASTI';
    END IF;

    p_no_nota := NULLIF(BTRIM(p_no_nota), '');
    p_status_baru := NULLIF(BTRIM(p_status_baru), '');
    p_keterangan := NULLIF(BTRIM(COALESCE(p_keterangan, '')), '');

    -- Validasi input
    IF p_no_nota IS NULL OR CHAR_LENGTH(p_no_nota) > 10 THEN
        RAISE EXCEPTION 'Nomor nota tidak valid';
    END IF;

    IF p_id_karyawan IS NULL OR p_id_karyawan <= 0 THEN
        RAISE EXCEPTION 'ID karyawan tidak valid';
    END IF;

    IF p_status_baru IS NULL OR p_status_baru NOT IN (
        'Menunggu',
        'Diterima',
        'Menunggu Persetujuan',
        'Dikerjakan',
        'Selesai',
        'Dibatalkan'
    ) THEN
        RAISE EXCEPTION 'Status pengerjaan tidak valid';
    END IF;

    IF CHAR_LENGTH(p_keterangan) > 255 THEN
        RAISE EXCEPTION 'Keterangan maksimal 255 karakter';
    END IF;

    -- Aktor berasal dari sesi PHP. Admin hanya berwenang membatalkan.
    IF p_status_baru = 'Dibatalkan' AND
       (p_keterangan IS NULL OR p_keterangan !~ '[^[:space:]]') THEN
        RAISE EXCEPTION 'Alasan pembatalan wajib diisi';
    END IF;

    SELECT lower(btrim(k.peran)) INTO v_peran
    FROM public.karyawan k
    WHERE k.id_karyawan = p_id_karyawan
      AND lower(coalesce(k.status, 'aktif')) = 'aktif';
    IF NOT FOUND OR v_peran IS NULL OR v_peran NOT IN ('admin', 'teknisi') THEN
        RAISE EXCEPTION 'Karyawan tidak aktif atau tidak berwenang';
    END IF;
    IF v_peran = 'admin' AND p_status_baru <> 'Dibatalkan' THEN
        RAISE EXCEPTION 'Admin hanya dapat membatalkan servis';
    END IF;

    
-- SIPASTI_FIFO_LOCK_V1
    PERFORM pg_advisory_xact_lock(731503, 1);

    -- Ambil dan kunci data servis
    SELECT
        s.status_pengerjaan,
        s.persetujuan_pelanggan
    INTO
        v_status_lama,
        v_persetujuan
    FROM public.servis s
    WHERE s.no_nota = p_no_nota
      AND (v_peran = 'admin' OR s.id_karyawan = p_id_karyawan)
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Servis tidak ditemukan atau bukan tugas Anda';
    END IF;

    -- Cegah tracking status yang sama
    IF v_status_lama = p_status_baru THEN
        IF p_keterangan IS NOT NULL THEN
            RAISE EXCEPTION
                'Keterangan hanya dapat ditambahkan saat status berubah';
        END IF;

        RETURN 'Status tidak berubah';
    END IF;

    -- Status final tidak dapat diubah
    IF v_status_lama IN ('Selesai', 'Dibatalkan') THEN
        RAISE EXCEPTION
            'Status % sudah final dan tidak dapat diubah',
            v_status_lama;
    END IF;

    -- Validasi transisi status
    v_transisi_valid := CASE
        WHEN v_status_lama = 'Menunggu'
            THEN p_status_baru IN (
                'Diterima',
                'Dibatalkan'
            )

        WHEN v_status_lama = 'Diterima'
            THEN p_status_baru IN (
                'Menunggu Persetujuan',
                'Dikerjakan',
                'Dibatalkan'
            )

        WHEN v_status_lama = 'Menunggu Persetujuan'
            THEN p_status_baru IN (
                'Dikerjakan',
                'Dibatalkan'
            )

        WHEN v_status_lama = 'Dikerjakan'
            THEN p_status_baru IN (
                'Selesai',
                'Dibatalkan'
            )

        ELSE FALSE
    END;

    IF NOT COALESCE(v_transisi_valid, false) THEN
        RAISE EXCEPTION
            'Perubahan status dari % ke % tidak diperbolehkan',
            v_status_lama,
            p_status_baru;
    END IF;

    -- Ya maupun Tidak mengizinkan servis dilanjutkan.
    -- Yang diblokir hanya jika keputusan belum dicatat.
    IF v_status_lama = 'Menunggu Persetujuan'
       AND p_status_baru = 'Dikerjakan'
       AND COALESCE(v_persetujuan, '') NOT IN ('Ya', 'Tidak')
    THEN
        RAISE EXCEPTION
            'Keputusan pelanggan belum dicatat oleh admin';
    END IF;

    
-- SIPASTI_FIFO_GUARD_V1
    IF p_status_baru = 'Dikerjakan' THEN
        DECLARE
            v_prioritas text;
        BEGIN
            v_prioritas := public.fn_get_prioritas_servis(p_id_karyawan);
            IF v_prioritas IS DISTINCT FROM p_no_nota::text THEN
                IF v_prioritas IS NULL THEN
                    RAISE EXCEPTION 'Prioritas antrean: tidak ada servis siap dikerjakan';
                END IF;
                RAISE EXCEPTION 'Prioritas antrean: nota % harus didahulukan', v_prioritas;
            END IF;
        END;
    END IF;

    -- Tentukan keterangan tracking
    v_keterangan := COALESCE(
        p_keterangan,
        CASE
            WHEN p_status_baru = 'Diterima'
                THEN 'Pengecekan awal oleh teknisi'

            WHEN p_status_baru = 'Menunggu Persetujuan'
                THEN 'Menunggu konfirmasi pekerjaan tambahan dari pelanggan'

            WHEN p_status_baru = 'Dikerjakan'
                 AND v_status_lama = 'Menunggu Persetujuan'
                 AND v_persetujuan = 'Ya'
                THEN 'Pengerjaan dimulai dengan pekerjaan tambahan yang disetujui'

            WHEN p_status_baru = 'Dikerjakan'
                 AND v_status_lama = 'Menunggu Persetujuan'
                 AND v_persetujuan = 'Tidak'
                THEN 'Pengerjaan servis awal dilanjutkan tanpa pekerjaan tambahan'

            WHEN p_status_baru = 'Dikerjakan'
                THEN 'Pengerjaan servis dimulai'

            WHEN p_status_baru = 'Selesai'
                THEN 'Perbaikan selesai dan sudah diuji'

            ELSE 'Status servis diperbarui'
        END
    );

    -- Perbarui status servis
    UPDATE public.servis
    SET status_pengerjaan = p_status_baru
    WHERE no_nota = p_no_nota
      AND (v_peran = 'admin' OR id_karyawan = p_id_karyawan);

    -- Simpan riwayat perubahan
    INSERT INTO public.tracking_servis (
        no_nota,
        status_pengerjaan,
        keterangan,
        id_karyawan
    )
    VALUES (
        p_no_nota,
        p_status_baru,
        v_keterangan,
        p_id_karyawan
    );

    -- Finalisasi berlaku untuk servis selesai maupun dibatalkan.
    -- Jangan ubah pembayaran/pengambilan yang sudah tercatat.
    IF p_status_baru IN ('Selesai', 'Dibatalkan') THEN
        INSERT INTO public.validasi (no_nota)
        VALUES (p_no_nota)
        ON CONFLICT (no_nota) DO NOTHING;
    END IF;

    RETURN FORMAT(
        'Status servis %s berhasil diubah dari %s menjadi %s',
        p_no_nota,
        v_status_lama,
        p_status_baru
    );
END;$function$;

-- Procedure khusus Admin. Stok dan detail atomik pada transaksi pemanggil.
-- Parameter p_alasan dipertahankan untuk kompatibilitas signature lama; tidak digunakan.
-- p_id = id_sparepart untuk Tambah, id_detail untuk Hapus.
CREATE OR REPLACE PROCEDURE public.sp_koreksi_sparepart_finalisasi(
    IN p_no_nota varchar, IN p_id_admin integer, IN p_aksi varchar,
    IN p_id integer, IN p_jumlah integer, IN p_alasan varchar
)
LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, public
AS $koreksi$
DECLARE
    v_status text;
    v_bayar text;
    v_ambil text;
    v_id_detail integer;
    v_id_sparepart integer;
    v_jumlah integer;
    v_stok integer;
    v_harga numeric;
BEGIN
    IF current_user IN ('anon','authenticated') THEN
        RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Koreksi harus melalui backend SIPASTI.';
    END IF;
    IF p_no_nota IS NULL OR btrim(p_no_nota) = '' OR length(p_no_nota)>10
       OR p_id_admin IS NULL OR p_id_admin<=0 OR p_id IS NULL OR p_id<=0
       OR p_aksi IS NULL OR p_aksi NOT IN ('Tambah','Hapus')
       OR (p_aksi='Tambah' AND (p_jumlah IS NULL OR p_jumlah<=0)) THEN
        RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Data koreksi tidak valid.';
    END IF;
    PERFORM pg_advisory_xact_lock(731503,1);
    PERFORM 1 FROM public.karyawan
    WHERE id_karyawan=p_id_admin AND lower(btrim(peran))='admin'
      AND lower(btrim(coalesce(status,'aktif')))='aktif' FOR SHARE;
    IF NOT FOUND THEN
        RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Hanya Admin aktif yang dapat mengoreksi Finalisasi.';
    END IF;
    SELECT status_pengerjaan INTO v_status FROM public.servis WHERE no_nota=p_no_nota FOR UPDATE;
    IF NOT FOUND OR v_status IS NULL OR v_status NOT IN ('Selesai','Dibatalkan') THEN
        RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Nota bukan transaksi Finalisasi.';
    END IF;
    SELECT status_pembayaran,status_pengambilan INTO v_bayar,v_ambil
    FROM public.validasi WHERE no_nota=p_no_nota FOR UPDATE;
    IF v_bayar='Lunas' OR v_ambil='Sudah Diambil' THEN
        RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Nota sudah lunas atau sudah diambil.';
    END IF;
    IF p_aksi='Tambah' THEN
        v_id_sparepart := p_id;
        v_jumlah := p_jumlah;
        SELECT stok_tersedia,harga_satuan INTO v_stok,v_harga
        FROM public.sparepart WHERE id_sparepart=v_id_sparepart FOR UPDATE;
        IF NOT FOUND OR v_stok IS NULL OR v_harga IS NULL OR v_harga<0 THEN
            RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Data sparepart tidak valid.';
        END IF;
        IF v_stok<v_jumlah THEN
            RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE=format('SIPASTI: Stok tidak cukup. Stok tersedia: %s unit.',v_stok);
        END IF;
        UPDATE public.sparepart SET stok_tersedia=stok_tersedia-v_jumlah
        WHERE id_sparepart=v_id_sparepart AND stok_tersedia>=v_jumlah;
        IF NOT FOUND THEN
            RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Stok berubah. Muat ulang halaman.';
        END IF;
        INSERT INTO public.detail_servis(no_nota,id_sparepart,jumlah_dipakai,harga_satuan,subtotal_harga)
        VALUES(p_no_nota,v_id_sparepart,v_jumlah,v_harga,v_harga*v_jumlah);
    ELSE
        v_id_detail := p_id;
        SELECT id_sparepart,jumlah_dipakai,harga_satuan INTO v_id_sparepart,v_jumlah,v_harga
        FROM public.detail_servis WHERE id_detail=v_id_detail AND no_nota=p_no_nota FOR UPDATE;
        IF NOT FOUND OR v_jumlah IS NULL OR v_jumlah<=0 OR v_harga IS NULL OR v_harga<0 THEN
            RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Pemakaian sparepart tidak ditemukan pada nota ini.';
        END IF;
        SELECT stok_tersedia INTO v_stok FROM public.sparepart WHERE id_sparepart=v_id_sparepart FOR UPDATE;
        IF NOT FOUND OR v_stok IS NULL OR v_stok<0 THEN
            RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Data stok tidak valid.';
        END IF;
        UPDATE public.sparepart SET stok_tersedia=stok_tersedia+v_jumlah WHERE id_sparepart=v_id_sparepart;
        DELETE FROM public.detail_servis WHERE id_detail=v_id_detail AND no_nota=p_no_nota;
        IF NOT FOUND THEN
            RAISE EXCEPTION USING ERRCODE='PZ001', MESSAGE='SIPASTI: Pemakaian berubah. Muat ulang halaman.';
        END IF;
    END IF;
END;
$koreksi$;
REVOKE EXECUTE ON PROCEDURE public.sp_koreksi_sparepart_finalisasi(varchar,integer,varchar,integer,integer,varchar) FROM PUBLIC, anon, authenticated;
REVOKE EXECUTE ON FUNCTION public.fn_update_status(varchar,varchar,varchar,integer) FROM PUBLIC, anon, authenticated;

COMMIT;
