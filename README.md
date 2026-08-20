# API Inventaris Sarpras — Backend

REST API untuk sistem peminjaman sarana dan prasarana (sarpras) sekolah. Dibangun dengan Laravel 13, mendukung manajemen kelas, siswa, barang, unit QR code, dan transaksi peminjaman/pengembalian.

---

## Tech Stack

| Layer | Teknologi |
|---|---|
| Framework | Laravel 13 (PHP 8.3+) |
| Auth | Laravel Sanctum (token-based) |
| Database | MySQL |
| QR Code | simplesoftwareio/simple-qrcode |
| Export Excel | maatwebsite/excel |
| Testing | PestPHP |

---

## Persyaratan

- PHP >= 8.3
- Composer
- MySQL
- Extension PHP: `gd` atau `imagick` (untuk QR code SVG)

---

## Instalasi

```bash
# 1. Clone & masuk ke folder
cd your_folder_name 

# 2. Install dependencies
composer install

# 3. Salin file environment
cp .env.example .env

# 4. Generate app key
php artisan key:generate

# 5. Konfigurasi database di .env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=api_inventaris
DB_USERNAME=root
DB_PASSWORD=

# 6. Jalankan migrasi + seeder
php artisan migrate

# 7. Buat symlink storage (untuk foto barang)
php artisan storage:link

# 8. Jalankan server
php artisan serve
```

Server berjalan di `http://localhost:8000`.

---

## Akun Default (Seeder)

| Field | Value |
|---|---|
| Email | `admin@example.com` |
| Password | `admin123` |

---

## Struktur Database

```
users               — akun admin
classes             — data kelas (grade, major, rombel)
students            — data siswa (nis, name, class_id)
items               — data barang (name, photo)
units               — unit fisik barang (qr_code, status)
transactions        — transaksi peminjaman (student_id, borrow_time, due_time, status)
transaction_details — detail unit per transaksi (transaction_id, unit_id, status)
```

---

## API Endpoints

Base URL: `http://localhost:8000/api`

### Auth

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| POST | `/login` | ❌ | Login, mendapat token |
| POST | `/logout` | ✅ | Logout, hapus token |
| GET | `/me` | ✅ | Info user yang login |

### Kelas

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| GET | `/classes` | ❌ | List semua kelas (+ `students_count`) |
| POST | `/classes` | ✅ | Tambah kelas baru |
| GET | `/classes/{id}` | ✅ | Detail kelas + daftar siswa |
| PUT | `/classes/{id}` | ✅ | Update kelas |
| DELETE | `/classes/{id}` | ✅ | Hapus kelas (gagal jika masih ada siswa) |

Query params `GET /classes`: `?major=PPLG` atau `?grade=10`

Response menyertakan field `full_name` (contoh: `"10 PPLG 1"`).

### Siswa

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| GET | `/students` | ❌ | List siswa aktif, filter `?class_id=1`, `?include_inactive=1` untuk ikut menampilkan siswa lulus/keluar |
| POST | `/students` | ✅ | Tambah siswa |
| GET | `/students/{id}` | ✅ | Detail siswa |
| PUT | `/students/{id}` | ✅ | Update siswa |
| DELETE | `/students/{id}` | ✅ | Hapus siswa |

### Barang

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| GET | `/items` | ✅ | List barang + `units_count` + `available_units_count` |
| POST | `/items` | ✅ | Tambah barang (multipart/form-data, field `photo` opsional) |
| GET | `/items/{id}` | ✅ | Detail barang |
| POST | `/items/{id}` | ✅ | Update barang (gunakan `_method=PUT` untuk multipart) |
| DELETE | `/items/{id}` | ✅ | Hapus barang (gagal jika ada unit dipinjam) |

### Unit & QR Code

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| GET | `/items/{id}/units` | ✅ | List unit milik barang |
| POST | `/items/{id}/units` | ✅ | Generate unit baru (`{ "jumlah": 5 }`) |
| GET | `/units/{id}/qr` | ✅ | Tampilkan QR code (SVG) |
| DELETE | `/units/{id}` | ✅ | Hapus unit (gagal jika sedang dipinjam) |

### Scan

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| POST | `/scan` | ❌ | Scan QR untuk pinjam — validasi unit tersedia |
| POST | `/return/scan` | ❌ | Scan QR untuk kembali — validasi unit dalam transaksi |

