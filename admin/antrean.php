<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/antrean_rules.php';
if (strtolower((string) ($_SESSION['role'] ?? '')) !== 'admin') { http_response_code(403); exit('Akses ditolak.'); }

if (empty($_SESSION['csrf_hapus_antrean'])) $_SESSION['csrf_hapus_antrean'] = bin2hex(random_bytes(32));

$page_title = 'Antrean';
$active_menu = 'antrean';
$search_placeholder = 'Cari nota, pelanggan, atau perangkat...';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/helpers.php';

/**
 * Helper format tanggal singkat Indonesia (contoh: 29 Sep)
 */
function formatTanggalSingkat($datetime) {
    if (empty($datetime)) {
        return '-';
    }
    $timestamp = strtotime($datetime);
    if (!$timestamp) {
        return '-';
    }
    $bulan = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agt',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
    ];
    $tgl = date('j', $timestamp);
    $bln = $bulan[(int)date('n', $timestamp)] ?? '';
    return $tgl . ' ' . $bln;
}

/**
 * Helper badge warna status pengerjaan
 */
function getBadgeStatusClass($status) {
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
function normalizeFilterStatus($status) {
    $s = strtolower(trim(rtrim((string)$status, '.')));
    if ($s === 'proses servis') return 'dikerjakan';
    if ($s === 'sedang dicek') return 'diterima';
    return $s;
}

// ==============================================================================
// AMBIL DATA ANTREAN AKTIF DENGAN URUTAN PRIORITAS:
// 0 -> Selesai (belum Lunas atau belum Diambil)
// 1 -> Menunggu Persetujuan
// 2 -> Dikerjakan (Proses Servis / Dikerjakan)
// 3 -> Diterima (Sedang Dicek / Diterima)
// 4 -> Menunggu
// (Status Dibatalkan & Selesai+Lunas+Sudah Diambil otomatis masuk ke Riwayat)
// ==============================================================================
$daftar_antrean = [];
$filter = is_string($_GET['filter'] ?? null) ? $_GET['filter'] : 'all';
$filters = ['all','menunggu persetujuan','dikerjakan','diterima','menunggu','express','reguler'];
if (!in_array($filter,$filters,true)) $filter='all';
$cari = is_string($_GET['q'] ?? null) ? trim(substr($_GET['q'],0,100)) : '';
$page = max(1, (int)filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT));
$total_antrean=0; $total_filtered=0; $pages=1;


