-- Jalankan satu kali di Supabase SQL Editor. Tidak mengubah tabel lama.
BEGIN;
CREATE TABLE public.konten_website (
    id_konten INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    kategori VARCHAR(30) NOT NULL CHECK (kategori IN ('informasi', 'cara_kerja')),
    judul VARCHAR(100) NOT NULL CHECK (btrim(judul) <> ''),
    deskripsi TEXT NOT NULL CHECK (btrim(deskripsi) <> '' AND char_length(deskripsi) <= 1000),
    icon VARCHAR(50),
    urutan INTEGER NOT NULL CHECK (urutan > 0),
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_by INTEGER REFERENCES public.karyawan(id_karyawan) ON DELETE SET NULL,
    CONSTRAINT konten_icon_valid CHECK (
        (kategori = 'cara_kerja' AND icon IS NULL) OR
        (kategori = 'informasi' AND icon IS NOT NULL AND icon IN (
            'map-pin','message-square','clock','settings','phone','wrench','laptop','monitor',
            'printer','shield-check','calendar-days','info','mail','store','headphones','package'
        ))
    ),
    CONSTRAINT konten_urutan_unique UNIQUE (kategori, urutan) DEFERRABLE INITIALLY DEFERRED
);

INSERT INTO public.konten_website (kategori, judul, deskripsi, icon, urutan) VALUES
('informasi', 'Alamat', E'Jl. Kertanegara No. 103,\nRuko Singhasari Utama Kav. 7,\nSingosari', 'map-pin', 1),
('informasi', 'Hubungi Kami', '0822-9053-8991', 'message-square', 2),
('informasi', 'Jam Buka', E'Senin - Sabtu\n09.00 - 17.00', 'clock', 3),
('informasi', 'Layanan', E'Laptop, komputer, printer,\ndan perangkat lainnya.', 'settings', 4),
('cara_kerja', 'Serahkan unit', 'Admin mencatat dan memberi nomor nota.', NULL, 1),
('cara_kerja', 'Pantau status', 'Masukkan nomor nota di halaman ini kapan saja.', NULL, 2),
('cara_kerja', 'Ambil perangkat', 'Datang saat status Selesai dan bawa nota.', NULL, 3);

-- Aplikasi memakai koneksi PDO server-side, bukan API anon Supabase.
ALTER TABLE public.konten_website ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON TABLE public.konten_website FROM PUBLIC, anon, authenticated;
REVOKE ALL ON SEQUENCE public.konten_website_id_konten_seq FROM PUBLIC, anon, authenticated;
COMMIT;
-- Pemilik tabel (umumnya postgres) dapat mengakses lewat PDO. Jika PDO menggunakan
-- role non-owner, berikan grant dan policy khusus untuk role backend tersebut.
