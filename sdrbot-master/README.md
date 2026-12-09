# SDRBot

SDRBot (Sumbawa Digital Ranch Bot) adalah chatbot berbasis PHP + SQLite untuk menjawab pertanyaan berdasarkan topik pengetahuan. Project ini menyediakan:

- **Web chat** untuk pengguna.
- **REST API** untuk integrasi aplikasi lain (dengan API key).
- **Dashboard admin** untuk mengelola topik, pengetahuan, ahli, user, dan klien API.

Pencocokan pertanyaan menggunakan metode hybrid **BiBM25** (character bigram Dice + BM25) sebagai pengganti `similar_text()`.

## Fitur

### Web Chat (`/`)
- Chat berbasis sesi browser (PHP session).
- Pemilihan satu atau lebih topik aktif (default: `umum`).
- Respons bot dipilih dari pengetahuan yang cocok dengan topik aktif.
- Pencatatan percakapan ke tabel `chat_log`.
- Reset sesi chat.

### API (`/api/index.php`)
- `GET /` — health check database.
- `POST /topics` — daftar topik (butuh `X-API-KEY`).
- `POST /chat` — kirim pertanyaan dan terima jawaban bot (butuh `X-API-KEY`).
- Validasi API key:
  - key tidak valid/kosong → `401`
  - key ditemukan tapi `active = 0` → `403`
  - key aktif (`active = 1`) → request diizinkan dan `clients.hit` bertambah 1
- `session_id` opsional; jika tidak dikirim server membuat otomatis.

Detail lengkap: [`api/README.md`](api/README.md).

### Dashboard Admin (`/adm/`)
Login menggunakan akun tabel `users` (password di-hash dengan Argon2id).

Role:
- **`adm` (Administrator)**
  - Kelola user ahli (`usr`) — CRUD.
  - Kelola topik — CRUD.
  - Kelola pengetahuan (input–response) untuk semua topik.
  - Kelola hak akses ahli (pemetaan user `usr` ke topik melalui tabel `manages`).
  - Kelola klien API (generate/regenerate API key, aktif/nonaktif, lihat hit).
  - Ganti password sendiri.
- **`usr` (Ahli)**
  - Kelola pengetahuan hanya untuk topik yang diizinkan.
  - Ganti password sendiri.

### Mesin Pencocokan (BiBM25)
BiBM25 adalah metode hybrid yang menggabungkan dua pendekatan:

- **Bigram karakter (Dice coefficient)** — mengukur kemiripan bentuk teks, sehingga lebih tahan terhadap typo/variasi penulisan.
- **BM25** — mengukur relevansi kata kunci berbasis token pada korpus kandidat.

Implementasi ada di `inc/bibm25_funcs.php` dan dipakai oleh `inc/funcs.php`.

- Skor akhir: `w_keyword * BM25_norm + w_bigram * Dice_bigram` (default `0.65 / 0.35`), rentang `0..1`.
- Kandidat diambil dari `chat_inputs` pada topik aktif.
- Jika skor terbaik di bawah threshold (`0.35`), sistem fallback ke input wildcard `*` (jika ada), lalu fallback aman.

## Struktur Direktori

```text
.
├── index.php              # UI web chat
├── chat.php               # Endpoint AJAX web chat
├── api/
│   ├── index.php          # REST API (health, chat, topics)
│   └── README.md          # Dokumentasi API
├── adm/
│   ├── index.php          # Dashboard admin (login + halaman admin)
│   ├── logout.php         # Logout dashboard
│   ├── dashboard.css      # Style dashboard
│   └── todo-list.txt      # Catatan kebutuhan dashboard
├── inc/
│   ├── db.php             # Koneksi PDO SQLite
│   ├── funcs.php          # Fungsi chat/matching/logging
│   ├── bibm25_funcs.php   # Fungsi BiBM25 (bigram + BM25)
│   └── auth.php           # Auth/session/CSRF/role helper
├── ast/
│   ├── style.css          # Style web chat
│   └── logo-sudira.png
├── .htaccess              # Hardening dasar (Apache)
├── api/.htaccess
├── adm/.htaccess
├── ast/.htaccess
└── inc/.htaccess
```

