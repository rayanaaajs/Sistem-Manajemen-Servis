<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/antrean_rules.php';
require_once __DIR__ . '/../includes/helpers.php';

$role = strtolower((string) ($_SESSION['role'] ?? ''));
$idKaryawan = (int) ($_SESSION['user_id'] ?? 0);

if (!in_array($role, ['admin', 'teknisi'], true) || $idKaryawan <= 0) {
  http_response_code(403);
  exit('Akses ditolak.');
}

$isAdmin = $role === 'admin';

$page_title = 'Riwayat Servis';
$active_menu = 'riwayat';
$search_placeholder = 'Cari riwayat nota, pelanggan, atau perangkat...';

// ==============================================================================
// VALIDASI & FORMAT RENTANG TANGGAL (ACUAN: validasi.tanggal_diambil)
// ==============================================================================
$zona = new DateTimeZone('Asia/Jakarta');
$sekarang = new DateTimeImmutable('now', $zona);
$hariIni = $sekarang->setTime(0, 0);

$tanggalMulaiCustom = $hariIni->format('Y-m-d');
$tanggalAkhirCustom = $tanggalMulaiCustom;
$isCustomRange = false;
$errorRentang = '';
$awalSql = null;
$akhirSql = null;

$parseTanggal = static function ($nilai) use ($zona): ?DateTimeImmutable {
  if (!is_string($nilai) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $nilai)) {
    return null;
  }
  $tanggal = DateTimeImmutable::createFromFormat('!Y-m-d', $nilai, $zona);
  return $tanggal && $tanggal->format('Y-m-d') === $nilai ? $tanggal : null;
};

$formatTanggalChip = static function (DateTimeImmutable $tanggal, bool $tahun = true): string {
  $bulan = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  return $tanggal->format('j') . ' ' . $bulan[(int) $tanggal->format('n')]
    . ($tahun ? ' ' . $tanggal->format('Y') : '');
};

$formatRentangChip = static function (DateTimeImmutable $dari, DateTimeImmutable $ke, bool $tahun = true) use ($formatTanggalChip): string {
  if ($dari->format('Y-m-d') === $ke->format('Y-m-d')) {
    return $formatTanggalChip($dari, $tahun);
  }
  if ($dari->format('Y-m') === $ke->format('Y-m')) {
    return $dari->format('j') . '–' . $formatTanggalChip($ke, $tahun);
  }
  if ($dari->format('Y') === $ke->format('Y')) {
    return $formatTanggalChip($dari, false) . ' – ' . $formatTanggalChip($ke, $tahun);
  }
  return $formatTanggalChip($dari) . ' – ' . $formatTanggalChip($ke);
};

$rawStart = $_GET['start_date'] ?? null;
$rawEnd = $_GET['end_date'] ?? null;
$adaParamTanggal = (is_string($rawStart) && trim($rawStart) !== '') || (is_string($rawEnd) && trim($rawEnd) !== '');

$labelPeriode = 'Rentang Tanggal';
if ($adaParamTanggal) {
  $mulai = $parseTanggal(is_string($rawStart) ? trim($rawStart) : null);
  $sampai = $parseTanggal(is_string($rawEnd) ? trim($rawEnd) : null);

  if (!$mulai || !$sampai || $mulai > $sampai) {
    $errorRentang = 'Rentang tanggal tidak valid. Pilih tanggal mulai dan akhir yang sesuai.';
  } else {
    $isCustomRange = true;
    $tanggalMulaiCustom = $mulai->format('Y-m-d');
    $tanggalAkhirCustom = $sampai->format('Y-m-d');
    $awalSql = $mulai->format('Y-m-d 00:00:00');
    $akhirSql = $sampai->modify('+1 day')->format('Y-m-d 00:00:00');
    $labelPeriode = $formatRentangChip($mulai, $sampai);
  }
}

