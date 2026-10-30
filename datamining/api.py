"""
FastAPI — Data Mining API
MinePOS | Capstone STIE Totalwin

Endpoints:
  GET  /health            — cek status server (publik, tanpa I/O database)
  POST /run               — jalankan pipeline untuk satu baris datamining_runs

Keamanan:
  POST /run wajib mengirim shared secret dari env DATAMINING_API_KEY lewat
  header ``X-API-Key`` atau ``Authorization: Bearer <secret>``. Bila server
  tidak dikonfigurasi, endpoint menolak semua permintaan (fail-closed).
  CORS hanya mengizinkan origin dari env DATAMINING_ALLOWED_ORIGINS.

Import berat (pandas, scikit-learn, Prophet, mlxtend) sengaja ditunda sampai
fungsi yang memakainya dipanggil. ``GET /health`` dan startup uvicorn cukup
memuat FastAPI; pipeline hanya membayar biaya import saat benar-benar jalan.
"""

from __future__ import annotations

import hmac, os, warnings, json
import importlib
from typing import Optional

from fastapi import Body, Depends, FastAPI, HTTPException, Request, Response
from fastapi.middleware.cors import CORSMiddleware
from dotenv import load_dotenv

try:
    from .db import date_bound, date_sql, float_cast_sql, get_adapter, placeholder
except ImportError:
    from db import date_bound, date_sql, float_cast_sql, get_adapter, placeholder

warnings.filterwarnings("ignore")
load_dotenv()


def _pipeline_module(name: str):
    """Import modul pipeline saat dipakai, bukan saat aplikasi diimpor.

    Mendukung dua cara pemuatan yang sudah dipakai repo/test:
    ``import datamining.api`` (paket) dan ``import api`` dari dalam
    ``datamining/`` (flat).
    """
    if __package__:
        return importlib.import_module(f".{name}", __package__)
    return importlib.import_module(name)


API_KEY_ENV = "DATAMINING_API_KEY"
CORS_ORIGINS_ENV = "DATAMINING_ALLOWED_ORIGINS"

# Hanya tipe yang dikenal _run_pipeline_for(). Divalidasi sebelum menyentuh DB
# supaya payload sembarang tidak pernah sampai ke pipeline.
ALLOWED_RUN_TYPES = frozenset({
    "clustering",
    "prediction",
    "association",
    "clustering-bahan-baku",
    "prediction-bahan-baku",
})

RUN_STATUS_RUNNING = "running"


def _csv_env(name: str) -> list[str]:
    """Baca daftar dipisah koma dari env; nilai kosong berarti daftar kosong."""
    raw = os.getenv(name, "")
    return [item.strip() for item in raw.split(",") if item.strip()]


app = FastAPI(title="MinePOS — Data Mining API", version="2.0.0")
# Allowlist eksplisit: tanpa env, tidak ada origin yang diizinkan (bukan "*").
# Laravel memanggil API server-ke-server; CORS hanya untuk klien browser.
app.add_middleware(
    CORSMiddleware,
    allow_origins=_csv_env(CORS_ORIGINS_ENV),
    allow_credentials=False,
    allow_methods=["GET", "POST"],
    allow_headers=["Content-Type", "X-API-Key", "Authorization"],
)


def _expected_api_key() -> Optional[str]:
    value = (os.getenv(API_KEY_ENV) or "").strip()
    return value or None


def _provided_api_key(request: Request) -> Optional[str]:
    header_key = (request.headers.get("x-api-key") or "").strip()
    if header_key:
        return header_key

    scheme, _, token = (request.headers.get("authorization") or "").partition(" ")
    if scheme.lower() == "bearer" and token.strip():
        return token.strip()

    return None


def require_api_key(request: Request) -> None:
    """Dependency FastAPI: tolak permintaan tanpa shared secret yang valid."""
    expected = _expected_api_key()
    if expected is None:
        # Fail-closed: service yang tidak punya secret tidak boleh menerima run.
        raise HTTPException(
            status_code=503,
            detail="DATAMINING_API_KEY belum dikonfigurasi pada server data mining.",
        )

    provided = _provided_api_key(request)
    if provided is None:
        raise HTTPException(
            status_code=401,
            detail="API key wajib dikirim lewat X-API-Key atau Authorization: Bearer.",
            headers={"WWW-Authenticate": "Bearer"},
        )

    if not hmac.compare_digest(provided, expected):
        raise HTTPException(status_code=403, detail="API key tidak valid.")


