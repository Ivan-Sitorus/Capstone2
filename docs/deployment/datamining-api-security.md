# Keamanan API data mining (FastAPI)

Dokumen ini menjelaskan kontrak keamanan layanan Python stateless di
`datamining/`. Python **tidak** membuka koneksi database dan **tidak** menulis
tabel aplikasi. Laravel mengirim dataset bounded; Python mengembalikan payload
v2 (`summary`/`tables`/`charts` spec).

## 1. Environment

| Variable | Dibaca oleh | Wajib | Arti |
|---|---|---|---|
| `DATAMINING_API_KEY` | FastAPI + Laravel | ya (produksi) | shared secret `POST /run` |
| `DATAMINING_ALLOWED_ORIGINS` | FastAPI | tidak | origin browser dipisah koma; kosong = tidak ada origin (bukan `*`) |
| `DATAMINING_URL` | Laravel | tidak | URL internal service, default `http://datamining:8001` |

Laravel mengirim secret sebagai `X-API-Key`; FastAPI juga menerima
`Authorization: Bearer <secret>`. Di Docker Compose, satu nilai
`DATAMINING_API_KEY` di `.env` diinterpolasi ke container `datamining` dan
dibaca Laravel lewat `config/datamining.php` → `datamining.api_key`.

Bila secret kosong di sisi Python, semua `POST /run` ditolak `503`
(fail-closed). Bila kosong di sisi Laravel, job gagal dan run menjadi `failed`.
Jangan commit nilai asli.

## 2. Kontrak endpoint

- `GET /health` publik, tanpa I/O database, dipakai healthcheck.
- `POST /run` membutuhkan secret:
  - tanpa header → `401`
  - secret salah → `403`
  - server belum dikonfigurasi → `503`
- Body memuat `run_id`, tipe run, rentang tanggal, dan `dataset` bounded yang
  dikirim Laravel. Dataset tidak boleh kosong; error validasi → `400`,
  data tidak cukup → `422`.
- Handler `/run` adalah `def` sinkron sehingga FastAPI menjalankannya di
  threadpool; pipeline panjang tidak memblokir event loop atau `/health`.
- Response sukses: `{"status":"ok","run_id":...,"payload":{...}}`.
  `payload_schema_version` harus `2`; payload v1 lama tidak didukung.
- Tidak ada file gambar, PNG/SVG, base64, atau path chart di response.
  `charts` adalah spec JSON (`type`, `labels`, `datasets`, `options`), dan
  `options` harus JSON-safe (tanpa fungsi JavaScript).

Contoh debug dari dalam network (port tidak dipublikasikan):

```bash
docker compose -f docker-compose.vps.yml exec app curl -sS \
  -H "X-API-Key: $DATAMINING_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"run_id":1,"type":"clustering-menu","date_from":"2026-01-01","date_to":"2026-01-31","dataset":{"rows":[],"schema_version":1,"total_transactions":0}}' \
  http://datamining:8001/run
```

Body di atas hanya contoh bentuk; dataset nyata dikirim oleh
`RunDataMiningJob`/`DataMiningRunner`.

## 3. Jaringan dan port

- VPS: hanya `expose: 8001` di network Compose; tidak ada `ports:` host.
- Hanya `app`/worker/scheduler di network yang sama dapat menjangkau service.
- Untuk debugging, gunakan `docker compose exec app ...` atau SSH port-forward
  sementara; jangan menambah `ports:` tanpa secret dan firewall.
- Vercel: `mining` adalah service internal yang di-bind ke service `web` lewat
  `DATAMINING_URL`; tidak diekspos publik.

## 4. Container non-root

`datamining/Dockerfile` membuat user `appuser` (UID 10001) dan menjalankan
uvicorn sebagai user tersebut. Di VPS, service `datamining` memakai `user:
'82:82'` agar file SQLite/WAL yang di-mount dapat dibaca. Pipeline tidak
menulis file chart atau file bisnis; output hanya JSON.

## 5. Verifikasi cepat

```bash
# 401 tanpa secret
docker compose -f docker-compose.vps.yml exec app curl -s -o /dev/null \
  -w '%{http_code}\n' -X POST http://datamining:8001/run \
  -H 'Content-Type: application/json' -d '{}'

# /health tetap cepat
docker compose -f docker-compose.vps.yml exec datamining python -c \
  "import time,urllib.request; t=time.time(); urllib.request.urlopen('http://127.0.0.1:8001/health'); print(time.time()-t)"

# Port tidak dipublikasikan ke host (harus kosong/error)
docker compose -f docker-compose.vps.yml port datamining 8001
```

Test regresi:

```bash
python -m pytest datamining/test_api_security.py -q
python -m pytest datamining -q
vendor/bin/phpunit --filter=DataminingRunnerTest
```

## 6. Batasan

- Service mining hanya aktif dengan profile `mining` di VPS.
- Di Vercel, `datamining_run=true` dan run mining berjalan **sinkron** lewat
  HTTP ke service `mining` (`DATAMINING_URL`); smoke Hobby membuktikan E2E
  (P6-15/P6-16). Status produksi tetap **WAIVED — Hobby smoke only**.
- Jangan mengklaim produksi Vercel disetujui: rate limit 10/menit masih per
  instance tanpa WAF global (RK-06).
- Jangan menambahkan koneksi database ke Python; itu melanggar kontrak
  stateless dan membuat Vercel/Android tidak portabel.
