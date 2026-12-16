-- SIPASTI: FIFO Express ketat, non-preemptive.
-- Menggantikan prioritas_express.sql sebelumnya. Jalankan setelah migrasi pembatalan.
-- Express menunggu persetujuan tetap menjadi prioritas meski belum ada keputusan.
-- Reguler tanpa Express aktif tetap memakai aturan kesiapan sebelumnya.
-- Tidak membuat tabel/trigger baru, tidak mengubah data/status yang sudah tersimpan.
BEGIN;

CREATE OR REPLACE FUNCTION public.fn_get_prioritas_servis(p_id_karyawan integer)
 RETURNS text
 LANGUAGE sql
AS $function$
    SELECT s.no_nota::text
    FROM public.servis AS s
    WHERE s.id_karyawan = p_id_karyawan
      AND (
          s.status_pengerjaan IN ('Dikerjakan', 'Menunggu', 'Diterima')
          OR (s.status_pengerjaan = 'Menunggu Persetujuan'
              AND (s.jenis_layanan = 'Express'
                   OR s.persetujuan_pelanggan IN ('Ya', 'Tidak')))
      )
    ORDER BY
        CASE WHEN s.status_pengerjaan = 'Dikerjakan' THEN 0 ELSE 1 END,
        CASE WHEN s.jenis_layanan = 'Express' THEN 0 ELSE 1 END,
        s.tanggal_masuk ASC NULLS LAST,
        s.no_nota ASC
    LIMIT 1;
$function$;

CREATE OR REPLACE FUNCTION public.fn_guard_antrean_fifo()
 RETURNS trigger
 LANGUAGE plpgsql
AS $function$
DECLARE
    v_prioritas text;
BEGIN
    -- Pemeriksaan ini berjalan setelah advisory lock tingkat statement yang sudah ada.
    -- Jangan hentikan Reguler yang sudah Dikerjakan, dan jangan mengubah status lama.
    IF OLD.status_pengerjaan IS DISTINCT FROM NEW.status_pengerjaan
       AND NEW.jenis_layanan = 'Reguler'
       AND NEW.status_pengerjaan IN ('Menunggu Persetujuan', 'Dikerjakan')
       AND EXISTS (
           SELECT 1 FROM public.servis s
           WHERE s.id_karyawan = NEW.id_karyawan
             AND s.no_nota <> NEW.no_nota
             AND s.jenis_layanan = 'Express'
             AND s.status_pengerjaan IN ('Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan')
       ) THEN
        RAISE EXCEPTION 'Prioritas Express: selesaikan atau batalkan servis Express aktif terlebih dahulu.';
    END IF;

    -- Express hanya boleh meminta persetujuan jika menjadi nota prioritas.
    -- Nota Express yang masih menunggu keputusan tetap menahan Express berikutnya.
    IF OLD.status_pengerjaan IS DISTINCT FROM NEW.status_pengerjaan
       AND NEW.jenis_layanan = 'Express'
       AND NEW.status_pengerjaan = 'Menunggu Persetujuan' THEN
        IF OLD.id_karyawan IS DISTINCT FROM NEW.id_karyawan THEN
            RAISE EXCEPTION 'Ubah penugasan sebelum meminta persetujuan';
        END IF;
        v_prioritas := public.fn_get_prioritas_servis(NEW.id_karyawan);
        IF v_prioritas IS DISTINCT FROM NEW.no_nota::text THEN
            IF v_prioritas IS NULL THEN
                RAISE EXCEPTION 'Prioritas antrean: tidak ada servis siap dikerjakan';
            END IF;
            RAISE EXCEPTION 'Prioritas antrean: nota % harus didahulukan', v_prioritas;
        END IF;
    END IF;

    IF NEW.status_pengerjaan = 'Dikerjakan' THEN
        IF OLD.status_pengerjaan IS DISTINCT FROM NEW.status_pengerjaan THEN
            -- Normalnya ID teknisi tetap sama saat status berubah.
            IF OLD.id_karyawan IS DISTINCT FROM NEW.id_karyawan THEN
                RAISE EXCEPTION 'Ubah penugasan sebelum memulai pengerjaan';
            END IF;
            v_prioritas := public.fn_get_prioritas_servis(NEW.id_karyawan);
            IF v_prioritas IS DISTINCT FROM NEW.no_nota::text THEN
                IF v_prioritas IS NULL THEN
                    RAISE EXCEPTION 'Prioritas antrean: tidak ada servis siap dikerjakan';
                END IF;
                RAISE EXCEPTION 'Prioritas antrean: nota % harus didahulukan', v_prioritas;
            END IF;
        ELSIF OLD.id_karyawan IS DISTINCT FROM NEW.id_karyawan THEN
            IF EXISTS (
                SELECT 1 FROM public.servis s
                WHERE s.id_karyawan = NEW.id_karyawan
                  AND s.status_pengerjaan = 'Dikerjakan'
                  AND s.no_nota <> NEW.no_nota
            ) THEN
                RAISE EXCEPTION 'Teknisi tujuan masih memiliki servis yang sedang dikerjakan';
            END IF;
        END IF;
    END IF;
    RETURN NEW;
END;
$function$;

COMMIT;
