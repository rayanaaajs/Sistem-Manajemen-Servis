<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'admin') {
  http_response_code(403);
  exit('Akses ditolak.');
}

$page_title = 'Antrean';
$active_menu = 'antrean';
$search_placeholder = 'Cari nota, pelanggan, atau perangkat...';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/helpers.php';

/**
 * Helper format tanggal singkat Indonesia (contoh: 29 Sep)
 */
function formatTanggalSingkat($datetime)
{
  if (empty($datetime)) {
    return '-';
  }
  $timestamp = strtotime($datetime);
  if (!$timestamp) {
    return '-';
  }
  $bulan = [
    1 => 'Jan',
    2 => 'Feb',
    3 => 'Mar',
    4 => 'Apr',
    5 => 'Mei',
    6 => 'Jun',
    7 => 'Jul',
    8 => 'Agt',
    9 => 'Sep',
    10 => 'Okt',
    11 => 'Nov',
    12 => 'Des'
  ];
  $tgl = date('j', $timestamp);
  $bln = $bulan[(int)date('n', $timestamp)] ?? '';
  return $tgl . ' ' . $bln;
}

/**
 * Helper badge warna status pengerjaan
 */
function getBadgeStatusClass($status)
{
  $s = strtolower(trim(preg_replace('/\s+/', ' ', (string)$status)));
  if ($s === 'selesai') {
    return 'bg-success-light text-success-dark';
  } elseif ($s === 'dikerjakan' || $s === 'proses servis') {
    return 'bg-lightblue-light text-lightblue-dark';
  } elseif ($s === 'diterima' || $s === 'sedang dicek') {
    return 'bg-warning-light text-warning-dark';
  } elseif (stripos($s, 'menunggu') !== false) {
    return 'bg-blue-light text-blue-hover';
  }
  return 'bg-white-hover text-white-darker';
}

/**
 * Normalisasi status untuk atribut data-status filter tab
 */
function normalizeFilterStatus($status)
{
  $s = strtolower(trim(rtrim((string)$status, '.')));
  if ($s === 'proses servis') return 'dikerjakan';
  if ($s === 'sedang dicek') return 'diterima';
  return $s;
}

// ==============================================================================
// AMBIL DATA ANTREAN AKTIF DENGAN PRIORITAS LAYANAN + FIFO:
// 1 -> Express, dari tanggal masuk paling awal
// 2 -> Reguler, dari tanggal masuk paling awal
// Nomor nota menjadi tie-breaker jika tanggal masuk sama.
// Status terminal masuk Finalisasi, lalu Riwayat setelah kewajiban selesai.
// ==============================================================================
$daftar_antrean = [];
$total_antrean = 0;

// Ambil seluruh antrean aktif satu kali; filter dan pagination di browser.
try {
  $sql = "
        SELECT s.no_nota, s.jenis_barang, s.merek_dan_spesifikasi,
               s.tanggal_masuk, s.estimasi_pengambilan, s.status_pengerjaan,
               s.jenis_layanan, s.nama_pelanggan, s.nama_karyawan
        FROM public.vw_ringkasan_servis s
    ";
  $sql .= " WHERE s.kategori_transaksi = 'Antrean'
        ORDER BY 
            CASE 
                WHEN LOWER(TRIM(COALESCE(s.jenis_layanan, ''))) = 'express' THEN 0 
                ELSE 1 
            END ASC,
            s.tanggal_masuk ASC, s.no_nota ASC
    ";
  $stmt = $pdo->query($sql);
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
  $total_antrean = count($rows);

  foreach ($rows as $row) {
    $status_raw = $row['status_pengerjaan'] ?? 'Menunggu';
    $status_tampil = function_exists('convertStatusAdmin')
      ? convertStatusAdmin($status_raw)
      : match (strtolower(trim($status_raw))) {
        'proses servis' => 'Dikerjakan',
        'sedang dicek'  => 'Diterima',
        default         => $status_raw,
      };
    $layanan_raw = $row['jenis_layanan'] ?? 'Reguler';

    $daftar_antrean[] = [
      'nota'      => $row['no_nota'],
      'pelanggan' => $row['nama_pelanggan'] ?? 'Pelanggan Umum',
      'perangkat' => $row['jenis_barang'] ?? '-',
      'merek' => $row['merek_dan_spesifikasi'] ?? '',
      'teknisi'   => $row['nama_karyawan'] ?? '-',
      'masuk'     => formatTanggalSingkat($row['tanggal_masuk']),
      'estimasi'  => formatTanggalSingkat($row['estimasi_pengambilan']),
      'status'    => $status_tampil,
      'layanan'   => $layanan_raw
    ];
  }
} catch (PDOException $e) {
  error_log("antrean.php: " . $e->getMessage());
  echo "<script>alert('Gagal mengambil data antrean.');</script>";
}


