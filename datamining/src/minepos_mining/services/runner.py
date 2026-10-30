"""Run one data-mining pipeline for a validated request.

The API layer and the tests share this function so a direct call rejects the
same input the HTTP endpoint would. Pipelines are imported on demand: the
service can answer ``/health`` without loading pandas or Prophet.

Side effects: reads the POS tables and runs a read-only pipeline.
"""

from __future__ import annotations

from typing import Optional

from .. import pipelines
from ..repositories import ingredients, orders
from ..services.selection import normalize_horizon_days, normalize_selection


def run_pipeline_for(
    run_type: str,
    date_from,
    date_to,
    horizon_days: Optional[int] = None,
    menu_ids: Optional[list[int]] = None,
    ingredient_ids: Optional[list[int]] = None,
) -> dict:
    """Fetch the rows for ``run_type`` and return the pipeline payload."""
    horizon_days = normalize_horizon_days(horizon_days)
    menu_ids = normalize_selection(menu_ids, field="menu_ids")
    ingredient_ids = normalize_selection(ingredient_ids, field="ingredient_ids")

    if run_type == "clustering":
        df = orders.fetch_order_data(date_from, date_to, menu_ids=menu_ids or None)
        if df.empty:
            raise ValueError("Tidak ada data pesanan selesai pada rentang tanggal yang dipilih.")
        if df["Nama Item"].nunique() < 2:
            raise ValueError("Clustering butuh minimal 2 menu berbeda.")
        return pipelines.load("clustering").run_pipeline(df)

    if run_type == "prediction":
        df = orders.fetch_order_data(date_from, date_to, menu_ids=menu_ids or None)
        if df.empty:
            raise ValueError("Tidak ada data pesanan selesai pada rentang tanggal yang dipilih.")
        if menu_ids and df["Nama Item"].nunique() < len(menu_ids):
            raise ValueError(
                "Sebagian menu terpilih tidak memiliki data pada rentang tanggal tersebut."
            )
        if df["Tanggal"].nunique() < 3:
            raise ValueError("Data terlalu sedikit: butuh minimal 3 hari transaksi.")
        return pipelines.load("prediction").run_prediction_pipeline(
            df, horizon_days=horizon_days, strict_items=bool(menu_ids)
        )

    if run_type == "association":
        df = orders.fetch_association_data(date_from, date_to)
        if df.empty:
            raise ValueError("Tidak ada data pesanan pada rentang tanggal tersebut.")
        return pipelines.load("association").run_association_pipeline(df)

    if run_type == "clustering-bahan-baku":
        df = ingredients.fetch_ingredient_data(
            date_from, date_to, ingredient_ids=ingredient_ids or None
        )
        if df.empty:
            raise ValueError("Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih.")
        return pipelines.load("bahanbaku").run_bahan_baku_pipeline(df)

    if run_type == "prediction-bahan-baku":
        df = ingredients.fetch_ingredient_data(
            date_from, date_to, ingredient_ids=ingredient_ids or None
        )
        if df.empty:
            raise ValueError("Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih.")
        if ingredient_ids and df["Bahan_Baku"].nunique() < len(ingredient_ids):
            raise ValueError(
                "Sebagian bahan baku terpilih tidak memiliki data pada rentang tanggal tersebut."
            )
        if df["Tanggal"].nunique() < 3:
            raise ValueError("Data terlalu sedikit: butuh minimal 3 hari data.")
        return pipelines.load("prediksibaku").run_prediction_pipeline_bahan_baku(
            df, horizon_days=horizon_days, strict_items=bool(ingredient_ids)
        )

    raise ValueError(f"Tipe data mining tidak dikenal: {run_type}")
