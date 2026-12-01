<?php
require_once __DIR__ . '/../includes/auth.php';   
require_once __DIR__ . '/../includes/koneksi.php'; 

$page_title = 'Tambah Karyawan';
$active_menu = 'karyawan';

require_once __DIR__ . '/../includes/master_rules.php';
masterAdmin();
$formError=''; $nama=''; $username=''; $email='';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    masterVerify();
    try {
        $nama=masterPost('nama'); $username=masterPost('username'); $email=masterPost('email');
        $password=$_POST['password'] ?? '';
        if ($nama==='' || $username==='' || !is_string($password) || $password==='' || $email==='') throw new DomainException('Semua bidang formulir wajib diisi.');
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) throw new DomainException('Format email tidak valid.');
        $stmt=$pdo->prepare('SELECT 1 FROM karyawan WHERE username=:username OR email=:email LIMIT 1');
        $stmt->execute(['username'=>$username,'email'=>$email]);
        if ($stmt->fetchColumn()) throw new DomainException('Username atau email sudah terdaftar.');
        $stmt=$pdo->prepare("INSERT INTO karyawan (nama_karyawan,username,password,peran,email,status) VALUES (:nama,:username,:password,'Teknisi',:email,'Aktif')");
        $stmt->execute(['nama'=>$nama,'username'=>$username,'password'=>password_hash($password,PASSWORD_DEFAULT),'email'=>$email]);
        masterRedirect('Karyawan berhasil ditambahkan.','/admin/karyawan');
    } catch (Throwable $e) {
        error_log('tambah_karyawan.php: '.$e->getMessage());
        $formError=$e instanceof DomainException ? $e->getMessage() : 'Gagal menyimpan data.';
        http_response_code($e instanceof DomainException ? 422 : 500);
    }
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/helpers.php';
?>

      <?php if ($formError !== ''): ?><div role="alert" class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium text-danger-dark"><?= masterHtml($formError) ?></div><?php endif; ?>
      <!-- FORM 2 KOLOM -->
      <form action="/admin/tambah-karyawan" method="POST" class="grid grid-cols-1 lg:grid-cols-3 gap-5 items-stretch">
        <input type="hidden" name="csrf_admin_master" value="<?= masterHtml(masterCsrf()) ?>">
        
        <!-- KARTU KIRI: DATA TEKNISI -->
        <div class="lg:col-span-2 bg-white-light rounded-3xl p-7 lg:p-8 border border-gray-200 flex flex-col justify-between">
          <div>
            <h2 class="text-xl font-bold text-blue-darker tracking-tight mb-6">Data Teknisi</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-5 lg:gap-6">
              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Nama</label>
                <input type="text" name="nama" value="<?= masterHtml($nama) ?>" required placeholder="Masukkan Nama"
                  class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
              </div>

              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Username</label>
                <input type="text" name="username" value="<?= masterHtml($username) ?>" required placeholder="Buat Username"
                  class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
              </div>

              <!-- Password dengan ikon mata -->
              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Password</label>
                <div class="relative">
                  <input type="password" id="passwordInput" name="password" required placeholder="••••••••"
                    class="w-full pl-4 pr-11 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm text-blue-darker tracking-wider focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
                  <button type="button" id="togglePasswordBtn" class="absolute inset-y-0 right-0 pr-4 flex items-center text-white-dark-hover hover:text-blue-darker cursor-pointer">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                    </svg>
                  </button>
                </div>
              </div>

              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Pilih Status Teknisi</label>
                <div class="relative">
                  <select name="status_teknisi" disabled class="w-full pl-4 pr-10 py-3.5 rounded-2xl border border-white-active bg-success-light/60 text-sm font-semibold text-success-dark appearance-none focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition cursor-pointer">
                    <option value="Aktif" selected>Aktif</option>
                    
                  </select>
                  <div class="absolute inset-y-0 right-0 pr-4 flex items-center pointer-events-none text-success-dark">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M19 9l-7 7-7-7" />
                    </svg>
                  </div>
                </div>
              </div>

              <!-- Validasi Email Google Form -->
              <div>
                <label class="block text-sm font-bold text-blue-darker mb-2">Email Teknisi</label>
                <input type="email" id="emailInput" name="email" value="<?= masterHtml($email) ?>" required placeholder="Example@gmail.com"
                  class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition" />
                <p id="emailError" class="hidden mt-1.5 text-xs font-semibold text-danger">Format email tidak valid (harus mengandung '@' dan domain).</p>
              </div>

            </div>
          </div>

          <div class="mt-12 pt-6 flex items-center justify-end gap-3.5">
            <a href="/admin/karyawan" class="px-8 py-3 rounded-full border border-tosca-dark hover:bg-tosca-dark-hover text-tosca-dark hover:text-white-light text-sm font-semibold transition text-center cursor-pointer">Batal</a>
            <button type="submit" class="px-8 py-3 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer">Tambah Karyawan</button>
          </div>
        </div>

        <!-- KARTU KANAN: RINGKASAN TEKNISI -->
        <div class="bg-white-light rounded-3xl p-7 lg:p-8 border border-gray-200 flex flex-col justify-between">
          <div>
            <h2 class="text-xl font-bold text-blue-darker tracking-tight mb-6">Ringkasan Teknisi</h2>

            <div class="flex flex-col items-center justify-center text-center py-12">
              <div class="w-16 h-16 rounded-full bg-white-hover/60 flex items-center justify-center mb-4">
                <svg class="w-8 h-8 text-white-dark" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                </svg>
              </div>
              <p class="text-sm font-semibold text-white-dark-hover mb-1">Belum ada data</p>
              <p class="text-xs text-white-dark-hover/80">Ringkasan muncul setelah ditambah</p>
            </div>

            <div class="space-y-4 text-xs font-medium text-white-darker mt-4">
              <div class="flex justify-between items-center py-1">
                <span>Status awal</span>
                <span class="font-bold text-success-dark text-sm">Aktif</span>
              </div>
              <div class="flex justify-between items-center py-1 border-t border-white-hover/60 pt-3">
                <span>Peran</span>
                <span class="font-bold text-blue-darker text-sm">Teknisi</span>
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
        // Toggle Password
        const togglePasswordBtn = document.getElementById("togglePasswordBtn");
        const passwordInput = document.getElementById("passwordInput");
        if (togglePasswordBtn && passwordInput) {
          togglePasswordBtn.addEventListener("click", function () {
            passwordInput.type = passwordInput.type === "password" ? "text" : "password";
          });
        }

        // Validasi Email ala Google Form
        const emailInput = document.getElementById("emailInput");
        const emailError = document.getElementById("emailError");
        const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/; // Format standar email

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