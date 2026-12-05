<div align="center">

# 🛠️ SIPASTI

### Sistem Informasi PASTI: Pusat Manajemen Antrian Servis dan Teknologi Informasi

<p>
  Platform berbasis web untuk mendukung pencatatan nota servis,
  pembagian pekerjaan teknisi, dan pelacakan progres perbaikan
  di Singosari Computer.
</p>

<div align="center">

[![PHP](https://img.shields.io/badge/PHP-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/docs.php)
[![PostgreSQL](https://img.shields.io/badge/PostgreSQL-4169E1?style=for-the-badge&logo=postgresql&logoColor=white)](https://www.postgresql.org/docs/)
[![Supabase](https://img.shields.io/badge/Supabase-3FCF8E?style=for-the-badge&logo=supabase&logoColor=white)](https://supabase.com/docs)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)](https://tailwindcss.com/docs)
[![HTML5](https://img.shields.io/badge/HTML5-E34F26?style=for-the-badge&logo=html5&logoColor=white)](https://developer.mozilla.org/docs/Web/HTML)
[![JavaScript](https://img.shields.io/badge/JavaScript-F7DF1E?style=for-the-badge&logo=javascript&logoColor=black)](https://developer.mozilla.org/docs/Web/JavaScript)
[![Chart.js](https://img.shields.io/badge/Chart.js-FF6384?style=for-the-badge&logo=chartdotjs&logoColor=white)](https://www.chartjs.org/docs/)
[![Composer](https://img.shields.io/badge/Composer-885630?style=for-the-badge&logo=composer&logoColor=white)](https://getcomposer.org/doc/)
[![Node.js](https://img.shields.io/badge/Node.js-339933?style=for-the-badge&logo=nodedotjs&logoColor=white)](https://nodejs.org/docs/latest/api/)
[![Figma](https://img.shields.io/badge/Figma-F24E1E?style=for-the-badge&logo=figma&logoColor=white)](https://help.figma.com/)
[![GitHub](https://img.shields.io/badge/GitHub-181717?style=for-the-badge&logo=github&logoColor=white)](https://docs.github.com/)

</div>

---

## 🌐 About The Project

**SIPASTI** atau **Sistem Informasi PASTI** merupakan aplikasi berbasis web
yang dikembangkan untuk membantu **Singosari Computer**, toko servis komputer,
laptop, dan printer, mengelola kegiatan servis secara terintegrasi.

Sistem ini menghubungkan **Admin/Kepala Teknisi, Teknisi, dan Pelanggan**
dalam satu platform, mulai dari pencatatan barang masuk, pembagian pekerjaan,
pemakaian sparepart, hingga pelacakan progres seperti melacak resi ekspedisi.

> **Servis lebih tertata, antrean PASTI jelas.**

### 📌 Latar Belakang

Pencatatan servis di toko sebelumnya dilakukan secara manual (nota kertas),
sehingga menimbulkan beberapa masalah:

- **Miskomunikasi status.** Pelanggan sering bertanya "servisnya sudah sampai mana?" dan toko harus mengecek manual.
- **Antrean tidak terorganisir.** Barang yang masuk menumpuk tanpa urutan pengerjaan yang jelas.
- **Pelanggan tidak bisa memantau sendiri.** Informasi progres hanya didapat dengan menghubungi toko.
- **Data mudah hilang dan sulit dicari.** Nota kertas rawan rusak, hilang, atau tercecer.

SIPASTI mendigitalkan seluruh alur tersebut, dengan aturan antrean yang adil dan transparan.

---

## ✨ Main Features

<table>
<tr>
<td width="50%">

### 👨‍💼 Admin / Kepala Teknisi

- Dashboard: servis masuk, selesai, sedang dikerjakan, omzet, grafik masuk vs selesai, dan beban tiap teknisi (filter hari ini / 7 hari / 30 hari / rentang custom)
- Buat, ubah, dan hapus nota servis
- Tugaskan teknisi & pilih layanan Reguler / Express
- Catat keputusan pelanggan untuk pekerjaan tambahan
- Hubungi pelanggan via WhatsApp (pesan otomatis)
- Catat status pembayaran & pengambilan barang
- Riwayat servis (nota selesai & batal)
- Kelola pelanggan, karyawan, dan sparepart
- Kelola konten halaman depan (alamat, jam buka, cara kerja)

</td>

<td width="50%">

### 🔧 Teknisi

- Dashboard teknisi dengan statistik antrean pribadi
- Daftar servis yang jadi tanggung jawabnya
- Nota prioritas ditandai (Express & urutan FIFO)
- Detail servis lengkap
- Update status servis
- Catatan temuan & keterangan progres
- Catat dan hapus pemakaian sparepart

</td>
</tr>

<tr>
<td width="50%">

### 🧑‍💻 Pelanggan

- Cek status dengan **No. Nota + PIN** (4 digit terakhir no. HP)
- Timeline progres ala resi ekspedisi
- Halaman depan berisi info toko & cara kerja
- Tanpa perlu membuat akun

</td>

<td width="50%">

### ⚙️ Otomatisasi & Keamanan

- Nomor nota otomatis (`SC-001`, `SC-002`, ...)
- Riwayat status tercatat otomatis
- Antrean Express + FIFO yang dijaga di level database
- Stok sparepart dikurangi / dikembalikan otomatis
- Pembatasan percobaan login & pelacakan
- Reset password lewat email (token + kedaluwarsa)
- Proteksi CSRF, prepared statement, dan hash password

</td>
</tr>
</table>

---

## 🔄 Alur Utama

| Tahap | Aktor | Yang terjadi | Status |
|---|---|---|---|
| 1 | Admin | Pelanggan membawa barang; admin membuat nota dengan nomor otomatis | `Menunggu` |
| 2 | Admin | Admin menugaskan teknisi ke nota | `Menunggu` |
| 3 | Teknisi | Teknisi menerima barang dan mendiagnosa kerusakan | `Diterima` |
| 4 | Admin | Jika ada pekerjaan tambahan, admin menghubungi pelanggan dan mencatat keputusannya (Ya / Tidak) | `Menunggu Persetujuan` |
| 5 | Teknisi | Teknisi mengerjakan servis dan mencatat sparepart yang dipakai | `Dikerjakan` |
| 6 | Teknisi | Servis selesai; sistem menyiapkan data pembayaran & pengambilan | `Selesai` |
| 7 | Admin | Admin mencatat pembayaran dan pengambilan barang; nota masuk riwayat | `Selesai` |
| 8 | Pelanggan | Sepanjang proses, pelanggan memantau lewat halaman **Lacak** | |

> Pada tahap 4, jawaban **Ya** maupun **Tidak** sama-sama mengizinkan servis dilanjutkan; bedanya hanya apakah pekerjaan tambahan ikut dikerjakan.

### 🧭 Alur Status

```mermaid
stateDiagram-v2
    direction LR
    state "Menunggu Persetujuan" as MenungguPersetujuan
    [*] --> Menunggu
    Menunggu --> Diterima
    Menunggu --> Dibatalkan
    Diterima --> MenungguPersetujuan: ada pekerjaan tambahan
    Diterima --> Dikerjakan
    Diterima --> Dibatalkan
    MenungguPersetujuan --> Dikerjakan
    MenungguPersetujuan --> Dibatalkan
    Dikerjakan --> Selesai
    Dikerjakan --> Dibatalkan
    Selesai --> [*]
    Dibatalkan --> [*]
```

Status **Selesai** dan **Dibatalkan** bersifat final dan tidak bisa diubah lagi.

### 📋 Aturan Antrean

Setiap teknisi memiliki antreannya sendiri dengan aturan **non-preemptive priority + FIFO**:

1. Servis yang **sedang dikerjakan** tidak boleh disela.
2. Layanan **Express** didahulukan dari Reguler.
3. Jika jenis layanannya sama, nota yang **masuk lebih dulu** dikerjakan lebih dulu.
4. Satu teknisi hanya mengerjakan **satu servis** pada satu waktu.

---

## 🗄️ Cara Kerja di Database

Aturan bisnis ditaruh langsung di PostgreSQL supaya konsisten, apa pun cara data diubah.

| Objek | Fungsi |
|---|---|
| `fn_update_status` | Satu-satunya jalan mengubah status: hanya teknisi penanggung jawab yang boleh memanggil, memvalidasi alur, dan mencatat riwayat dalam satu transaksi |
| `fn_get_prioritas_servis` | Menentukan nota yang harus dikerjakan berikutnya untuk tiap teknisi |
| `sp_pakai_sparepart` | Mencatat pemakaian sparepart, mengurangi stok, dan menyimpan harga saat transaksi |
| `sp_hapus_pemakaian_sparepart` | Membatalkan pemakaian sparepart dan mengembalikan stok |
| `vw_ringkasan_servis` | Ringkasan nota: pelanggan, teknisi, total biaya, status bayar, dan kategori (Antrean, Finalisasi, Riwayat) |
| Trigger antrean FIFO | Menjaga aturan antrean tetap berlaku, termasuk saat data diubah langsung lewat SQL |
| `mv_rekap_servis_bulanan` | Rekap jumlah servis per bulan |

Tabel utama: `karyawan`, `pelanggan`, `sparepart`, `servis`, `detail_servis`, `tracking_servis`, `validasi`, `percobaan_login`, dan `konten_website`.

---

## 🚀 Menjalankan Secara Lokal

```bash
# 1. Install dependensi
composer install
npm install

# 2. Build CSS (Tailwind)
npm run build:css        # atau: npm run watch:css saat development

# 3. Siapkan database
#    Jalankan script di folder database/ pada PostgreSQL / Supabase SQL Editor

# 4. Buat file .env
#    DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASSWORD,
#    SMTP_EMAIL, SMTP_PASSWORD, APP_URL

# 5. Jalankan server (router.php sebagai front controller)
php -S localhost:8000 router.php
```

Buka `http://localhost:8000`, halaman depan langsung menampilkan menu **Lacak Servis**. Login karyawan ada di `/login`.

> ⚠️ File `.env` berisi kredensial, jangan pernah di-commit ke GitHub.

---

## 👤 Penulis

Dibuat oleh **[Nama Kamu]** sebagai proyek mata kuliah Manajemen Proyek (PBL).
