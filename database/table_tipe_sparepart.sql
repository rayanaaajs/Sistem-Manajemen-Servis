CREATE TABLE IF NOT EXISTS public.tipe_sparepart (
    id_tipe SERIAL PRIMARY KEY,
    nama_tipe VARCHAR(100) NOT NULL
);

-- Cegah duplikat beda huruf besar/kecil (misal "type c" vs "Type C")
CREATE UNIQUE INDEX IF NOT EXISTS uq_tipe_sparepart_nama_lower
    ON public.tipe_sparepart (LOWER(BTRIM(nama_tipe)));

ALTER TABLE public.sparepart
    ADD COLUMN IF NOT EXISTS id_tipe INTEGER NULL
    REFERENCES public.tipe_sparepart(id_tipe)
    ON UPDATE CASCADE
    ON DELETE SET NULL;