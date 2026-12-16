<?php
require_once __DIR__ . '/../includes/auth.php';   
$page_title = 'Edit Pelanggan';
$active_menu = 'pelanggan';
require_once __DIR__ . '/../includes/koneksi.php';
require_once __DIR__ . '/../includes/master_rules.php';
masterAdmin();
$formError=''; $pelanggan=['nama'=>'','alamat'=>'','nomor'=>'']; $id=0;
try {
    $id=masterId($_GET['id'] ?? null);
    $stmt=$pdo->prepare('SELECT nama_pelanggan,no_hp,alamat FROM pelanggan WHERE id_pelanggan=:id');
    $stmt->execute(['id'=>$id]); $row=$stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new DomainException('Pelanggan tidak ditemukan.');
    $pelanggan=['nama'=>(string)$row['nama_pelanggan'],'alamat'=>(string)$row['alamat'],'nomor'=>(string)$row['no_hp']];
} catch (Throwable $e) { error_log('edit_pelanggan.php: '.$e->getMessage()); masterRedirect('Gagal memuat pelanggan.','/admin/pelanggan'); }
if ($_SERVER['REQUEST_METHOD']==='POST') {
    masterVerify();
    try {
        foreach (['nama','alamat','nomor'] as $key) $pelanggan[$key]=masterPost($key);
        masterSavePelanggan($pdo,$id,$pelanggan['nama'],$pelanggan['nomor'],$pelanggan['alamat']);
        masterRedirect('Data pelanggan berhasil disimpan.','/admin/pelanggan');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('form pelanggan: '.$e->getMessage());
        $formError=$e instanceof DomainException?$e->getMessage():'Gagal menyimpan pelanggan.';
        http_response_code($e instanceof DomainException?422:500);
    }
}
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/helpers.php';
?>

      <!-- FORM EDIT PELANGGAN SESUAI FIGMA (KARTU TUNGGAL DATA PELANGGAN) -->
      <div class="max-w-xl">
        <?php if ($formError !== ''): ?><div role="alert" class="mb-5 rounded-2xl border border-gray-200 bg-white-light px-5 py-4 text-sm font-medium text-danger-dark"><?= masterHtml($formError) ?></div><?php endif; ?>
        <form action="/admin/edit-pelanggan?id=<?= (int)$id ?>" method="POST" class="bg-white-light rounded-3xl p-7 lg:p-8 border border-gray-200">
          <input type="hidden" name="csrf_admin_master" value="<?= masterHtml(masterCsrf()) ?>">
          <h2 class="text-xl font-bold text-blue-darker tracking-tight mb-6">Data Pelanggan</h2>

          <div class="space-y-5 lg:space-y-6">
            <!-- Nama -->
            <div>
              <label class="block text-sm font-bold text-blue-darker mb-2">Nama</label>
              <input type="text"
                     name="nama"
                     placeholder="Masukkan Nama"
                     value="<?= masterHtml($pelanggan['nama']) ?>" required
                     class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
            </div>

            <!-- Alamat -->
            <div>
              <label class="block text-sm font-bold text-blue-darker mb-2">Alamat</label>
              <input type="text"
                     name="alamat"
                     placeholder="Masukkan Alamat"
                     value="<?= masterHtml($pelanggan['alamat']) ?>" required
                     class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
            </div>

            <!-- Nomor -->
            <div>
              <label class="block text-sm font-bold text-blue-darker mb-2">Nomor</label>
              <input type="tel"
                     name="nomor"
                     placeholder="Masukkan Nomor Whatsapp"
                     value="<?= masterHtml($pelanggan['nomor']) ?>" required
                     class="w-full px-4 py-3.5 rounded-2xl border border-white-active bg-white-light text-sm font-medium text-blue-darker placeholder-white-dark-hover focus:outline-none focus:border-tosca-dark focus:ring-2 focus:ring-tosca-dark/20 transition">
            </div>
          </div>

          <!-- Tombol Aksi Bawah: Batal & Simpan Perubahan -->
          <div class="mt-12 pt-6 flex items-center justify-end gap-3.5">
            <a href="/admin/pelanggan"
               class="px-8 py-2.5 rounded-full border border-tosca-dark text-tosca-dark hover:bg-tosca-dark-hover hover:text-white-light text-sm font-semibold transition text-center cursor-pointer">
              Batal
            </a>
            <button type="submit"
                    class="px-8 py-2.5 rounded-full bg-orange hover:bg-orange-hover text-white-light text-sm font-semibold transition cursor-pointer">
              Simpan Perubahan
            </button>
          </div>
        </form>
      </div>

<script>
 document.addEventListener('DOMContentLoaded',()=>{
   const input=document.querySelector('input[name="nomor"]');
   input.addEventListener('input',()=>input.setCustomValidity(''));
   input.form.addEventListener('submit',event=>{
     if(!/^(08|62)[0-9]{8,13}$/.test(input.value.replace(/[\s\-()+]/g,''))){event.preventDefault();input.setCustomValidity('Nomor WhatsApp tidak valid. Gunakan awalan 08 atau 62 (10–15 digit angka).');input.reportValidity();input.focus();}
   });
 });
</script>
<?php
require_once __DIR__ . '/../includes/footer.php';
?>