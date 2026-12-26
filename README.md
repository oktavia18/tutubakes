# Tutu Bakes
```
Matkul   : Bisnis Elektronik 2
Dosen    : Muhammad Fatchan. S.Kom, M.Kom, MTCNA
```

<h3 align="center">-----------I231A----------</h3>
<table align="center">
   <tr>
      <th>Nama</th>
      <th>NIM</th>
   </tr>
   <tr>
      <td>Ananda Rahmadani</td>
      <td>312310461</td>
   </tr>
      <tr>
      <td>Raditya Tansy Lizara</td>
      <td>312310454</td>
   </tr>
      <tr>
      <td>Lutpiah Ainus Shiddik</td>
      <td>312310474</td>
    </tr>
          <tr>
      <td>Nurul Aisyah</td>
      <td>312310476</td>
   </tr>
          <tr>
      <td>Oktavia Rizkha Kurniawati</td>
      <td>312310509</td>
   </tr>
</table>

> **Goodness You Can Taste** — Website katalog dan pemesanan online UMKM bakery rumahan berbasis **PHP Native (8+)**, **MySQL/MariaDB (PDO)**, **HTML5**, **CSS3**, dan **Vanilla JavaScript**. Tanpa React, Vite, Tailwind build step, maupun Node.js/Express.

