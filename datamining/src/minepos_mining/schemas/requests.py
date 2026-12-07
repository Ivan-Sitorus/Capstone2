"""Request contract for stateless ``POST /run``.

The endpoint keeps manual parsing instead of a Pydantic body model: the
existing contract rejects bad input with ``400`` and an Indonesian message,
while FastAPI's model validation would answer ``422`` with a different shape.
Parsing here keeps every rule in one place and leaves the router thin.

The caller sends a bounded ``dataset``; the service does not read a database.
See :mod:`minepos_mining.datasets` for the dataset schema and caps.

Side effects: none (reads the ``DATAMINING_CODE_VERSION`` env via cache_key).
"""

from __future__ import annotations

from dataclasses import dataclass
from typing import Any, Optional, TypedDict

from ..datasets import normalize_dataset
from ..services.cache_key import build_cache_key
from ..services.selection import normalize_horizon_days, normalize_selection

ALLOWED_RUN_TYPES = frozenset({
    "clustering",
    "prediction",
    "association",
    "clustering-bahan-baku",
    "prediction-bahan-baku",
})


class RunBody(TypedDict, total=False):
    """Accepted JSON body shape; every field is validated below."""

    run_id: int
    type: str
    date_from: str
    date_to: str
    horizon_days: int
    menu_ids: list[int]
    ingredient_ids: list[int]
    fingerprint: str
    code_version: str
    dataset: dict


def as_text(value) -> str:
    return value.strip() if isinstance(value, str) else ""


def as_positive_int(value) -> Optional[int]:
    """Terima hanya integer JSON positif; bool dan string ditolak."""
    if isinstance(value, bool) or not isinstance(value, int):
        return None
    return value if value > 0 else None


@dataclass(slots=True)
class RunRequest:
    """Validated ``/run`` call, including the cache key the caller should use."""

    run_id: int
    run_type: str
    date_from: Optional[str]
    date_to: Optional[str]
    horizon_days: int
    menu_ids: list[int]
    ingredient_ids: list[int]
    dataset: dict
    cache_key: str


def parse_run_request(payload: Any) -> RunRequest:
    """Validate a JSON body; raise ``ValueError`` with the API-facing message."""
    body = payload if isinstance(payload, dict) else {}

    run_id = as_positive_int(body.get("run_id"))
    run_type = as_text(body.get("type"))
    date_from = as_text(body.get("date_from")) or None
    date_to = as_text(body.get("date_to")) or None

    if run_id is None or not run_type:
        raise ValueError("run_id dan type wajib diisi.")

    if run_type not in ALLOWED_RUN_TYPES:
        raise ValueError(f"Tipe data mining tidak dikenal: {run_type}")

    horizon_days = normalize_horizon_days(body.get("horizon_days"))
    menu_ids = normalize_selection(body.get("menu_ids"), field="menu_ids")
    ingredient_ids = normalize_selection(
        body.get("ingredient_ids"), field="ingredient_ids"
    )
    if menu_ids and ingredient_ids:
        raise ValueError("Pilih menu atau bahan baku, tidak keduanya.")

    dataset = normalize_dataset(run_type, body.get("dataset"))

    cache_key = build_cache_key(
        run_type,
        date_from,
        date_to,
        menu_ids=menu_ids,
        ingredient_ids=ingredient_ids,
        horizon_days=horizon_days,
        fingerprint=as_text(body.get("fingerprint")) or None,
        code_version=as_text(body.get("code_version")) or None,
    )

    return RunRequest(
        run_id=run_id,
        run_type=run_type,
        date_from=date_from,
        date_to=date_to,
        horizon_days=horizon_days,
        menu_ids=menu_ids,
        ingredient_ids=ingredient_ids,
        dataset=dataset,
        cache_key=cache_key,
    )
