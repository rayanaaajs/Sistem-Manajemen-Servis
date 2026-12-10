<?php

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/konten_icons.php';

if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    exit('403 - Hanya Admin yang dapat mengelola konten.');
}

const CMS_URL = '/admin/konten-website';

const CMS_CATEGORIES = [
    'informasi' => 'Info Tempat Servis',
    'cara_kerja' => 'Cara Kerja'
];

function cmsText(array $input, string $key): string
{
    $value = $input[$key] ?? '';
    return is_string($value) ? trim($value) : '';
}

function cmsId($value): int
{
    if (!is_string($value) && !is_int($value)) {
        return 0;
    }

    return filter_var($value, FILTER_VALIDATE_INT, [
        'options' => [
            'min_range' => 1,
            'max_range' => 2147483647
        ]
    ]) ?: 0;
}

function cmsCategory(string $value): string
{
    return isset(CMS_CATEGORIES[$value])
        ? $value
        : 'informasi';
}

function cmsLength(string $text): int
{
    return preg_match_all('/./us', $text);
}

function cmsNextOrder(PDO $pdo, string $category): int
{
    $stmt = $pdo->prepare("
        SELECT COALESCE(MAX(urutan), 0) + 1
        FROM public.konten_website
        WHERE kategori = :kategori
    ");

    $stmt->execute(['kategori' => $category]);

    return (int) $stmt->fetchColumn();
}

function cmsRedirect(string $category): void
{
    header(
        'Location: ' . CMS_URL
            . '?kategori=' . rawurlencode($category),
        true,
        303
    );

    exit;
}

$category = cmsCategory(cmsText($_GET, 'kategori'));
$error = '';
$flash = $_SESSION['cms_flash'] ?? '';

unset($_SESSION['cms_flash']);

$editor = null;
$deleteId = 0;
$icons = kontenIcons();

// ======================================================
// PROSES CRUD
// ======================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? null;

    if (!is_string($csrf) || $csrf === '') {
        http_response_code(403);
        exit('Permintaan ditolak: token CSRF tidak valid.');
    }

    csrf_verify();

    $action = cmsText($_POST, 'aksi');
    $id = cmsId($_POST['id_konten'] ?? null);
    $category = cmsCategory(cmsText($_POST, 'kategori'));

    try {
        $allowedActions = [
            'tambah',
            'edit',
            'toggle',
            'up',
            'down',
            'hapus'
        ];

        if (!in_array($action, $allowedActions, true)) {
            throw new DomainException('Aksi tidak valid.');
        }

        // Validasi tambah dan edit.
        if ($action === 'tambah' || $action === 'edit') {
            $editor = [
                'id_konten' => $id,
                'kategori' => cmsText($_POST, 'kategori'),
                'judul' => cmsText($_POST, 'judul'),
                'deskripsi' => cmsText($_POST, 'deskripsi'),
                'icon' => cmsText($_POST, 'icon'),
                'is_active' => cmsText($_POST, 'is_active') === '1',
                'updated_at' => cmsText($_POST, 'updated_at'),
                'aksi' => $action,
            ];

            if (!isset(CMS_CATEGORIES[$editor['kategori']])) {
                throw new DomainException('Kategori tidak valid.');
            }

            if (
                $editor['judul'] === ''
                || $editor['deskripsi'] === ''
                || preg_match('//u', $editor['judul']) !== 1
                || preg_match('//u', $editor['deskripsi']) !== 1
                || str_contains($editor['judul'], "\0")
                || str_contains($editor['deskripsi'], "\0")
                || cmsLength($editor['judul']) > 100
                || cmsLength($editor['deskripsi']) > 1000
            ) {
                throw new DomainException(
                    'Judul wajib diisi (maks. 100 karakter) '
                        . 'dan deskripsi maks. 1000 karakter.'
                );
            }

            if (
                $category === 'informasi'
                && !isset($icons[$editor['icon']])
            ) {
                throw new DomainException('Pilih icon yang tersedia.');
            }
        }

        if ($action !== 'tambah' && !$id) {
            throw new DomainException('ID konten tidak valid.');
        }

        if (
            $action === 'hapus'
            && cmsText($_POST, 'konfirmasi') !== '1'
        ) {
            throw new DomainException(
                'Konfirmasi penghapusan terlebih dahulu.'
            );
        }

        $pdo->beginTransaction();

        $pdo->exec("SET LOCAL lock_timeout = '5s'");

        // Mencegah konflik urutan ketika beberapa Admin mengedit.
        $pdo->exec("
            LOCK TABLE public.konten_website
            IN SHARE ROW EXCLUSIVE MODE
        ");

        $current = null;

        if ($action !== 'tambah') {
            $stmt = $pdo->prepare("
                SELECT
                    id_konten,
                    kategori,
                    urutan,
                    is_active,
                    updated_at
                FROM public.konten_website
                WHERE id_konten = :id
                FOR UPDATE
            ");

            $stmt->execute(['id' => $id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$current) {
                throw new DomainException(
                    'Card sudah tidak tersedia.'
                );
            }

            if ($action !== 'edit') {
                $category = $current['kategori'];
            }

            if (
                $action === 'edit'
                && $editor['updated_at']
                !== (string) $current['updated_at']
            ) {
                throw new DomainException(
                    'Card telah diubah oleh sesi lain. '
                        . 'Batal lalu buka ulang card.'
                );
            }
        }

        $actor = (int) $_SESSION['user_id'];

        switch ($action) {

            // ==========================================
            // TAMBAH DAN EDIT
            // ==========================================

            case 'tambah':
            case 'edit':

                $params = [
                    'kategori' => $category,
                    'judul' => $editor['judul'],
                    'deskripsi' => $editor['deskripsi'],
                    'icon' => $category === 'informasi'
                        ? $editor['icon']
                        : null,

                    'urutan' => $current
                        && $current['kategori'] === $category
                        ? (int) $current['urutan']
                        : cmsNextOrder($pdo, $category),

                    'aktif' => $editor['is_active']
                        ? 'true'
                        : 'false',

                    'actor' => $actor,
                ];

                if ($action === 'tambah') {
                    $sql = "
                        INSERT INTO public.konten_website (
                            kategori,
                            judul,
                            deskripsi,
                            icon,
                            urutan,
                            is_active,
                            updated_by
                        )
                        VALUES (
                            :kategori,
                            :judul,
                            :deskripsi,
                            :icon,
                            :urutan,
                            CAST(:aktif AS BOOLEAN),
                            :actor
                        )
                    ";
                } else {
                    $sql = "
                        UPDATE public.konten_website
                        SET
                            kategori = :kategori,
                            judul = :judul,
                            deskripsi = :deskripsi,
                            icon = :icon,
                            urutan = :urutan,
                            is_active = CAST(:aktif AS BOOLEAN),
                            updated_by = :actor,
                            updated_at = clock_timestamp()
                        WHERE id_konten = :id
                    ";

                    $params['id'] = $id;
                }

                $pdo->prepare($sql)->execute($params);

                $message = $action === 'tambah'
                    ? 'Card berhasil ditambahkan.'
                    : 'Card berhasil diperbarui.';

                break;

            // ==========================================
            // AKTIFKAN / NONAKTIFKAN
            // ==========================================

            case 'toggle':

                $stmt = $pdo->prepare("
                    UPDATE public.konten_website
                    SET
                        is_active = NOT is_active,
                        updated_by = :actor,
                        updated_at = clock_timestamp()
                    WHERE id_konten = :id
                ");

                $stmt->execute([
                    'id' => $id,
                    'actor' => $actor
                ]);

                $message = kontenAktif($current['is_active'])
                    ? 'Card dinonaktifkan.'
                    : 'Card diaktifkan.';

                break;

            // ==========================================
            // PENGATURAN URUTAN CARD
            // ==========================================

            case 'up':
            case 'down':

                $sql = $action === 'up'
                    ? "
                        SELECT id_konten, urutan
                        FROM public.konten_website
                        WHERE kategori = :kategori
                            AND urutan < :urutan
                        ORDER BY urutan DESC
                        LIMIT 1
                    "
                    : "
                        SELECT id_konten, urutan
                        FROM public.konten_website
                        WHERE kategori = :kategori
                            AND urutan > :urutan
                        ORDER BY urutan ASC
                        LIMIT 1
                    ";

                $stmt = $pdo->prepare($sql);

                $stmt->execute([
                    'kategori' => $category,
                    'urutan' => $current['urutan']
                ]);

                $neighbor = $stmt->fetch(PDO::FETCH_ASSOC);

                if ($neighbor) {
                    $stmt = $pdo->prepare("
                        UPDATE public.konten_website
                        SET
                            urutan = :urutan,
                            updated_by = :actor,
                            updated_at = clock_timestamp()
                        WHERE id_konten = :id
                    ");

                    $stmt->execute([
                        'urutan' => $neighbor['urutan'],
                        'actor' => $actor,
                        'id' => $id
                    ]);

                    $stmt->execute([
                        'urutan' => $current['urutan'],
                        'actor' => $actor,
                        'id' => $neighbor['id_konten']
                    ]);
                }

                $message = $neighbor
                    ? 'Urutan card diperbarui.'
                    : 'Card sudah berada di batas urutan.';

                break;

            // ==========================================
            // HAPUS CARD
            // ==========================================

            case 'hapus':

                $stmt = $pdo->prepare("
                    DELETE FROM public.konten_website
                    WHERE id_konten = :id
                ");

                $stmt->execute(['id' => $id]);

                $message = 'Card berhasil dihapus.';

                break;
        }

        $pdo->commit();

        $_SESSION['cms_flash'] = $message;

        cmsRedirect($category);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        if (!$e instanceof DomainException) {
            error_log(
                'konten_website admin: ' . $e->getMessage()
            );
        }

        $error = $e instanceof DomainException
            ? $e->getMessage()
            : 'Gagal menyimpan perubahan. Silakan coba lagi.';

        http_response_code(
            $e instanceof DomainException ? 422 : 500
        );
    }
}

// ======================================================
// AMBIL DATA CARD
// ======================================================

$cards = [];
$loadFailed = false;

try {
    $cards = $pdo->query("
        SELECT
            id_konten,
            kategori,
            judul,
            deskripsi,
            icon,
            urutan,
            is_active,
            updated_at
        FROM public.konten_website
        ORDER BY kategori, urutan, id_konten
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log(
        'konten_website baca: ' . $e->getMessage()
    );

    $error = 'Konten tidak dapat dimuat. '
        . 'Pastikan migrasi database sudah dijalankan '
        . 'dan akses PDO tersedia.';

    $loadFailed = true;

    http_response_code(503);
}

// ======================================================
// PERSIAPAN FORM TAMBAH, EDIT, DAN HAPUS
// ======================================================

if (!$loadFailed && $_SERVER['REQUEST_METHOD'] === 'GET') {

    if (cmsText($_GET, 'tambah') === '1') {
        $editor = [
            'id_konten' => 0,
            'kategori' => $category,
            'judul' => '',
            'deskripsi' => '',
            'icon' => 'info',
            'is_active' => true,
            'updated_at' => '',
            'aksi' => 'tambah'
        ];
    } elseif (isset($_GET['edit'])) {
        $editId = cmsId($_GET['edit']);

        foreach ($cards as $item) {
            if ((int) $item['id_konten'] === $editId) {
                $editor = $item + ['aksi' => 'edit'];
                $category = $item['kategori'];
                break;
            }
        }

        if (!$editor) {
            $error = 'Card tidak ditemukan.';
        }
    } elseif (isset($_GET['hapus'])) {
        $deleteId = cmsId($_GET['hapus']);

        foreach ($cards as $item) {
            if ((int) $item['id_konten'] === $deleteId) {
                $category = $item['kategori'];
                $deleteCard = $item;
                break;
            }
        }

        if (!isset($deleteCard)) {
            $error = 'Card tidak ditemukan.';
        }
    }
}

$visibleCards = array_values(array_filter(
    $cards,
    static fn($item) => $item['kategori'] === $category
));

$activeCount = count(array_filter(
    $cards,
    static fn($item) => kontenAktif($item['is_active'])
));

$tabUrl = CMS_URL . '?kategori=' . $category;

$page_title = 'Konten Website';
$active_menu = 'konten_website';
$search_placeholder = 'Cari card...';

require_once __DIR__ . '/../includes/header.php';

?>

<style>
    .cms {
        --cms-tosca: #116973;
        --cms-ink: #141c43;
        color: var(--cms-ink);
        font-size: 14px;
        line-height: 1.55;
    }

    .cms * {
        box-sizing: border-box;
    }

    .cms-top,
    .cms-actions,
    .cms-tabs {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }

    .cms-top {
        justify-content: space-between;
        margin-bottom: 20px;
    }

    .cms a,
    .cms button {
        cursor: pointer;
    }

    .cms-btn {
        display: inline-flex;
        justify-content: center;
        align-items: center;
        gap: 6px;
        padding: 8px 15px;
        border: 1px solid #d2dddc;
        border-radius: 999px;
        background: #fffefd;
        color: var(--cms-tosca);
        font: inherit;
        font-size: 13px;
        font-weight: 600;
        text-decoration: none;
    }

    .cms-btn:hover {
        border-color: var(--cms-tosca);
    }

    .cms-btn:focus-visible,
    .cms input:focus-visible,
    .cms select:focus-visible,
    .cms textarea:focus-visible,
    .cms-icon:focus-within {
        outline: 2px solid var(--cms-tosca);
        outline-offset: 2px;
    }

    .cms-btn:disabled {
        opacity: .45;
        cursor: not-allowed;
    }

    .cms-primary {
        background: var(--cms-tosca);
        color: white;
        border-color: var(--cms-tosca);
    }

    .cms-danger {
        color: #a33528;
    }

    .cms-stats,
    .cms-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit,
                minmax(min(100%, 220px), 1fr));
        gap: 14px;
    }

    .cms-stats {
        margin-bottom: 20px;
    }

    .cms-stat,
    .cms-card,
    .cms-panel {
        background: #fffefd;
        border: 1px solid #dce6e3;
        border-radius: 22px;
        padding: 20px;
        min-width: 0;
    }

    .cms-stat strong {
        display: block;
        font-size: 25px;
        color: var(--cms-tosca);
    }

    .cms-tabs {
        margin: 20px 0;
    }

    .cms-tabs a[aria-current="page"] {
        background: var(--cms-tosca);
        color: white;
    }

    .cms-card {
        display: flex;
        flex-direction: column;
        gap: 12px;
        overflow-wrap: anywhere;
    }

    .cms-card-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
    }

    .cms-bubble {
        width: 48px;
        height: 48px;
        flex: none;
        border-radius: 50%;
        display: grid;
        place-items: center;
        background: var(--cms-tosca);
        color: #fff;
        font-weight: 700;
        font-size: 18px;
    }

    .cms-status {
        padding: 4px 10px;
        border-radius: 999px;
        background: #e9f2ec;
        color: #1f7a45;
        font-size: 12px;
    }

    .cms-status-off {
        background: #ececec;
        color: #666;
    }

    .cms-card h3,
    .cms-panel h2 {
        font-weight: 600;
        margin: 0;
    }

    .cms-muted {
        font-size: 12px;
        color: #656b70;
        white-space: normal;
        overflow-wrap: anywhere;
        padding-bottom: 2px;
    }

    .cms-actions {
        margin-top: auto;
        padding-top: 8px;
    }

    .cms-actions form {
        display: inline-flex;
    }

    .cms-alert {
        padding: 12px 16px;
        border-radius: 14px;
        margin-bottom: 16px;
        background: #e9f2ec;
        color: #1f7a45;
    }

    .cms-alert-error {
        background: #fbece9;
        color: #a33528;
    }

    .cms-panel {
        margin-bottom: 20px;
    }

    .cms-field {
        display: block;
        margin: 12px 0;
        font-weight: 500;
    }

    .cms-field input:not([type=checkbox]),
    .cms-field select,
    .cms-field textarea {
        display: block;
        width: 100%;
        padding: 10px 12px;
        border: 1px solid #cad9d7;
        border-radius: 12px;
        background: #fff;
        font: inherit;
        margin-top: 5px;
    }

    .cms-field textarea {
        resize: vertical;
    }

    .cms-icon-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(72px, 1fr));
        gap: 7px;
        margin: 8px 0;
    }

    .cms-icon {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 5px;
        padding: 8px 4px;
        border: 1px solid #d2dddc;
        border-radius: 12px;
        font-size: 11px;
        cursor: pointer;
        text-align: center;
    }

    .cms-icon:has(input:checked) {
        background: #e1f1ef;
        border-color: var(--cms-tosca);
        color: var(--cms-tosca);
    }

    .cms-icon input {
        accent-color: var(--cms-tosca);
    }

    .cms-preview {
        border: 1px solid #dce6e3;
        border-radius: 16px;
        padding: 15px;
        margin: 12px 0;
        overflow-wrap: anywhere;
    }

    .cms-preview h3 {
        font-weight: 600;
        margin: 8px 0 4px;
    }

    .cms-dialog {
        width: min(94vw, 640px);
        max-height: 90vh;
        overflow: auto;
        margin: auto;
        border: 0;
        background: transparent;
        padding: 0;
        position: fixed;
        inset: 0;
    }

    .cms-dialog::backdrop {
        background: rgba(0, 0, 0, .45);
    }

    .cms-dialog .cms-panel {
        margin: 0;
    }

    .cms [hidden] {
        display: none !important;
    }

    .cms-arrow-mobile {
        display: none;
    }

    @media (max-width: 640px) {
        .cms-arrow-desktop {
            display: none;
        }

        .cms-arrow-mobile {
            display: inline;
        }
    }

    .cms [hidden] {
        display: none !important;
    }
</style>

<div class="cms">

    <!-- HEADER CMS -->
    <div class="cms-top">
        <div>
            <p class="cms-muted">
                Kelola card informasi dan panduan pada halaman pelanggan.
            </p>

            <a class="cms-btn"
                href="/lacak"
                target="_blank"
                rel="noopener noreferrer">
                Lihat Halaman Pelanggan
            </a>
        </div>

        <?php if (!$loadFailed): ?>
            <a class="cms-btn cms-primary"
                href="<?= e($tabUrl . '&tambah=1') ?>">
                + Tambah Card
            </a>
        <?php endif; ?>
    </div>

    <?php if ($flash): ?>
        <p role="status" class="cms-alert">
            <?= e($flash) ?>
        </p>
    <?php endif; ?>

    <?php if ($error): ?>
        <p role="alert" class="cms-alert cms-alert-error">
            <?= e($error) ?>
        </p>
    <?php endif; ?>

    <?php if (!$loadFailed): ?>

        <!-- STATISTIK CARD -->
        <div class="cms-stats">
            <div class="cms-stat">
                <span>Total Card</span>
                <strong><?= count($cards) ?></strong>
            </div>

            <div class="cms-stat">
                <span>Aktif</span>
                <strong><?= $activeCount ?></strong>
            </div>

            <div class="cms-stat">
                <span>Nonaktif</span>
                <strong>
                    <?= count($cards) - $activeCount ?>
                </strong>
            </div>
        </div>

        <!-- TAB KATEGORI -->
        <div class="cms-tabs" aria-label="Kategori konten">

            <?php foreach (CMS_CATEGORIES as $key => $label): ?>

                <a class="cms-btn"
                    href="<?= e(CMS_URL . '?kategori=' . $key) ?>"
                    <?= $key === $category
                        ? 'aria-current="page"'
                        : '' ?>>

                    <?= e($label) ?>
                </a>

            <?php endforeach; ?>

        </div>

        <!-- FORM TAMBAH DAN EDIT -->
        <?php if ($editor): ?>

            <section
                class="cms-panel"
                id="cms-editor"
                data-cancel-url="<?= e($tabUrl) ?>"
                aria-labelledby="cms-editor-title">

                <h2 id="cms-editor-title">
                    <?= $editor['aksi'] === 'tambah'
                        ? 'Tambah Card'
                        : 'Edit Card' ?>
                </h2>

                <?php if ($error): ?>
                    <p class="cms-alert cms-alert-error">
                        <?= e($error) ?>
                    </p>
                <?php endif; ?>

                <form
                    action="<?= CMS_URL ?>"
                    method="POST"
                    id="cms-edit-form">

                    <?= csrf_field() ?>

                    <input type="hidden"
                        name="aksi"
                        value="<?= e($editor['aksi']) ?>">

                    <input type="hidden"
                        name="id_konten"
                        value="<?= (int) $editor['id_konten'] ?>">

                    <input type="hidden"
                        name="updated_at"
                        value="<?= e($editor['updated_at']) ?>">

                    <label class="cms-field">
                        Kategori

                        <select
                            name="kategori"
                            id="cms-category"
                            required>

                            <?php foreach (
                                CMS_CATEGORIES as $key => $label
                            ): ?>

                                <option
                                    value="<?= e($key) ?>"
                                    <?= $editor['kategori'] === $key
                                        ? 'selected'
                                        : '' ?>>

                                    <?= e($label) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>
                    </label>

                    <label class="cms-field">
                        Judul

                        <input
                            name="judul"
                            id="cms-title"
                            maxlength="100"
                            placeholder="Contoh: Garansi Servis"
                            value="<?= e($editor['judul']) ?>"
                            required>
                    </label>

                    <label class="cms-field">
                        Deskripsi

                        <textarea
                            name="deskripsi"
                            id="cms-description"
                            maxlength="1000"
                            rows="4"
                            placeholder="Tulis informasi untuk pelanggan"
                            required><?= e($editor['deskripsi']) ?></textarea>
                    </label>

                    <!-- ICON PICKER -->
                    <fieldset id="cms-icon-field">

                        <legend>
                            Pilih Icon (Info Tempat Servis)
                        </legend>

                        <div class="cms-icon-grid">

                            <?php

                            $chosenIcon = isset(
                                $icons[$editor['icon'] ?? '']
                            )
                                ? $editor['icon']
                                : 'info';

                            foreach ($icons as $name => $meta):

                            ?>

                                <label class="cms-icon">

                                    <input
                                        type="radio"
                                        name="icon"
                                        value="<?= e($name) ?>"
                                        <?= $name === $chosenIcon
                                            ? 'checked'
                                            : '' ?>>

                                    <?= kontenIcon($name) ?>

                                    <span>
                                        <?= e($meta['label']) ?>
                                    </span>

                                </label>

                            <?php endforeach; ?>

                        </div>
                    </fieldset>

                    <label class="cms-field">

                        <input
                            type="checkbox"
                            name="is_active"
                            value="1"
                            <?= kontenAktif($editor['is_active'])
                                ? 'checked'
                                : '' ?>>

                        Tampilkan pada halaman pelanggan

                    </label>

                    <!-- LIVE PREVIEW -->
                    <p class="cms-muted">
                        Preview card. Nomor Cara Kerja
                        menyesuaikan urutan aktif.
                    </p>

                    <div class="cms-preview">

                        <div
                            class="cms-bubble"
                            id="cms-preview-icon">

                            <?= $editor['kategori'] === 'cara_kerja'
                                ? '1'
                                : kontenIcon($chosenIcon) ?>

                        </div>

                        <h3 id="cms-preview-title">
                            <?= e($editor['judul'] ?: 'Judul Card') ?>
                        </h3>

                        <p
                            class="cms-muted"
                            id="cms-preview-desc">

                            <?= e(
                                $editor['deskripsi']
                                    ?: 'Deskripsi card'
                            ) ?>

                        </p>

                    </div>

                    <div class="cms-actions">

                        <a
                            class="cms-btn"
                            href="<?= e($tabUrl) ?>">
                            Batal
                        </a>

                        <button
                            class="cms-btn cms-primary"
                            type="submit">
                            Simpan Card
                        </button>

                    </div>

                </form>

            </section>

        <?php endif; ?>

        <!-- KONFIRMASI HAPUS -->
        <?php if (isset($deleteCard)): ?>

            <section
                class="cms-panel"
                id="cms-delete"
                data-cancel-url="<?= e($tabUrl) ?>"
                aria-labelledby="cms-delete-title">

                <h2 id="cms-delete-title">
                    Hapus card <?= e($deleteCard['judul']) ?>?
                </h2>

                <p>
                    Card akan dihapus permanen.
                    Gunakan Nonaktifkan jika hanya
                    ingin menyembunyikannya.
                </p>

                <form method="POST" action="<?= CMS_URL ?>">

                    <?= csrf_field() ?>

                    <input type="hidden"
                        name="aksi"
                        value="hapus">

                    <input type="hidden"
                        name="id_konten"
                        value="<?= (int) $deleteCard['id_konten'] ?>">

                    <input type="hidden"
                        name="kategori"
                        value="<?= e($category) ?>">

                    <label class="cms-field">
                        <input
                            type="checkbox"
                            name="konfirmasi"
                            value="1"
                            required>

                        Saya yakin ingin menghapus card ini.
                    </label>

                    <div class="cms-actions">

                        <a class="cms-btn"
                            href="<?= e($tabUrl) ?>">
                            Batal
                        </a>

                        <button
                            type="submit"
                            class="cms-btn cms-danger">
                            Hapus Permanen
                        </button>

                    </div>

                </form>

            </section>

        <?php endif; ?>

        <!-- DAFTAR CARD -->
        <div class="cms-grid" id="cms-cards">

            <?php

            $number = 0;

            foreach ($visibleCards as $index => $item):

                $active = kontenAktif($item['is_active']);

                if ($active) {
                    $number++;
                }

            ?>

                <article class="cms-card">

                    <div class="cms-card-head">

                        <div class="cms-bubble">

                            <?= $category === 'informasi'
                                ? kontenIcon($item['icon'])
                                : ($active ? (string) $number : '-') ?>

                        </div>

                        <span class="cms-status <?= $active
                                                    ? ''
                                                    : 'cms-status-off' ?>">

                            <?= $active ? 'Aktif' : 'Nonaktif' ?>

                        </span>

                    </div>

                    <h3><?= e($item['judul']) ?></h3>

                    <p class="cms-muted">
                        <?= e($item['deskripsi']) ?>
                    </p>

                    <div class="cms-actions">

                        <!-- ATUR URUTAN -->
                        <form method="POST" action="<?= CMS_URL ?>">

                            <?= csrf_field() ?>

                            <input type="hidden"
                                name="id_konten"
                                value="<?= (int) $item['id_konten'] ?>">

                            <input type="hidden"
                                name="kategori"
                                value="<?= e($category) ?>">

                            <button
                                class="cms-btn"
                                name="aksi"
                                value="up"
                                aria-label="Urutan sebelumnya"
                                title="Urutan sebelumnya"
                                <?= $index === 0
                                    ? 'disabled'
                                    : '' ?>>
                                <span class="cms-arrow-desktop" aria-hidden="true">←</span>
                                <span class="cms-arrow-mobile" aria-hidden="true">↑</span>
                            </button>

                            <button
                                class="cms-btn"
                                name="aksi"
                                value="down"
                                aria-label="Urutan berikutnya"
                                title="Urutan berikutnya"
                                <?= $index === count($visibleCards) - 1
                                    ? 'disabled'
                                    : '' ?>>
                                <span class="cms-arrow-desktop" aria-hidden="true">→</span>
                                <span class="cms-arrow-mobile" aria-hidden="true">↓</span>
                            </button>

                        </form>

                        <!-- EDIT -->
                        <a class="cms-btn"
                            href="<?= e(
                                        $tabUrl . '&edit='
                                            . (int) $item['id_konten']
                                    ) ?>">
                            Edit
                        </a>

                        <!-- STATUS -->
                        <form method="POST" action="<?= CMS_URL ?>">

                            <?= csrf_field() ?>

                            <input type="hidden"
                                name="id_konten"
                                value="<?= (int) $item['id_konten'] ?>">

                            <input type="hidden"
                                name="kategori"
                                value="<?= e($category) ?>">

                            <button
                                class="cms-btn"
                                name="aksi"
                                value="toggle">

                                <?= $active
                                    ? 'Nonaktifkan'
                                    : 'Aktifkan' ?>

                            </button>

                        </form>

                        <!-- HAPUS -->
                        <a class="cms-btn cms-danger"
                            href="<?= e(
                                        $tabUrl . '&hapus='
                                            . (int) $item['id_konten']
                                    ) ?>">
                            Hapus
                        </a>

                    </div>

                </article>

            <?php endforeach; ?>

        </div>

        <?php if (!$visibleCards): ?>
            <p class="cms-panel">
                Belum ada card pada kategori ini.
                Klik Tambah Card untuk memulai.
            </p>
        <?php endif; ?>

        <p class="cms-muted" id="cms-no-results" hidden>
            Tidak ada card yang cocok dengan pencarian.
        </p>

    <?php endif; ?>

</div>

<script src="/assets/js/konten_website.js" defer></script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>