# Sistem Manajemen Piket Basecamp

Frontend SI PIKET terhubung ke API PHP dan database MySQL. Anggota login menggunakan NIM dan password, administrator login menggunakan username, dan verifikasi email tidak diperlukan. Anggota dapat memasukkan email di halaman anggota untuk menerima pengingat jadwal piket hari ini. Sesi PHP dan opsi remember-me berbasis token acak yang disimpan sebagai hash tetap digunakan. Anggota dapat diedit atau dinonaktifkan tanpa menghapus riwayat.

## Kebutuhan

- PHP 8.1 atau lebih baru dengan ekstensi `pdo_mysql`, `fileinfo`, dan `openssl`
- Composer 2 untuk memasang PHPMailer
- MySQL 8.0+ (atau MariaDB yang kompatibel)
- Browser modern; Tailwind CSS dan font Poppins dimuat dari CDN

## Menjalankan di Windows

Langkah ini berlaku untuk Laragon maupun XAMPP. Jika memakai Laragon, klik **Start All** (atau nyalakan MySQL saja), lalu pilih **Menu > Tools > Path > Add Laragon to Path**. Tutup dan buka kembali PowerShell agar perintah PHP Laragon dikenali. Tidak perlu memindahkan proyek ke folder `www`; jalankan perintah dari folder proyek ini.

1. Pastikan MySQL aktif, lalu impor `database/schema.sql` satu kali. Di Laragon, buka **Menu > MySQL > HeidiSQL**, sambungkan dengan host `127.0.0.1`, port `3306`, user `root`, dan password kosong (pengaturan standar), lalu buka dan jalankan file SQL tersebut. Di XAMPP, gunakan phpMyAdmin (`http://localhost/phpmyadmin`) > **Import**. Kedua cara membuat database `sistem_piket` beserta tabelnya.

   Alternatif lewat PowerShell dari folder proyek:

   ```powershell
   Get-Content -Raw .\database\schema.sql | mysql -u root
   ```

   Bila MySQL meminta password, tambahkan `-p` pada perintah `mysql`.

2. Buka PowerShell baru, pindah ke folder proyek, lalu pasang dependency:

   ```powershell
   cd "C:\Users\ASUS\Documents\!ATHA\PEMROGRAMAN WEB\Sistem Manajamen Piket Basecamp"
   composer install
   ```

   Sesuaikan path `cd` jika folder proyek Anda berbeda. Pastikan `php -v` dan `composer --version` berhasil.

3. Jika memakai MySQL Laragon standar (`127.0.0.1`, port `3306`, user `root`, password kosong), konfigurasi database dapat dilewati. Jika Anda mengatur password MySQL, jalankan ini di PowerShell yang sama sebelum membuat admin:

   ```powershell
   $env:DB_HOST = "127.0.0.1"
   $env:DB_PORT = "3306"
   $env:DB_NAME = "sistem_piket"
   $env:DB_USER = "root"
   $env:DB_PASSWORD = "password-MySQL-Anda"
   ```

4. Buat akun admin. Tentukan username, email opsional untuk notifikasi, dan password minimal 12 karakter:

   ```powershell
   $env:ADMIN_LOGIN = "admin"
   $env:ADMIN_EMAIL = "admin@example.com"
   $env:ADMIN_PASSWORD = "adminetmin"
   php setup.php
   ```

   Pesan `Setup selesai` berarti akun berhasil dibuat. Login administrator menggunakan `admin`, bukan alamat email. Setup hanya dapat dijalankan jika tabel `users` belum berisi akun.

5. Jalankan aplikasi dari folder proyek:

   ```powershell
   php -S 127.0.0.1:8000
   ```

   Buka `http://127.0.0.1:8000/Frontend.html` dan login dengan akun admin tadi. Jangan membuka file HTML langsung dari disk. Jika port `8000` sudah dipakai, gunakan `8001` pada perintah dan alamat browser.

**Notifikasi email.** Email tidak diverifikasi. Anggota mengisi alamat email di halaman anggota; sistem mengirim pengingat saat anggota memiliki jadwal piket hari ini. Admin dapat login tanpa SMTP. Agar notifikasi email terkirim, isi pengaturan berikut di PowerShell sebelum menjalankan cron, menggunakan data dari penyedia email Anda:

```powershell
$env:MAIL_HOST = "smtp.example.com"
$env:MAIL_PORT = "587"
$env:MAIL_ENCRYPTION = "tls"
$env:MAIL_USERNAME = "akun-smtp"
$env:MAIL_PASSWORD = "password-aplikasi-smtp"
$env:MAIL_FROM = "noreply@example.com"
$env:MAIL_FROM_NAME = "SI PIKET Basecamp"
```

Tanpa konfigurasi SMTP, aplikasi tidak dapat mengirim notifikasi email. Tautan aktivasi akun anggota tetap dibuat oleh admin dan dibagikan langsung kepada anggota.
Pastikan variabel SMTP tersedia untuk akun Windows yang menjalankan Task Scheduler, bukan hanya pada sesi PowerShell tempat server web dijalankan.

