"""Run one data-mining pipeline from a bounded, caller-supplied dataset.

The service is stateless compute: Laravel reads the POS tables, bounds the
rows, and sends them in ``dataset``. This module validates the dataset, applies
the request's date/selection guards, runs the numeric pipeline, and returns the
canonical payload v2. It never opens a database connection and never writes a
run row.

Pipelines are imported on demand: the service can answer ``/health`` without
loading pandas or Prophet.

Side effects: none.
"""

from __future__ import annotations

from typing import Optional

from .. import pipelines
from ..datasets import DatasetError, dataframe_for
from ..services.payload import build_payload
from ..services.selection import normalize_horizon_days, normalize_selection


def _date_filter(frame, date_from: Optional[str], date_to: Optional[str]):
    import pandas as pd

    if date_from:
        try:
            start = pd.Timestamp(date_from)
        except (TypeError, ValueError) as exc:
            raise DatasetError("date_from bukan tanggal yang valid.") from exc
        frame = frame[frame["Tanggal"] >= start]

    if date_to:
        try:
            end = pd.Timestamp(date_to) + pd.Timedelta(days=1)
        except (TypeError, ValueError) as exc:
            raise DatasetError("date_to bukan tanggal yang valid.") from exc
        frame = frame[frame["Tanggal"] < end]

    return frame


def prepare_dataset(
    run_type: str,
    dataset,
    *,
    date_from: Optional[str] = None,
    date_to: Optional[str] = None,
):
    """Validate dataset, apply date bounds, and return ``(frame, metadata)``."""
    frame, normalized = dataframe_for(run_type, dataset)

    if date_from or date_to:
        frame = _date_filter(frame, date_from, date_to)

    if frame.empty:
        raise ValueError(
            "Tidak ada data pada dataset untuk rentang tanggal yang dipilih."
        )

    metadata = {
        "total_transactions": normalized.get("total_transactions"),
        "total_menu": int(frame["Nama Item"].nunique())
        if "Nama Item" in frame.columns
        else None,
        "total_ingredients": int(frame["Bahan_Baku"].nunique())
        if "Bahan_Baku" in frame.columns
        else None,
    }

    return frame.reset_index(drop=True), metadata


def run_pipeline_for(
    run_type: str,
    dataset,
    date_from=None,
    date_to=None,
    horizon_days: Optional[int] = None,
    menu_ids: Optional[list[int]] = None,
    ingredient_ids: Optional[list[int]] = None,
) -> dict:
    """Run the pipeline and return the legacy pipeline result dictionary."""
    horizon_days = normalize_horizon_days(horizon_days)
    menu_ids = normalize_selection(menu_ids, field="menu_ids")
    ingredient_ids = normalize_selection(ingredient_ids, field="ingredient_ids")

    if menu_ids and ingredient_ids:
        raise ValueError("Pilih menu atau bahan baku, tidak keduanya.")

    frame, _metadata = prepare_dataset(
        run_type,
        dataset,
        date_from=date_from,
        date_to=date_to,
    )
    return _run_pipeline(
        run_type,
        frame,
        horizon_days=horizon_days,
        menu_ids=menu_ids,
        ingredient_ids=ingredient_ids,
    )


def run_request(
    run_type: str,
    dataset,
    date_from=None,
    date_to=None,
    horizon_days: Optional[int] = None,
    menu_ids: Optional[list[int]] = None,
    ingredient_ids: Optional[list[int]] = None,
) -> dict:
    """Run the pipeline and convert its result to canonical payload v2."""
    horizon_days = normalize_horizon_days(horizon_days)
    menu_ids = normalize_selection(menu_ids, field="menu_ids")
    ingredient_ids = normalize_selection(
        ingredient_ids, field="ingredient_ids"
    )

    if menu_ids and ingredient_ids:
        raise ValueError("Pilih menu atau bahan baku, tidak keduanya.")

    frame, metadata = prepare_dataset(
        run_type,
        dataset,
        date_from=date_from,
        date_to=date_to,
    )

    result = _run_pipeline(
        run_type,
        frame,
        horizon_days=horizon_days,
        menu_ids=menu_ids,
        ingredient_ids=ingredient_ids,
    )

    total_transactions = metadata.get("total_transactions")
    if total_transactions is None:
        if run_type == "association":
            total_transactions = int(frame["Order_id"].nunique())
        else:
            # Laravel supplies the exact count. A missing count must not make
            # the v2 summary invalid; 0 is explicit "not supplied" and keeps
            # the key scalar as the contract requires.
            total_transactions = 0

    return build_payload(
        run_type,
        result,
        horizon_days=horizon_days,
        total_menu=metadata.get("total_menu"),
        total_ingredients=metadata.get("total_ingredients"),
        total_transactions=total_transactions,
    )


def _run_pipeline(
    run_type: str,
    frame,
    *,
    horizon_days: int,
    menu_ids: list[int],
    ingredient_ids: list[int],
) -> dict:
    if run_type == "clustering":
        if frame.empty:
            raise ValueError(
                "Tidak ada data pesanan selesai pada rentang tanggal yang dipilih."
            )
        if frame["Nama Item"].nunique() < 2:
            raise ValueError("Clustering butuh minimal 2 menu berbeda.")
        return pipelines.load("clustering").run_pipeline(frame)

    if run_type == "prediction":
        if frame.empty:
            raise ValueError(
                "Tidak ada data pesanan selesai pada rentang tanggal yang dipilih."
            )
        if menu_ids and frame["Nama Item"].nunique() < len(menu_ids):
            raise ValueError(
                "Sebagian menu terpilih tidak memiliki data pada rentang tanggal tersebut."
            )
        if frame["Tanggal"].nunique() < 3:
            raise ValueError("Data terlalu sedikit: butuh minimal 3 hari transaksi.")
        return pipelines.load("prediction").run_prediction_pipeline(
            frame, horizon_days=horizon_days, strict_items=bool(menu_ids)
        )

    if run_type == "association":
        if frame.empty:
            raise ValueError(
                "Tidak ada data pesanan pada rentang tanggal tersebut."
            )
        return pipelines.load("association").run_association_pipeline(frame)

    if run_type == "clustering-bahan-baku":
        if frame.empty:
            raise ValueError(
                "Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih."
            )
        return pipelines.load("bahanbaku").run_bahan_baku_pipeline(frame)

    if run_type == "prediction-bahan-baku":
        if frame.empty:
            raise ValueError(
                "Tidak ada data pemakaian bahan baku pada rentang tanggal yang dipilih."
            )
        if ingredient_ids and frame["Bahan_Baku"].nunique() < len(ingredient_ids):
            raise ValueError(
                "Sebagian bahan baku terpilih tidak memiliki data pada rentang tanggal tersebut."
            )
        if frame["Tanggal"].nunique() < 3:
            raise ValueError("Data terlalu sedikit: butuh minimal 3 hari data.")
        return pipelines.load("prediksibaku").run_prediction_pipeline_bahan_baku(
            frame, horizon_days=horizon_days, strict_items=bool(ingredient_ids)
        )

    raise ValueError(f"Tipe data mining tidak dikenal: {run_type}")
