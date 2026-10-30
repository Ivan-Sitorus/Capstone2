"""Forecast request options: horizon bounds and item selection.

These rules are shared by the FastAPI layer and the Prophet pipelines so the
same request is rejected the same way whether it arrives over HTTP or is
called directly from a test/job.

Side effects: none (pure validation helpers).
"""

from __future__ import annotations

from typing import Optional

MAX_SELECTED_ITEMS = 10
HORIZON_MIN_DAYS = 1
HORIZON_MAX_DAYS = 7
DEFAULT_HORIZON_DAYS = 2
MIN_FORECAST_DAYS = 3


def normalize_selection(values, *, field: str = "menu_ids") -> list[int]:
    """Validate a selected item id list and return unique ids in input order.

    ``None`` and ``[]`` mean "no filter" and return an empty list. Only JSON
    integers are accepted; booleans and numeric strings are rejected so a
    typo cannot silently select a different item.
    """
    if values is None:
        return []
    if not isinstance(values, (list, tuple)):
        raise ValueError(f"{field} harus berupa daftar id bilangan bulat positif.")

    unique: list[int] = []
    for raw in values:
        if isinstance(raw, bool) or not isinstance(raw, int) or raw <= 0:
            raise ValueError(f"{field} hanya boleh berisi id bilangan bulat positif.")
        if raw not in unique:
            unique.append(raw)

    if len(unique) > MAX_SELECTED_ITEMS:
        raise ValueError(
            f"Maksimal {MAX_SELECTED_ITEMS} item dapat dipilih sekaligus; "
            f"permintaan ini berisi {len(unique)} item."
        )

    return unique


def normalize_horizon_days(value: Optional[int]) -> int:
    """Return a validated 1–7 day horizon; ``None`` keeps the legacy 2 days."""
    if value is None:
        return DEFAULT_HORIZON_DAYS
    if isinstance(value, bool) or not isinstance(value, int):
        raise ValueError("horizon_days harus berupa bilangan bulat 1–7.")
    if not HORIZON_MIN_DAYS <= value <= HORIZON_MAX_DAYS:
        raise ValueError(
            f"horizon_days harus antara {HORIZON_MIN_DAYS} dan "
            f"{HORIZON_MAX_DAYS} hari."
        )
    return value


def minimum_history_days(horizon_days: int) -> int:
    """Minimum distinct transaction days needed to forecast a horizon.

    The pipeline always needs at least three days (train + test). A longer
    horizon additionally needs at least one training day per forecast day so
    the request cannot ask for seven days from two days of history.
    """
    return max(MIN_FORECAST_DAYS, horizon_days + 1)
