<?php
// ==============================================================================
// includes/session.php
// Satu-satunya tempat session dimulai, supaya cookie-nya selalu aman.
// Di-require oleh: auth.php, header.php, auth/login.php, auth/proses_login.php, auth/logout.php
// ==============================================================================

const SIPASTI_IDLE_SECONDS = 1800;

function sipasti_sisa_sesi(): int
{
    return max(0, SIPASTI_IDLE_SECONDS - (time() - (int) ($_SESSION['aktif_terakhir'] ?? 0)));
}

function sipasti_akhiri_sesi(string $pesan): void
{
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['auth_error'] = $pesan;
}

function mulai_session_aman(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

    // Beri waktu penyimpanan session lebih panjang daripada idle timeout aplikasi.
    ini_set('session.gc_maxlifetime', '3600');
    ini_set('session.use_strict_mode', '1');   // tolak session ID buatan penyerang
    ini_set('session.use_only_cookies', '1');  // jangan terima session ID dari URL

    session_set_cookie_params([
        'lifetime' => 0,          // hilang saat browser ditutup
        'path'     => '/',
        'secure'   => $https,     // hanya lewat HTTPS (otomatis aktif di production)
        'httponly' => true,       // tidak bisa dibaca JavaScript
        'samesite' => 'Lax',      // cookie tidak ikut request lintas-situs
    ]);
    session_start();
}

function kirim_header_keamanan(): void
{
    if (headers_sent()) return;
    header('X-Frame-Options: DENY');                         // cegah clickjacking
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

mulai_session_aman();
kirim_header_keamanan();