?>

<?php if (!empty($_SESSION['flash_antrean'])): ?>
  <div role="alert" class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium text-success-dark"><?= e($_SESSION['flash_antrean']['pesan'] ?? '') ?></div>
  <?php unset($_SESSION['flash_antrean']); ?>
<?php endif; ?>
<!-- FILTER STATUS & TOMBOL + ANTREAN BARU -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
  <!-- Kelompok Pill Filter Kategori -->
  <div class="flex flex-wrap items-center gap-2" id="filterStatusGroupAntrean">
    <button type="button" class="filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold shadow-xs transition cursor-pointer whitespace-nowrap" data-filter="all">
      Semua <?= $total_antrean ?>
    </button>
    <button type="button" class="filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="menunggu persetujuan">
      Menunggu Persetujuan
    </button>
    <button type="button" class="filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="dikerjakan">
      Dikerjakan
    </button>
    <button type="button" class="filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="diterima">
      Diterima
    </button>
    <button type="button" class="filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="menunggu">
      Menunggu
    </button>
    <button type="button" class="filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="express">
      Express
    </button>
    <button type="button" class="filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="reguler">
      Reguler
    </button>
  </div>

  <!-- Tombol + Antrean Baru (Orange) -->
  <a href="/admin/tambah-antrean" class="inline-flex items-center justify-center gap-1.5 w-full sm:w-auto sm:px-12 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold transition-all whitespace-nowrap cursor-pointer">
    <span class="text-sm font-bold">+</span>
    <span>Antrean Baru</span>
  </a>
</div>

<!-- ==============================================================================
           KARTU TABEL DAFTAR SERVIS SAAT INI
           ============================================================================== -->
