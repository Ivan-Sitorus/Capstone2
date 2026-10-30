"""Menu clustering pipeline (K-Means + silhouette K selection).

Mengikuti 2REV_K_Means_REV_Pesanan.ipynb sel per sel.

Side effects: none (read-only transformation of the given DataFrame).
"""

from __future__ import annotations

from . import load


def run_pipeline(df: pd.DataFrame) -> dict:
    import pandas as pd
    from sklearn.preprocessing import MinMaxScaler

    prediction = load("prediction")
    select_kmeans = load("kmeans_utils").select_kmeans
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