// Pertahankan state filter chip & pencarian saat form rentang tanggal di-submit
$allowedFilters = ['all', 'selesai', 'dibatalkan', 'express', 'reguler'];
$initialFilter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
if (!in_array($initialFilter, $allowedFilters, true)) {
  $initialFilter = 'all';
}
$initialSearch = substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
$currentPath = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');

require_once __DIR__ . '/../includes/header.php';

/**
 * Helper format tanggal singkat Indonesia (contoh: 29 Sep)
 */
function formatTanggalSingkatRiwayat($datetime)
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
    8 => 'Agu',
    9 => 'Sep',
    10 => 'Okt',
    11 => 'Nov',
    12 => 'Des'
  ];
  $tgl = date('j', $timestamp);
  $bln = $bulan[(int) date('n', $timestamp)] ?? '';
  $thn = date('Y', $timestamp);
  return $tgl . ' ' . $bln . ($thn !== date('Y') ? ' ' . $thn : '');
}

/**
 * Helper badge warna status riwayat
 */
function getBadgeStatusRiwayatClass($status)
{
  $s = strtolower(trim(preg_replace('/\s+/', ' ', (string) $status)));
  if ($s === 'selesai') {
    return 'bg-success-light text-success-dark';
  } elseif ($s === 'dibatalkan') {
    return 'bg-danger-light text-danger-dark';
  }
  return 'bg-white-hover text-white-darker';
}

// ==============================================================================
// AMBIL DATA RIWAYAT SERVIS:
// - Status Selesai + Lunas + Sudah Diambil
// - Status Dibatalkan + Sudah Diambil
// - Filter rentang tanggal mengacu pada public.validasi (kolom tanggal_diambil)
// ==============================================================================
$daftar_riwayat = [];
$errorQuery = '';

try {
  $sql = "
    SELECT s.no_nota, s.jenis_barang, s.merek_dan_spesifikasi,
           s.tanggal_masuk, s.status_pengerjaan,
           s.jenis_layanan, s.nama_pelanggan, s.nama_karyawan,
           s.status_pembayaran, s.status_pengambilan,
           v.tanggal_diambil
    FROM public.vw_ringkasan_servis s
    LEFT JOIN public.validasi v ON v.no_nota = s.no_nota
  ";

  if ($isAdmin) {
    // Riwayat admin berdasarkan penyelesaian transaksi servis.
    $sql .= " WHERE s.kategori_transaksi = 'Riwayat'";
  } else {
    // Riwayat teknisi berdasarkan status akhir pengerjaan.
    $sql .= "
      WHERE s.id_karyawan = :karyawan
      AND s.status_pengerjaan IN ('Selesai', 'Dibatalkan')
    ";
  }

  if ($isCustomRange && $awalSql !== null && $akhirSql !== null) {
    $sql .= " AND v.tanggal_diambil >= :awal AND v.tanggal_diambil < :akhir";
  }

  $sql .= " ORDER BY v.tanggal_diambil DESC NULLS LAST, s.no_nota DESC";

  $stmt = $pdo->prepare($sql);

  if (!$isAdmin) {
    $stmt->bindValue(':karyawan', $idKaryawan, PDO::PARAM_INT);
  }
  if ($isCustomRange && $awalSql !== null && $akhirSql !== null) {
    $stmt->bindValue(':awal', $awalSql, PDO::PARAM_STR);
    $stmt->bindValue(':akhir', $akhirSql, PDO::PARAM_STR);
  }

  $stmt->execute();
  $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

  foreach ($rows as $row) {
    $statusRaw = $row['status_pengerjaan'] ?? 'Selesai';

    $statusTampil = function_exists('convertStatusAdmin')
      ? convertStatusAdmin($statusRaw)
      : $statusRaw;

    $daftar_riwayat[] = [
      'nota'      => $row['no_nota'],
      'pelanggan' => $row['nama_pelanggan'] ?? 'Pelanggan Umum',
      'perangkat' => $row['jenis_barang'] ?? '-',
      'teknisi'   => $row['nama_karyawan'] ?? '-',
      'masuk'     => formatTanggalSingkatRiwayat($row['tanggal_masuk']),
      'diambil'   => formatTanggalSingkatRiwayat($row['tanggal_diambil']),
      'status'    => $statusTampil,
      'layanan'   => $row['jenis_layanan'] ?? 'Reguler'
    ];
  }
} catch (PDOException $e) {
  error_log('riwayat.php: ' . $e->getMessage());
  $errorQuery = 'Gagal mengambil data riwayat.';
}

