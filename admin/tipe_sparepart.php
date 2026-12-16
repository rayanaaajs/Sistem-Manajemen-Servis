<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/csrf.php';

if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'admin') {
    http_response_code(403);
    exit('Akses hanya untuk Admin.');
}

const TIPE_URL = '/admin/tipe-sparepart';

function tipeId($value): int
{
    $id = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 2147483647]
    ]) : false;
    if ($id === false) throw new DomainException('ID tipe tidak valid.');
    return $id;
}

function tipeNama($value): string
{
    if (!is_string($value)) throw new DomainException('Nama tipe tidak valid.');
    $nama = trim($value, ' ');
    if (!preg_match('/\A[\p{L}\p{N} .-]{1,100}\z/u', $nama)
        || !preg_match('/[\p{L}\p{N}]/u', $nama)) {
        throw new DomainException('Nama tipe maksimal 100 karakter, harus mengandung huruf atau angka, dan hanya boleh memakai huruf, angka, spasi, titik, serta tanda hubung.');
    }
    return $nama;
}

$error = '';
$flash = $_SESSION['flash_tipe_sparepart'] ?? '';
unset($_SESSION['flash_tipe_sparepart']);
$old = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || $_POST['csrf_token'] === '') {
        http_response_code(403);
        exit('Token CSRF tidak valid. Muat ulang halaman.');
    }
    csrf_verify();
    try {
        $aksi = $_POST['aksi'] ?? '';
        if (!in_array($aksi, ['tambah', 'edit', 'hapus'], true)) {
            throw new DomainException('Aksi tidak valid.');
        }
        $id = $aksi === 'tambah' ? 0 : tipeId($_POST['id_tipe'] ?? null);
        if ($aksi !== 'hapus') {
            $old = ['aksi' => $aksi, 'id' => $id, 'nama' => is_string($_POST['nama_tipe'] ?? null) ? $_POST['nama_tipe'] : ''];
            $nama = tipeNama($old['nama']);
        }
        $pdo->beginTransaction();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->exec("SET LOCAL lock_timeout = '5s'");
        if ($aksi !== 'tambah') {
            // Kunci induk sebelum memeriksa pemakaian: transaksi sparepart
            // mengambil FOR KEY SHARE pada baris yang sama.
            $stmt = $pdo->prepare('SELECT id_tipe FROM public.tipe_sparepart WHERE id_tipe = :id FOR UPDATE');
            $stmt->execute(['id' => $id]);
            if (!$stmt->fetchColumn()) throw new DomainException('Tipe sparepart tidak ditemukan.');
        }
        if ($aksi === 'hapus') {
            $stmt = $pdo->prepare('SELECT 1 FROM public.sparepart WHERE id_tipe = :id LIMIT 1');
            $stmt->execute(['id' => $id]);
            if ($stmt->fetchColumn()) throw new DomainException('Tipe masih digunakan oleh sparepart dan tidak dapat dihapus.');
            $pdo->prepare('DELETE FROM public.tipe_sparepart WHERE id_tipe = :id')->execute(['id' => $id]);
            $message = 'Tipe sparepart berhasil dihapus.';
        } else {
            // Unique index LOWER(BTRIM(nama_tipe)) pada database juga
            // menangani duplikat yang masuk bersamaan dari sesi berbeda.
            $stmt = $pdo->prepare('SELECT 1 FROM public.tipe_sparepart WHERE LOWER(BTRIM(nama_tipe)) = LOWER(:nama) AND id_tipe <> :id LIMIT 1');
            $stmt->execute(['nama' => $nama, 'id' => $id]);
            if ($stmt->fetchColumn()) throw new DomainException('Nama tipe sudah terdaftar.');
            if ($aksi === 'tambah') {
                $pdo->prepare('INSERT INTO public.tipe_sparepart (nama_tipe) VALUES (:nama)')->execute(['nama' => $nama]);
                $message = 'Tipe sparepart berhasil ditambahkan.';
            } else {
                $pdo->prepare('UPDATE public.tipe_sparepart SET nama_tipe = :nama WHERE id_tipe = :id')->execute(['nama' => $nama, 'id' => $id]);
                $message = 'Tipe sparepart berhasil diperbarui.';
            }
        }
        $pdo->commit();
        $_SESSION['flash_tipe_sparepart'] = $message;
        header('Location: ' . TIPE_URL, true, 303);
        exit;
    } catch (DomainException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
        http_response_code(422);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $duplicate = (string) $e->getCode() === '23505';
        $error = $duplicate ? 'Nama tipe sudah terdaftar.' : 'Gagal menyimpan data tipe. Silakan coba lagi.';
        if (!$duplicate) error_log('tipe_sparepart.php: ' . $e->getMessage());
        http_response_code($duplicate ? 422 : 500);
    }
}

