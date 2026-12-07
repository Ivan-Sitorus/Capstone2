"""Bounded dataset contract for the stateless mining API.

Laravel owns the database and sends one already-filtered, bounded dataset per
request. This module validates that dataset and turns it into the DataFrame
shape the numeric pipelines already understand. The service never opens a
database connection, never reads DB credentials, and never writes a run row.

Dataset schema (``schema_version`` 1)::

    {
      "schema_version": 1,
      "rows": [ {<column>: <scalar>, ...}, ... ],
      "total_transactions": 42
    }

Required columns by run type:

    clustering / prediction          Tanggal, Nama Item, Jumlah, Keuntungan
    association                      Tanggal, Order_id, Nama Item
    clustering-bahan-baku /
    prediction-bahan-baku            Tanggal, Bahan_Baku, Jumlah_Digunakan, Unit

``total_transactions`` is an optional integer >= 0 supplied by Laravel; it is
used for the v2 ``summary`` block because the aggregated rows no longer carry
order identifiers.

Side effects: none (pure validation and DataFrame construction).
"""

from __future__ import annotations

import json
import math
from datetime import date, datetime
from typing import Any

DATASET_SCHEMA_VERSION = 1

# One request must stay small enough to fit a VPS/worker memory budget. The
# Laravel side applies the same cap while it streams rows.
MAX_DATASET_ROWS = 20_000
MAX_DATASET_BYTES = 16 * 1024 * 1024

ORDER_COLUMNS = ("Tanggal", "Nama Item", "Jumlah", "Keuntungan")
ASSOCIATION_COLUMNS = ("Tanggal", "Order_id", "Nama Item")
INGREDIENT_COLUMNS = ("Tanggal", "Bahan_Baku", "Jumlah_Digunakan", "Unit")

_NUMERIC_COLUMNS = {
    "Jumlah": True,
    "Keuntungan": True,
    "Jumlah_Digunakan": True,
}

_MENU_TYPES = frozenset({"clustering", "prediction"})
_INGREDIENT_TYPES = frozenset({"clustering-bahan-baku", "prediction-bahan-baku"})


class DatasetError(ValueError):
    """Invalid or oversized dataset request."""


def required_columns(run_type: str) -> tuple[str, ...]:
    if run_type in _MENU_TYPES:
        return ORDER_COLUMNS
    if run_type == "association":
        return ASSOCIATION_COLUMNS
    if run_type in _INGREDIENT_TYPES:
        return INGREDIENT_COLUMNS
    raise DatasetError(f"Tipe data mining tidak dikenal: {run_type}")


def _is_scalar(value: Any) -> bool:
    if value is None or isinstance(value, (str, int, float, bool)):
        return True
    # numpy scalars expose item(); accepting them keeps the function useful
    # to direct pipeline tests without importing numpy at module import time.
    return hasattr(value, "item") and callable(value.item)


def _plain_scalar(value: Any) -> Any:
    if hasattr(value, "item") and callable(value.item):
        value = value.item()
    if isinstance(value, float) and not math.isfinite(value):
        raise DatasetError("Dataset memuat angka non-finite.")
    if isinstance(value, (datetime, date)):
        return value.isoformat()
    if value is None or isinstance(value, (str, int, float, bool)):
        return value
    raise DatasetError("Setiap nilai dataset harus skalar atau null.")


def normalize_dataset(run_type: str, dataset: Any) -> dict:
    """Validate and normalize a dataset object; raise ``DatasetError``."""
    if not isinstance(dataset, dict):
        raise DatasetError("dataset wajib berupa objek JSON.")

    version = dataset.get("schema_version", DATASET_SCHEMA_VERSION)
    if version != DATASET_SCHEMA_VERSION:
        raise DatasetError(
            f"schema_version dataset harus {DATASET_SCHEMA_VERSION}."
        )

    rows = dataset.get("rows")
    if not isinstance(rows, list):
        raise DatasetError("dataset.rows wajib berupa daftar.")
    if len(rows) > MAX_DATASET_ROWS:
        raise DatasetError(
            f"Dataset maksimal {MAX_DATASET_ROWS} baris; permintaan ini berisi "
            f"{len(rows)} baris."
        )

    columns = required_columns(run_type)
    normalized: list[dict] = []

    for index, row in enumerate(rows):
        if not isinstance(row, dict) or not row:
            raise DatasetError(f"dataset.rows[{index}] harus berupa objek baris.")
        missing = [column for column in columns if column not in row]
        if missing:
            raise DatasetError(
                f"dataset.rows[{index}] tidak memiliki kolom: {', '.join(missing)}."
            )

        clean: dict = {}
        for column in columns:
            value = _plain_scalar(row[column])
            if value is None:
                raise DatasetError(
                    f"dataset.rows[{index}].{column} tidak boleh null."
                )
            if column in _NUMERIC_COLUMNS:
                if isinstance(value, bool):
                    raise DatasetError(
                        f"dataset.rows[{index}].{column} harus angka."
                    )
                try:
                    value = float(value)
                except (TypeError, ValueError) as exc:
                    raise DatasetError(
                        f"dataset.rows[{index}].{column} harus angka."
                    ) from exc
                if value < 0:
                    raise DatasetError(
                        f"dataset.rows[{index}].{column} tidak boleh negatif."
                    )
            elif not isinstance(value, str) or value.strip() == "":
                raise DatasetError(
                    f"dataset.rows[{index}].{column} harus string tidak kosong."
                )
            else:
                value = value.strip()
            clean[column] = value
        normalized.append(clean)

    try:
        encoded_size = len(
            json.dumps(
                {"rows": normalized},
                ensure_ascii=False,
                separators=(",", ":"),
                default=str,
            ).encode("utf-8")
        )
    except (TypeError, ValueError) as exc:
        raise DatasetError("dataset tidak JSON-safe.") from exc

    if encoded_size > MAX_DATASET_BYTES:
        raise DatasetError(
            f"Dataset maksimal {MAX_DATASET_BYTES // (1024 * 1024)} MiB."
        )

    total_transactions = dataset.get("total_transactions")
    if total_transactions is not None:
        if isinstance(total_transactions, bool) or not isinstance(total_transactions, int):
            raise DatasetError("dataset.total_transactions harus integer >= 0.")
        if total_transactions < 0:
            raise DatasetError("dataset.total_transactions harus integer >= 0.")

    return {
        "schema_version": DATASET_SCHEMA_VERSION,
        "rows": normalized,
        "total_transactions": total_transactions,
    }


def dataframe_for(run_type: str, dataset: Any):
    """Build the pipeline DataFrame from a validated dataset.

    pandas is imported lazily so importing the API never pulls in the heavy
    numeric dependency tree.
    """
    import pandas as pd

    normalized = normalize_dataset(run_type, dataset)

    if not normalized["rows"]:
        raise DatasetError(
            "Tidak ada data pada dataset untuk rentang tanggal yang dipilih."
        )

    frame = pd.DataFrame(normalized["rows"])
    frame["Tanggal"] = pd.to_datetime(frame["Tanggal"], errors="raise")

    for column in _NUMERIC_COLUMNS:
        if column in frame.columns:
            frame[column] = pd.to_numeric(frame[column], errors="raise").astype(float)

    return frame, normalized