$total_riwayat = count($daftar_riwayat);
?>

<style>
  #filterRiwayatGroup {
    position: relative;
  }

  #customRangeWrap {
    position: relative;
  }

  #formRentangCustom {
    position: absolute;
    top: calc(100% + 8px);
    right: 0;
    width: 18rem;
    max-width: calc(100vw - 3rem);
    z-index: 30;
  }

  #formRentangCustom[hidden] {
    display: none;
  }

  @media (max-width: 639px) {
    #customRangeWrap {
      position: static;
    }

    #formRentangCustom {
      left: 0;
      right: auto;
      max-width: 100%;
    }
  }
</style>

<?php if ($errorQuery !== ''): ?>
  <div role="alert" class="mb-5 rounded-2xl border border-danger bg-danger-light px-5 py-4 text-sm font-medium text-danger-dark">
    <?= e($errorQuery) ?>
  </div>
<?php endif; ?>

<?php if ($errorRentang !== ''): ?>
  <p role="alert" class="mb-4 text-sm text-danger-dark"><?= e($errorRentang) ?></p>
<?php endif; ?>

<!-- FILTER STATUS & RENTANG TANGGAL RIWAYAT -->
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 mb-5">
  <div class="flex flex-wrap items-center gap-2" id="filterRiwayatGroup">
    <button type="button" class="filter-riwayat-btn shrink-0 px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold shadow-xs transition cursor-pointer whitespace-nowrap" data-filter="all">
      Semua <?= $total_riwayat ?>
    </button>
    <button type="button" class="filter-riwayat-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="selesai">
      Selesai
    </button>
    <button type="button" class="filter-riwayat-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="dibatalkan">
      Dibatalkan
    </button>
    <button type="button" class="filter-riwayat-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="express">
      Express
    </button>
    <button type="button" class="filter-riwayat-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap" data-filter="reguler">
      Reguler
    </button>

    <!-- CHIP RANGE TANGGAL (STYLE MENGIKUTI DASHBOARD) -->
    <div id="customRangeWrap">
      <button
        type="button"
        id="btnRentangCustom"
        aria-controls="formRentangCustom"
        aria-expanded="false"
        class="shrink-0 px-6 py-2.5 rounded-full <?= $isCustomRange ? 'bg-tosca-active text-white-light font-semibold' : 'bg-white-light text-gray-600 border border-gray-200 font-medium hover:bg-gray-50' ?> text-xs transition cursor-pointer whitespace-nowrap">
        <span class="inline-flex items-center gap-2">
          <span><?= e($labelPeriode) ?></span>
          <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <rect x="3" y="5" width="18" height="16" rx="2" />
            <path d="M16 3v4M8 3v4M3 10h18" />
          </svg>
        </span>
      </button>

      <form method="GET" action="<?= e($currentPath) ?>" id="formRentangCustom" hidden class="rounded-2xl border border-gray-200 bg-white-light p-4 shadow-lg space-y-3">
        <input type="hidden" name="filter" id="hiddenFilterInput" value="<?= e($initialFilter) ?>">
        <input type="hidden" name="q" id="hiddenSearchInput" value="<?= e($initialSearch) ?>">

        <label class="block text-xs font-medium text-blue-darker">Dari tanggal
          <input type="date" name="start_date" required value="<?= e($tanggalMulaiCustom) ?>" class="block w-full mt-1 rounded-xl border border-gray-200 bg-white-light-hover px-3 py-2 text-xs text-blue-darker">
        </label>
        <label class="block text-xs font-medium text-blue-darker">Sampai tanggal
          <input type="date" name="end_date" required value="<?= e($tanggalAkhirCustom) ?>" class="block w-full mt-1 rounded-xl border border-gray-200 bg-white-light-hover px-3 py-2 text-xs text-blue-darker">
        </label>

        <div class="flex items-center gap-2 pt-1">
          <?php if ($isCustomRange): ?>
            <?php
            $resetParams = [];
            if ($initialFilter !== 'all') {
              $resetParams['filter'] = $initialFilter;
            }
            if ($initialSearch !== '') {
              $resetParams['q'] = $initialSearch;
            }
            $urlResetRange = $currentPath . (!empty($resetParams) ? '?' . http_build_query($resetParams) : '');
            ?>
            <a href="<?= e($urlResetRange) ?>" class="w-1/2 text-center px-4 py-2.5 rounded-full border border-gray-200 bg-white-light text-gray-600 hover:bg-gray-50 text-xs font-medium transition">
              Reset
            </a>
            <button type="submit" class="w-1/2 px-4 py-2.5 rounded-full bg-tosca-active text-white-light text-xs font-semibold transition cursor-pointer">
              Terapkan
            </button>
          <?php else: ?>
            <button type="submit" class="w-full px-5 py-2.5 rounded-full bg-tosca-active text-white-light text-xs font-semibold transition cursor-pointer">
              Terapkan
            </button>
          <?php endif; ?>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- ==============================================================================
     KARTU TABEL RIWAYAT SERVIS
     ============================================================================== -->
