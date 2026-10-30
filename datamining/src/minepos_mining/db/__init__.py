"""Database adapters and dialect helpers for the data-mining service.

Side effects: none at import time; adapters connect lazily.
"""

from .adapters import (
    BaseAdapter,
    MySQLAdapter,
    PostgresAdapter,
    SQLiteAdapter,
    get_adapter,
)
from .queries import (
    MYSQL,
    POSTGRES,
    SQLITE,
    date_bound,
    date_sql,
    float_cast_sql,
    json_cast_sql,
    placeholder,
    resolve_driver,
)

__all__ = [
    "MYSQL",
    "POSTGRES",
    "SQLITE",
    "BaseAdapter",
    "MySQLAdapter",
    "PostgresAdapter",
    "SQLiteAdapter",
    "date_bound",
    "date_sql",
    "float_cast_sql",
    "get_adapter",
    "json_cast_sql",
    "placeholder",
    "resolve_driver",
]
