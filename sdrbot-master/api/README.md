# SDRBot API

Dokumentasi API chatbot SDRBot (`api/index.php`).

API ini menyediakan:
- Health check koneksi/statistik database chat.
- Endpoint chat yang mencocokkan input user dengan topik aktif, mengembalikan respons bot, dan menyimpan percakapan ke `chat_log`.
- Endpoint daftar topik yang tersedia di tabel `topics`.

## Menjalankan Server (Lokal)

Dari root project:

```bash
php -S localhost:8000 -t .
```

Base URL API (contoh lokal):

```text
http://localhost:8000/api/index.php
```

## Autentikasi

Endpoint `/chat` wajib menggunakan API key dari tabel `clients`.

Kirim API key melalui header:

```http
X-API-KEY: <api_key>
```

Validasi yang dilakukan:
- API key kosong/tidak ditemukan: `401`
- API key ditemukan tetapi `active = 0`: `403`
- API key aktif (`active = 1`): request diizinkan, dan kolom `hit` pada tabel `clients` dinaikkan 1 setiap request yang memakai API key.

Nilai `hit` terbaru dikembalikan pada `client.hit`.

## Format Request

- `GET /` tidak membutuhkan body.
- `POST /chat` dan `POST /topics` memerlukan header `X-API-KEY`.
- `POST /chat` mendukung body:
  - JSON (`Content-Type: application/json`)
  - Form-encoded (`application/x-www-form-urlencoded`)
  - Form data (`multipart/form-data`)

Respons selalu dalam format JSON.

## Endpoint

### 1. Health Check

Mengecek apakah database chat bisa diakses dan menampilkan statistik ringkas.

- **Method:** `GET`
- **Path:** `/`
- **Auth:** tidak perlu
- **URL contoh:** `http://localhost:8000/api/index.php/`

#### Contoh Request (curl)

```bash
curl http://localhost:8000/api/index.php/
```

#### Contoh Response Sukses

```json
{
  "ok": true,
  "status": "healthy",
  "message": "Database chat sehat.",
  "timestamp": "2026-12-07 11:56:50",
  "database": {
    "connected": true,
    "stats": {
      "topics": 2,
      "chat_inputs": 15,
      "chat_responses": 48,
      "clients": 1
    }
  }
}
```

#### Contoh Response Error (DB tidak sehat)

```json
{
  "ok": false,
  "status": "unhealthy",
  "message": "Database chat tidak sehat.",
  "timestamp": "2026-12-07 11:56:50"
}
```

---

### 2. Chat

Mengirim pesan user ke chatbot dan menerima respons berdasarkan topik yang dipilih.

- **Method:** `POST`
- **Path:** `/chat`
- **Auth:** wajib (`X-API-KEY`)
- **URL contoh:** `http://localhost:8000/api/index.php/chat`

#### Parameter

| Parameter | Tipe | Wajib | Keterangan |
|---|---|---:|---|
| `input` | string | Ya | Pesan dari user. Maksimal 2000 karakter. |
| `topics_id` | int / array / string | Tidak | ID topik yang dipilih. Default: topik `umum`. |
| `session_id` | string | Tidak | ID sesi percakapan dari client. Jika kosong, server membuat otomatis. Maksimal 128 karakter. |

#### Format `topics_id` yang didukung

- Array JSON: `"topics_id": [1, 2]`
- String comma-separated: `"topics_id": "1,2"`
- Nilai tunggal: `"topics_id": 1`
- Form-encoded array: `topics_id[]=1&topics_id[]=2`

Jika ada `topics_id` yang tidak valid, API mengembalikan `400` beserta daftar topik yang tersedia.

#### Contoh Request (JSON)

```bash
curl -X POST http://localhost:8000/api/index.php/chat \
  -H "X-API-KEY: <api_key>" \
  -H "Content-Type: application/json" \
  -d '{"input":"halo","topics_id":[1],"session_id":"sess-client-123"}'
```

#### Contoh Request (Form-encoded)

```bash
curl -X POST http://localhost:8000/api/index.php/chat \
  -H "X-API-KEY: <api_key>" \
  -d "input=halo&topics_id=1&session_id=sess-client-123"
```

#### Contoh Request (Postman)

- Method: `POST`
- URL: `http://localhost:8000/api/index.php/chat`
- Headers:
  - `X-API-KEY`: `<api_key>`
  - `Content-Type`: `application/json` (jika pakai raw JSON)
- Body (raw JSON):

```json
{
  "input": "halo",
  "topics_id": [1],
  "session_id": "sess-client-123"
}
```

#### Contoh Response Sukses

```json
{
  "ok": true,
  "timestamp": "2026-12-07 12:01:05",
  "client": {
    "id": 1,
    "name": "yipsip"
  },
  "input": "halo",
  "response": "Halo..",
  "topic": "umum",
  "topics": [
    {
      "id": 1,
      "topic": "umum"
    }
  ],
  "meta": {
    "session_id": "sess-client-123",
    "topic_id": 1,
    "input_id": 2,
    "score": 100
  }
}
```

## Session ID

- `session_id` **dibuat otomatis** oleh server jika tidak dikirim.
- Untuk melanjutkan percakapan yang sama lintas request, kirim `session_id` yang sama pada setiap request `/chat`.
- `session_id` yang dipakai akan dikembalikan pada `meta.session_id` dan disimpan ke tabel `chat_log`.

## Error Response (Umum)

### 401 - API key tidak ada / tidak valid

```json
{
  "ok": false,
  "error": "API key wajib diisi pada header X-API-KEY."
}
```

### 400 - Parameter input kosong

```json
{
  "ok": false,
  "error": "Parameter 'input' wajib diisi."
}
```

### 400 - `topics_id` tidak valid

```json
{
  "ok": false,
  "error": "topics_id tidak valid: 99",
  "available_topics": [
    {
      "id": 1,
      "topic": "umum",
      "description": "Topik percakapan umum, tanpa pengetahuan spesifik"
    }
  ]
}
```

### 404 - Endpoint tidak ditemukan

```json
{
  "ok": false,
  "error": "Endpoint tidak ditemukan.",
  "available_endpoints": {
    "GET /": "Health check database",
    "POST /chat": "Chat endpoint (header X-API-KEY, body: input, topics_id[])"
  }
}
```

### 405 - Method tidak sesuai

Contoh: memanggil `/chat` dengan method selain `POST`.

## Catatan Implementasi

- API menggunakan SQLite (`sdrbot.db`) dan logika pencocokan respons yang sama dengan web chat (`inc/funcs.php`).
- Jika `topics_id` tidak dikirim, API default ke topik `umum`.
- Percakapan yang berhasil diproses akan dicatat ke tabel `chat_log` (`sess_id`, `topic`, `input`, `response`).
- Pada Windows, jika menggunakan `curl` dengan body JSON, perhatikan escaping tanda kutip. Alternatif yang aman: gunakan form-encoded (`-d "input=...&topics_id=..."`) atau kirim JSON melalui Postman.
