# Python Runtime, CI, dan Lazy Import (T15)

Status: selesai, 30 Oktober 2026. Dokumen ini mencatat runtime Python data
mining, perubahan CI, probe wheel Python 3.15.2, peta lazy import, dan angka
sebelum/sesudah. Tidak ada perubahan algoritma atau skema respons API.

## 1. Runtime dan CI

| Lokasi | Interpreter | Keterangan |
|---|---|---|
| Image runtime `datamining/Dockerfile` | `python:3.15.1-slim` | Target produksi, sudah dipakai sebelum T15 |
| Job CI `python` | container `python:3.15.1-slim` | Sama dengan image runtime; bukan lagi Python 3.13 |
| Job CI `security` (`pip-audit`, `semgrep`) | `actions/setup-python` 3.13 | Hanya membaca lockfile dan menjalankan scanner; tidak mengimpor aplikasi |

`actions/setup-python` belum menyediakan 3.15, jadi job tes memakai container
image yang sama dengan runtime. Job melakukan `apt-get install git` sebelum
`actions/checkout`, lalu memasang `datamining/requirements.txt`, `pytest`, dan
`httpx` di dalam container.

## 2. Probe wheel Python 3.15.2

Perintah probe (di image `python:3.15.2-slim`):

```bash
docker run --rm python:3.15.2-slim sh -lc '
  pip install -q --upgrade pip
  pip download --only-binary=:all: --no-deps --dest /tmp/w \
    pandas==3.1.0 scikit-learn==1.9.1 prophet==1.5.0 \
    mlxtend==0.25.0 numpy==2.5.4 scipy==1.18.1
  ls -1 /tmp/w
'
```

Hasil 30 Oktober 2026: **semua wheel tersedia** untuk `cp315`:

```text
mlxtend-0.25.0-py3-none-any.whl
numpy-2.5.4-cp315-cp315-manylinux_2_27_x86_64.manylinux_2_28_x86_64.whl
pandas-3.1.0-cp315-cp315-manylinux_2_24_x86_64.manylinux_2_28_x86_64.whl
prophet-1.5.0-py3-none-manylinux_2_27_x86_64.manylinux_2_28_x86_64.whl
scikit_learn-1.9.1-cp315-cp315-manylinux_2_27_x86_64.manylinux_2_28_x86_64.whl
scipy-1.18.1-cp315-cp315-manylinux_2_27_x86_64.manylinux_2_28_x86_64.whl
```

Keputusan T15: runtime dan CI **tetap di 3.15.1**. Probe membuktikan 3.15.2
bisa dipakai, tetapi kenaikan versi runtime tidak termasuk perubahan ini supaya
image, lockfile, dan CI tetap pada satu versi yang sudah diuji end-to-end.
Kenaikan ke 3.15.2 dapat dilakukan di task dependency berikutnya setelah image
direbuild dan parity dijalankan ulang.

## 3. Peta lazy import

Tidak memakai PEP 810. Semua perubahan memakai `import` biasa di dalam fungsi,
kompatibel dengan Python 3.13 dan 3.15.

| Modul | Import yang ditunda | Kapan dimuat |
|---|---|---|
| `minepos_mining/api/` | `pandas`, `sklearn.preprocessing.MinMaxScaler`, seluruh modul pipeline | Saat `fetch_*`, `run_pipeline`, atau `run_pipeline_for` dipanggil |
| `minepos_mining/pipelines/prediction.py` | `prophet.Prophet`, `sklearn.metrics` | Saat `build_prophet_model` / `evaluate_model` dipanggil |
| `minepos_mining/pipelines/prediksibaku.py` | `prophet.Prophet`, `sklearn.metrics` | Saat pipeline prediksi bahan baku dipanggil |
| `minepos_mining/pipelines/association.py` | `mlxtend.frequent_patterns` | Saat pipeline asosiasi dipanggil |
| `minepos_mining/pipelines/bahanbaku.py` | `sklearn.preprocessing.MinMaxScaler` | Saat pipeline clustering bahan baku dipanggil |
| `minepos_mining/pipelines/kmeans_utils.py` | `sklearn.cluster.KMeans`, `sklearn.metrics.silhouette_score` | Saat `select_kmeans` dipanggil |

`GET /health` hanya memuat FastAPI, Starlette, Pydantic, dan python-dotenv.
Modul pipeline baru diimpor lewat `pipelines.load()` ketika sebuah run
benar-benar dieksekusi, jadi startup uvicorn dan health check tidak menunggu
Prophet/scikit-learn.

## 4. Sebelum vs sesudah

Benchmark dijalankan di image `python:3.15.1-slim` dengan lima proses baru
(`datamining/benchmark_imports.py`). Setiap proses mengimpor
`minepos_mining.api`, mencatat waktu import dan peak RSS, lalu memanggil
`health()`.

| Metrik | Sebelum | Sesudah | Perubahan |
|---|---:|---:|---|
| Import `minepos_mining.api` (median, T15) | 7,505 s | 1,311 s | **5,7x lebih cepat** |
| Peak RSS setelah import (median) | 216.656 KiB (~211,6 MiB) | 46.824 KiB (~45,7 MiB) | **~78% lebih kecil** |
| Modul berat termuat | pandas, numpy, sklearn, prophet, mlxtend, matplotlib | tidak ada | — |
| `health()` (median, setelah import) | 0,003 ms | 0,003 ms | tetap |

Rentang pengukuran: import 6,702–15,942 s sebelum, 1,087–1,557 s sesudah;
RSS 214.324–217.032 KiB sebelum, 46.752–46.916 KiB sesudah. Angka wall-clock
mengikuti beban host; rasio dan daftar modul adalah bukti utamanya.

Reproduksi:

```bash
docker run --rm -v "$PWD:/work:ro" -w /work minepos-datamining:latest \
  python datamining/benchmark_imports.py --repeat 5
```

## 5. Tes dan parity

Perintah di image runtime:

```bash
docker run --rm -v "$PWD:/work" -w /work minepos-datamining:latest sh -lc '
  pip install -q pytest httpx
  PYTHONPATH=/work:/work/datamining/src python -m pytest datamining -q
'
```

Hasil 30 Oktober 2026: **42 lulus, 11 subtes lulus** di Python 3.15.1
(image runtime) dan Python 3.13 (kompatibilitas). Tidak ada tes yang di-skip.
Angka 42 sudah termasuk lima tes parity pipeline.

Tes baru `datamining/test_lazy_imports.py` memakai subprocess terpisah supaya
`sys.modules` milik pytest tidak menutupi regresi:

- import `minepos_mining.api` tidak memuat pandas/numpy/sklearn/prophet/mlxtend/matplotlib;
- import `minepos_mining.pipelines.{prediction,prediksibaku,association,bahanbaku,kmeans_utils}`
  tidak memuat dependency beratnya;
- `health()` tetap mengembalikan `{"status": "ok", ...}` dengan cepat.

Parity lama tetap menjadi gerbang hasil bisnis:
`test_pipeline_parity.py` menjalankan dataset beku melalui kelima pipeline dan
membandingkan golden JSON. T15 tidak mengubah kode perhitungan, hanya lokasi
`import`, sehingga output clustering, prediksi, asosiasi, dan bahan baku tetap
sama.
