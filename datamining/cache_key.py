"""Versioned cache key for forecast payloads.

The Laravel runner owns the cache, but the key must change whenever the
selection, data fingerprint, or pipeline code changes. This module keeps the
format in one place so the Python service can advertise the key it expects
(``X-Datamining-Cache-Key``) and Laravel can adopt it without re-deriving the
rules.

Side effects: none (pure key builder; reads ``DATAMINING_CODE_VERSION``).
"""

from __future__ import annotations

import os
from typing import Optional

try:
    from .selection import normalize_horizon_days, normalize_selection
except ImportError:  # when run from inside datamining/
    from selection import normalize_horizon_days, normalize_selection  # type: ignore

CODE_VERSION_ENV = "DATAMINING_CODE_VERSION"
DEFAULT_CODE_VERSION = "3a"


def resolve_code_version(value: Optional[str] = None) -> str:
    """Explicit value wins, then env, then the legacy config default."""
    if value is not None and value.strip():
        return value.strip()
    return (os.getenv(CODE_VERSION_ENV) or "").strip() or DEFAULT_CODE_VERSION


def build_cache_key(
    run_type: str,
    date_from: Optional[str] = None,
    date_to: Optional[str] = None,
    *,
    menu_ids=None,
    ingredient_ids=None,
    horizon_days: Optional[int] = None,
    fingerprint: Optional[str] = None,
    code_version: Optional[str] = None,
) -> str:
    """Build a cache key containing type, range, selection, and versions.

    With no selection and the legacy two-day horizon the key keeps the old
    ``datamining:type:from:to:fingerprint:code`` shape. Any selection or
    non-default horizon adds explicit segments, so an old payload can never be
    served for a new selection.
    """
    menus = normalize_selection(menu_ids, field="menu_ids")
    ingredients = normalize_selection(ingredient_ids, field="ingredient_ids")
    if menus and ingredients:
        raise ValueError("Pilih menu atau bahan baku, tidak keduanya.")

    horizon = normalize_horizon_days(horizon_days)
    parts = [
        "datamining",
        (run_type or "-").strip(),
        (date_from or "-").strip(),
        (date_to or "-").strip(),
    ]

    if menus:
        parts.append("menus=" + ",".join(str(i) for i in sorted(menus)))
    if ingredients:
        parts.append("ingredients=" + ",".join(str(i) for i in sorted(ingredients)))
    if horizon != 2:
        parts.append(f"days={horizon}")

    parts.append((fingerprint or "").strip() or "-")
    parts.append(resolve_code_version(code_version))

    return ":".join(parts)
