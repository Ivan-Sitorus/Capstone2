# Keamanan API data mining (FastAPI)

Dokumen ini menjelaskan kontrak keamanan `POST /run` pada service Python di
`datamining/`. Perubahan perilaku bisnis/pipeline tidak tercakup di sini.

## Variabel environment

| Variabel | Dibaca oleh | Wajib | Arti |
|---|---|---|---|
| `DATAMINING_API_KEY` | FastAPI + Laravel | ya (produksi) | Shared secret untuk `POST /run`. Laravel mengirimnya sebagai `X-API-Key`; service Python juga menerima `Authorization: Bearer <secret>`. |
| `DATAMINING_ALLOWED_ORIGINS` | FastAPI | tidak | Daftar origin browser dipisah koma, mis. `https://pos.example.com,https://admin.example.com`. Kosong berarti tidak ada origin yang diizinkan (bukan `*`). |
| `DATAMINING_URL` | Laravel | tidak | URL internal service, default `http://datamining:8001`. |

Dengan Docker Compose, satu nilai di `.env` sudah cukup: Laravel membacanya
dari `config/datamining.php` → `datamining.api_key` (dipakai
`App\Services\DataMiningRunner::authHeaders()` dan `RunDataMiningJob`), dan
Compose menginterpolasi `${DATAMINING_API_KEY}` ke environment container
`datamining` karena container Python tidak me-mount `.env` Laravel. Jalankan
ulang `docker compose up -d` setelah nilai berubah.

Di Vercel, isi variabel yang sama pada environment service `web` **dan**
`mining` (project → Settings → Environment Variables). Jangan menaruh nilai
nyata di repository.

Bila `DATAMINING_API_KEY` kosong di sisi Python, semua `POST /run` ditolak
dengan `503` (fail-closed). Bila kosong di sisi Laravel, job gagal dengan
`401` dari Python dan status run menjadi `failed`; ini disengaja agar
konfigurasi yang lupa diisi tidak diam-diam menjalankan pipeline.

## Kontrak endpoint

- `GET /health` publik, tidak menyentuh database, dipakai healthcheck compose.
- `POST /run` memerlukan secret:
  - tanpa header → `401`
  - secret salah → `403`
  - secret server belum diisi → `503`
- Handler `/run` adalah `def` sinkron sehingga FastAPI menjalankannya di
  threadpool; pipeline panjang tidak memblokir event loop atau `/health`.
- Body `run_id` harus integer JSON positif dan harus ada di `datamining_runs`.
  Tipe pada body harus sama dengan tipe baris tersebut, dan baris harus masih
  berstatus `running`. Run yang sudah selesai/gagal ditolak `409`, sehingga
  hasil tidak bisa ditimpa. Update status memakai guard
  `WHERE id = ? AND status = 'running'`.

Contoh panggilan dari host (hanya untuk debugging; port tidak dipublikasikan):

```bash
docker compose exec app curl -sS \
  -H "X-API-Key: $DATAMINING_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"run_id":1,"type":"clustering","date_from":"2026-01-01","date_to":"2026-01-31"}' \
  http://datamining:8001/run
```

## Jaringan dan port

Service `datamining` **tidak** lagi mempublikasikan `8001` ke host. Compose
memakai `expose: 8001` pada network internal (`pos` atau `lite`), sehingga
hanya container Laravel (app/worker) yang bisa menjangkau FastAPI. Variabel
`DATAMINING_PORT` dan `LITE_DATAMINING_PORT` sudah tidak dipakai.

Untuk mengakses endpoint dari laptop saat debugging, gunakan
`docker compose exec app ...` atau port-forward sementara lewat SSH; jangan
menambahkan kembali `ports:` tanpa secret.

## Container non-root

`datamining/Dockerfile` membuat user `appuser` (UID 10001) dan menjalankan
uvicorn sebagai user tersebut. Profil lite menimpanya dengan `user: '82:82'`
agar volume SQLite tetap bisa ditulis bersama container PHP. Pipeline hanya
menulis ke database, bukan ke filesystem image.

## Verifikasi cepat

```bash
# 401 tanpa secret (dari dalam network compose)
docker compose exec app curl -s -o /dev/null -w '%{http_code}\n' -X POST \
  http://datamining:8001/run -H 'Content-Type: application/json' \
  -d '{"run_id":1,"type":"clustering"}'

# /health tetap cepat
docker compose exec datamining python -c \
  "import time,urllib.request; t=time.time(); urllib.request.urlopen('http://127.0.0.1:8001/health'); print(time.time()-t)"

# Port tidak dipublikasikan ke host (perintah ini harus error/kosong)
docker compose port datamining 8001
```

Uji regresi otomatis ada di `datamining/test_api_security.py`
(`python -m unittest datamining.test_api_security`) dan
`tests/Feature/DataminingRunnerTest.php`.