# ── Koneksi DB ─────────────────────────────────────────────────────────────
def get_connection():
    """Return a DB-API connection for PostgreSQL, MySQL/TiDB, or SQLite."""
    return get_adapter()


def fetch_order_data(date_from: Optional[str] = None,
                     date_to:   Optional[str] = None,
                     menu_ids: Optional[list[int]] = None) -> pd.DataFrame:
    import pandas as pd
    ph = placeholder()
    date_expr = date_sql("o.created_at")
    where_clauses = ["o.status = 'completed'"]
    params: list = []

    if date_from and date_from.strip():
        where_clauses.append(f"o.created_at >= {ph}")
        params.append(date_bound(date_from))
    if date_to and date_to.strip():
        where_clauses.append(f"o.created_at < {ph}")
        params.append(date_bound(date_to, end=True))
    if menu_ids:
        id_placeholders = ", ".join([ph] * len(menu_ids))
        where_clauses.append(f"m.id IN ({id_placeholders})")
        params.extend(menu_ids)

    where_sql = " AND ".join(where_clauses)

    sql = f"""
        SELECT
            {date_expr}                                                  AS "Tanggal",
            m.name                                                      AS "Nama Item",
            {float_cast_sql("SUM(oi.quantity)")}                                     AS "Jumlah",
            {float_cast_sql("SUM(oi.subtotal - COALESCE(oi.cost_price, 0) * oi.quantity)")} AS "Keuntungan"
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN menus  m ON m.id = oi.menu_id
        WHERE {where_sql}
        GROUP BY {date_expr}, m.name
        ORDER BY {date_expr} ASC
    """

    conn = get_connection()
    try:
        cur = conn.cursor()
        try:
            cur.execute(sql, params or [])
            rows = cur.fetchall()
        finally:
            cur.close()
    finally:
        conn.close()

    df = pd.DataFrame([dict(r) for r in rows])
    if not df.empty:
        df["Tanggal"] = pd.to_datetime(df["Tanggal"])
    return df


def fetch_association_data(date_from: Optional[str] = None,
                           date_to:   Optional[str] = None) -> pd.DataFrame:
    import pandas as pd

    ph = placeholder()
    date_expr = date_sql("o.created_at")
    where_clauses = ["o.status = 'completed'"]
    params: list = []

    if date_from and date_from.strip():
        where_clauses.append(f"o.created_at >= {ph}")
        params.append(date_bound(date_from))
    if date_to and date_to.strip():
        where_clauses.append(f"o.created_at < {ph}")
        params.append(date_bound(date_to, end=True))

    where_sql = " AND ".join(where_clauses)

    sql = f"""
        SELECT
            {date_expr}   AS "Tanggal",
            o.order_code         AS "Order_id",
            m.name               AS "Nama Item"
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN menus  m ON m.id = oi.menu_id
        WHERE {where_sql}
    """

    conn = get_connection()
    try:
        cur = conn.cursor()
        try:
            cur.execute(sql, params or [])
            rows = cur.fetchall()
        finally:
            cur.close()
    finally:
        conn.close()

    df = pd.DataFrame([dict(r) for r in rows])
    if not df.empty:
        df["Tanggal"] = pd.to_datetime(df["Tanggal"])
    return df


def fetch_ingredient_data(date_from: Optional[str] = None,
                          date_to:   Optional[str] = None,
                          ingredient_ids: Optional[list[int]] = None) -> pd.DataFrame:
    import pandas as pd
    ph = placeholder()
    date_expr = date_sql("o.created_at")
    where_clauses = ["o.status = 'completed'"]
    params: list = []

    if date_from and date_from.strip():
        where_clauses.append(f"o.created_at >= {ph}")
        params.append(date_bound(date_from))
    if date_to and date_to.strip():
        where_clauses.append(f"o.created_at < {ph}")
        params.append(date_bound(date_to, end=True))
    if ingredient_ids:
        id_placeholders = ", ".join([ph] * len(ingredient_ids))
        where_clauses.append(f"i.id IN ({id_placeholders})")
        params.extend(ingredient_ids)

    where_sql = " AND ".join(where_clauses)

    sql = f"""
        SELECT
            {date_expr}                          AS "Tanggal",
            i.name                                      AS "Bahan_Baku",
            i.unit                                      AS "Unit",
            {float_cast_sql("SUM(oi.quantity * mi.quantity_used)")}  AS "Jumlah_Digunakan"
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN menu_ingredients mi ON mi.menu_id = oi.menu_id
        JOIN ingredients i ON i.id = mi.ingredient_id
        WHERE {where_sql}
        GROUP BY {date_expr}, i.id, i.name, i.unit
        ORDER BY {date_expr} ASC
    """

    conn = get_connection()
    try:
        cur = conn.cursor()
        try:
            cur.execute(sql, params or [])
            rows = cur.fetchall()
        finally:
            cur.close()
    finally:
        conn.close()

    df = pd.DataFrame([dict(r) for r in rows])
    if not df.empty:
        df["Tanggal"] = pd.to_datetime(df["Tanggal"])
    return df