<div class="bg-white-light rounded-2xl p-4 sm:p-6 lg:p-8 border border-gray-200">
  <!-- Header Tabel & Info Jumlah -->
  <div class="flex flex-wrap items-center justify-between gap-2 mb-5">
    <div class="flex flex-wrap items-center gap-2">
      <h2 class="text-lg font-bold text-blue-darker tracking-tight">Riwayat Servis Selesai</h2>
      <?php if ($isCustomRange): ?>
        <span class="rounded-full bg-white-hover px-3 py-1 text-xs font-medium text-blue-darker">
          Periode: <?= e($labelPeriode) ?>
        </span>
      <?php endif; ?>
    </div>
    <span id="headerCountRiwayat" class="text-sm text-white-dark-hover font-medium"><?= $total_riwayat ?> riwayat</span>
  </div>

  <!-- Tabel Responsif -->
  <div class="overflow-x-auto">
    <table class="w-full min-w-160 whitespace-nowrap text-left border-collapse text-sm" id="tableRiwayat">
      <thead>
        <tr class="border-b border-white-hover text-white-darker font-bold text-[13px] tracking-wider">
          <th class="py-4 px-5">Nota</th>
          <th class="py-4 px-5">Pelanggan</th>
          <th class="py-4 px-5">Perangkat</th>
          <th class="hidden lg:table-cell py-4 px-5">Teknisi</th>
          <th class="hidden lg:table-cell py-4 px-5">Masuk</th>
          <th class="hidden lg:table-cell py-4 px-5">Diambil</th>
          <th class="py-4 px-5 text-center">Status</th>
          <th class="py-4 px-5 text-center">Layanan</th>
          <th class="py-4 px-5 text-center">Aksi</th>
        </tr>
      </thead>
      <tbody id="tableBodyRiwayat" class="divide-y divide-white-hover text-white-darker font-medium">
        <?php foreach ($daftar_riwayat as $item): ?>
          <?php
          $status_norm  = strtolower(trim(rtrim((string) $item['status'], '.')));
          $layanan_norm = strtolower(trim($item['layanan']));
          $search_blob  = strtolower($item['nota'] . ' ' . $item['pelanggan'] . ' ' . $item['perangkat'] . ' ' . $item['teknisi']);
          ?>
          <tr class="hover:bg-warning-light/40 transition-colors row-riwayat"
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

            <!-- Diambil -->
            <td class="hidden lg:table-cell py-4 px-5 text-white-dark-active"><?= e($item['diambil']) ?></td>

            <!-- Status -->
            <td class="py-4 px-5 text-center">
              <span style="display: inline-block; min-width: 7.5rem; padding: 0.5rem 1.1rem;"
                class="rounded-full text-xs font-semibold tracking-wide <?= getBadgeStatusRiwayatClass($item['status']) ?>">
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
              <?php
              $urlDetail = $isAdmin
                ? '/admin/detail-antrean'
                : '/teknisi/detail-servis';
              $urlDetail .= '?nota=' . rawurlencode($item['nota'])
                . '&from=riwayat';
              ?>
              <div class="inline-flex items-center gap-2">
                <a href="<?= e($urlDetail) ?>"
                  class="px-3.5 py-2 rounded-full bg-tosca-dark hover:bg-tosca-dark-hover text-white-light text-xs font-semibold transition">
                  Detail
                </a>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>

        <!-- Baris Kosong Jika Data Kosong / Filter Tidak Cocok -->
        <tr id="emptyRiwayatRow" style="<?= $total_riwayat === 0 ? '' : 'display: none;' ?>">
          <td colspan="9" id="emptyRiwayatText" class="py-10 text-center text-sm text-white-dark-hover">
            <?= $isCustomRange
              ? 'Tidak ada riwayat servis pada rentang tanggal yang dipilih.'
              : 'Belum ada riwayat servis yang selesai dan diambil.' ?>
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <!-- PAGINATION CONTROLS -->
  <div id="paginationRiwayatContainer" class="mt-6 pt-4 border-t border-white-hover flex flex-col sm:flex-row items-center justify-between gap-3">
    <p id="paginationRiwayatInfo" class="text-xs text-white-dark-hover font-medium"></p>
    <div id="paginationRiwayatButtons" class="flex items-center gap-1.5 flex-wrap"></div>
  </div>