![PHP](https://img.shields.io/badge/PHP-8%2B-777BB4?logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL%20%2F%20MariaDB-PDO%20utf8mb4-4479A1?logo=mysql&logoColor=white)
![JavaScript](https://img.shields.io/badge/JavaScript-Vanilla-F7DF1E?logo=javascript&logoColor=black)
![Leaflet](https://img.shields.io/badge/Maps-Leaflet%20%2F%20OpenStreetMap-199900?logo=leaflet&logoColor=white)

---

## Tentang Proyek

**Tutu Bakes** adalah aplikasi web e-commerce sederhana namun lengkap untuk bakery rumahan. Seluruh halaman menggunakan file `.php` langsung di bawah subfolder `BASE_URL = '/tutubakes/'` tanpa bergantung pada `.htaccess` rewrite, sehingga siap dijalankan langsung melalui Apache lokal (XAMPP / Laragon).

Palet visual diadaptasi langsung dari logo brand:
- Cokelat gelap (`#3B2114`)
- Hijau sage / olive (`#6B7E52`)
- Krem hangat (`#F4F1EA` / `#FAF8F4`)

---

## Fitur Utama

### Pelanggan
- **Katalog Menu Interaktif (`index.php`)**: 15 menu dalam 4 kategori (**Brownies**, **Cookies**, **Cake**, **Dessert Box**) dengan filter kategori, pencarian langsung, badge produk, indikator stok otomatis (*Stok / Menipis / Habis*), dan *floating cart bar*.
- **Halaman Detail Produk (`produk.php`)**: Foto produk besar, deskripsi lengkap, harga, ukuran/isi, varian rasa, daya tahan, rekomendasi menu terkait, dan proteksi otomatis saat stok habis (tidak bisa dipesan).
- **Keranjang & Checkout (`form-pesanan.php`)**:
  - Keranjang tersimpan di `localStorage` dengan *qty stepper*.
  - Harga final & kode unik 3 digit (`101–499`) selalu dihitung ulang di sisi server dalam transaksi MySQL (`SELECT ... FOR UPDATE`).
  - Pilihan pengambilan: **Ambil Sendiri (Pickup)** atau **Antar ke Alamat (Delivery)**.
  - **Share Live Location** opsional saat memilih *Delivery* menggunakan peta interaktif **Leaflet / OpenStreetMap** (pin dapat digeser, ambil lokasi saat ini, mode *Live Location*, dan tautan Google Maps).
- **Metode Pembayaran Fleksibel**:
  - **Tunai** (*Bayar saat terima*)
  - **Transfer bank** dengan 9 pilihan bank: **SeaBank**, **Bank BCA**, **Bank Mandiri**, **Bank BNI**, **Bank BRI**, **Bank Syariah Indonesia (BSI)**, **Bank Permata**, **Bank CIMB Niaga**, dan **Bank lainnya**
  - **E-Wallet** dengan 8 pilihan: **QRIS**, **blu by BCA Digital**, **GoPay**, **ShopeePay**, **OVO**, **DANA**, **Jenius Pay**, dan **GoPayLater**
- **Pembayaran Langsung & Upload Bukti (`pembayaran.php`)**:
  - Panduan 3 langkah ringkas dengan tombol **Salin** rekening/akun tujuan dan nominal tepat (dilengkapi fallback `execCommand`).
  - Upload foto bukti transfer (JPG/PNG/WEBP, maks. 4 MB) dengan preview sebelum kirim yang otomatis mengirim notifikasi ke admin.
- **Cek Status & Riwayat Pesanan (`saya.php`)**:
  - Lacak pesanan cukup menggunakan **nomor WhatsApp** (menampilkan hingga 10 pesanan terbaru).
  - Timeline progres pesanan, status verifikasi pembayaran (*Belum Bayar / Menunggu Verifikasi / Terverifikasi / Ditolak*), serta kontrol **Share Live Location** real-time untuk pesanan *Delivery*.
- **Jam Buka & Kontak (`kontak.php`)**: Jadwal operasional, panduan cara pesan, FAQ, dan tautan Instagram [`@taaryzka`](https://www.instagram.com/taaryzka/).

### Dashboard Admin (`admin/`)
Dilengkapi **sidebar kiri** responsif (berubah menjadi *drawer* di mobile/tablet), autentikasi session PHP + `bcrypt`, serta proteksi **CSRF token** pada setiap aksi tulis.

- **Notifikasi Otomatis Real-Time**:
  - Ikon lonceng dengan badge `unread_count`, dropdown notifikasi terbaru, **Tandai Semua Dibaca**, dan toggle **Suara & Notifikasi** (bunyi *chime* via **Web Audio API** + Desktop Notification browser, preferensi disimpan di `localStorage`).
  - Polling otomatis setiap **6 detik** saat tab aktif (berhenti saat tab tersembunyi, cek instan saat tab kembali dibuka).
  - Muncul *toast pop-up* pojok kanan bawah, perubahan judul tab sementara, dan banner muat ulang tabel tanpa menutup modal yang sedang dibuka.
- **Daftar Pesanan (`?tab=orders`)**: Filter berdasarkan status, ubah status produksi (stok otomatis dikembalikan jika pesanan dibatalkan), modal **Verifikasi Bukti Transfer** (**Terima Pembayaran** / **Tolak Bukti**), dan modal **Pantau Live Location** (auto-polling peta tiap 5 detik).
- **Kelola Menu & Stok (`?tab=products`)**: Ringkasan *Tersedia / Menipis / Habis*, tambah menu baru dengan upload foto, edit harga/stok/status aktif, serta tombol cepat **`−1`**, **`+5`**, dan **`Habis`**.
- **Laporan Penjualan (`?tab=reports`)**:
  - Filter periode: **Harian (7 Hari)**, **Mingguan (8 Minggu)**, **Bulanan (12 Bulan)**, dan **Semua Waktu**.
  - KPI: total pendapatan, pesanan selesai, pesanan aktif, rata-rata nilai pesanan.
  - Grafik batang pendapatan (CSS murni) dan peringkat **Produk Paling Laris**.
  - Ekspor laporan ke **Excel (`.xls`)** dan tampilan **Cetak / Simpan PDF** (`admin/export_report.php`).

---

## Teknologi

| Lapisan | Teknologi |
| --- | --- |
| Backend | PHP 8+ (Native, PDO prepared statements) |
| Database | MySQL / MariaDB (`InnoDB`, `utf8mb4_unicode_ci`) |
| Frontend | HTML5, CSS3 (variabel tema & Grid/Flexbox responsif), Vanilla JavaScript |
| Peta | Leaflet.js + OpenStreetMap (CDN) |
| Notifikasi | Polling REST JSON + Web Audio API + Browser Notification API |
| Web Server | Apache (XAMPP / Laragon) |

---

## Struktur Folder

```text
tutubakes/
├── index.php                        # Beranda (Hero + Katalog Menu)
├── produk.php                       # Halaman Detail Produk
├── form-pesanan.php                 # Checkout, Pembayaran & Share Live Location
├── pembayaran.php                   # Instruksi Transfer/E-Wallet & Upload Bukti
├── saya.php                         # Lacak Status (by No. WA) & Riwayat Pesanan
├── kontak.php                       # Jam Buka, Panduan Pesan, FAQ & Kontak
├── admin/
│   ├── login.php                    # Login khusus admin (session + bcrypt + CSRF)
│   ├── logout.php                   # Logout admin
│   ├── index.php                    # Dashboard admin (sidebar kiri, pesanan, stok, laporan)
│   └── export_report.php            # Ekspor laporan Excel (.xls) & cetak/PDF
├── api/
│   ├── health.php                   # GET cek status PHP & koneksi database
│   ├── products.php                 # GET katalog produk (filter category & search)
│   ├── orders.php                   # POST buat pesanan baru (transaksi + notif admin)
│   ├── track.php                    # POST lacak pesanan via nomor WhatsApp
│   ├── location.php                 # GET/POST share & monitor live location
│   └── admin_notifications.php      # GET/POST notifikasi real-time admin (auth + CSRF)
├── config/
│   ├── config.php                   # BASE_URL, DB, bank/e-wallet, status, identitas brand
│   ├── db.php                       # Singleton koneksi PDO MySQL (utf8mb4)
│   └── .htaccess                    # Deny akses web langsung
├── includes/
│   ├── helpers.php                  # Helper URL, Rupiah, escape HTML, WA, notifikasi
│   ├── auth.php                     # Helper session admin
│   ├── csrf.php                     # Generator & validator CSRF token
│   ├── report_helper.php            # Query agregasi laporan penjualan
│   ├── header.php                   # Sticky navbar & stylesheet
│   └── footer.php                   # Checkerboard divider & footer
├── database/
│   ├── schema.sql                   # Skema lengkap + seed 15 produk awal
│   ├── migration_notifications.sql  # Migrasi tabel admin_notifications & bukti bayar
│   ├── migration_ewallet.sql        # Migrasi dukungan e-wallet & provider
│   ├── migration_location.sql       # Migrasi kolom live location pengiriman
│   ├── migration_bank_provider.sql  # Migrasi kolom bank_provider
│   └── .htaccess                    # Deny akses web langsung
├── scripts/
│   ├── create_admin.php             # Skrip CLI untuk membuat / mengganti akun admin
│   └── .htaccess                    # Deny akses web langsung
├── uploads/
│   └── payments/                    # Penyimpanan bukti transfer (eksekusi skrip diblokir)
│       └── .htaccess
└── assets/
    ├── css/style.css                # Stylesheet utama responsif
    ├── js/app.js                    # Logika keranjang, filter, checkout, tracking, peta
    ├── js/admin-notifications.js    # Polling notifikasi, Web Audio chime, toast & modal
    └── images/
        ├── logo-tutu-bakes.png      # Logo brand Tutu Bakes
        └── products/                # Foto produk katalog
```

---

## Instalasi Lokal (XAMPP)

### 1. Letakkan Proyek di Document Root
Salin atau clone folder `tutubakes` ke direktori document root web server (misalnya `C:\xampp3\htdocs\tutubakes`). Sesuaikan `BASE_URL` di `config/config.php` bila menggunakan subfolder berbeda.

### 2. Jalankan Apache & MySQL
Pastikan **Apache** dan **MySQL/MariaDB** aktif melalui XAMPP Control Panel. Jika memakai port khusus seperti `8082`, akses melalui `http://localhost:8082/tutubakes/`.

### 3. Impor Database
Untuk **instalasi baru**, impor `database/schema.sql` melalui phpMyAdmin atau CLI:
```powershell
C:\xampp3\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 -e "source C:/xampp3/htdocs/tutubakes/database/schema.sql"
```

Untuk **upgrade database lama** (tanpa menghapus data yang sudah ada), jalankan file migrasi secara berurutan:
1. `database/migration_notifications.sql`
2. `database/migration_ewallet.sql`
3. `database/migration_location.sql`
4. `database/migration_bank_provider.sql`

### 4. Sesuaikan Konfigurasi
Edit `config/config.php` sesuai kebutuhan:
- Kredensial database: `DB_HOST`, `DB_PORT`, `DB_NAME` (default `tutubakes_db`), `DB_USER`, `DB_PASS` (mendukung environment variable `TB_DB_HOST`, `TB_DB_PORT`, `TB_DB_NAME`, `TB_DB_USER`, `TB_DB_PASS`).
- Rekening bank & akun e-wallet: `BANK_NAME`, `BANK_ACCOUNT_NUMBER`, `BANK_ACCOUNT_NAME`, `BANK_PROVIDERS`, dan `EWALLET_PROVIDERS`.
- Kontak & ongkir: `WHATSAPP_NUMBER`, `WHATSAPP_DISPLAY`, `APP_INSTAGRAM`, `DELIVERY_FEE`.

### 5. Buat Akun Admin (CLI)
`scripts/create_admin.php` hanya dapat dijalankan melalui CLI (tidak bisa diakses dari browser):
```powershell
C:\xampp3\php\php.exe scripts\create_admin.php admin PasswordKuat123! "Owner Tutu Bakes"
```

### 6. Buka Aplikasi
- **Website Utama**: `http://localhost:8082/tutubakes/`
- **Cek Koneksi API**: `http://localhost:8082/tutubakes/api/health.php`
- **Dashboard Admin**: `http://localhost:8082/tutubakes/admin/login.php`

---

## Ringkasan Endpoint API

| Method | Endpoint | Autentikasi | Fungsi |
| --- | --- | --- | --- |
| `GET` | `/api/health.php` | Publik | Cek koneksi PHP & database serta jumlah produk |
| `GET` | `/api/products.php` | Publik | Daftar produk aktif (`?category=` & `?search=`) |
| `POST` | `/api/orders.php` | Publik | Buat pesanan baru (hitung ulang harga, kurangi stok, notif admin) |
| `POST` | `/api/track.php` | Publik | Lacak pesanan berdasarkan nomor WhatsApp (`order_code` opsional) |
| `POST` | `/api/location.php` | Publik (cocok kode + WA) | Perbarui koordinat & status *live location* pengiriman |
| `GET` | `/api/location.php` | Admin (`order_id`) / Pelanggan (`order_code` + `phone`) | Ambil lokasi pengiriman terbaru |
| `GET` | `/api/admin_notifications.php` | Session Admin (`401` bila belum login) | Ambil notifikasi terbaru, `unread_count`, dan `new_items` (`?since_id=`) |
| `POST` | `/api/admin_notifications.php` | Session Admin + CSRF | Tandai 1 (`mark_read`) atau semua (`mark_all_read`) notifikasi dibaca |

---

## Catatan Keamanan & GitHub

- Seluruh query database menggunakan **PDO prepared statements** (`ATTR_EMULATE_PREPARES = false`).
- Output HTML di-escape melalui helper `e()` untuk mencegah XSS.
- Password admin di-hash dengan **bcrypt** (`password_hash` / `password_verify`).
- Folder `config/`, `database/`, dan `scripts/` dilindungi `.htaccess` (`Require all denied`), sedangkan `uploads/payments/` memblokir eksekusi skrip.
- Sebelum melakukan **push ke GitHub publik**:
  1. Ganti placeholder nomor rekening & akun e-wallet di `config/config.php` sesuai kebutuhan (atau pisahkan kredensial produksi ke environment variable).
  2. Tambahkan `uploads/payments/*` (kecuali `.htaccess`) ke `.gitignore` agar bukti transfer pelanggan tidak ikut terunggah ke repositori.
  3. Gunakan password admin yang kuat bila website dipublikasikan secara online.

---

## Kontak

- **Instagram**: [`@taaryzka`](https://www.instagram.com/taaryzka/)
- **Jam Operasional**: Selasa – Minggu, 09.00 – 19.00 WIB *(Senin tutup)*
