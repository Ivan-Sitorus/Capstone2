"""Dialect helpers for the few SQL fragments that differ between engines.

The PHP application supports PostgreSQL, MySQL/TiDB, and SQLite. This module
keeps the Python service on the same matrix: one canonical driver name, the
DB-API placeholder, and the SQL expressions whose syntax genuinely differs.

Side effects: reads ``DB_DRIVER``/``DB_CONNECTION`` when no driver is given.
"""

from __future__ import annotations

import os
from datetime import date, timedelta
from typing import Optional

POSTGRES = "postgres"
MYSQL = "mysql"
SQLITE = "sqlite"

_DRIVER_ALIASES = {
    "postgres": POSTGRES,
    "postgresql": POSTGRES,
    "pgsql": POSTGRES,
    "mysql": MYSQL,
    "mariadb": MYSQL,
    "tidb": MYSQL,
    "sqlite": SQLITE,
    "sqlite3": SQLITE,
}


def resolve_driver(raw: Optional[str] = None) -> str:
    """Return the canonical driver name for an explicit value or the env."""
    value = (
        raw
        or os.getenv("DB_DRIVER")
        or os.getenv("DB_CONNECTION")
        or POSTGRES
    ).strip().lower()

    try:
        return _DRIVER_ALIASES[value]
    except KeyError as exc:
        raise ValueError(
            f"Unsupported DB_DRIVER/DB_CONNECTION: {raw or value!r}. "
            "Expected postgres, mysql, or sqlite."
        ) from exc


def placeholder(driver: Optional[str] = None) -> str:
    """DB-API parameter placeholder for the selected driver."""
    return "?" if resolve_driver(driver) == SQLITE else "%s"


def date_bound(value: str, *, end: bool = False) -> str:
    """Half-open timestamp bound for an index-friendly ``created_at`` filter.

    ``date_to`` is inclusive for the user, so callers pass ``end=True`` to get
    midnight of the following day and use ``created_at < bound``.
    """
    day = date.fromisoformat(value.strip()[:10])
    if end:
        day = day + timedelta(days=1)
    return f"{day.isoformat()} 00:00:00"


def date_sql(expr: str, driver: Optional[str] = None) -> str:
    """Portable date-truncation expression (no time component)."""
    resolved = resolve_driver(driver)
    if resolved == POSTGRES:
        return f"({expr})::date"
    return f"DATE({expr})"


def float_cast_sql(expr: str, driver: Optional[str] = None) -> str:
    """Cast an aggregate to a floating point value for pandas/numpy."""
    resolved = resolve_driver(driver)
    if resolved == POSTGRES:
        return f"CAST({expr} AS DOUBLE PRECISION)"
    if resolved == SQLITE:
        return f"CAST({expr} AS REAL)"
    return f"CAST({expr} AS DOUBLE)"


def json_cast_sql(token: str, driver: Optional[str] = None) -> str:
    """JSON cast that works on PostgreSQL, MySQL/TiDB, and SQLite."""
    resolved = resolve_driver(driver)
    if resolved == POSTGRES:
        return f"CAST({token} AS JSON)"
    # MySQL/TiDB menerima nilai teks JSON secara langsung; SQLite menyimpan teks.
    return token
