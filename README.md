# Sistem Informasi Pemeriksaan Holter ECG — Kardiologi RSPAD Gatot Soebroto

Aplikasi web berbasis **Laravel 11** untuk pencatatan, pengarsipan, pemantauan statistik, dan pencetakan hasil pemeriksaan **BTL CardioPoint Holter ECG** di lingkungan Kardiologi **RSPAD Gatot Soebroto**.

Aplikasi ini juga dilengkapi fitur **Scan & Ekstraksi Otomatis** berbasis **Google Gemini Vision API** untuk membaca lembar hasil pemeriksaan Holter ECG (format PDF maupun foto/scan kertas, termasuk tulisan tangan dan stempel dokter) dan mengisikannya langsung ke dalam formulir pemeriksaan.

---

## Fitur Utama

- **Autentikasi Petugas**: Login dan logout berbasis session Laravel.
- **Dashboard Monitoring**:
  - Ringkasan total arsip pemeriksaan, jumlah pemeriksaan bulan berjalan, persentase periode, dan rata-rata kualitas sinyal.
  - Filter data berdasarkan periode (*Semua*, *Hari Ini*, *7 Hari Terakhir*, *Bulan Ini*, *Tahun Ini*, serta rentang tanggal *Custom*) dan kategori kualitas sinyal (`>= 90%`, `70% - 89%`, `< 70%`).
- **Statistik & Visualisasi**:
  - Grafik tren jumlah pemeriksaan 6 bulan terakhir (Chart.js).
  - Distribusi pasien berdasarkan jenis kelamin dan kategori kualitas sinyal.
  - Rekap Top 5 dokter pemeriksa.
- **Manajemen Data Pemeriksaan Holter ECG (CRUD)**:
  - Pencarian cepat berdasarkan **Nama Pasien** atau **No. RM**.
  - Perhitungan **durasi rekaman otomatis** dari waktu mulai dan waktu selesai.
  - Penyimpanan metrik lengkap mesin BTL CardioPoint dalam struktur JSON (`Heart Rate`, `Pauses`, `Atrial Fibrillation / Flutter`, `Bradycardia`, `ST Segment`, `Ventricular Ectopy`, `Supraventricular Ectopy`).
  - Pencatatan temuan klinis (`Medical Findings`, `Conclusion`, `Suggestion`) dan integrasi master data **Dokter** (nama, jabatan, dan No. SIP).
- **Scan & Ekstraksi Otomatis (AI Vision + Fallback Lokal)**:
  - Mendukung unggah file `PDF`, `JPG`, `JPEG`, `PNG`, dan `WEBP` (maksimal `15 MB`).
  - Mengekstrak identitas pasien, informasi rekaman, metrik mesin, stempel dokter, serta catatan tulisan tangan ke dalam form secara otomatis.
  - Memberikan penilaian keterbacaan/kualitas dokumen (`jelas`, `kurang_jelas`, `tidak_terbaca`).
- **Cetak Laporan Medis**: Format cetak laporan pemeriksaan Holter ECG siap print atau simpan ke PDF.

---

## Teknologi yang Digunakan

- **Backend**: PHP `^8.2`, Laravel `^11.0`
- **Frontend**: Blade Template, Tailwind CSS, Chart.js, SweetAlert2
- **Database**: SQLite (default) atau MySQL/MariaDB
- **AI Vision Integration**: Google Gemini API (`v1beta` `generateContent`)
- **Fallback Pembacaan Lokal**: PDF.js & OCR browser (`public/js/holter-scanner.js`)

---

## Instalasi & Menjalankan Project

### Prasyarat
- PHP >= 8.2 (beserta ekstensi standar Laravel seperti `pdo`, `mbstring`, `openssl`, `curl`, `fileinfo`)
- Composer
- Node.js & NPM (opsional, untuk build aset Vite)
- Database SQLite atau MySQL

### Langkah Instalasi

1. **Clone repository**
   ```bash
   git clone <URL-REPO-ANDA>
   cd kardiologi-rspad
   ```

2. **Install dependensi PHP**
   ```bash
   composer install
   ```

3. **Salin konfigurasi environment & generate application key**
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   *(Di Windows PowerShell, gunakan `Copy-Item .env.example .env`)*

4. **Konfigurasi database di `.env`**
   - Untuk **SQLite** (default): pastikan file `database/database.sqlite` tersedia dan `DB_CONNECTION=sqlite`.
   - Untuk **MySQL**: sesuaikan `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD`.

5. **Jalankan migrasi dan seeder**
   ```bash
   php artisan migrate --seed
   ```

6. **Jalankan server aplikasi**
   ```bash
   php artisan serve
   ```
   Akses aplikasi melalui `http://127.0.0.1:8000`.

### Akun Default (Hasil Seeder)
Setelah menjalankan `php artisan migrate --seed`, akun bawaan yang dibuat oleh `UserSeeder`:
- **Email**: `admin@rspad.id`
- **Password**: `password123`

> **Catatan Keamanan:** Segera ganti password akun default sebelum aplikasi digunakan di lingkungan produksi.

---

## Integrasi API Key (Google Gemini Vision API)