### Transaksi

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| GET | `/transactions` | ✅ | List transaksi (paginasi, filter `?status=active&per_page=50`) |
| POST | `/transactions` | ✅ | Buat transaksi peminjaman |
| GET | `/transactions/{id}` | ✅ | Detail transaksi |
| POST | `/transactions/{id}/return` | ✅ | Proses pengembalian unit |
| GET | `/transactions/export` | ✅ | Download Excel laporan transaksi |
| GET | `/transactions/rekap` | ✅ | Download Excel rekap gabungan |

### Sinkronisasi Master Data

| Method | Endpoint | Auth | Keterangan |
|---|---|---|---|
| POST | `/sync` | ✅ | Tarik kelas & siswa dari Manajemen Guru & Siswa (`?force=1` untuk mengabaikan gerbang "belum berubah") |

---

## Sinkronisasi dari Manajemen Guru & Siswa

Aplikasi ini **consumer**, bukan penyedia. Master data kelas dan siswa berasal dari
`manajemen-guru-siswa`; kontraknya ada di `manajemen-guru-nilai-docs/docs/api-sync.md`.

### Menyiapkan token

Token diterbitkan **dari aplikasi pusat**, lewat menu **Klien API (Integrasi)**
(khusus role teknisi) atau:

```bash
php artisan sync:client:create api-inventaris \
    --scopes=rombels:read,siswas:read,version:read
```

Salin hasilnya ke `GURU_SISWA_API_TOKEN` di `.env`. Token ditampilkan sekali saja, dan
**generate ulang atau ubah scope mencabut token lama** — sinkronisasi akan berhenti
dengan pesan 401 sampai nilainya diperbarui.

### Menjalankan

```bash
php artisan sync:master-data           # hormati gerbang "pusat belum berubah"
php artisan sync:master-data --force   # tarik walau versi pusat sama
php artisan sync:master-data --reset   # buang penanda waktu, tarik ulang semuanya
```

### Aturan yang dipegang

| Aturan | Alasannya |
|---|---|
| Hanya endpoint kanonik `/api/v1/...` | Alias tanpa versi membawa perilaku warisan (eager load & page size berbeda) |
| `meta.delete_boundary` menentukan hak hapus, bukan absennya record | `rombels` di pusat tersaring ke tahun ajaran aktif — rombel tahun lalu masih ada di sana, cuma tidak terbawa |
| Penghapusan butuh `meta` di **semua** halaman dan seluruh halaman terkumpul | Tarikan yang putus di tengah tampak persis seperti tarikan sah yang lebih pendek |
| `updated_since` memakai jam pusat (`/api/v1/version`) | Selisih jam antar server membuat record yang berubah saat sync berjalan tidak pernah terbawa lagi |
| Siswa yang masih punya riwayat peminjaman tidak pernah dihapus, hanya ditandai | `transactions.student_id` cascade on delete — riwayatnya tidak ada duplikatnya di pusat |
| Record yang dilewati selalu dilaporkan beserta alasannya | Pernah terjadi: kolom `nama` di pusat di-rename jadi `nama_lengkap`, consumer melewati **seluruh** siswa dan tetap melapor "berhasil" |

Kelas dan siswa yang **tidak** berasal dari pusat (`source_id` kosong — hasil input
manual atau seeder) tidak pernah ikut dihakimi payload.

---

## Contoh Request

### Login
```http
POST /api/login
Content-Type: application/json

{
  "email": "admin@example.com",
  "password": "admin123"
}
```

### Tambah Kelas
```http
POST /api/classes
Authorization: Bearer {token}
Content-Type: application/json

{
  "grade": 10,
  "major": "PPLG",
  "rombel": 1
}
```

### Buat Transaksi Peminjaman
```http
POST /api/transactions
Authorization: Bearer {token}
Content-Type: application/json

{
  "student_id": 1,
  "units": [3, 7],
  "due_time": "2026-05-03 17:00:00",
  "notes": "Untuk praktikum"
}
```

---

## Validasi Penting

- `grade` harus salah satu dari: `10`, `11`, `12`, `13`
- Kombinasi `grade + major + rombel` harus unik
- `NIS` siswa harus unik
- `due_time` harus di masa depan
- Unit yang sedang dipinjam tidak bisa dihapus
- Kelas yang masih punya siswa tidak bisa dihapus

---

## Testing

```bash
php artisan test
# atau
./vendor/bin/pest
```

---

## Format QR Code

```
INV-{item_id_4digit}-{sequence_3digit}-{random_hex_4char}
Contoh: INV-0001-003-A7F2
```
