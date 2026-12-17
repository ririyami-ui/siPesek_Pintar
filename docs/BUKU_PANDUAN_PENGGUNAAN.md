# Buku Panduan Penggunaan Aplikasi Sekolah Pintar

> Dokumen ini adalah panduan penggunaan aplikasi **Sekolah Pintar (Smart School)**.  
> Tempat penempatan tangkapan layar (screenshot) ditandai dengan blok **[SCREENSHOT]**. Simpan file gambar pada folder `docs/images/manual/` lalu sesuaikan nama filenya.

---

## Daftar Isi

1. [Panduan Instalasi](#1-panduan-instalasi)
   - 1.1 [Kebutuhan Sistem](#11-kebutuhan-sistem)
   - 1.2 [Instalasi di Server / Lokal (Laravel + Vite)](#12-instalasi-di-server--lokal-laravel--vite)
   - 1.3 [Konfigurasi Environment (.env)](#13-konfigurasi-environment-env)
   - 1.4 [Migrasi Database & Storage](#14-migrasi-database--storage)
   - 1.5 [Menjalankan Aplikasi (Development)](#15-menjalankan-aplikasi-development)
   - 1.6 [Build Produksi](#16-build-produksi)
   - 1.7 [Pembaruan Aplikasi (Deploy Update)](#17-pembaruan-aplikasi-deploy-update)
2. [Tahap Awal Penggunaan](#2-tahap-awal-penggunaan)
   - 2.1 [Login ke Aplikasi](#21-login-ke-aplikasi)
   - 2.2 [Peran Pengguna (Role)](#22-peran-pengguna-role)
   - 2.3 [Pengaturan Awal oleh Admin](#23-pengaturan-awal-oleh-admin)
   - 2.4 [Pengaturan Profil Sekolah & Pengguna](#24-pengaturan-profil-sekolah--pengguna)
   - 2.5 [Instalasi PWA (Aplikasi di HP/Desktop)](#25-instalasi-pwa-aplikasi-di-hpdesktop)
3. [Panduan Fitur Aplikasi (Keseluruhan)](#3-panduan-fitur-aplikasi-keseluruhan)
   - 3.1 [Dashboard](#31-dashboard)
   - 3.2 [Modul Perencanaan](#32-modul-perencanaan)
   - 3.3 [Modul Akademik](#33-modul-akademik)
   - 3.4 [Modul Kedisiplinan](#34-modul-kedisiplinan)
   - 3.5 [Modul Analisis & Rekap](#35-modul-analisis--rekap)
   - 3.6 [Modul Perwalian (Wali Kelas)](#36-modul-perwalian-wali-kelas)
   - 3.7 [Master Data / Data Saya](#37-master-data--data-saya)
   - 3.8 [Portal Perpustakaan](#38-portal-perpustakaan)
   - 3.9 [Portal Siswa](#39-portal-siswa)
   - 3.10 [Portal Orang Tua](#310-portal-orang-tua)
   - 3.11 [Pengumuman, Notifikasi, dan PWA](#311-pengumuman-notifikasi-dan-pwa)
4. [Panduan Cetak / Ekspor PDF & Excel](#4-panduan-cetak--ekspor-pdf--excel)
5. [Troubleshooting (Masalah Umum)](#5-troubleshooting-masalah-umum)
6. [Catatan Teknis Singkat](#6-catatan-teknis-singkat)

---

## 1. Panduan Instalasi

### 1.1 Kebutuhan Sistem

Pastikan server/komputer memenuhi kebutuhan berikut:

| Komponen | Kebutuhan |
|---|---|
| PHP | PHP 8.3+ (sesuai `composer.json`) |
| Composer | Composer 2.x |
| Node.js | Node.js 18+ (disarankan LTS) |
| NPM | NPM 9+ |
| Database | MySQL/MariaDB (atau database yang didukung Laravel) |
| Web Server | Apache/Nginx (produksi) atau `php artisan serve` (lokal) |
| Ekstensi PHP umum | `mbstring`, `openssl`, `pdo`, `pdo_mysql`, `fileinfo`, `gd`/`imagick` (sesuai kebutuhan), `zip` |

> **[SCREENSHOT: Halaman cek versi PHP/Composer/Node di terminal]**  
> `![Cek versi lingkungan](images/manual/01-cek-versi-lingkungan.png)`

### 1.2 Instalasi di Server / Lokal (Laravel + Vite)

1. **Salin source code** aplikasi ke folder server.
2. Buka terminal di folder proyek (root proyek: folder yang berisi `artisan`, `composer.json`, `package.json`).
3. **Install dependensi PHP**:
   ```bash
   composer install
   ```
4. **Install dependensi frontend**:
   ```bash
   npm install
   ```
5. **Siapkan file environment**:
   - Jika ada `.env.example`: salin menjadi `.env`.
   - Jika belum ada: buat file `.env` sesuai konfigurasi Laravel standar dan sesuaikan nilai-nilainya.
   ```bash
   copy .env.example .env
   ```
   *(Linux/Mac: `cp .env.example .env`)*

6. **Generate application key**:
   ```bash
   php artisan key:generate
   ```

> **[SCREENSHOT: Proses composer install / npm install berhasil]**  
> `![Instalasi dependensi](images/manual/02-instalasi-dependensi.png)`

### 1.3 Konfigurasi Environment (.env)

Atur nilai penting pada `.env`:

```env
APP_NAME="Sekolah Pintar"
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000

# Lokasi/kota untuk tanda tangan dokumen PDF
APP_CITY="NamaKota"

APP_LOCALE=id

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=nama_database
DB_USERNAME=user_database
DB_PASSWORD=password_database
```

Catatan:
- `APP_CITY` dipakai sebagai kota pada tanda tangan PDF (contoh: rekap absensi).
- `APP_URL` sesuaikan dengan alamat domain/server.
- Untuk produksi: set `APP_ENV=production` dan `APP_DEBUG=false`.

> **[SCREENSHOT: Contoh konfigurasi .env]**  
> `![Konfigurasi env](images/manual/03-konfigurasi-env.png)`

### 1.4 Migrasi Database & Storage

1. Buat database kosong sesuai nama di `.env`.
2. Jalankan migrasi:
   ```bash
   php artisan migrate
   ```
3. (Jika tersedia seeder dan dibutuhkan data awal) jalankan seeder sesuai kebutuhan:
   ```bash
   php artisan db:seed
   ```
4. Buat symbolic link storage (untuk file upload/logo/foto):
   ```bash
   php artisan storage:link
   ```

> **[SCREENSHOT: Hasil migrate berhasil]**  
> `![Migrasi database](images/manual/04-migrasi-database.png)`

### 1.5 Menjalankan Aplikasi (Development)

Jalankan backend dan frontend (dua terminal):

**Terminal 1 — Laravel:**
```bash
php artisan serve
```

**Terminal 2 — Vite (frontend):**
```bash
npm run dev
```

Buka browser ke alamat yang ditampilkan (umumnya `http://127.0.0.1:8000`).

> **[SCREENSHOT: Tampilan terminal menjalankan artisan serve dan npm run dev]**  
> `![Menjalankan aplikasi dev](images/manual/05-run-dev.png)`

### 1.6 Build Produksi

1. Build asset frontend:
   ```bash
   npm run build
   ```
2. Pastikan folder `public/build/` terisi hasil build.
3. Optimasi Laravel (disarankan di produksi):
   ```bash
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   ```
4. Pastikan web server mengarah ke folder `public/`.

> **[SCREENSHOT: Hasil npm run build berhasil]**  
> `![Build produksi](images/manual/06-build-produksi.png)`

### 1.7 Pembaruan Aplikasi (Deploy Update)

Saat ada update kode:

1. Upload/ambil kode terbaru.
2. Jalankan (jika ada perubahan dependensi):
   ```bash
   composer install
   npm install
   ```
3. Jalankan migrasi jika ada perubahan database:
   ```bash
   php artisan migrate
   ```
4. Build frontend:
   ```bash
   npm run build
   ```
5. Upload seluruh isi `public/build/` ke server (jika build dilakukan lokal).
6. Bersihkan cache Laravel setelah update:
   ```bash
   php artisan optimize:clear
   php artisan config:cache
   ```
7. Lakukan hard refresh browser (`Ctrl+F5`) agar asset terbaru termuat.

> **[SCREENSHOT: Checklist deploy update]**  
> `![Deploy update](images/manual/07-deploy-update.png)`

---

## 2. Tahap Awal Penggunaan

### 2.1 Login ke Aplikasi

1. Buka alamat aplikasi di browser.
2. Masukkan akun (email/username sesuai konfigurasi sistem) dan password.
3. Klik **Masuk/Login**.
4. Setelah login, pengguna akan diarahkan ke halaman sesuai perannya (role).

> **[SCREENSHOT: Halaman Login]**  
> `![Halaman login](images/manual/08-login.png)`

### 2.2 Peran Pengguna (Role)

Aplikasi memiliki beberapa peran dengan tampilan/menu yang berbeda:

| Role | Keterangan | Arah Halaman Awal |
|---|---|---|
| **Admin / Adminer** | Pengelola sistem, master data, monitoring, pengaturan sekolah | Dashboard utama (`/`) |
| **Guru** | Guru mapel; dapat juga menjadi Wali Kelas jika ditugaskan | Dashboard guru (`/`) |
| **Pustakawan (Librarian)** | Pengelola perpustakaan | Portal perpustakaan (`/library/dashboard`) |
| **Siswa** | Melihat jadwal, kehadiran, nilai, tugas, pelanggaran, perpustakaan, laporan | Portal siswa (`/siswa`) |
| **Orang Tua** | Melihat data anak (jadwal, kehadiran, nilai, tugas, pelanggaran, laporan) | Portal orang tua (`/orangtua`) |

> **[SCREENSHOT: Contoh dashboard berdasarkan role]**  
> `![Dashboard per role](images/manual/09-dashboard-role.png)`

### 2.3 Pengaturan Awal oleh Admin

Urutan pengaturan awal yang disarankan:

1. **Login sebagai Admin**.
2. Buka **Master Data**.
3. Lengkapi data dasar secara berurutan:
   - Data sekolah/profil sekolah (nama sekolah, kepala sekolah, NIP, alamat, logo, tahun ajaran, semester aktif, dll.).
   - Data kelas/rombel.
   - Data mata pelajaran.
   - Data guru (termasuk akun guru).
   - Data siswa.
   - Penugasan guru mengajar (guru–mapel–kelas).
   - Jadwal pelajaran.
4. Pastikan **Tahun Ajaran** dan **Semester Aktif** sudah benar.
5. Jika ada wali kelas, tetapkan wali kelas pada rombel.

> **[SCREENSHOT: Menu Master Data - tab data sekolah]**  
> `![Master data sekolah](images/manual/10-master-data-sekolah.png)`

> **[SCREENSHOT: Master Data - data kelas/siswa/guru]**  
> `![Master data kelas siswa guru](images/manual/11-master-data-kelas-siswa-guru.png)`

### 2.4 Pengaturan Profil Sekolah & Pengguna

- **Profil Sekolah** (umumnya dikelola admin): nama sekolah, NPSN/NSS, alamat, kepala sekolah, NIP, logo, semester aktif, tahun ajaran, hari sekolah.
- **Profil Pengguna**: data akun/pengguna yang sedang login.
- Data profil sekolah dipakai pada kop/tanda tangan dokumen PDF.

Langkah umum:
1. Buka menu profil/pengaturan profil.
2. Isi data yang diperlukan.
3. Simpan perubahan.

> **[SCREENSHOT: Form profil sekolah/pengguna]**  
> `![Profil sekolah](images/manual/12-profil-sekolah.png)`

### 2.5 Instalasi PWA (Aplikasi di HP/Desktop)

Aplikasi mendukung PWA (Progressive Web App) sehingga bisa dipasang seperti aplikasi.

1. Buka aplikasi di browser (Chrome/Edge/Android).
2. Pada menu **Tentang Aplikasi** atau prompt instalasi, klik **Install/Tambahkan ke Layar Utama**.
3. Ikuti instruksi browser.
4. Setelah terpasang, aplikasi bisa dibuka dari ikon di layar utama.

> **[SCREENSHOT: Tombol install PWA]**  
> `![Install PWA](images/manual/13-install-pwa.png)`

---

## 3. Panduan Fitur Aplikasi (Keseluruhan)

### 3.1 Dashboard

**Menu:** `Dashboard` (`/`)

Fungsi:
- Ringkasan informasi utama pengguna.
- Akses cepat ke fitur penting.
- Informasi/jadwal/kegiatan sesuai role.

> **[SCREENSHOT: Dashboard utama]**  
> `![Dashboard](images/manual/14-dashboard.png)`

### 3.2 Modul Perencanaan

#### A. Jadwal Mengajar
**Menu:** `Jadwal Mengajar` (`/jadwal`)  
Digunakan untuk melihat/mengelola jadwal mengajar.

> **[SCREENSHOT: Halaman Jadwal Mengajar]**  
> `![Jadwal Mengajar](images/manual/15-jadwal-mengajar.png)`

#### B. Program Mengajar
**Menu:** `Program Mengajar` (`/program-mengajar`)  
Digunakan untuk menyusun/menampilkan program mengajar guru.

> **[SCREENSHOT: Halaman Program Mengajar]**  
> `![Program Mengajar](images/manual/16-program-mengajar.png)`

#### C. Penyusunan RPP
**Menu:** `Penyusunan RPP` (`/rpp`)  
Digunakan untuk menyusun RPP (termasuk dukungan generator/format sesuai sistem).

> **[SCREENSHOT: Halaman Penyusunan RPP]**  
> `![Penyusunan RPP](images/manual/17-rpp.png)`

#### D. Generator LKPD
**Menu:** `Generator LKPD` (`/lkpd-generator`)  
Membantu membuat LKPD.

> **[SCREENSHOT: Generator LKPD]**  
> `![Generator LKPD](images/manual/18-lkpd.png)`

#### E. Generator Bahan Ajar
**Menu:** `Generator Bahan Ajar` (`/handout-generator`)  
Membantu membuat bahan ajar/handout.

> **[SCREENSHOT: Generator Bahan Ajar]**  
> `![Generator Bahan Ajar](images/manual/19-bahan-ajar.png)`

#### F. Generator Soal
**Menu:** `Generator Soal` (`/quiz-generator`)  
Membantu membuat soal/quiz.

> **[SCREENSHOT: Generator Soal]**  
> `![Generator Soal](images/manual/20-generator-soal.png)`

#### G. Penugasan Siswa (Guru)
**Menu:** `Penugasan Siswa` (`/penugasan`)  
Digunakan guru untuk mengelola tugas siswa.

> **[SCREENSHOT: Penugasan Siswa]**  
> `![Penugasan Siswa](images/manual/21-penugasan.png)`

### 3.3 Modul Akademik

#### A. Absensi Siswa (Guru)
**Menu:** `Absensi Siswa` (`/absensi`)  
Guru mencatat kehadiran siswa per sesi/mapel.

Langkah umum:
1. Pilih kelas/mapel/sesi/jam yang sesuai.
2. Tandai status kehadiran siswa (Hadir, Sakit, Izin, Alpha).
3. Simpan absensi.

> **[SCREENSHOT: Halaman Absensi Siswa]**  
> `![Absensi Siswa](images/manual/22-absensi.png)`

#### B. Monitoring Absensi (Admin)
**Menu:** `Monitoring Absensi` (`/monitoring-absensi`)  
Admin memantau absensi.

> **[SCREENSHOT: Monitoring Absensi]**  
> `![Monitoring Absensi](images/manual/23-monitoring-absensi.png)`

#### C. Absensi Terlewat
**Menu:** `Absensi Terlewat` (`/absensi-terlewat`)  
Menampilkan/menangani absensi yang belum terisi/terlewat.

> **[SCREENSHOT: Absensi Terlewat]**  
> `![Absensi Terlewat](images/manual/24-absensi-terlewat.png)`

#### D. Jurnal Mengajar
**Menu:** `Jurnal Mengajar` (`/jurnal`)  
Mencatat jurnal pembelajaran.

> **[SCREENSHOT: Jurnal Mengajar]**  
> `![Jurnal Mengajar](images/manual/25-jurnal.png)`

#### E. Input Nilai (Guru)
**Menu:** `Input Nilai` (`/nilai`)  
Guru menginput nilai siswa.

> **[SCREENSHOT: Input Nilai]**  
> `![Input Nilai](images/manual/26-input-nilai.png)`

#### F. Monitoring Nilai (Admin)
**Menu:** `Monitoring Nilai` (`/monitoring-nilai`)  
Admin memantau nilai.

> **[SCREENSHOT: Monitoring Nilai]**  
> `![Monitoring Nilai](images/manual/27-monitoring-nilai.png)`

#### G. Penilaian KKTP
**Menu:** `Penilaian KKTP` (`/penilaian-kktp`)  
Digunakan untuk penilaian berbasis KKTP.

> **[SCREENSHOT: Penilaian KKTP]**  
> `![Penilaian KKTP](images/manual/28-penilaian-kktp.png)`

#### H. Analisis Ulangan Harian
**Menu:** `Analisis Ulangan Harian` (`/analisis-ulangan-harian`)  
Analisis butir soal/hasil ulangan harian.

> **[SCREENSHOT: Analisis Ulangan Harian]**  
> `![Analisis Ulangan Harian](images/manual/29-analisis-ulangan-harian.png)`

### 3.4 Modul Kedisiplinan

#### A. Catatan Pelanggaran
**Menu:** `Catatan Pelanggaran` (`/pelanggaran`)  
Mencatat pelanggaran siswa.

> **[SCREENSHOT: Catatan Pelanggaran]**  
> `![Catatan Pelanggaran](images/manual/30-pelanggaran.png)`

#### B. Leaderboard
**Menu:** `Leaderboard` (`/leaderboard`)  
Menampilkan peringkat/rekap terkait kedisiplinan/prestasi sesuai pengaturan aplikasi.

> **[SCREENSHOT: Leaderboard]**  
> `![Leaderboard](images/manual/31-leaderboard.png)`

### 3.5 Modul Analisis & Rekap

#### A. Rekapitulasi
**Menu:** `Rekapitulasi` (`/rekapitulasi`)  
Menampilkan rekap kehadiran, jurnal, nilai, dan pelanggaran (sesuai tab yang tersedia).

Fitur umum:
- Filter kelas/mapel/periode.
- Tab rekap (mis. kehadiran, jurnal, nilai, pelanggaran).
- Ekspor/unduh laporan (Excel/PDF sesuai fitur).

> **[SCREENSHOT: Rekapitulasi - tab Kehadiran]**  
> `![Rekapitulasi Kehadiran](images/manual/32-rekapitulasi-kehadiran.png)`

#### B. Rekap Individu
**Menu:** `Rekap Individu` (`/rekap-individu`)  
Rekap per siswa (nilai, kehadiran, pelanggaran, catatan).

> **[SCREENSHOT: Rekap Individu]**  
> `![Rekap Individu](images/manual/33-rekap-individu.png)`

#### C. Analisis Kelas
**Menu:** `Analisis Kelas` (`/analisis-kelas`)  
Analisis performa kelas.

> **[SCREENSHOT: Analisis Kelas]**  
> `![Analisis Kelas](images/manual/34-analisis-kelas.png)`

#### D. Sistem Peringatan Dini
**Menu:** `Sistem Peringatan Dini` (`/sistem-peringatan`)  
Menampilkan indikator/peringatan siswa berisiko (berdasarkan data kehadiran/nilai/pelanggaran).

> **[SCREENSHOT: Sistem Peringatan Dini]**  
> `![Sistem Peringatan Dini](images/manual/35-early-warning.png)`

#### E. Portofolio Guru
**Menu:** `Portofolio Guru` (`/portfolio`)  
Dokumentasi/portofolio guru.

> **[SCREENSHOT: Portofolio Guru]**  
> `![Portofolio Guru](images/manual/36-portofolio.png)`

#### F. Kartu Kendali Tugas
**Menu:** `Kartu Kendali Tugas` (`/kartu-kendali`)  
Kartu kendali penugasan/tugas.

> **[SCREENSHOT: Kartu Kendali Tugas]**  
> `![Kartu Kendali Tugas](images/manual/37-kartu-kendali.png)`

#### G. Laporan Orang Tua
**Menu:** `Laporan Orang Tua` (`/monitoring-laporan-ortu`)  
Monitoring laporan untuk orang tua.

> **[SCREENSHOT: Laporan Orang Tua]**  
> `![Laporan Orang Tua](images/manual/38-laporan-ortu.png)`

#### H. Pengumuman Sekolah
**Menu:** `Pengumuman Sekolah` (`/pengumuman`)  
Pengelolaan/publikasi pengumuman.

> **[SCREENSHOT: Pengumuman Sekolah]**  
> `![Pengumuman Sekolah](images/manual/39-pengumuman.png)`

#### I. Instalasi Aplikasi
**Menu:** `Instalasi Aplikasi` (`/instalasi-aplikasi`)  
Informasi instalasi aplikasi/PWA di perangkat.

> **[SCREENSHOT: Instalasi Aplikasi]**  
> `![Instalasi Aplikasi](images/manual/40-instalasi-aplikasi.png)`

### 3.6 Modul Perwalian (Wali Kelas)

**Menu:** `Wali Kelas` (`/wali-kelas`) — muncul jika pengguna adalah wali kelas yang ditugaskan.

Fungsi utama:
- Monitoring kelas binaan.
- Ringkasan kehadiran harian/sesi.
- Riwayat ketidakhadiran.
- Rekap pelanggaran kelas.
- Unduh rekap absensi bulanan (PDF).

Langkah unduh PDF absensi bulanan:
1. Buka menu **Wali Kelas**.
2. Pilih **Bulan** dan **Tahun**.
3. Klik **Unduh PDF Bulanan**.
4. PDF akan terunduh.

Isi PDF absensi (format saat ini):
- Ringkasan keseluruhan.
- Rekap ringkas per bulan (angka).
- Matriks kehadiran per bulan (pecah per bulan; header tabel berulang saat lanjut halaman).
- Tanda tangan Kepala Sekolah dan Wali Kelas.

> **[SCREENSHOT: Halaman Wali Kelas]**  
> `![Wali Kelas](images/manual/41-wali-kelas.png)`

> **[SCREENSHOT: Contoh PDF Rekap Absensi]**  
> `![PDF Rekap Absensi](images/manual/42-pdf-rekap-absensi.png)`

### 3.7 Master Data / Data Saya

**Admin:** `Master Data` (`/master-data`)  
**Guru:** `Data Saya` (`/master-data`)

Fungsi (tergantung role):
- Admin: kelola data sekolah, guru, siswa, kelas, mapel, jadwal, penugasan, dan data pendukung lainnya.
- Guru: melihat/mengelola data yang relevan untuk dirinya.

> **[SCREENSHOT: Master Data Admin]**  
> `![Master Data Admin](images/manual/43-master-data-admin.png)`

> **[SCREENSHOT: Data Saya Guru]**  
> `![Data Saya Guru](images/manual/44-data-saya-guru.png)`

### 3.8 Portal Perpustakaan

**Role:** Pustakawan (`/library/dashboard`) / akses admin ke menu perpustakaan.

Menu:
- **Dashboard Perpustakaan** (`/library/dashboard`)
- **Katalog Buku** (`/library/books`)
- **Peminjaman** (`/library/loans`)

> **[SCREENSHOT: Dashboard Perpustakaan]**  
> `![Dashboard Perpustakaan](images/manual/45-library-dashboard.png)`

> **[SCREENSHOT: Katalog Buku]**  
> `![Katalog Buku](images/manual/46-library-books.png)`

> **[SCREENSHOT: Manajemen Peminjaman]**  
> `![Peminjaman Buku](images/manual/47-library-loans.png)`

### 3.9 Portal Siswa

**Role:** Siswa (akses `/siswa`)

Menu:
- Dashboard Siswa
- Jadwal (`/siswa/jadwal`)
- Kehadiran (`/siswa/kehadiran`)
- Nilai (`/siswa/nilai`)
- Tugas (`/siswa/tugas`)
- Pelanggaran (`/siswa/pelanggaran`)
- Perpustakaan (`/siswa/perpustakaan`)
- Laporan (`/siswa/laporan`)

> **[SCREENSHOT: Dashboard Siswa]**  
> `![Dashboard Siswa](images/manual/48-siswa-dashboard.png)`

> **[SCREENSHOT: Halaman Kehadiran/Nilai Siswa]**  
> `![Siswa Kehadiran Nilai](images/manual/49-siswa-kehadiran-nilai.png)`

### 3.10 Portal Orang Tua

**Role:** Orang Tua (akses `/orangtua`)

Menu:
- Dashboard Orang Tua
- Jadwal (`/orangtua/jadwal`)
- Kehadiran (`/orangtua/kehadiran`)
- Nilai (`/orangtua/nilai`)
- Tugas (`/orangtua/tugas`)
- Pelanggaran (`/orangtua/pelanggaran`)
- Perpustakaan (`/orangtua/perpustakaan`)
- Laporan (`/orangtua/laporan`)

> **[SCREENSHOT: Dashboard Orang Tua]**  
> `![Dashboard Orang Tua](images/manual/50-orangtua-dashboard.png)`

### 3.11 Pengumuman, Notifikasi, dan PWA

- **Pengumuman**: admin/guru (sesuai akses) dapat melihat/mengelola pengumuman.
- **Notifikasi**: aplikasi memiliki dukungan notifikasi/pengingatan (tergantung izin browser/perangkat).
- **Mode offline/PWA**: aplikasi memiliki service worker dan indikator offline; beberapa fungsi tetap membutuhkan koneksi server.

> **[SCREENSHOT: Popup/widget pengumuman]**  
> `![Pengumuman](images/manual/51-pengumuman-popup.png)`

> **[SCREENSHOT: Izin notifikasi browser]**  
> `![Notifikasi browser](images/manual/52-notifikasi-browser.png)`

---

## 4. Panduan Cetak / Ekspor PDF & Excel

Beberapa modul menyediakan ekspor/cetak. Contoh yang tersedia di aplikasi:

| Fitur | Format | Lokasi | Catatan |
|---|---|---|---|
| Rekap Absensi Bulanan (Wali Kelas) | PDF | Wali Kelas → "Unduh PDF Bulanan" | PDF server-side (DomPDF), periode bulanan/rentang didukung endpoint |
| Rekapitulasi Kehadiran | Excel/PDF (sesuai tombol) | Rekapitulasi → tab Kehadiran | Ekspor dari halaman rekap |
| Rekap Individu | PDF | Rekap Individu | Rekap portofolio siswa |
| Laporan lain (jurnal/nilai/pelanggaran/kartu kendali/dll.) | PDF/Excel/Word sesuai modul | Menu terkait | Tergantung modul |

> **[SCREENSHOT: Contoh tombol ekspor PDF/Excel]**  
> `![Tombol ekspor](images/manual/53-export-pdf-excel.png)`

**Tips cetak PDF:**
- Pastikan data periode (bulan/tahun/semester/tahun ajaran) sudah benar.
- Jika kop surat belum benar (nama sekolah/kepala sekolah), periksa **Profil Sekolah** di Master Data/Admin.
- Jika kota tanda tangan salah/kosong, set `APP_CITY` di `.env` lalu jalankan `php artisan config:clear`.

---

## 5. Troubleshooting (Masalah Umum)

### A. Tidak bisa login
- Pastikan email/username dan password benar.
- Pastikan server backend berjalan dan database terhubung.
- Cek `APP_URL` dan konfigurasi session/database di `.env`.

### B. Halaman kosong / error setelah update
- Jalankan:
  ```bash
  npm run build
  php artisan optimize:clear
  ```
- Pastikan `public/build/` hasil build terbaru sudah ter-upload.
- Hard refresh browser (`Ctrl+F5`).

### C. PDF gagal diunduh / kop tidak sesuai
- Pastikan user punya akses ke kelas/mapel.
- Pastikan profil sekolah admin sudah terisi.
- Pastikan `APP_CITY` di `.env` terisi.
- Jalankan:
  ```bash
  php artisan config:clear
  php artisan config:cache
  ```

### D. Error 403 (Forbidden) saat akses data
- Periksa role user (admin/guru/wali kelas).
- Beberapa endpoint hanya untuk admin (mis. manajemen/assignment tertentu).
- Untuk guru, pastikan penugasan mapel/kelas sudah diatur admin.

### E. Upload/logo/file tidak tampil
- Pastikan sudah menjalankan:
  ```bash
  php artisan storage:link
  ```
- Pastikan permission folder `storage/` dan `bootstrap/cache/` writable.

### F. Data jadwal/absensi/nilai tidak muncul
- Pastikan master data sudah lengkap (kelas, siswa, mapel, guru, penugasan, jadwal).
- Pastikan filter periode/semester/tahun ajaran sesuai.

> **[SCREENSHOT: Contoh pesan error umum]**  
> `![Troubleshooting](images/manual/54-troubleshooting.png)`

---

## 6. Catatan Teknis Singkat

- **Backend:** Laravel (PHP 8.3+), Sanctum auth, DomPDF.
- **Frontend:** React + Vite + Tailwind.
- **Mode UI:** mendukung tema terang/gelap (dark mode) dan PWA.
- **Penting saat deploy:** jika mengubah `config/*.php` atau `.env` yang dipakai config, jalankan `php artisan config:clear` (dan `config:cache` di produksi).

---

## Checklist Screenshot yang Perlu Disiapkan

Buat folder: `docs/images/manual/`

Daftar file screenshot yang direkomendasikan:
- `01-cek-versi-lingkungan.png`
- `02-instalasi-dependensi.png`
- `03-konfigurasi-env.png`
- `04-migrasi-database.png`
- `05-run-dev.png`
- `06-build-produksi.png`
- `07-deploy-update.png`
- `08-login.png`
- `09-dashboard-role.png`
- `10-master-data-sekolah.png`
- `11-master-data-kelas-siswa-guru.png`
- `12-profil-sekolah.png`
- `13-install-pwa.png`
- `14-dashboard.png`
- `15-jadwal-mengajar.png`
- `16-program-mengajar.png`
- `17-rpp.png`
- `18-lkpd.png`
- `19-bahan-ajar.png`
- `20-generator-soal.png`
- `21-penugasan.png`
- `22-absensi.png`
- `23-monitoring-absensi.png`
- `24-absensi-terlewat.png`
- `25-jurnal.png`
- `26-input-nilai.png`
- `27-monitoring-nilai.png`
- `28-penilaian-kktp.png`
- `29-analisis-ulangan-harian.png`
- `30-pelanggaran.png`
- `31-leaderboard.png`
- `32-rekapitulasi-kehadiran.png`
- `33-rekap-individu.png`
- `34-analisis-kelas.png`
- `35-early-warning.png`
- `36-portofolio.png`
- `37-kartu-kendali.png`
- `38-laporan-ortu.png`
- `39-pengumuman.png`
- `40-instalasi-aplikasi.png`
- `41-wali-kelas.png`
- `42-pdf-rekap-absensi.png`
- `43-master-data-admin.png`
- `44-data-saya-guru.png`
- `45-library-dashboard.png`
- `46-library-books.png`
- `47-library-loans.png`
- `48-siswa-dashboard.png`
- `49-siswa-kehadiran-nilai.png`
- `50-orangtua-dashboard.png`
- `51-pengumuman-popup.png`
- `52-notifikasi-browser.png`
- `53-export-pdf-excel.png`
- `54-troubleshooting.png`

---

*Dokumen ini dibuat berdasarkan struktur menu/route aplikasi yang ada di kode sumber. Jika ada penambahan fitur baru, perbarui bagian menu dan screenshot terkait.*