Folder `uploads/` dibuat otomatis saat foto bukti pertama diunggah. Pastikan PHP memiliki izin tulis ke folder proyek. Untuk unggahan hingga 5 MB, atur `upload_max_filesize = 5M` dan `post_max_size = 6M` di `php.ini`, lalu mulai ulang server PHP.

Untuk database lama, jangan impor ulang `schema.sql`. Buat backup terlebih dahulu. Jika database dibuat sebelum fitur akun email, jalankan `database/migrate_email_accounts.sql`. Jika database masih memakai login lama, jalankan `database/migrate_login_identifier.sql` setelahnya. Untuk mengaktifkan email opsional dan pengingat piket hari ini, jalankan `database/migrate_daily_email_reminders.sql` satu kali setelah tabel `schedules` dan `email_notifications` tersedia. Jalankan migrasi fitur lama lain hanya jika diperlukan:

- Untuk basis data sebelum aturan harian, jalankan `database/migrate_daily_duty.sql` satu kali. Migrasi menyatukan penugasan ganda per anggota/tanggal, menghapus kolom shift lama, dan menghubungkan denda otomatis ke jadwal terkait.
- Untuk basis data sebelum nama kolom diubah, jalankan `database/migrate_division_to_department.sql` satu kali.
- Untuk basis data sebelum rota berulang ditambahkan, jalankan `database/migrate_recurring_schedules.sql` satu kali.

## Aturan piket harian dan denda otomatis

- Rota dapat dibuat sekaligus untuk banyak anggota. Pilih tanggal mulai dan tanggal akhir; anggota dibagi rata pada siklus 14 hari pertama sesuai urutan nama lalu setiap anggota diulang setiap 14 hari sampai tanggal akhir. Rentang maksimal dua tahun dan maksimal 10.000 jadwal per batch.
- Menu **Tukar Jadwal** dapat menukar dua tugas mendatang untuk satu tanggal saja, atau menukar pola giliran kedua seri berulang mulai tanggal yang dipilih sampai akhir rota. Pertukaran permanen ditolak jika jadwal berbenturan dengan tugas lain atau mempunyai riwayat yang tidak dapat dipindahkan.
- Satu anggota mendapat paling banyak satu penugasan untuk satu tanggal. Tidak ada shift/jam piket; tugas dapat diselesaikan kapan saja pada hari tersebut.
- Anggota harus mengirim foto bukti sebelum pergantian tanggal pukul 00.00 WIB. Setelah tanggal tugas berlalu, penugasan yang belum selesai berubah menjadi **Tidak Piket** dan denda **Rp10.000** dicatat otomatis satu kali untuk tanggal tersebut.
- Jalankan `api/cron.php` melalui Windows Task Scheduler setiap **5 menit**. Gunakan `php.exe` dari versi PHP aktif di Laragon atau XAMPP, argumen berupa path lengkap ke `api/cron.php`, dan *Start in* berupa folder proyek. Job ini memproses piket terlewat, mengantrekan pengingat untuk jadwal hari ini satu kali per jadwal, dan mengirim antrean notifikasi email. Pastikan SMTP sudah dikonfigurasi agar email benar-benar terkirim.

## Fitur/API

- `login` menerima `identifier`, `password`, dan `remember_me`. Anggota memakai NIM (contoh `4.41.24.3.08`) dan administrator memakai username `admin`. Pendaftaran mandiri dinonaktifkan dan verifikasi email tidak diperlukan.
- `POST ...?action=activate` menerima email, token undangan admin, dan password buatan anggota.
- Admin: `POST` action `members` (tambah), `PUT` action `members` (edit profil/status), `POST` action `members-activation` (buat tautan aktivasi/reset), `members-import` (impor 1-500 anggota), `schedules`, `swap-schedules`, `fines`, dan `payments`.
- `GET api/index.php?action=me`, `POST ...?action=logout`, dan `GET ...?action=bootstrap`.
- Anggota: `POST api/index.php?action=complete-duty` dengan `schedule_id` dan file `proof` (JPG/PNG/WebP, maksimal 5 MB)
- Anggota: `PUT api/index.php?action=member-email` untuk menyimpan atau menghapus email notifikasi.
- Semua operasi yang mengubah data memerlukan token CSRF sesi pada header `X-CSRF-Token`.

Anggota dibuat atau diaktifkan oleh admin dan masuk ke rekap anggota setelah akun disimpan. Login anggota menggunakan NIM, misalnya `4.41.24.3.08`, bukan alamat email. Pengingat jadwal hari ini serta notifikasi jadwal, denda, dan pembayaran dikirim melalui SMTP dari antrean `email_notifications`; cron mencoba kembali email yang belum terkirim. Anggota yang memiliki histori tidak dapat dihapus permanen; ubah status menjadi **Nonaktif**.