try {
    $sql = "
        SELECT 
            s.no_nota,
            s.jenis_barang,
            s.merek_dan_spesifikasi,
            s.tanggal_masuk,
            s.estimasi_pengambilan,
            s.status_pengerjaan,
            s.jenis_layanan, s.biaya_jasa,
            (SELECT COUNT(*) FROM detail_servis ds WHERE ds.no_nota=s.no_nota) AS jumlah_detail,
            (SELECT COUNT(*) FROM tracking_servis t WHERE t.no_nota=s.no_nota) AS jumlah_tracking,
            p.nama_pelanggan,
            k.nama_karyawan,
            COALESCE(v.status_pembayaran, 'Belum Dibayar') AS status_pembayaran,
            COALESCE(v.status_pengambilan, 'Belum Diambil') AS status_pengambilan
        FROM servis s
        LEFT JOIN pelanggan p ON s.id_pelanggan = p.id_pelanggan
        LEFT JOIN karyawan k ON s.id_karyawan = k.id_karyawan
        LEFT JOIN validasi v ON s.no_nota = v.no_nota
    ";
    $where = " WHERE s.status_pengerjaan IN ('Menunggu','Diterima','Menunggu Persetujuan','Dikerjakan') ";
    $from = substr($sql, strpos($sql, 'FROM servis s'));
    $total_antrean = (int)$pdo->query('SELECT COUNT(*) ' . $from . $where)->fetchColumn();
    $args=[];
    if ($filter !== 'all') {
        $where .= in_array($filter,['express','reguler'],true) ? ' AND LOWER(s.jenis_layanan) = :filter' : ' AND LOWER(s.status_pengerjaan) = :filter';
        $args['filter']=$filter;
    }
    if ($cari !== '') {
        $where .= " AND CONCAT_WS(' ',s.no_nota,p.nama_pelanggan,s.jenis_barang,s.merek_dan_spesifikasi,k.nama_karyawan) ILIKE :cari";
        $args['cari']='%'.$cari.'%';
    }
    $count=$pdo->prepare('SELECT COUNT(*) ' . $from . $where);
    $count->execute($args); $total_filtered=(int)$count->fetchColumn();
    $pages=max(1,(int)ceil($total_filtered/8)); $page=min($page,$pages);
    $sql .= $where . "
        ORDER BY 
            CASE 
                WHEN LOWER(TRIM(COALESCE(s.status_pengerjaan, ''))) = 'selesai' THEN 0
                WHEN LOWER(TRIM(COALESCE(s.status_pengerjaan, ''))) = 'menunggu persetujuan' THEN 1
                WHEN LOWER(TRIM(COALESCE(s.status_pengerjaan, ''))) IN ('dikerjakan', 'proses servis') THEN 2
                WHEN LOWER(TRIM(COALESCE(s.status_pengerjaan, ''))) IN ('diterima', 'sedang dicek') THEN 3
                ELSE 4
            END ASC,
            CASE 
                WHEN LOWER(TRIM(COALESCE(s.jenis_layanan, ''))) = 'express' THEN 0 
                ELSE 1 
            END ASC,
            s.tanggal_masuk ASC, s.no_nota ASC
    ";
    $stmt = $pdo->prepare($sql . " LIMIT 8 OFFSET :offset");
    foreach ($args as $key=>$value) $stmt->bindValue(':'.$key,$value,PDO::PARAM_STR);
    $stmt->bindValue(':offset',($page-1)*8,PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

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
            'boleh_hapus' => sipBolehHapus($row),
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
        <a href="tambah_antrean.php" class="inline-flex items-center justify-center gap-1.5 w-full sm:w-auto sm:px-12 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold transition-all whitespace-nowrap cursor-pointer">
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
          <span id="headerCountInfo" class="text-sm text-white-dark-hover font-medium"><?= count($daftar_antrean) ?> dari <?= $total_filtered ?> antrean</span>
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
                      <a href="edit_antrean.php?nota=<?= urlencode($item['nota']) ?>" class="px-3.5 py-2 rounded-full border border-tosca-darker text-tosca-darker hover:bg-tosca-darker hover:text-white-light text-xs font-semibold transition">
                        Edit
                      </a>
                      <a href="detail_antrean.php?nota=<?= urlencode($item['nota']) ?>" class="px-3.5 py-2 rounded-full bg-tosca-dark hover:bg-tosca-dark-hover text-white-light text-xs font-semibold transition">
                        Detail
                      </a>
                      <?php if ($item['boleh_hapus']): ?>
                      <button type="button"
                              onclick="bukaModalHapusAntrean(<?= htmlspecialchars(json_encode($item['nota']), ENT_QUOTES) ?>)"
                              class="px-3.5 py-2 rounded-full border border-danger text-danger hover:bg-danger hover:text-white-light text-xs font-semibold transition cursor-pointer">
                        Hapus
                      </button>
                      <?php endif; ?>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>

              <!-- Baris Kosong Jika Data Kosong / Filter Tidak Cocok -->
              <tr id="emptyFilterRow" style="<?= $total_filtered === 0 ? '' : 'display: none;' ?>">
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

      <!-- ==============================================================================
           MODAL POP-UP KONFIRMASI HAPUS (Posisi Presisi Tengah Layar)
           ============================================================================== -->
      <div id="modalHapusAntrean" onclick="if(event.target === this) tutupModalHapusAntrean()" style="display: none; position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; z-index: 99999; background-color: rgba(0, 0, 0, 0.4); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem;">
        <div class="bg-white-light w-full max-w-sm rounded-3xl p-6 text-center shadow-2xl border border-gray-200">
          <div class="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-danger-light mb-5">
            <svg class="h-8 w-8 text-danger" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
            </svg>
          </div>

          <h3 class="mb-2 text-xl font-bold text-blue-darker">Hapus Data?</h3>
          <p class="mb-7 text-sm text-white-dark-hover leading-relaxed">
            Data nota <span id="textNotaHapusAntrean" class="font-bold text-blue-darker"></span> akan dihapus permanen. Tindakan ini tidak bisa dibatalkan.
          </p>

          <form method="POST" action="hapus_antrean.php" class="flex items-center justify-center gap-3">
            <input type="hidden" name="nota" id="inputNotaHapusAntrean">
            <input type="hidden" name="csrf_hapus_antrean" value="<?= e($_SESSION['csrf_hapus_antrean']) ?>">
            <button type="button" onclick="tutupModalHapusAntrean()" class="w-full rounded-full border border-gray-300 py-3 text-sm font-semibold text-blue-darker hover:bg-gray-50 transition cursor-pointer">
              Batal
            </button>
            <button type="submit" id="btnConfirmHapusAntrean" class="w-full rounded-full bg-danger py-3 text-sm font-semibold text-white-light hover:bg-danger-dark transition cursor-pointer">
              Ya, Hapus
            </button>
          </form>
        </div>
      </div>

      <!-- JAVASCRIPT: Filter, Live Search, Pagination (8 Baris/Halaman) & Modal -->
      <script>
        document.addEventListener("DOMContentLoaded", function () {
          const filter = <?= json_encode($filter) ?>;
          const q = <?= json_encode($cari, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
          const page = <?= $page ?>, pages = <?= $pages ?>, total = <?= $total_filtered ?>;
          const search = document.querySelector('input[placeholder*="Cari"], header input[type="text"], header input[type="search"]');
          const go = (f, query, p=1, focus=false) => { const url=new URL(location.href); if(focus) url.searchParams.set("focus","1"); else url.searchParams.delete("focus"); url.searchParams.set('filter',f); url.searchParams.set('q',query); url.searchParams.set('page',p); location.href=url.toString(); };
          document.querySelectorAll('.filter-tab-btn').forEach(btn=>{
            btn.className = btn.dataset.filter===filter ? 'filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-tosca-dark text-white-light text-xs font-semibold shadow-xs transition cursor-pointer whitespace-nowrap' : 'filter-tab-btn shrink-0 px-6 py-2.5 rounded-full bg-white-light text-white-darker border border-gray-200 text-xs font-medium hover:bg-white-light-hover transition cursor-pointer whitespace-nowrap';
            btn.addEventListener('click',()=>go(btn.dataset.filter,search?.value.trim()??q));
          });
          if(search){ search.value=q; if(new URL(location.href).searchParams.get("focus")==="1"){search.focus();search.setSelectionRange(q.length,q.length);} let timer; search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>go(filter,search.value.trim(),1,true),400);}); search.closest('form')?.addEventListener('submit',e=>{e.preventDefault();clearTimeout(timer);go(filter,search.value.trim());}); }
          document.getElementById('paginationInfo').textContent=total?`Menampilkan ${(page-1)*8+1}-${Math.min(page*8,total)} dari ${total} antrean`:'Menampilkan 0 antrean';
          const nav=document.getElementById('paginationButtons');
          const add=(label,p,disabled=false,active=false)=>{const b=document.createElement('button');b.type='button';b.textContent=label;b.disabled=disabled;b.className=active?'w-9 h-9 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold shadow-xs transition cursor-pointer':'px-4 py-2 rounded-full bg-white-light text-white-darker border border-gray-200 hover:border-orange hover:text-orange text-xs font-medium transition cursor-pointer';if(disabled)b.classList.add('opacity-50','cursor-not-allowed');b.addEventListener('click',()=>go(filter,q,p));nav.appendChild(b);};
          if(pages>1){add('Sebelumnya',page-1,page===1);for(let i=Math.max(1,page-2);i<=Math.min(pages,page+2);i++)add(i,i,false,i===page);add('Selanjutnya',page+1,page===pages);}
        });

        function bukaModalHapusAntrean(nota) {
          document.getElementById('textNotaHapusAntrean').textContent = nota;
          document.getElementById('inputNotaHapusAntrean').value = nota;
          document.getElementById('modalHapusAntrean').style.display = 'flex';
        }

        function tutupModalHapusAntrean() {
          document.getElementById('modalHapusAntrean').style.display = 'none';
        }
      </script>

<?php
require_once __DIR__ . '/../includes/footer.php';
?>