</div>

<!-- JAVASCRIPT: Filter Chip, Custom Date Range Popover, Live Search & Pagination (8 Baris/Halaman) -->
<script>
  document.addEventListener("DOMContentLoaded", function() {
    const filterButtons = document.querySelectorAll(".filter-riwayat-btn");
    const allRows = Array.from(document.querySelectorAll(".row-riwayat"));
    const emptyRow = document.getElementById("emptyRiwayatRow");
    const emptyText = document.getElementById("emptyRiwayatText");
    const headerCountInfo = document.getElementById("headerCountRiwayat");
    const paginationInfo = document.getElementById("paginationRiwayatInfo");
    const paginationButtons = document.getElementById("paginationRiwayatButtons");
    const searchInput = document.getElementById("searchNotaInput");
    const hiddenFilterInput = document.getElementById("hiddenFilterInput");
    const hiddenSearchInput = document.getElementById("hiddenSearchInput");

    const isCustomRange = <?= json_encode($isCustomRange) ?>;
    const rowsPerPage = 8;
    let currentPage = 1;
    let currentFilter = <?= json_encode($initialFilter, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let currentSearch = <?= json_encode(mb_strtolower($initialSearch, 'UTF-8'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    const activeChipClass = "filter-riwayat-btn shrink-0 px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold shadow-xs transition cursor-pointer whitespace-nowrap";
    const inactiveChipClass = "filter-riwayat-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap";

    // Sinkronkan tampilan awal tombol filter & input pencarian
    filterButtons.forEach(btn => {
      btn.className = btn.getAttribute("data-filter") === currentFilter ? activeChipClass : inactiveChipClass;
    });

    if (searchInput && currentSearch !== "") {
      searchInput.value = <?= json_encode($initialSearch, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    }

    // =========================================================================
    // INTERAKSI POPOVER RENTANG TANGGAL (SAMA SEPERTI DASHBOARD)
    // =========================================================================
    const chipCustom = document.getElementById("btnRentangCustom");
    const formCustom = document.getElementById("formRentangCustom");

    if (chipCustom && formCustom) {
      const sesuaikanPosisiPopover = () => {
        formCustom.style.left = "";
        formCustom.style.right = "";
        const rect = formCustom.getBoundingClientRect();
        if (rect.left < 12) {
          formCustom.style.left = "0";
          formCustom.style.right = "auto";
        } else if (rect.right > window.innerWidth - 12) {
          formCustom.style.right = "0";
          formCustom.style.left = "auto";
        }
      };

      const tutupCustom = (fokus = false) => {
        formCustom.hidden = true;
        chipCustom.setAttribute("aria-expanded", "false");
        if (fokus) chipCustom.focus();
      };

      chipCustom.addEventListener("click", () => {
        formCustom.hidden = !formCustom.hidden;
        chipCustom.setAttribute("aria-expanded", String(!formCustom.hidden));
        if (!formCustom.hidden) {
          sesuaikanPosisiPopover();
          formCustom.querySelector('[name="start_date"]')?.focus();
        }
      });

      document.addEventListener("click", event => {
        if (!formCustom.hidden && !event.target.closest("#customRangeWrap")) {
          tutupCustom();
        }
      });

      document.addEventListener("keydown", event => {
        if (event.key === "Escape" && !formCustom.hidden) {
          tutupCustom(true);
        }
      });

      window.addEventListener("resize", () => {
        if (!formCustom.hidden) sesuaikanPosisiPopover();
      });

      const mulai = formCustom.elements.start_date;
      const sampai = formCustom.elements.end_date;
      const validasiTanggal = () => {
        sampai.min = mulai.value;
        sampai.setCustomValidity(
          mulai.value && sampai.value && sampai.value < mulai.value ?
          "Tanggal akhir tidak boleh lebih awal dari tanggal mulai." :
          ""
        );
      };
      mulai.addEventListener("input", validasiTanggal);
      sampai.addEventListener("input", validasiTanggal);
      validasiTanggal();

      formCustom.addEventListener("submit", () => {
        if (hiddenFilterInput) hiddenFilterInput.value = currentFilter;
        if (hiddenSearchInput) hiddenSearchInput.value = searchInput ? searchInput.value.trim() : currentSearch;
      });
    }

    // =========================================================================
    // FILTER STATUS, LAYANAN, SEARCH & PAGINATION
    // =========================================================================
    function getFilteredRows() {
      return allRows.filter(row => {
        const status = row.getAttribute("data-status") || "";
        const layanan = row.getAttribute("data-layanan") || "";
        const searchText = row.getAttribute("data-search") || "";

        const matchFilter = currentFilter === "all" ||
          status === currentFilter ||
          layanan === currentFilter;
        const matchSearch = currentSearch === "" || searchText.includes(currentSearch);

        return matchFilter && matchSearch;
      });
    }

    function renderTable() {
      const filteredRows = getFilteredRows();
      const totalItems = filteredRows.length;
      const totalPages = Math.ceil(totalItems / rowsPerPage) || 1;

      if (currentPage > totalPages) {
        currentPage = totalPages;
      }

      const startIndex = (currentPage - 1) * rowsPerPage;
      const endIndex = startIndex + rowsPerPage;

      allRows.forEach(row => {
        row.style.display = "none";
      });

      const visibleRows = filteredRows.slice(startIndex, endIndex);
      visibleRows.forEach(row => {
        row.style.display = "";
      });

      if (emptyRow) {
        emptyRow.style.display = totalItems === 0 ? "" : "none";
      }

      if (emptyText && totalItems === 0) {
        if (allRows.length === 0 && !isCustomRange) {
          emptyText.textContent = "Belum ada riwayat servis yang selesai dan diambil.";
        } else {
          emptyText.textContent = "Tidak ada riwayat servis yang sesuai dengan filter.";
        }
      }

      if (headerCountInfo) {
        headerCountInfo.textContent = `${visibleRows.length} dari ${totalItems} riwayat`;
      }

      if (paginationInfo) {
        if (totalItems === 0) {
          paginationInfo.textContent = "Menampilkan 0 riwayat";
        } else {
          const showStart = startIndex + 1;
          const showEnd = Math.min(endIndex, totalItems);
          paginationInfo.textContent = `Menampilkan ${showStart}-${showEnd} dari ${totalItems} riwayat`;
        }
      }

      if (paginationButtons) {
        paginationButtons.innerHTML = "";

        if (totalPages > 1) {
          const prevBtn = document.createElement("button");
          prevBtn.type = "button";
          prevBtn.textContent = "Sebelumnya";
          prevBtn.disabled = currentPage === 1;
          prevBtn.className = currentPage === 1 ?
            "px-4 py-2 rounded-full bg-white-light text-white-dark border border-gray-200 text-xs font-medium opacity-50 cursor-not-allowed" :
            "px-4 py-2 rounded-full bg-white-light text-white-darker border border-gray-200 hover:border-orange hover:text-orange text-xs font-medium transition cursor-pointer";
          prevBtn.addEventListener("click", () => {
            if (currentPage > 1) {
              currentPage--;
              renderTable();
            }
          });
          paginationButtons.appendChild(prevBtn);

          for (let i = 1; i <= totalPages; i++) {
            const pageBtn = document.createElement("button");
            pageBtn.type = "button";
            pageBtn.textContent = i;
            pageBtn.className = i === currentPage ?
              "w-9 h-9 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold shadow-xs transition cursor-pointer" :
              "w-9 h-9 rounded-full bg-white-light text-white-darker border border-gray-200 hover:border-orange hover:text-orange text-xs font-medium transition cursor-pointer";
            pageBtn.addEventListener("click", () => {
              currentPage = i;
              renderTable();
            });
            paginationButtons.appendChild(pageBtn);
          }

          const nextBtn = document.createElement("button");
          nextBtn.type = "button";
          nextBtn.textContent = "Selanjutnya";
          nextBtn.disabled = currentPage === totalPages;
          nextBtn.className = currentPage === totalPages ?
            "px-4 py-2 rounded-full bg-white-light text-white-dark border border-gray-200 text-xs font-medium opacity-50 cursor-not-allowed" :
            "px-4 py-2 rounded-full bg-white-light text-white-darker border border-gray-200 hover:border-orange hover:text-orange text-xs font-medium transition cursor-pointer";
          nextBtn.addEventListener("click", () => {
            if (currentPage < totalPages) {
              currentPage++;
              renderTable();
            }
          });
          paginationButtons.appendChild(nextBtn);
        }
      }
    }

    if (searchInput) {
      const parentForm = searchInput.closest("form");
      if (parentForm) {
        parentForm.addEventListener("submit", function(e) {
          e.preventDefault();
        });
      }

      searchInput.addEventListener("input", function() {
        currentSearch = this.value.toLowerCase().trim();
        if (hiddenSearchInput) hiddenSearchInput.value = this.value.trim();
        currentPage = 1;
        renderTable();
      });
    }

    filterButtons.forEach(btn => {
      btn.addEventListener("click", function() {
        filterButtons.forEach(b => {
          b.className = inactiveChipClass;
        });
        this.className = activeChipClass;

        currentFilter = this.getAttribute("data-filter");
        if (hiddenFilterInput) hiddenFilterInput.value = currentFilter;
        currentPage = 1;
        renderTable();
      });
    });

    renderTable();
  });
</script>

<?php
require_once __DIR__ . '/../includes/footer.php';
?>