# ── PIPELINE (mengikuti 2REV_K_Means_REV_Pesanan.ipynb sel per sel) ────────
def run_pipeline(df: pd.DataFrame) -> dict:
    import pandas as pd
    from sklearn.preprocessing import MinMaxScaler

    prediction = _pipeline_module("prediction")
    select_kmeans = _pipeline_module("kmeans_utils").select_kmeans
    _fill_missing_dates = prediction._fill_missing_dates
    _cap_iqr = prediction._cap_iqr

    logs = []

    # ── Parsing tanggal ───────────────────────────────────────────────────
    # Data dari sistem POS sudah bersih: tidak ada missing value atau duplikat
    # karena setiap baris order_item dibuat oleh sistem secara otomatis.
    df["Tanggal"] = pd.to_datetime(df["Tanggal"])
    logs.append({
        "tahap":  "Load Data Riwayat Pesanan",
        "detail": (
            f"Berhasil memuat {len(df)} baris item pesanan dari {df['Nama Item'].nunique()} menu unik. "
            f"Rentang data: {df['Tanggal'].min().date()} s/d {df['Tanggal'].max().date()}."
        ),
    })

    # ── Agregasi harian per menu (cell-7) ─────────────────────────────────
    df_sorted = df.sort_values("Tanggal", ascending=True)
    df_daily = df_sorted.groupby(
        ["Tanggal", "Nama Item"], as_index=False
    )[["Jumlah", "Keuntungan"]].sum()
    logs.append({
        "tahap":  "Agregasi Harian per Menu",
        "detail": (
            f"Diagregasi per Tanggal × Nama Item. "
            f"Baris: {len(df_daily)}, menu unik: {df_daily['Nama Item'].nunique()}."
        ),
    })

    # ── Lengkapi tanggal yang hilang per menu → isi 0 (cell-11) ──────────
    # Vektorisasi: satu operasi repeat/merge untuk semua menu dan kedua kolom,
    # menggantikan loop `pd.date_range` + merge per menu.
    df_daily["Tanggal"] = pd.to_datetime(df_daily["Tanggal"])
    min_date = df_daily["Tanggal"].min()
    max_date = df_daily["Tanggal"].max()

    df_final = _fill_missing_dates(df_daily, "Nama Item", ["Jumlah", "Keuntungan"])
    df_final = df_final.sort_values(["Nama Item", "Tanggal"]).reset_index(drop=True)
    logs.append({
        "tahap":  "Lengkapi Tanggal Kosong",
        "detail": f"Tanggal hilang diisi Jumlah=0, Keuntungan=0. Total baris setelah: {len(df_final)}.",
    })

    # ── Outlier IQR Capping per menu — untuk KEDUA variabel (cell-17) ─────
    # Aturan bounds tetap: hanya cap bila IQR > 0, batas floor/ceil 1.5×IQR.
    df_final, outlier_j = _cap_iqr(df_final, "Nama Item", "Jumlah")
    df_capped, outlier_k = _cap_iqr(df_final, "Nama Item", "Keuntungan")
    logs.append({
        "tahap":  "Outlier IQR Capping (Jumlah & Keuntungan)",
        "detail": f"Outlier di-cap: Jumlah={outlier_j} baris, Keuntungan={outlier_k} baris.",
    })

    # ── Agregasi total per menu — 2 variabel (cell-19) ────────────────────
    df_total = df_capped.groupby("Nama Item", as_index=False).agg(
        Total_Jumlah=("Jumlah", "sum"),
        Total_Keuntungan=("Keuntungan", "sum"),
    )
    logs.append({
        "tahap":  "Agregasi Total per Menu",
        "detail": (
            f"Total {len(df_total)} menu. "
            f"Total_Jumlah: min={df_total['Total_Jumlah'].min():.1f}, "
            f"max={df_total['Total_Jumlah'].max():.1f}. "
            f"Total_Keuntungan: min=Rp{df_total['Total_Keuntungan'].min():,.0f}, "
            f"max=Rp{df_total['Total_Keuntungan'].max():,.0f}."
        ),
    })

    # ── Feature Scaling MinMax pada 2 variabel (cell-22) ──────────────────
    x_train = df_total[["Total_Jumlah", "Total_Keuntungan"]].values
    scaler  = MinMaxScaler()
    x_train = scaler.fit_transform(x_train)
    logs.append({
        "tahap":  "Feature Scaling (MinMaxScaler)",
        "detail": "MinMaxScaler diterapkan pada [Total_Jumlah, Total_Keuntungan] → rentang [0, 1].",
    })

    sel = select_kmeans(x_train)

    best_k      = sel["best_k"]
    best_sil    = sel["best_sil"]
    sil_scores  = sel["sil_scores"]
    inertias    = sel["inertias"]
    k_range     = sel["k_range"]
    labels_by_k = sel["labels_by_k"]

    logs.append({
        "tahap":  "Penentuan K Optimal (Silhouette Score)",
        "detail": (
            f"K terbaik: {best_k} (Silhouette Score: {best_sil:.4f}). "
            f"Rentang K yang diuji: 2–{max(k_range)}."
        ),
    })

    df_total["Klaster"] = labels_by_k[best_k]
    logs.append({
        "tahap":  "K-Means Clustering",
        "detail": f"K-Means dijalankan: K={best_k}, random_state=42, n_init=10.",
    })

    # ── Cluster summary — rata-rata per klaster (cell-26, 28) ─────────────
    cs = df_total.groupby("Klaster", as_index=False).agg(
        rata_jumlah=("Total_Jumlah", "mean"),
        rata_keuntungan=("Total_Keuntungan", "mean"),
    )
    cs.columns = ["Klaster", "Rata-rata Jumlah Penjualan", "Rata-rata Keuntungan"]

    # ── Kategorisasi berdasarkan Total_Jumlah (cell-31) ───────────────────
    def kategori(j: float) -> str:
        if j >= 400:
            return "Sangat Laris"
        elif j >= 350:
            return "Laris"
        elif j >= 200:
            return "Cukup"
        return "Kurang Laris"

    df_total["Kategori"] = df_total["Total_Jumlah"].apply(kategori)
    logs.append({
        "tahap":  "Kategorisasi Penjualan",
        "detail": (
            "Kategori berdasarkan Total_Jumlah: "
            "Sangat Laris (≥400), Laris (350–399), Cukup (200–349), Kurang Laris (<200)."
        ),
    })

    # ── Laporan hasil clustering (cell-27) ────────────────────────────────
    laporan_clustering = (
        df_total[["Nama Item", "Total_Jumlah", "Total_Keuntungan", "Klaster"]]
        .sort_values(["Klaster", "Total_Keuntungan"], ascending=[True, False])
        .reset_index(drop=True)
    )

    # ── Laporan kategorisasi (cell-32) ────────────────────────────────────
    laporan_kategori = (
        df_total[["Nama Item", "Total_Jumlah", "Total_Keuntungan", "Klaster", "Kategori"]]
        .sort_values(["Kategori", "Total_Jumlah"], ascending=[True, False])
        .reset_index(drop=True)
    )

    # ── Susun output ──────────────────────────────────────────────────────
    cluster_summary_out = cs.to_dict(orient="records")
    for r in cluster_summary_out:
        r["Klaster"]                     = int(r["Klaster"])
        r["Rata-rata Jumlah Penjualan"]  = round(float(r["Rata-rata Jumlah Penjualan"]), 2)
        r["Rata-rata Keuntungan"]        = round(float(r["Rata-rata Keuntungan"]), 2)

    table_rows = laporan_clustering.to_dict(orient="records")
    for r in table_rows:
        r["Total_Jumlah"]     = float(r["Total_Jumlah"])
        r["Total_Keuntungan"] = float(r["Total_Keuntungan"])
        r["Klaster"]          = int(r["Klaster"])

    kategorisasi_rows = laporan_kategori.to_dict(orient="records")
    for r in kategorisasi_rows:
        r["Total_Jumlah"]     = float(r["Total_Jumlah"])
        r["Total_Keuntungan"] = float(r["Total_Keuntungan"])
        r["Klaster"]          = int(r["Klaster"])

    return {
        "status":             "success",
        "best_k":             best_k,
        "silhouette_score":   round(best_sil, 4),
        "total_menu":         int(len(df_total)),
        "date_range":         {"from": str(min_date.date()), "to": str(max_date.date())},
        "preprocessing_logs": logs,
        "table_rows":         table_rows,
        "kategorisasi_rows":  kategorisasi_rows,
        "cluster_summary":    cluster_summary_out,
        "elbow":              {"k": [int(k) for k in k_range], "inertia": [round(float(x), 6) for x in inertias]},
        "silhouette_curve":   {"k": [int(k) for k in k_range], "score": [round(float(x), 6) for x in sil_scores]},
    }


