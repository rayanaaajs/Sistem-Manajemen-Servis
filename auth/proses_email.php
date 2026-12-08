<?php

use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../vendor/autoload.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$dariAdmin = $method === 'GET';
$idKembali = 0;
$tujuan = '/lupa-password';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$dariAdmin = $method === 'GET';
$idKembali = 0;
$tujuan = '/lupa-password';

if ($dariAdmin) {
    // Link reset dari halaman edit karyawan hanya boleh digunakan admin.
    require_once __DIR__ . '/../includes/auth.php';
    if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'admin') {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    $idKembali = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($idKembali === false) {
        http_response_code(400);
        exit('ID karyawan tidak valid.');
    }
    $tujuan = '/admin/edit-karyawan?id=' . $idKembali;
} elseif ($method !== 'POST') {
    http_response_code(405);
    exit;
}

$notifikasi = static function (string $pesan) use ($tujuan): void {
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
    echo '<script>alert(' . json_encode($pesan, $flags) . '); window.location.href=' . json_encode($tujuan, $flags) . ';</script>';
    exit;
};

$emailInput = $dariAdmin ? ($_GET['email'] ?? '') : ($_POST['email'] ?? '');
$emailTujuan = is_string($emailInput) ? trim($emailInput) : '';
if (!filter_var($emailTujuan, FILTER_VALIDATE_EMAIL)) {
    $notifikasi('Email tidak valid!');
}

try {
    $stmt = $pdo->prepare('SELECT id_karyawan, nama_karyawan FROM karyawan WHERE email = :email' . ($dariAdmin ? ' AND id_karyawan = :id' : ''));
    $params = ['email' => $emailTujuan];
    if ($dariAdmin) $params['id'] = $idKembali;
    $stmt->execute($params);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $notifikasi($dariAdmin ? 'Email tidak sesuai dengan data karyawan.' : 'Jika email terdaftar, link reset akan dikirim.');
    }

    // Pembaca .env dan environment Wasmer sudah disediakan koneksi.php.
    $smtpEmail = trim($getEnvValue('SMTP_EMAIL'));
    $smtpPass = preg_replace('/\s+/', '', $getEnvValue('SMTP_PASSWORD'));
    // Default adalah domain deployment resmi SIPASTI; APP_URL dapat dioverride untuk lokal.
    $appUrl = rtrim(trim($getEnvValue('APP_URL', 'https://singhasaricomputer.wasmer.app')), '/');
    if (!filter_var($smtpEmail, FILTER_VALIDATE_EMAIL) || $smtpPass === '') {
        throw new RuntimeException('SMTP_EMAIL tidak valid atau SMTP_PASSWORD belum tersedia.');
    }
    if (
        !filter_var($appUrl, FILTER_VALIDATE_URL) ||
        !in_array(parse_url($appUrl, PHP_URL_SCHEME), ['http', 'https'], true) ||
        parse_url($appUrl, PHP_URL_QUERY) !== null || parse_url($appUrl, PHP_URL_FRAGMENT) !== null ||
        parse_url($appUrl, PHP_URL_USER) !== null || !in_array(parse_url($appUrl, PHP_URL_PATH), [null, ''], true)
    ) {
        throw new RuntimeException('APP_URL harus berupa URL dasar aplikasi, tanpa path, query, atau fragment.');
    }
if ($dariAdmin) {
    // Link reset dari halaman edit karyawan hanya boleh digunakan admin.
    require_once __DIR__ . '/../includes/auth.php';
    if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'admin') {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    $idKembali = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($idKembali === false) {
        http_response_code(400);
        exit('ID karyawan tidak valid.');
    }
    $tujuan = '/admin/edit-karyawan?id=' . $idKembali;
} elseif ($method !== 'POST') {
    http_response_code(405);
    exit;
}

$notifikasi = static function (string $pesan) use ($tujuan): void {
    $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE;
    echo '<script>alert(' . json_encode($pesan, $flags) . '); window.location.href=' . json_encode($tujuan, $flags) . ';</script>';
    exit;
};

$emailInput = $dariAdmin ? ($_GET['email'] ?? '') : ($_POST['email'] ?? '');
$emailTujuan = is_string($emailInput) ? trim($emailInput) : '';
if (!filter_var($emailTujuan, FILTER_VALIDATE_EMAIL)) {
    $notifikasi('Email tidak valid!');
}

