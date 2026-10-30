"""Portable database access for the data-mining service.

The PHP application supports PostgreSQL, MySQL/TiDB, and SQLite. This module
keeps the Python service on the same matrix: one adapter per driver and the
small set of SQL fragments whose syntax genuinely differs between engines.

Environment variables (Laravel-compatible names are accepted as fallbacks):

    DB_DRIVER or DB_CONNECTION   postgres | mysql | sqlite  (default: postgres)
    DB_HOST                      default 127.0.0.1
    DB_PORT                      default 5432 (postgres) / 3306 (mysql)
    DB_NAME or DB_DATABASE       database name (or SQLite file path)
    DB_USER or DB_USERNAME       user name
    DB_PASSWORD                  password
    DB_TIMEZONE                  PostgreSQL session timezone (default Asia/Jakarta)
    MYSQL_ATTR_SSL_CA            path to a CA bundle for MySQL TLS
"""

from __future__ import annotations

import os
import sqlite3
from datetime import date, timedelta
from pathlib import Path
from typing import Any, Optional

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


class BaseAdapter:
    driver = ""

    def __init__(
        self,
        *,
        host: Optional[str] = None,
        port: Optional[int | str] = None,
        database: Optional[str] = None,
        user: Optional[str] = None,
        password: Optional[str] = None,
    ) -> None:
        self.host = host or os.getenv("DB_HOST", "127.0.0.1")
        self.port = int(port or os.getenv("DB_PORT") or self.default_port())
        self.database = (
            database
            or os.getenv("DB_NAME")
            or os.getenv("DB_DATABASE")
            or self.default_database()
        )
        self.user = user or os.getenv("DB_USER") or os.getenv("DB_USERNAME") or "postgres"
        self.password = (
            password if password is not None else os.getenv("DB_PASSWORD", "")
        )
        self._connection: Any = None

    def default_port(self) -> int:
        raise NotImplementedError

    def default_database(self) -> str:
        raise NotImplementedError

    def _connect(self) -> Any:
        raise NotImplementedError

    def connection(self) -> Any:
        if self._connection is None:
            self._connection = self._connect()
        return self._connection

    def cursor(self) -> Any:
        return self.connection().cursor()

    def execute(self, sql: str, params: Optional[list | tuple] = None) -> list[dict]:
        cursor = self.cursor()
        try:
            cursor.execute(sql, params or [])
            return [dict(row) for row in cursor.fetchall()]
        finally:
            cursor.close()

    def commit(self) -> None:
        self.connection().commit()

    def rollback(self) -> None:
        self.connection().rollback()

    def close(self) -> None:
        if self._connection is not None:
            self._connection.close()
            self._connection = None

    def __enter__(self) -> "BaseAdapter":
        self.connection()
        return self

    def __exit__(self, exc_type, exc, tb) -> None:
        if exc_type is None:
            self.commit()
        else:
            self.rollback()
        self.close()


class PostgresAdapter(BaseAdapter):
    driver = POSTGRES

    def default_port(self) -> int:
        return 5432

    def default_database(self) -> str:
        return "pos_cafe"

    def _connect(self) -> Any:
        import psycopg2
        from psycopg2.extras import RealDictCursor

        return psycopg2.connect(
            host=self.host,
            port=self.port,
            dbname=self.database,
            user=self.user,
            password=self.password,
            options=f"-c TimeZone={os.getenv('DB_TIMEZONE', 'Asia/Jakarta')}",
            cursor_factory=RealDictCursor,
        )


class MySQLAdapter(BaseAdapter):
    driver = MYSQL

    def default_port(self) -> int:
        return 3306

    def default_database(self) -> str:
        return "pos_cafe"

    def _connect(self) -> Any:
        import pymysql
        from pymysql.cursors import DictCursor

        options: dict[str, Any] = {
            "host": self.host,
            "port": self.port,
            "database": self.database,
            "user": self.user,
            "password": self.password,
            "charset": "utf8mb4",
            "cursorclass": DictCursor,
            "autocommit": False,
        }

        ssl_ca = os.getenv("MYSQL_ATTR_SSL_CA") or os.getenv("DB_SSL_CA")
        if ssl_ca:
            options["ssl"] = {"ca": ssl_ca}

        return pymysql.connect(**options)


class SQLiteAdapter(BaseAdapter):
    driver = SQLITE

    def default_port(self) -> int:
        return 0

    def default_database(self) -> str:
        return str(Path(__file__).resolve().parent.parent / "database" / "database.sqlite")

    def __init__(self, **kwargs: Any) -> None:
        # SQLite tidak memiliki endpoint jaringan atau kredensial.
        super().__init__(host="127.0.0.1", port=0, user="", password="", **kwargs)

    def _connect(self) -> Any:
        database = self.database
        if database != ":memory:":
            Path(database).parent.mkdir(parents=True, exist_ok=True)

        connection = sqlite3.connect(
            database,
            timeout=int(os.getenv("DB_SQLITE_BUSY_TIMEOUT", "5000")) / 1000,
        )
        connection.row_factory = sqlite3.Row
        connection.execute("PRAGMA foreign_keys = ON")
        connection.execute("PRAGMA busy_timeout = 5000")
        connection.execute("PRAGMA journal_mode = WAL")
        connection.execute("PRAGMA synchronous = NORMAL")

        return connection


_ADAPTERS = {
    POSTGRES: PostgresAdapter,
    MYSQL: MySQLAdapter,
    SQLITE: SQLiteAdapter,
}


def get_adapter(driver: Optional[str] = None, **kwargs: Any) -> BaseAdapter:
    """Create an adapter without opening a connection until it is used."""
    resolved = resolve_driver(driver)
    return _ADAPTERS[resolved](**kwargs)