# ── ENDPOINTS ──────────────────────────────────────────────────────────────
@app.get("/health")
def health():
    return {"status": "ok", "service": "MinePOS Data Mining API"}


# ── Jalankan pipeline berdasarkan tipe (untuk fire-and-forget) ─────────────
def _run_pipeline_for(
    run_type: str,
    date_from,
    date_to,
    horizon_days: Optional[int] = None,
    menu_ids: Optional[list[int]] = None,
    ingredient_ids: Optional[list[int]] = None,
) -> dict:
    try:
        from .selection import normalize_horizon_days, normalize_selection
    except ImportError:
        from selection import normalize_horizon_days, normalize_selection  # type: ignore

    horizon_days = normalize_horizon_days(horizon_days)
    menu_ids = normalize_selection(menu_ids, field="menu_ids")
    ingredient_ids = normalize_selection(ingredient_ids, field="ingredient_ids")

    if run_type == "clustering":
        df = fetch_order_data(date_from, date_to, menu_ids=menu_ids or None)
        if df.empty:
            raise ValueError("Tidak ada data pesanan selesai pada rentang tanggal yang dipilih.")
        if df["Nama Item"].nunique() < 2:
            raise ValueError("Clustering butuh minimal 2 menu berbeda.")
        return run_pipeline(df)

    if run_type == "prediction":
        df = fetch_order_data(date_from, date_to, menu_ids=menu_ids or None)
        if df.empty:
            raise ValueError("Tidak ada data pesanan selesai pada rentang tanggal yang dipilih.")
        if menu_ids and df["Nama Item"].nunique() < len(menu_ids):
            raise ValueError(
                "Sebagian menu terpilih tidak memiliki data pada rentang tanggal tersebut."
            )
        if df["Tanggal"].nunique() < 3:
            raise ValueError("Data terlalu sedikit: butuh minimal 3 hari transaksi.")
        return _pipeline_module("prediction").run_prediction_pipeline(
            df, horizon_days=horizon_days, strict_items=bool(menu_ids)
        )

    if run_type == "association":
        df = fetch_association_data(date_from, date_to)
        if df.empty:
            raise ValueError("Tidak ada data pesanan pada rentang tanggal tersebut.")
        return _pipeline_module("association").run_association_pipeline(df)

    if run_type == "clustering-bahan-baku":
        df = fetch_ingredient_data(date_from, date_to, ingredient_ids=ingredient_ids or None)
        if df.empty:
            raise ValueError("Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih.")
        return _pipeline_module("bahanbaku").run_bahan_baku_pipeline(df)

    if run_type == "prediction-bahan-baku":
        df = fetch_ingredient_data(date_from, date_to, ingredient_ids=ingredient_ids or None)
        if df.empty:
            raise ValueError("Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih.")
        if ingredient_ids and df["Bahan_Baku"].nunique() < len(ingredient_ids):
            raise ValueError(
                "Sebagian bahan baku terpilih tidak memiliki data pada rentang tanggal tersebut."
            )
        if df["Tanggal"].nunique() < 3:
            raise ValueError("Data terlalu sedikit: butuh minimal 3 hari data.")
        return _pipeline_module("prediksibaku").run_prediction_pipeline_bahan_baku(
            df, horizon_days=horizon_days, strict_items=bool(ingredient_ids)
        )

    raise ValueError(f"Tipe data mining tidak dikenal: {run_type}")