Fitur scan otomatis lembar hasil Holter ECG (`POST /kardiologi/holter/scan`) terintegrasi dengan **Google Gemini API** untuk membaca dokumen PDF maupun foto/scan hasil BTL CardioPoint secara akurat.

### 1. Cara Mendapatkan API Key
1. Buka [Google AI Studio — API Keys](https://aistudio.google.com/apikey) dan login dengan akun Google Anda.
2. Klik **Create API key** lalu pilih atau buat Google Cloud Project.
3. Salin API key yang dihasilkan.

### 2. Konfigurasi di File `.env`
Buka file `.env` di root project, lalu isi variabel berikut:

```env
GEMINI_API_KEY=isi_dengan_api_key_gemini_anda
GEMINI_MODEL=gemini-3-flash-preview
```

Setelah menyimpan perubahan pada `.env`, bersihkan cache konfigurasi Laravel agar nilai terbaru terbaca:

```bash
php artisan config:clear
```

### 3. Cara Kerja & Mekanisme Fallback
Konfigurasi API dibaca melalui `config/services.php` (`services.gemini.api_key` dan `services.gemini.model`) dan diproses di `PemeriksaanHolterController::scan()`:

- **Endpoint**: `https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent`
- **Header Autentikasi**: `x-goog-api-key: <GEMINI_API_KEY>`
- **Format Respons**: JSON terstruktur (`responseMimeType: application/json`, `temperature: 0.1`) yang dipetakan langsung ke seluruh field formulir pemeriksaan Holter.
- **Fallback Model Otomatis**: Jika model utama pada `GEMINI_MODEL` sedang sibuk atau gagal (misalnya HTTP `503`), sistem otomatis mencoba daftar model cadangan secara berurutan (`gemini-3-flash-preview`, `gemini-3.5-flash-lite`, `gemini-3.6-flash`, `gemini-3.1-flash-lite`). Jika API key ditolak (`400`/`401`/`403`), percobaan dihentikan segera.
- **Fallback Pembacaan Lokal**: Apabila `GEMINI_API_KEY` belum diisi atau permintaan ke Gemini API gagal, endpoint akan mengembalikan `{ "mode": "fallback" }` sehingga browser otomatis beralih menggunakan pembacaan lokal (PDF.js / OCR browser).

### 4. Keamanan API Key
- **Jangan pernah** menuliskan API key secara langsung di dalam kode sumber atau mengunggah file `.env` ke GitHub.
- File `.env` sudah dikecualikan di `.gitignore`. Gunakan `.env.example` hanya sebagai template variabel tanpa nilai rahasia.
- Jika API key sempat terekspos, segera lakukan **revoke/regenerate** di Google AI Studio.

---

## Ringkasan Route Utama

| Method | URI | Deskripsi |
| --- | --- | --- |
| `GET` | `/login` | Halaman login petugas |
| `POST` | `/login` | Proses autentikasi |
| `POST` | `/logout` | Keluar dari sesi |
| `GET` | `/kardiologi/dashboard` | Dashboard monitoring & filter arsip |
| `GET` | `/kardiologi/statistik` | Grafik tren & rekap statistik Holter |
| `GET` | `/kardiologi/holter` | Daftar & pencarian data pemeriksaan Holter |
| `GET` | `/kardiologi/holter/create` | Form input pemeriksaan Holter baru |
| `POST` | `/kardiologi/holter` | Simpan pemeriksaan Holter baru |
| `POST` | `/kardiologi/holter/scan` | Scan & ekstraksi otomatis PDF/gambar (Gemini Vision / fallback lokal) |
| `GET` | `/kardiologi/holter/{holter}/edit` | Form ubah data pemeriksaan Holter |
| `PUT/PATCH` | `/kardiologi/holter/{holter}` | Perbarui data pemeriksaan Holter |
| `DELETE` | `/kardiologi/holter/{holter}` | Hapus data pemeriksaan Holter |
| `GET` | `/kardiologi/holter/{holter}/cetak` | Halaman cetak laporan pemeriksaan Holter |

---

## Struktur Ringkas Project

```text
app/
├── Http/
│   ├── Controllers/
│   │   ├── AuthController.php
│   │   ├── DashboardController.php
│   │   └── PemeriksaanHolterController.php   # CRUD, cetak, & integrasi Gemini Vision API
│   └── Requests/
│       └── SimpanPemeriksaanHolterRequest.php
└── Models/
    ├── Dokter.php
    ├── PemeriksaanHolter.php
    └── User.php
config/
└── services.php                               # Konfigurasi services.gemini
database/
├── migrations/                                # Skema tabel pemeriksaan_holter & dokter
└── seeders/                                   # UserSeeder & DokterSeeder
public/
└── js/
    ├── holter-scanner.js                      # Handler upload scan & fallback lokal
    └── rspad-modal.js
resources/views/
├── auth/login.blade.php
├── layouts/app.blade.php
└── kardiologi/
    ├── dashboard.blade.php
    ├── statistik.blade.php
    └── holter/                                # index, create, edit, _form, cetak
```

---

## Lisensi

Project ini dikembangkan untuk kebutuhan internal pengelolaan data pemeriksaan Holter ECG Kardiologi RSPAD Gatot Soebroto.
