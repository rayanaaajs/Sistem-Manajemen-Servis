<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/koneksi.php';

$page_title = 'Edit Karyawan';
$active_menu = 'karyawan';

require_once __DIR__ . '/../includes/master_rules.php';
masterAdmin();
$formError=''; $oldInput=[];
try { $id_karyawan=masterId($_GET['id'] ?? $_POST['id'] ?? null); }
catch (DomainException $e) { masterRedirect($e->getMessage(),'/admin/karyawan'); }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    masterVerify();
    try {
        foreach (['nama','username','email','status_karyawan'] as $key) $oldInput[$key]=masterPost($key);
        $nama=$oldInput['nama']; $username=$oldInput['username']; $email=$oldInput['email'];
        $pdo->beginTransaction(); sipLock($pdo);
        $stmt=$pdo->prepare('SELECT * FROM karyawan WHERE id_karyawan=:id FOR UPDATE');
        $stmt->execute(['id'=>$id_karyawan]); $current=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$current) throw new DomainException('Karyawan tidak ditemukan.');
        $status=masterPost('status_karyawan',(string)($current['status'] ?? 'Aktif'));
        if (!in_array($status,['Aktif','Nonaktif'],true)) throw new DomainException('Status tidak valid.');
        if ($status==='Nonaktif' && strtolower($current['peran'])==='admin') throw new DomainException('Akun Admin tidak dapat dinonaktifkan.');
        if ($status==='Nonaktif' && masterUnitAktif($pdo,$id_karyawan)>0) throw new DomainException('Teknisi masih memiliki unit aktif. Selesaikan atau pindahkan antrean terlebih dahulu.');
        if ($nama==='' || $username==='' || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new DomainException('Nama, username dan email valid wajib diisi.');
        $stmt=$pdo->prepare('SELECT 1 FROM karyawan WHERE (username=:username OR email=:email) AND id_karyawan<>:id LIMIT 1');
        $stmt->execute(['username'=>$username,'email'=>$email,'id'=>$id_karyawan]);
        if ($stmt->fetchColumn()) throw new DomainException('Username atau email sudah digunakan.');
        $stmt=$pdo->prepare('UPDATE karyawan SET nama_karyawan=:nama,username=:username,email=:email,status=:status WHERE id_karyawan=:id');
        $stmt->execute(['nama'=>$nama,'username'=>$username,'email'=>$email,'status'=>$status,'id'=>$id_karyawan]);
        $pdo->commit(); masterRedirect('Data karyawan berhasil diperbarui.','/admin/karyawan');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('edit_karyawan.php: '.$e->getMessage());
        $formError=$e instanceof DomainException ? $e->getMessage() : 'Gagal memperbarui data.';
        http_response_code($e instanceof DomainException ? 422 : 500);
    }
}
try {
    $stmt=$pdo->prepare('SELECT * FROM karyawan WHERE id_karyawan=:id');
    $stmt->execute(['id'=>$id_karyawan]); $karyawan=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$karyawan) throw new DomainException('Karyawan tidak ditemukan.');
    $unitAktif=masterUnitAktif($pdo,$id_karyawan);
    $kunciNonaktif=strtolower($karyawan['peran'])==='admin' || $unitAktif>0;
} catch (Throwable $e) {
    error_log('edit_karyawan.php (load): '.$e->getMessage()); masterRedirect('Gagal memuat karyawan.','/admin/karyawan');
}
$status_saat_ini = $kunciNonaktif ? 'Aktif' : ($karyawan['status'] ?? 'Aktif');
if (!$kunciNonaktif && in_array($oldInput['status_karyawan'] ?? '', ['Aktif','Nonaktif'],true)) $status_saat_ini=$oldInput['status_karyawan'];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/helpers.php';
?>

      <?php if ($formError !== ''): ?><div role="alert" class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium text-danger-dark"><?= masterHtml($formError) ?></div><?php endif; ?>
      <form action="/admin/edit-karyawan?id=<?= $id_karyawan ?>" method="POST" class="grid grid-cols-1 lg:grid-cols-3 gap-5 items-stretch">
        <input type="hidden" name="csrf_admin_master" value="<?= masterHtml(masterCsrf()) ?>">
        <input type="hidden" name="id" value="<?= $id_karyawan ?>">

        <div class="lg:col-span-2 bg-white-light rounded-3xl p-7 lg:p-8 border border-gray-200 flex flex-col justify-between">
          <div>
            <h2 class="text-xl font-bold text-blue-darker tracking-tight mb-6">Data <?= htmlspecialchars($karyawan['peran']) ?></h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-5 lg:gap-6">
              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Nama</label>
                <input type="text" name="nama" required value="<?= masterHtml((string)($oldInput['nama'] ?? $karyawan['nama_karyawan'])) ?>"
                       class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
              </div>

              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Username</label>
                <input type="text" name="username" required value="<?= masterHtml((string)($oldInput['username'] ?? $karyawan['username'])) ?>"
                       class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
              </div>

              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Password</label>
                <input type="text" name="password" value="••••••••" readonly
                       class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm text-blue-darker tracking-wider focus:outline-none transition cursor-default">
              </div>

              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Pilih Status Karyawan</label>
                <div class="relative">
                  <select name="status_karyawan" class="w-full pl-4 pr-10 py-3.5 rounded-2xl border border-success-light-active/60 bg-success-light text-sm font-semibold text-success-dark appearance-none focus:outline-none transition cursor-pointer">
                    <option value="Aktif" <?= (strtolower($status_saat_ini) === 'aktif') ? 'selected' : '' ?>>Aktif</option>
                    <option value="Nonaktif" <?= $kunciNonaktif ? 'disabled' : '' ?> <?= (strtolower($status_saat_ini) === 'nonaktif') ? 'selected' : '' ?>>Nonaktif</option>
                  </select>
                  <div id="statusArrowIcon" class="absolute inset-y-0 right-0 pr-4 flex items-center pointer-events-none text-success-dark">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7" /></svg>
                  </div>
                </div>
                <?php if ($kunciNonaktif): ?><p class="mt-1.5 text-xs text-gray-500"><?= strtolower($karyawan['peran'])==='admin' ? 'Akun Admin harus tetap aktif.' : 'Masih ada '.$unitAktif.' unit aktif. Nonaktifkan setelah antrean selesai.' ?></p><?php endif; ?>
              </div>

              <!-- Validasi Email -->
              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Email</label>
                <input type="email" id="emailInput" name="email" required value="<?= masterHtml((string)($oldInput['email'] ?? $karyawan['email'])) ?>"
                       class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
                <p id="emailError" class="hidden mt-1.5 text-xs font-semibold text-danger">Format email tidak valid (harus mengandung '@' dan domain).</p>
              </div>
            </div>
          </div>

          <!-- BAGIAN RESET PASSWORD -->
          <div class="mt-8">
            <h3 class="text-sm font-bold text-blue-darker mb-3">Ubah Password</h3>
            <div class="flex flex-col sm:flex-row items-center gap-4 p-5 rounded-2xl bg-white-light-active border border-gray-200">
              <div class="w-14 h-14 rounded-full bg-orange-light-active flex items-center justify-center shrink-0">
                <svg class="w-7 h-7 text-orange" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                </svg>
              </div>
              <div class="flex-1 text-center sm:text-left">
                <p class="text-sm font-bold text-blue-darker">Kirim Tautan Reset Password</p>
                <p class="text-xs text-blue-darker/70 mt-0.5">Kirimkan link ke <span class="font-bold"><?= htmlspecialchars($karyawan['email']) ?></span> untuk perbarui sandi.</p>
              </div>
              <a href="/proses-email?email=<?= urlencode($karyawan['email']) ?>&id=<?= $id_karyawan ?>" onclick="return confirm('Yakin ingin mengirim link reset password?')" class="px-5 py-2.5 rounded-full bg-orange hover:bg-orange-hover text-white-light text-xs font-semibold transition cursor-pointer whitespace-nowrap shrink-0">Kirim Link Reset</a>
            </div>
          </div>

          <div class="mt-8 pt-6 flex items-center justify-end gap-3.5">
            <a href="/admin/karyawan" class="px-8 py-3 rounded-full border border-tosca-dark text-tosca-dark hover:bg-tosca-dark-hover hover:text-white-hover text-sm font-bold transition text-center cursor-pointer">Batal</a>
            <button type="submit" class="px-8 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer">Simpan Perubahan</button>
          </div>
        </div>

        <!-- KARTU KANAN: RINGKASAN TEKNISI -->
        <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-gray-200 flex flex-col justify-between">
          <div>
            <h2 class="text-xl font-bold text-blue-darker tracking-tight mb-6">Ringkasan <?= htmlspecialchars($karyawan['peran']) ?></h2>

            <div class="bg-orange-light-active rounded-2xl p-6 mb-6">
              <p class="text-xs text-orange-dark font-medium mb-1">Username</p>
              <h3 class="text-3xl font-extrabold text-orange-dark tracking-tight"><?= htmlspecialchars($karyawan['username']) ?></h3>
              <p class="text-[11px] text-orange-dark/80 mt-2 font-medium">Data diambil dari database</p>
            </div>

            <div class="text-xs font-medium text-blue-darker">
              <div class="flex justify-between items-center py-3.5 border-b border-white-hover/60">
                <span class="text-blue-darker/70">Status awal</span>
                <span id="ringkasanStatusBadge" class="inline-block px-6 py-1 rounded-full text-xs font-semibold transition-all">
                  <?= htmlspecialchars($status_saat_ini) ?>
                </span>
              </div>
              <div class="flex justify-between items-center py-3.5 border-b border-white-hover/60">
                <span class="text-blue-darker/70">Peran</span>
                <span class="font-bold text-blue-darker text-sm"><?= htmlspecialchars($karyawan['peran']) ?></span>
              </div>
            </div>
          </div>

          <div class="mt-8 p-5 rounded-2xl bg-lightblue-light text-lightblue-darker text-xs font-medium">
            <h4 class="font-bold text-lightblue-darker mb-2 text-xs">Setelah disimpan</h4>
            <ul class="space-y-1.5 text-[11px] text-lightblue-dark font-medium list-disc list-inside">
              <li>Akun bisa di loginkan</li>
              <li>Dapat di edit lagi</li>
            </ul>
          </div>
        </div>
      </form>

    <script>
      document.addEventListener("DOMContentLoaded", function () {
        // Dropdown Status Sinkronisasi Warna
        const statusSelect = document.querySelector('select[name="status_karyawan"]');
        const statusArrow = document.getElementById("statusArrowIcon");
        const ringkasanBadge = document.getElementById("ringkasanStatusBadge");

        if (statusSelect) {
          function updateStatusColor() {
            const isAktif = statusSelect.value === "Aktif";
            if (isAktif) {
              statusSelect.className = "w-full pl-4 pr-10 py-3.5 rounded-2xl border border-success-light-active/60 bg-success-light text-sm font-semibold text-success-dark appearance-none focus:outline-none transition cursor-pointer";
              if (statusArrow) statusArrow.className = "absolute inset-y-0 right-0 pr-4 flex items-center pointer-events-none text-success-dark";
            } else {
              statusSelect.className = "w-full pl-4 pr-10 py-3.5 rounded-2xl border border-white-active bg-white-hover text-sm font-semibold text-blue-darker appearance-none focus:outline-none transition cursor-pointer";
              if (statusArrow) statusArrow.className = "absolute inset-y-0 right-0 pr-4 flex items-center pointer-events-none text-blue-darker";
            }

            if (ringkasanBadge) {
              ringkasanBadge.textContent = statusSelect.value;
              ringkasanBadge.className = isAktif ? "inline-block px-6 py-1 rounded-full text-xs font-semibold bg-success-light text-success-dark transition-all" : "inline-block px-6 py-1 rounded-full text-xs font-semibold bg-white-hover text-blue-darker transition-all";
            }
          }
          statusSelect.addEventListener("change", updateStatusColor);
          updateStatusColor();
        }

        // Validasi Email Real-time
        const emailInput = document.getElementById("emailInput");
        const emailError = document.getElementById("emailError");
        const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

        if (emailInput) {
          emailInput.addEventListener("input", function () {
            const value = emailInput.value.trim();
            if (value === "") {
              emailInput.className = "w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition";
              emailError.classList.add("hidden");
            } else if (!emailRegex.test(value)) {
              emailInput.className = "w-full px-4 py-3.5 rounded-2xl border border-danger bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-danger focus:ring-2 focus:ring-danger/20 transition";
              emailError.classList.remove("hidden");
            } else {
              emailInput.className = "w-full px-4 py-3.5 rounded-2xl border border-tosca-dark bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition";
              emailError.classList.add("hidden");
            }
          });
        }
      });
    </script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>