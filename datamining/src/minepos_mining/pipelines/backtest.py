"""Seven-day holdout backtest summary.

The Prophet pipelines already split each item 75:25 into train/test. This
module turns the last seven test days into a compact backtest block: actual
versus predicted point values from the model that never saw those days. No
extra model is fitted, so the existing forecast runtime and business numbers
are unchanged.

Side effects: none (pure metrics).
"""

from __future__ import annotations

import math
from typing import Iterable

import numpy as np

BACKTEST_HORIZON_DAYS = 7


def _mape(actual: np.ndarray, predicted: np.ndarray) -> float:
    mask = actual != 0
    if not mask.any():
        return 0.0
    return float(
        np.mean(np.abs((actual[mask] - predicted[mask]) / actual[mask])) * 100
    )


def _smape(actual: np.ndarray, predicted: np.ndarray) -> float:
    denominator = (np.abs(actual) + np.abs(predicted)) / 2
    mask = denominator != 0
    if not mask.any():
        return 0.0
    return float(
        np.mean(np.abs(actual[mask] - predicted[mask]) / denominator[mask]) * 100
    )


def summarize_holdout(
    actual: Iterable[float],
    predicted: Iterable[float],
    horizon: int = BACKTEST_HORIZON_DAYS,
) -> dict:
    """Summarise the most recent ``horizon`` test rows for one item.

    Returns ``{"ok": False, ...}`` when the test split is shorter than the
    horizon; the caller aggregates those as ``skipped`` instead of inventing
    a metric from too few points.
    """
    y_true = np.asarray(list(actual), dtype=float)
    y_pred = np.asarray(list(predicted), dtype=float)
    usable = min(len(y_true), len(y_pred))

    if usable < horizon:
        return {
            "ok": False,
            "n_test": usable,
            "reason": f"Butuh minimal {horizon} hari data uji.",
        }

    y_true = y_true[-horizon:]
    y_pred = y_pred[-horizon:]

    return {
        "ok": True,
        "n_test": horizon,
        "mae": round(float(np.mean(np.abs(y_true - y_pred))), 2),
        "rmse": round(float(math.sqrt(np.mean((y_true - y_pred) ** 2))), 2),
        "mape": round(_mape(y_true, y_pred), 2),
        "smape": round(_smape(y_true, y_pred), 2),
    }


def aggregate_backtests(results: list[dict]) -> dict:
    """Average per-item backtest metrics into the payload-level block."""
    valid = [row for row in results if row.get("ok")]

    summary = {
        "horizon_days": BACKTEST_HORIZON_DAYS,
        "method": "last_n_test_days",
        "items": len(results),
        "evaluated": len(valid),
        "skipped": len(results) - len(valid),
    }

    if not valid:
        summary["mae"] = None
        summary["rmse"] = None
        summary["mape"] = None
        summary["smape"] = None
        return summary

    for field in ("mae", "rmse", "mape", "smape"):
        summary[field] = round(float(np.mean([row[field] for row in valid])), 2)

    return summary