def _fetch_run(run_id: int) -> Optional[dict]:
    """Ambil baris run yang akan diisi; None bila id tidak ada."""
    ph = placeholder()
    conn = get_connection()
    try:
        cur = conn.cursor()
        try:
            cur.execute(
                f"SELECT id, type, status FROM datamining_runs WHERE id = {ph}",
                (run_id,),
            )
            row = cur.fetchone()
        finally:
            cur.close()
    finally:
        conn.close()
    return dict(row) if row is not None else None


def _update_run(
    run_id: int,
    status: str,
    payload: Optional[dict] = None,
    error: Optional[str] = None,
    *,
    expected_status: Optional[str] = None,
) -> bool:
    """Update satu baris run; False bila guard ``expected_status`` gagal.

    ``expected_status`` mencegah hasil menimpa run yang sudah selesai/dibatalkan
    oleh permintaan lain (compare-and-set di level SQL).
    """
    ph = placeholder()
    where = f"id = {ph}"
    params: list = [status, json.dumps(payload, default=str) if payload is not None else None, error, run_id]
    if expected_status is not None:
        where += f" AND status = {ph}"
        params.append(expected_status)

    conn = get_connection()
    try:
        cur = conn.cursor()
        try:
            cur.execute(
                f"""UPDATE datamining_runs
                   SET status = {ph},
                       payload = {ph},
                       error = {ph},
                       updated_at = CURRENT_TIMESTAMP
                   WHERE {where}""",
                params,
            )
            conn.commit()
            return cur.rowcount > 0
        finally:
            cur.close()
    finally:
        conn.close()