<div class="bg-white-light rounded-2xl p-4 sm:p-6 lg:p-8 border border-gray-200">
  <!-- Header Tabel & Info Jumlah -->
  <div class="flex flex-wrap items-center justify-between gap-2 mb-5">
    <h2 class="text-lg font-bold text-blue-darker tracking-tight">Daftar Servis Saat Ini</h2>
    <span id="headerCountInfo" class="text-sm text-white-dark-hover font-medium"><?= count($daftar_antrean) ?> dari <?= $total_antrean ?> antrean</span>
  </div>

  <!-- Tabel Responsif -->
  <div class="overflow-x-auto">
    <table class="w-full min-w-160 whitespace-nowrap text-left border-collapse text-sm" id="tableAntrean">
      <thead>
        <tr class="border-b border-white-hover text-white-darker font-bold text-[13px] tracking-wider">
          <th class="py-4 px-5">Nota</th>
          <th class="py-4 px-5">Pelanggan</th>
          <th class="py-4 px-5">Perangkat</th>
          <th class="hidden lg:table-cell py-4 px-5">Teknisi</th>
          <th class="hidden lg:table-cell py-4 px-5">Masuk</th>
          <th class="hidden lg:table-cell py-4 px-5">Estimasi</th>
          <th class="py-4 px-5 text-center">Status</th>
          <th class="py-4 px-5 text-center">Layanan</th>
          <th class="py-4 px-5 text-center">Aksi</th>
        </tr>
      </thead>
      <tbody id="tableBodyAntrean" class="divide-y divide-white-hover text-white-darker font-medium">
        <?php foreach ($daftar_antrean as $item): ?>
          <?php
          $status_norm  = normalizeFilterStatus($item['status']);
          $layanan_norm = strtolower(trim($item['layanan']));
          $search_blob  = strtolower($item['nota'] . ' ' . $item['pelanggan'] . ' ' . $item['perangkat'] . ' ' . $item['merek'] . ' ' . $item['teknisi']);
          ?>
          <tr class="hover:bg-warning-light/40 transition-colors row-antrean"
            data-status="<?= e($status_norm) ?>"
            data-layanan="<?= e($layanan_norm) ?>"
            data-search="<?= e($search_blob) ?>">

            <!-- Nota -->
            <td class="py-4 px-5 font-semibold text-blue-darker"><?= e($item['nota']) ?></td>

            <!-- Pelanggan -->
            <td class="py-4 px-5 font-medium text-blue-darker"><?= e($item['pelanggan']) ?></td>

            <!-- Perangkat -->
            <td class="py-4 px-5"><?= e($item['perangkat']) ?></td>

            <!-- Teknisi -->
            <td class="hidden lg:table-cell py-4 px-5"><?= e($item['teknisi']) ?></td>

            <!-- Masuk -->
            <td class="hidden lg:table-cell py-4 px-5 text-white-dark-active"><?= e($item['masuk']) ?></td>

            <!-- Estimasi -->
            <td class="hidden lg:table-cell py-4 px-5 text-white-dark-active"><?= e($item['estimasi']) ?></td>

            <!-- Status -->
            <td class="py-4 px-5 text-center">
              <span style="display: inline-block; min-width: 7.5rem; padding: 0.5rem 1.1rem;"
                class="rounded-full text-xs font-semibold tracking-wide <?= getBadgeStatusClass($item['status']) ?>">
                <?= e($item['status']) ?>
              </span>
            </td>

            <!-- Layanan (Express / Reguler) -->
            <td class="py-4 px-5 text-center">
              <?php if ($layanan_norm === 'express'): ?>
                <span class="font-semibold text-danger-hover text-sm">Express</span>
              <?php else: ?>
                <span class="font-medium text-blue-darker text-sm">Reguler</span>
              <?php endif; ?>
            </td>

            <!-- Aksi -->
            <td class="py-4 px-5 text-center">
              <div class="inline-flex items-center gap-2">
                <a href="/admin/edit-antrean?nota=<?= urlencode($item['nota']) ?>" class="px-3.5 py-2 rounded-full border border-tosca-darker text-tosca-darker hover:bg-tosca-darker hover:text-white-light text-xs font-semibold transition">
                  Edit
                </a>
                <a href="/admin/detail-antrean?nota=<?= urlencode($item['nota']) ?>" class="px-3.5 py-2 rounded-full bg-tosca-dark hover:bg-tosca-dark-hover text-white-light text-xs font-semibold transition">
                  Detail
                </a>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>

        <!-- Baris Kosong Jika Data Kosong / Filter Tidak Cocok -->
        <tr id="emptyFilterRow" style="<?= $total_antrean === 0 ? '' : 'display: none;' ?>">
          <td colspan="9" class="py-10 text-center text-sm text-white-dark-hover">
            Belum ada data antrean servis yang sesuai.
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <!-- PAGINATION CONTROLS -->
  <div id="paginationContainer" class="mt-6 pt-4 border-t border-white-hover flex flex-col sm:flex-row items-center justify-between gap-3">
    <p id="paginationInfo" class="text-xs text-white-dark-hover font-medium"></p>
    <div id="paginationButtons" class="flex items-center gap-1.5 flex-wrap"></div>
  </div>
</div>