$daftar = [];
$loadFailed = false;
try {
    $daftar = $pdo->query("
        SELECT t.id_tipe, t.nama_tipe,
               EXISTS (SELECT 1 FROM public.sparepart s WHERE s.id_tipe = t.id_tipe) AS digunakan
        FROM public.tipe_sparepart t
        ORDER BY t.nama_tipe ASC, t.id_tipe ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('tipe_sparepart.php (list): ' . $e->getMessage());
    $error = 'Gagal mengambil data tipe sparepart. Silakan coba lagi.';
    $loadFailed = true;
    http_response_code(503);
}

$page_title = 'Tipe Sparepart';
$active_menu = 'tipe_sparepart';
$search_placeholder = 'Cari nama tipe sparepart...';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
    <div class="flex flex-wrap items-center gap-2">
        <span class="shrink-0 px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold shadow-xs whitespace-nowrap">Semua <?= count($daftar) ?></span>
    </div>
    <?php if (!$loadFailed): ?>
        <button type="button" id="btnTambahTipe" class="inline-flex items-center justify-center gap-1.5 w-full sm:w-auto sm:px-10 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold transition-all whitespace-nowrap cursor-pointer">
            <span class="text-sm font-bold">+</span><span>Tipe Baru</span>
        </button>
    <?php endif; ?>
</div>

<?php if ($flash): ?>
    <p role="status" class="mb-5 rounded-2xl p-4 bg-success-light text-success-dark text-sm font-medium"><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($error): ?>
    <p role="alert" class="mb-5 rounded-2xl p-4 bg-danger-light text-danger-dark text-sm font-medium"><?= e($error) ?></p>
<?php endif; ?>

<div class="bg-white-light rounded-2xl p-4 sm:p-6 lg:p-8 border border-gray-200">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-5">
        <h2 class="text-lg font-bold text-blue-darker tracking-tight">Daftar Tipe Sparepart</h2>
        <span id="jumlahTipe" class="text-sm text-white-dark-hover font-medium"><?= count($daftar) ?> tipe</span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full whitespace-nowrap text-left border-collapse text-sm">
            <thead>
                <tr class="border-b border-white-hover text-white-darker font-bold text-[13px] tracking-wider">
                    <th scope="col" class="py-4 px-5">No.</th>
                    <th scope="col" class="py-4 px-5">Nama Tipe</th>
                    <th scope="col" class="py-4 px-5 text-center">Status</th>
                    <th scope="col" class="py-4 px-5 text-center">Aksi</th>
                </tr>
            </thead>
            <tbody id="tableBodyTipe" class="divide-y divide-white-hover text-white-darker font-medium">
                <?php foreach ($daftar as $index => $item):
                    $dipakai = in_array($item['digunakan'], [true, 1, '1', 't', 'true'], true);
                ?>
                    <tr class="hover:bg-warning-light/40 transition-colors row-tipe" data-id="<?= (int) $item['id_tipe'] ?>" data-nama="<?= e($item['nama_tipe']) ?>">
                        <td class="py-4 px-5 nomor-tipe"><?= $index + 1 ?></td>
                        <td class="py-4 px-5 font-semibold text-blue-darker" style="white-space:normal;overflow-wrap:anywhere"><?= e($item['nama_tipe']) ?></td>
                        <td class="py-4 px-5 text-center text-xs text-white-dark-hover">
                            <?= $dipakai ? 'Masih digunakan' : 'Belum digunakan' ?>
                        </td>
                        <td class="py-4 px-5 text-center">
                            <div class="inline-flex items-center gap-2">
                                <button type="button" data-aksi="edit" class="px-3.5 py-2 rounded-full border border-tosca-darker text-tosca-darker hover:bg-tosca-darker hover:text-white-light text-xs font-semibold transition cursor-pointer">Edit</button>
                                <button type="button" data-aksi="hapus" <?= $dipakai ? 'disabled title="Tipe masih digunakan oleh sparepart" style="opacity:.45;cursor:not-allowed"' : '' ?> class="px-3.5 py-2 rounded-full border border-danger text-danger hover:bg-danger hover:text-white-light text-xs font-semibold transition cursor-pointer">Hapus</button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr id="emptyTipeRow" style="<?= count($daftar) ? 'display:none;' : '' ?>">
                    <td colspan="4" class="py-10 text-center text-sm text-white-dark-hover"><?= $loadFailed ? 'Data tidak dapat dimuat.' : 'Belum ada tipe sparepart yang sesuai.' ?></td>
                </tr>
            </tbody>
        </table>
    </div>
    <div class="mt-6 pt-4 border-t border-white-hover flex flex-col sm:flex-row items-center justify-between gap-3">
        <p id="infoTipe" class="text-xs text-white-dark-hover font-medium"></p>
        <div id="pagerTipe" class="flex items-center gap-1.5 flex-wrap"></div>
    </div>
</div>

<?php if (!$loadFailed): ?>
<!-- Satu modal untuk tambah dan edit; tidak ada halaman detail. -->
<dialog id="modalFormTipe" aria-labelledby="judulFormTipe" class="bg-white-light w-full max-w-md rounded-3xl p-6 sm:p-7 shadow-2xl border border-gray-200" style="margin:auto;width:calc(100% - 2rem);max-height:90vh;overflow:auto;">
    <div class="flex items-center justify-between mb-5">
        <h3 id="judulFormTipe" class="text-xl font-bold text-blue-darker">Tambah Tipe Sparepart</h3>
        <button type="button" data-close-tipe aria-label="Tutup" class="text-white-dark-hover hover:text-blue-darker text-xl font-bold cursor-pointer">×</button>
    </div>
    <p id="errorFormTipe" role="alert" class="mb-5 rounded-2xl p-4 bg-danger-light text-danger-dark text-sm" hidden></p>
    <form action="<?= TIPE_URL ?>" method="POST" class="space-y-4">
        <?= csrf_field() ?>
        <input type="hidden" name="aksi" id="aksiFormTipe" value="tambah">
        <input type="hidden" name="id_tipe" id="idFormTipe" value="">
        <div>
            <label for="namaFormTipe" class="block text-sm font-bold text-blue-darker mb-1.5">Nama Tipe</label>
            <input type="text" name="nama_tipe" id="namaFormTipe" required maxlength="100" placeholder="Contoh: SSD, USB Type-C, M.2"
                   class="w-full px-4 py-3 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
            <p class="mt-2 text-xs text-white-dark-hover">Gunakan huruf, angka, spasi, titik, dan tanda hubung.</p>
        </div>
        <div class="pt-3 flex items-center justify-end gap-3">
            <button type="button" data-close-tipe class="w-full rounded-full border border-gray-300 py-3 text-sm font-semibold text-blue-darker hover:bg-gray-50 transition cursor-pointer">Batal</button>
            <button type="submit" id="simpanFormTipe" class="w-full rounded-full bg-orange hover:bg-orange-hover py-3 text-sm font-semibold text-white-light transition cursor-pointer">Simpan Tipe</button>
        </div>
    </form>
</dialog>
<dialog id="modalHapusTipe" aria-labelledby="judulHapusTipe" class="bg-white-light w-full max-w-sm rounded-3xl p-6 shadow-2xl border border-gray-200" style="margin:auto;width:calc(100% - 2rem);max-height:90vh;overflow:auto;">
    <div class="w-16 h-16 rounded-full bg-danger/10 text-danger-dark-hover mx-auto flex items-center justify-center mb-5">
        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m4-3h6m-12 3h18M10 11v6m4-6v6"/></svg>
    </div>
    <h3 id="judulHapusTipe" class="text-xl font-semibold text-danger-dark-hover text-center mb-2">Hapus Tipe Sparepart?</h3>
    <p class="text-sm text-white-dark-active text-center mb-6" style="overflow-wrap:anywhere">Tipe <strong id="namaHapusTipe"></strong> akan dihapus permanen.</p>
    <form action="<?= TIPE_URL ?>" method="POST" class="flex flex-col-reverse sm:flex-row gap-3 justify-center">
        <?= csrf_field() ?>
        <input type="hidden" name="aksi" value="hapus">
        <input type="hidden" name="id_tipe" id="idHapusTipe" value="">
        <button type="button" data-close-tipe class="px-6 py-2.5 bg-white-light rounded-full border border-gray-300 text-blue-darker font-medium hover:bg-white-light-active transition w-full cursor-pointer">Batal</button>
        <button type="submit" class="px-6 py-2.5 rounded-full bg-danger hover:bg-danger-hover text-white-light font-medium transition w-full text-center cursor-pointer">Ya, Hapus</button>
    </form>
</dialog>
<style>
    #modalFormTipe::backdrop, #modalHapusTipe::backdrop { background:rgba(0,0,0,.4); backdrop-filter:blur(4px); }
</style>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const rows = [...document.querySelectorAll('#tableBodyTipe .row-tipe')];
    const search = document.getElementById('searchNotaInput');
    const pager = document.getElementById('pagerTipe');
    const info = document.getElementById('infoTipe');
    const empty = document.getElementById('emptyTipeRow');
    const count = document.getElementById('jumlahTipe');
    const perPage = 7;
    let page = 1;
    function render() {
        const q = (search?.value || '').trim().toLocaleLowerCase('id-ID');
        const matches = rows.filter(row => row.dataset.nama.toLocaleLowerCase('id-ID').includes(q));
        const pages = Math.max(1, Math.ceil(matches.length / perPage));
        page = Math.min(Math.max(1, page), pages);
        const start = (page - 1) * perPage;
        rows.forEach(row => row.style.display = 'none');
        matches.slice(start, start + perPage).forEach((row, index) => {
            row.style.display = '';
            row.querySelector('.nomor-tipe').textContent = start + index + 1;
        });
        count.textContent = `${matches.length} tipe`;
        empty.style.display = matches.length ? 'none' : '';
        info.textContent = `Menampilkan ${matches.length ? start + 1 : 0}–${Math.min(start + perPage, matches.length)} dari ${matches.length} tipe`;
        pager.replaceChildren();
        const add = (label, target, active = false, disabled = false) => {
            const btn = document.createElement('button');
            btn.type = 'button'; btn.textContent = label; btn.disabled = disabled;
            btn.className = active ? 'w-8 h-8 rounded-full bg-orange text-white-light font-bold text-xs flex items-center justify-center cursor-pointer shadow-xs' : 'w-8 h-8 rounded-full text-blue-darker hover:bg-white-hover font-medium text-xs flex items-center justify-center transition cursor-pointer';
            if (active) btn.setAttribute('aria-current', 'page');
            if (disabled) btn.style.opacity = '.45';
            btn.addEventListener('click', () => { page = target; render(); });
            pager.append(btn);
        };
        if (pages > 1) {
            add('‹', page - 1, false, page === 1);
            for (let i = Math.max(1, page - 2); i <= Math.min(pages, page + 2); i++) add(String(i), i, page === i);
            add('›', page + 1, false, page === pages);
        }
    }
    search?.addEventListener('input', () => { page = 1; render(); });
    render();

    const modal = document.getElementById('modalFormTipe');
    const hapus = document.getElementById('modalHapusTipe');
    if (!modal || !hapus) return;
    const nama = document.getElementById('namaFormTipe');
    const msg = document.getElementById('errorFormTipe');
    function bukaForm(aksi, id = '', nilai = '', error = '') {
        document.getElementById('aksiFormTipe').value = aksi;
        document.getElementById('idFormTipe').value = id;
        document.getElementById('judulFormTipe').textContent = aksi === 'edit' ? 'Edit Tipe Sparepart' : 'Tambah Tipe Sparepart';
        document.getElementById('simpanFormTipe').textContent = aksi === 'edit' ? 'Simpan Perubahan' : 'Simpan Tipe';
        nama.value = nilai;
        nama.setCustomValidity('');
        msg.textContent = error; msg.hidden = !error;
        modal.showModal(); nama.focus();
    }
    document.getElementById('btnTambahTipe').addEventListener('click', () => bukaForm('tambah'));
    document.getElementById('tableBodyTipe').addEventListener('click', event => {
        const btn = event.target.closest('button[data-aksi]');
        if (!btn || btn.disabled) return;
        const row = btn.closest('.row-tipe');
        if (btn.dataset.aksi === 'edit') bukaForm('edit', row.dataset.id, row.dataset.nama);
        else {
            document.getElementById('idHapusTipe').value = row.dataset.id;
            document.getElementById('namaHapusTipe').textContent = row.dataset.nama;
            hapus.showModal();
        }
    });
    document.querySelectorAll('[data-close-tipe]').forEach(btn => btn.addEventListener('click', () => btn.closest('dialog').close()));
    nama.addEventListener('input', () => nama.setCustomValidity(''));
    modal.querySelector('form').addEventListener('submit', event => {
        const value = nama.value.replace(/^ +| +$/g, '');
        if (!/^[\p{L}\p{N} .-]{1,100}$/u.test(value) || !/[\p{L}\p{N}]/u.test(value)) {
            event.preventDefault();
            nama.setCustomValidity('Gunakan huruf, angka, spasi, titik, dan tanda hubung saja.');
            nama.reportValidity();
        }
    });
    const old = <?= json_encode($old, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
    if (old) bukaForm(old.aksi, old.id, old.nama, <?= json_encode($error, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>);
});
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