try {
    $stmt = $pdo->prepare('SELECT id_karyawan, nama_karyawan FROM karyawan WHERE email = :email' . ($dariAdmin ? ' AND id_karyawan = :id' : ''));
    $params = ['email' => $emailTujuan];
    if ($dariAdmin) $params['id'] = $idKembali;
    $stmt->execute($params);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $notifikasi($dariAdmin ? 'Email tidak sesuai dengan data karyawan.' : 'Jika email terdaftar, link reset akan dikirim.');
    }

    // Pembaca .env dan environment Wasmer sudah disediakan koneksi.php.
    $smtpEmail = trim($getEnvValue('SMTP_EMAIL'));
    $smtpPass = preg_replace('/\s+/', '', $getEnvValue('SMTP_PASSWORD'));
    // Default adalah domain deployment resmi SIPASTI; APP_URL dapat dioverride untuk lokal.
    $appUrl = rtrim(trim($getEnvValue('APP_URL', 'https://singhasaricomputer.wasmer.app')), '/');
    if (!filter_var($smtpEmail, FILTER_VALIDATE_EMAIL) || $smtpPass === '') {
        throw new RuntimeException('SMTP_EMAIL tidak valid atau SMTP_PASSWORD belum tersedia.');
    }
    if (
        !filter_var($appUrl, FILTER_VALIDATE_URL) ||
        !in_array(parse_url($appUrl, PHP_URL_SCHEME), ['http', 'https'], true) ||
        parse_url($appUrl, PHP_URL_QUERY) !== null || parse_url($appUrl, PHP_URL_FRAGMENT) !== null ||
        parse_url($appUrl, PHP_URL_USER) !== null || !in_array(parse_url($appUrl, PHP_URL_PATH), [null, ''], true)
    ) {
        throw new RuntimeException('APP_URL harus berupa URL dasar aplikasi, tanpa path, query, atau fragment.');
    }

    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = $smtpEmail;
    $mail->Password = $smtpPass;
    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = 587;
    // Log hanya kegagalan koneksi; jangan log percakapan SMTP atau kredensial.
    $mail->SMTPDebug = \PHPMailer\PHPMailer\SMTP::DEBUG_CONNECTION;
    $mail->Debugoutput = static function ($message, $level): void {
        if (
            $level === \PHPMailer\PHPMailer\SMTP::DEBUG_CONNECTION &&
            (str_starts_with($message, 'Connection failed. Error #') || $message === 'Connection: opened')
        ) {
            error_log('SMTP connection: ' . $message);
        }
    };
    $mail->Timeout = 15;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($smtpEmail, 'Admin Singhasari Computer');
    $mail->addAddress($emailTujuan);

    $tokenBaru = bin2hex(random_bytes(16));
    $expired = (new DateTimeImmutable('+30 minutes', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
    $update = $pdo->prepare('UPDATE karyawan SET token_reset_password = :token, token_expired = :expired WHERE id_karyawan = :id');
    $update->execute(['token' => $tokenBaru, 'expired' => $expired, 'id' => $user['id_karyawan']]);

    $link = $appUrl . '/reset-password?token=' . rawurlencode($tokenBaru);
    $linkHtml = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $namaHtml = htmlspecialchars((string) $user['nama_karyawan'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $mail->isHTML(true);
    $mail->Subject = 'Permintaan Reset Kata Sandi';
    $mail->Body = "Halo {$namaHtml},<br><br>Anda menerima permintaan reset kata sandi SIPASTI.<br>"
        . "Klik tautan berikut untuk membuat sandi baru (berlaku 30 menit):<br><br>"
        . "<a href=\"{$linkHtml}\">{$linkHtml}</a><br><br>Jika Anda tidak meminta ini, abaikan email ini.";
    $mail->AltBody = "Reset kata sandi SIPASTI (berlaku 30 menit):\n{$link}\nJika tidak meminta reset, abaikan email ini.";

    try {
        $mail->send();
    } catch (Throwable $e) {
        // Hapus hanya token dari percobaan gagal ini, bukan token request lain.
        try {
            $hapus = $pdo->prepare('UPDATE karyawan SET token_reset_password = NULL, token_expired = NULL WHERE id_karyawan = :id AND token_reset_password = :token');
            $hapus->execute(['id' => $user['id_karyawan'], 'token' => $tokenBaru]);
        } catch (PDOException $cleanupError) {
            error_log('Reset password: gagal membatalkan token pengiriman gagal.');
        }
        throw $e;
    }

    $notifikasi($dariAdmin ? 'Link reset teknisi telah dikirim!' : 'Jika email terdaftar, link reset akan dikirim.');
} catch (PDOException $e) {
    error_log('Reset password database: SQLSTATE ' . $e->getCode());
    $notifikasi('Terjadi kesalahan pada database Supabase!');
} catch (Throwable $e) {
    error_log('Reset password PHPMailer: ' . $e->getMessage());
    $notifikasi('Gagal mengirim email. Silakan coba lagi.');
    try {
        $mail->send();
    } catch (Throwable $e) {
        // Hapus hanya token dari percobaan gagal ini, bukan token request lain.
        try {
            $hapus = $pdo->prepare('UPDATE karyawan SET token_reset_password = NULL, token_expired = NULL WHERE id_karyawan = :id AND token_reset_password = :token');
            $hapus->execute(['id' => $user['id_karyawan'], 'token' => $tokenBaru]);
        } catch (PDOException $cleanupError) {
            error_log('Reset password: gagal membatalkan token pengiriman gagal.');
        }
        throw $e;
    }

    $notifikasi($dariAdmin ? 'Link reset teknisi telah dikirim!' : 'Jika email terdaftar, link reset akan dikirim.');
} catch (PDOException $e) {
    error_log('Reset password database: SQLSTATE ' . $e->getCode());
    $notifikasi('Terjadi kesalahan pada database Supabase!');
} catch (Throwable $e) {
    error_log('Reset password PHPMailer: ' . $e->getMessage());
    $notifikasi('Gagal mengirim email. Silakan coba lagi.');
}
}