<!-- JAVASCRIPT: Filter, Live Search, Pagination (8 Baris/Halaman) -->
<script>
  document.addEventListener("DOMContentLoaded", function() {
    const PER_PAGE = 8;
    const rows = Array.from(document.querySelectorAll('#tableBodyAntrean .row-antrean'));
    const tabs = Array.from(document.querySelectorAll('#filterStatusGroupAntrean .filter-tab-btn'));
    const search = document.getElementById('searchNotaInput');
    const empty = document.getElementById('emptyFilterRow');
    const info = document.getElementById('paginationInfo');
    const headerCount = document.getElementById('headerCountInfo');
    const nav = document.getElementById('paginationButtons');
    const activeClass = 'filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold shadow-xs transition cursor-pointer whitespace-nowrap';
    const inactiveClass = 'filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap';

    // Tetap mendukung link lama yang memiliki parameter filter, q, dan page.
    const params = new URLSearchParams(location.search);
    let filter = tabs.some(btn => btn.dataset.filter === params.get('filter')) ? params.get('filter') : 'all';
    let query = (params.get('q') || '').trim();
    let page = Math.max(1, Number.parseInt(params.get('page'), 10) || 1);
    if (search) search.value = query;

    const add = (label, p, disabled = false, active = false) => {
      const b = document.createElement('button');
      b.type = 'button';
      b.textContent = label;
      b.disabled = disabled;
      b.className = active ? 'w-9 h-9 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold shadow-xs transition cursor-pointer' : 'px-4 py-2 rounded-full bg-white-light text-white-darker border border-gray-200 hover:border-orange hover:text-orange text-xs font-medium transition cursor-pointer';
      if (disabled) b.classList.add('opacity-50', 'cursor-not-allowed');
      if (active) b.setAttribute('aria-current', 'page');
      b.addEventListener('click', () => { page = p; render(); });
      nav.appendChild(b);
    };

    function render() {
      const keyword = query.toLocaleLowerCase('id-ID');
      const filtered = rows.filter(row => {
        const matchFilter = filter === 'all' ||
          (['express', 'reguler'].includes(filter) ? row.dataset.layanan === filter : row.dataset.status === filter);
        return matchFilter && (row.dataset.search || '').toLocaleLowerCase('id-ID').includes(keyword);
      });
      // Urutan SQL Express + FIFO dipertahankan; filter tidak mengurutkan ulang.
      const total = filtered.length;
      const pages = Math.max(1, Math.ceil(total / PER_PAGE));
      page = Math.min(Math.max(1, page), pages);
      const start = (page - 1) * PER_PAGE;
      const end = Math.min(start + PER_PAGE, total);
      const visible = new Set(filtered.slice(start, end));
      rows.forEach(row => { row.style.display = visible.has(row) ? '' : 'none'; });
      empty.style.display = total === 0 ? '' : 'none';
      headerCount.textContent = `${visible.size} dari ${total} antrean`;
      info.textContent = total ? `Menampilkan ${start + 1}-${end} dari ${total} antrean` : 'Menampilkan 0 antrean';
      tabs.forEach(btn => {
        const active = btn.dataset.filter === filter;
        btn.className = active ? activeClass : inactiveClass;
        btn.setAttribute('aria-pressed', String(active));
      });
      nav.replaceChildren();
      if (pages > 1) {
        add('Sebelumnya', page - 1, page === 1);
        for (let i = Math.max(1, page - 2); i <= Math.min(pages, page + 2); i++) add(i, i, false, i === page);
        add('Selanjutnya', page + 1, page === pages);
      }
    }

    tabs.forEach(btn => btn.addEventListener('click', () => {
      filter = btn.dataset.filter;
      page = 1;
      render();
    }));
    if (search) {
      const updateSearch = () => { query = search.value.trim(); page = 1; render(); };
      search.addEventListener('input', updateSearch);
      search.closest('form')?.addEventListener('submit', event => {
        event.preventDefault();
        updateSearch();
      });
    }
    render();
  });

</script>

<?php
require_once __DIR__ . '/../includes/footer.php';
?>