def _as_text(value) -> str:
    return value.strip() if isinstance(value, str) else ""


def _as_positive_int(value) -> Optional[int]:
    """Terima hanya integer JSON positif; bool dan string ditolak."""
    if isinstance(value, bool) or not isinstance(value, int):
        return None
    return value if value > 0 else None


# Sync def: FastAPI menjalankannya di threadpool sehingga pipeline panjang
# tidak memblokir event loop maupun endpoint /health.
@app.post("/run", dependencies=[Depends(require_api_key)])
def run(response: Response, payload: Optional[dict] = Body(default=None)):
    body = payload if isinstance(payload, dict) else {}

    run_id    = _as_positive_int(body.get("run_id"))
    run_type  = _as_text(body.get("type"))
    date_from = _as_text(body.get("date_from")) or None
    date_to   = _as_text(body.get("date_to"))   or None

    if run_id is None or not run_type:
        raise HTTPException(status_code=400, detail="run_id dan type wajib diisi.")

    if run_type not in ALLOWED_RUN_TYPES:
        raise HTTPException(status_code=400, detail=f"Tipe data mining tidak dikenal: {run_type}")

    try:
        from .cache_key import build_cache_key
        from .selection import normalize_horizon_days, normalize_selection
    except ImportError:
        from cache_key import build_cache_key  # type: ignore
        from selection import normalize_horizon_days, normalize_selection  # type: ignore

    try:
        horizon_days = normalize_horizon_days(body.get("horizon_days"))
        menu_ids = normalize_selection(body.get("menu_ids"), field="menu_ids")
        ingredient_ids = normalize_selection(
            body.get("ingredient_ids"), field="ingredient_ids"
        )
        if menu_ids and ingredient_ids:
            raise ValueError("Pilih menu atau bahan baku, tidak keduanya.")
        cache_key = build_cache_key(
            run_type,
            date_from,
            date_to,
            menu_ids=menu_ids,
            ingredient_ids=ingredient_ids,
            horizon_days=horizon_days,
            fingerprint=_as_text(body.get("fingerprint")) or None,
            code_version=_as_text(body.get("code_version")) or None,
        )
    except ValueError as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc

    response.headers["X-Datamining-Cache-Key"] = cache_key

    run_row = _fetch_run(run_id)
    if run_row is None:
        raise HTTPException(status_code=404, detail="Run data mining tidak ditemukan.")

    stored_type = _as_text(run_row.get("type"))
    if stored_type != run_type:
        raise HTTPException(status_code=409, detail="Tipe run tidak sesuai dengan data run.")

    if _as_text(run_row.get("status")) != RUN_STATUS_RUNNING:
        raise HTTPException(status_code=409, detail="Run sudah diproses; hasil tidak boleh ditimpa.")

    try:
        result = _run_pipeline_for(
            run_type,
            date_from,
            date_to,
            horizon_days=horizon_days,
            menu_ids=menu_ids,
            ingredient_ids=ingredient_ids,
        )
    except Exception as e:
        _update_run(run_id, "failed", error=str(e)[:2000], expected_status=RUN_STATUS_RUNNING)
        return {"status": "error", "run_id": run_id, "message": str(e)}

    if not _update_run(run_id, "completed", payload=result, expected_status=RUN_STATUS_RUNNING):
        raise HTTPException(status_code=409, detail="Run tidak lagi berstatus berjalan; hasil tidak disimpan.")

    return {"status": "ok", "run_id": run_id}
