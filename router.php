<?php

declare(strict_types=1);

// SIPASTI: front controller untuk PHP built-in server (termasuk Wasmer).
// Fallback index pada tiap folder juga memakai file ini.
// URL publik tidak pernah digunakan sebagai nama file untuk require.
$routes = [
    '/login'                    => 'auth/login.php',
    '/proses-login'             => 'auth/proses_login.php',
    '/logout'                   => 'auth/logout.php',
    '/session-ping'             => 'auth/session_ping.php',
    '/lupa-password'            => 'auth/lupa_password.php',
    '/proses-email'             => 'auth/proses_email.php',
    '/reset-password'           => 'auth/reset_password.php',
    '/proses-reset-password'    => 'auth/proses_reset_password.php',
    '/lacak'                    => 'pelanggan/lacak.php',

    '/admin/dashboard'          => 'admin/dashboard.php',
    '/admin/antrean'            => 'admin/antrean.php',
    '/admin/tambah-antrean'     => 'admin/tambah_antrean.php',
    '/admin/edit-antrean'       => 'admin/edit_antrean.php',
    '/admin/detail-antrean'     => 'admin/detail_antrean.php',
    '/admin/riwayat'            => 'admin/riwayat.php',
    '/admin/karyawan'           => 'admin/karyawan.php',
    '/admin/tambah-karyawan'    => 'admin/tambah_karyawan.php',
    '/admin/edit-karyawan'      => 'admin/edit_karyawan.php',
    '/admin/detail-karyawan'    => 'admin/detail_karyawan.php',
    '/admin/hapus-karyawan'     => 'admin/hapus_karyawan.php',
    '/admin/pelanggan'          => 'admin/pelanggan.php',
    '/admin/tambah-pelanggan'   => 'admin/tambah_pelanggan.php',
    '/admin/edit-pelanggan'     => 'admin/edit_pelanggan.php',
    '/admin/detail-pelanggan'   => 'admin/detail_pelanggan.php',
    '/admin/konten-website' => 'admin/konten_website.php',
    '/admin/tipe-sparepart'     => 'admin/tipe_sparepart.php',

    '/teknisi/dashboard'        => 'teknisi/dashboard.php',
    '/teknisi/edit-servis'      => 'teknisi/edit_servis.php',
    '/teknisi/detail-servis'    => 'teknisi/detail_servis.php',

    '/sparepart/daftar'         => 'sparepart/index.php',
    '/sparepart/tambah'         => 'sparepart/tambah.php',
    '/sparepart/edit'           => 'sparepart/edit.php',
    '/sparepart/detail'         => 'sparepart/detail.php',
    '/sparepart/hapus'          => 'sparepart/hapus.php',
    '/sparepart/pakai'          => 'sparepart/pakai.php',
    '/sparepart/proses-pakai'   => 'sparepart/proses_pakai.php',
    '/sparepart/hapus-pakai'    => 'sparepart/hapus_pakai.php',
];

$notFound = static function (): void {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Cache-Control: no-store');
    echo '404 - Halaman tidak ditemukan.';
};

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
[$rawPath, $query] = array_pad(explode('?', $uri, 2), 2, '');
$path = rawurldecode($rawPath);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

// Jangan normalisasi traversal menjadi rute yang valid.
if (
    $path === '' || $path[0] !== '/' || str_contains($path, '//') ||
    str_contains($path, '\\') || preg_match('/[\x00-\x20\x7f?#%]/', $path) ||
    preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) ||
    preg_match('/[\x00-\x1f\x7f]/', $query)
) {
    $notFound();
    return;
}

// Hanya aset publik yang boleh dilayani langsung; bukan .env, SQL, vendor,
// includes, source PHP, atau direktori internal lainnya.
if (str_starts_with($path, '/assets/')) {
    $assetsRoot = realpath(__DIR__ . '/assets');
    $asset = realpath(__DIR__ . $path);
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (
        in_array($method, ['GET', 'HEAD'], true) && $assetsRoot !== false &&
        $asset !== false && is_file($asset) &&
        str_starts_with($asset, $assetsRoot . DIRECTORY_SEPARATOR) &&
        in_array($extension, ['css', 'js', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'ico', 'woff', 'woff2'], true) &&
        $asset === $assetsRoot . substr($path, strlen('/assets'))
    ) {
        return false; // PHP server melayani file statis dengan MIME type aslinya.
    }
    $notFound();
    return;
}

// Kompatibilitas link, form, AJAX, dan link reset password versi lama.
$aliases = [
    '/' => '/lacak',
    '/index.php' => '/lacak',
    '/admin/index.php' => '/admin/dashboard',
    '/teknisi/index.php' => '/teknisi/dashboard',
    '/auth/index.php' => '/login',
    '/auth' => '/login',
    '/pelanggan/index.php' => '/lacak',
    '/admin' => '/admin/dashboard',
    '/teknisi' => '/teknisi/dashboard',
    '/sparepart' => '/sparepart/daftar',
    '/pelanggan' => '/lacak',
];
foreach ($routes as $canonical => $file) {
    $aliases['/' . $file] = $canonical;
    // Alias ekstensi-less lama, termasuk nama file dengan underscore.
    $aliases['/' . substr($file, 0, -4)] = $canonical;
    // Auth dan pelacakan pindah ke root: referensi relatif lama masih bekerja.
    if (str_starts_with($file, 'auth/') || $file === 'pelanggan/lacak.php') {
        $aliases['/' . basename($file)] = $canonical;
        $aliases['/' . basename($file, '.php')] = $canonical;
    }
}

$normalized = $path === '/' ? '/' : rtrim($path, '/');
$canonical = $routes[$normalized] ?? null;
$destination = $canonical !== null ? $normalized : ($aliases[$normalized] ?? null);

if ($destination === null || !isset($routes[$destination])) {
    $notFound();
    return;
}
if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD, POST');
    header('Cache-Control: no-store');
    return;
}

if ($rawPath !== $destination && $method !== 'POST') {
    // GET/HEAD lama menuju URL kanonik. POST lama langsung didispatch
    // tanpa redirect tambahan, agar body dan token CSRF tetap utuh.
    header('Cache-Control: no-store');
    header('Location: ' . $destination . ($query !== '' ? '?' . $query : ''), true, 302);
    return;
}

$file = __DIR__ . '/' . $routes[$destination];
if (!is_file($file)) {
    $notFound();
    return;
}

// Guard auth.php dan header.php mengandalkan identitas file PHP asli.
// REQUEST_URI tetap URL publik. $_GET, $_POST dan sesi tidak diubah.
$_SERVER['SCRIPT_FILENAME'] = $file;
$_SERVER['SCRIPT_NAME'] = '/' . $routes[$destination];
$_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
unset($_SERVER['PATH_INFO'], $_SERVER['PATH_TRANSLATED']);
// Penanda hanya berlaku untuk request PHP ini, bukan input dari browser.
define('SIPASTI_ROUTE_DISPATCHED', true);
require $file;