Catatan: folder/file lokal yang diabaikan Git (lihat `.gitignore`) antara lain `sdrbot.db`, `sql/`, `test/`, dan beberapa dokumen internal.

## Kebutuhan

- PHP 8.0+ (disarankan 8.1+)
- Ekstensi PHP: `pdo_sqlite`, `mbstring`, `session`
- SQLite 3
- Web server Apache (untuk `.htaccess`) atau PHP built-in server untuk pengembangan

## Menjalankan Secara Lokal

Dari root project:

```bash
php -S localhost:8000 -t .
```

Lalu buka:

- Web chat: `http://localhost:8000/`
- Dashboard admin: `http://localhost:8000/adm/`
- API health check: `http://localhost:8000/api/index.php/`

## Database

Project ini memakai SQLite (`sdrbot.db`) dengan koneksi terpusat di `inc/db.php`.

Tabel utama yang digunakan aplikasi:

- `topics` — daftar topik.
- `chat_inputs` — pola input/pertanyaan per topik.
- `chat_responses` — respons untuk setiap input (relasi 1 input ke banyak response).
- `chat_log` — log percakapan (`sess_id`, `topic`, `input`, `response`).
- `users` — akun dashboard (`adm` / `usr`).
- `manages` — pemetaan hak akses ahli (`users_id` ↔ `topics_id`).
- `clients` — klien API (`api_key`, `active`, `hit`).

> `sdrbot.db` tidak di-commit ke repository. Siapkan database/skema sesuai environment Anda sebelum menjalankan aplikasi.

## Cara Kerja Chat

1. User mengirim pesan (web atau API) beserta topik aktif.
2. Sistem mengambil kandidat `chat_inputs` dari topik aktif.
3. `bibm25_score()` menghitung skor kemiripan kandidat.
4. Kandidat skor tertinggi dipilih; jika rendah, fallback ke wildcard `*`.
5. Satu respons dipilih secara acak dari `chat_responses` yang terkait.
6. Percakapan dicatat ke `chat_log`.

## API Singkat

Header untuk endpoint terproteksi:

```http
X-API-KEY: <api_key>
```

Contoh chat:

```bash
curl -X POST http://localhost:8000/api/index.php/chat \
  -H "Content-Type: application/json" \
  -H "X-API-KEY: <api_key>" \
  -d '{"input":"halo","topics_id":[1],"session_id":"sess-1"}'
```

Lihat dokumentasi lengkap di [`api/README.md`](api/README.md).

## Keamanan / Deploy

Hardening dasar yang sudah disertakan (Apache):

- `.htaccess` root menonaktifkan directory listing dan memblokir file sensitif (`.db`, `.sql`, `.env`, `.log`, dll).
- Folder `inc/` diblokir dari akses langsung; file helper PHP juga punya guard `403` jika diakses langsung.
- `api/.htaccess` mengarahkan request ke `api/index.php`.
- `adm/.htaccess` membatasi file internal.
- `ast/.htaccess` mencegah eksekusi script di folder aset.

Rekomendasi deploy:

- Jangan upload `sdrbot.db`, `sql/`, dan `test/` ke production.
- Simpan `sdrbot.db` di luar webroot jika memungkinkan (ubah path di `inc/db.php`).
- Gunakan HTTPS.
- Set `display_errors=Off` di production.
- Aturan `.htaccess` berlaku untuk Apache; untuk Nginx/IIS gunakan konfigurasi setara.

## Pengembangan

- Logika matching/chat: `inc/funcs.php`
- Mesin skor BiBM25: `inc/bibm25_funcs.php`
- Web chat: `index.php`, `chat.php`
- API: `api/index.php`
- Dashboard: `adm/index.php`

Tes manual lokal (folder `test/` diabaikan Git) dapat dipakai untuk eksperimen matching, misalnya `dochat.php` / `dochat-bibm25.php` bila tersedia di environment lokal.

## Lisensi

Belum ditentukan.
Sumbawa Digital Ranch (SDR) adalah pengembangan peternakan digital di Sumbawa sebagai kolaborasi antara Universitas Amikom Yogyakarta, STIKOM Bali, dan Universitas Teknologi Sumbawa.
