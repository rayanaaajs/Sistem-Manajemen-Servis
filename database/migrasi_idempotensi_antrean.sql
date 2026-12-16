BEGIN;

CREATE TABLE public.servis_idempotensi (
    idempotency_key VARCHAR(64) PRIMARY KEY,

    id_admin INTEGER NOT NULL
        REFERENCES public.karyawan(id_karyawan),

    request_hash VARCHAR(64) NOT NULL,

    no_nota VARCHAR(30) UNIQUE
        REFERENCES public.servis(no_nota),

    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),

    CONSTRAINT idempotency_key_format
        CHECK (idempotency_key ~ '^[0-9a-f]{64}$'),

    CONSTRAINT request_hash_format
        CHECK (request_hash ~ '^[0-9a-f]{64}$')
);

-- Lindungi tabel dari akses API publik Supabase.
ALTER TABLE public.servis_idempotensi
    ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON TABLE public.servis_idempotensi
    FROM PUBLIC, anon, authenticated, service_role;

COMMIT;