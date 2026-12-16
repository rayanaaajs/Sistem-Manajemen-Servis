-- VIEW: satu baris per nota. Biaya sparepart memakai harga transaksi historis.
-- Subquery mengagregasi detail sebelum JOIN agar jumlah nota tidak berlipat.
-- security_invoker mempertahankan hak akses/RLS pemanggil.
CREATE OR REPLACE VIEW public.vw_ringkasan_servis
WITH (security_invoker = true) AS
WITH ringkasan AS (
    SELECT s.no_nota, s.id_pelanggan, s.id_karyawan,
           s.tanggal_masuk, s.estimasi_pengambilan,
           s.jenis_barang, s.merek_dan_spesifikasi,
           s.status_pengerjaan, s.jenis_layanan,
           p.nama_pelanggan, p.no_hp, k.nama_karyawan,
           (p.id_pelanggan IS NOT NULL) AS pelanggan_ada,
           COALESCE(s.biaya_jasa, 0) AS biaya_jasa,
           COALESCE(s.biaya_urgent, 0) AS biaya_urgent,
           COALESCE(d.total_sparepart, 0) AS total_sparepart,
           COALESCE(d.jumlah_sparepart, 0) AS jumlah_sparepart,
           COALESCE(d.jumlah_detail, 0) AS jumlah_detail,
           COALESCE(s.biaya_jasa, 0) + COALESCE(s.biaya_urgent, 0)
               + COALESCE(d.total_sparepart, 0) AS total_biaya,
           COALESCE(v.status_pembayaran, 'Belum Dibayar') AS status_pembayaran,
           COALESCE(v.status_pengambilan, 'Belum Diambil') AS status_pengambilan
    FROM public.servis s
    LEFT JOIN public.pelanggan p ON p.id_pelanggan = s.id_pelanggan
    LEFT JOIN public.karyawan k ON k.id_karyawan = s.id_karyawan
    LEFT JOIN public.validasi v ON v.no_nota = s.no_nota
    LEFT JOIN (
        SELECT no_nota, SUM(subtotal_harga) AS total_sparepart,
               SUM(jumlah_dipakai) AS jumlah_sparepart, COUNT(*) AS jumlah_detail
        FROM public.detail_servis
        GROUP BY no_nota
    ) d ON d.no_nota = s.no_nota
), aturan AS (
    SELECT r.*,
           COALESCE(status_pengerjaan IN ('Selesai', 'Dibatalkan'), false) AS is_terminal,
           COALESCE(status_pengerjaan = 'Dibatalkan' AND total_biaya = 0, false) AS bebas_tagihan
    FROM ringkasan r
), klasifikasi AS (
    SELECT a.*,
           (is_terminal AND status_pengambilan = 'Sudah Diambil'
            AND (status_pembayaran = 'Lunas' OR bebas_tagihan)) AS is_tutup
    FROM aturan a
)
SELECT k.*,
       CASE WHEN status_pembayaran = 'Lunas' THEN 'Lunas'
            WHEN bebas_tagihan THEN 'Tanpa Tagihan'
            ELSE 'Belum Lunas' END AS label_pembayaran,
       CASE WHEN is_tutup THEN 'Riwayat'
            WHEN is_terminal THEN 'Finalisasi'
            WHEN status_pengerjaan IN ('Menunggu', 'Diterima', 'Menunggu Persetujuan', 'Dikerjakan') THEN 'Antrean'
            ELSE 'Tidak Terklasifikasi' END AS kategori_transaksi
FROM klasifikasi k;