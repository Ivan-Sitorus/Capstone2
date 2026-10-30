"""Non-DB portability checks for the data-mining database layer.

Run with:  python -m unittest datamining.test_db_portability
The tests never open a connection; they only inspect generated SQL and the
adapter factory, so they are safe to run while another agent uses the shared
database.
"""

import unittest

try:
    from datamining.db import (
        MYSQL,
        POSTGRES,
        SQLITE,
        MySQLAdapter,
        PostgresAdapter,
        SQLiteAdapter,
        date_bound,
        date_sql,
        float_cast_sql,
        get_adapter,
        json_cast_sql,
        placeholder,
        resolve_driver,
    )
except ImportError:  # when run from inside datamining/
    from db import (  # type: ignore
        MYSQL,
        POSTGRES,
        SQLITE,
        MySQLAdapter,
        PostgresAdapter,
        SQLiteAdapter,
        date_bound,
        date_sql,
        float_cast_sql,
        get_adapter,
        json_cast_sql,
        placeholder,
        resolve_driver,
    )


class DialectTest(unittest.TestCase):
    def test_driver_aliases(self):
        self.assertEqual(resolve_driver("pgsql"), POSTGRES)
        self.assertEqual(resolve_driver("postgresql"), POSTGRES)
        self.assertEqual(resolve_driver("tidb"), MYSQL)
        self.assertEqual(resolve_driver("mariadb"), MYSQL)
        self.assertEqual(resolve_driver("sqlite3"), SQLITE)
        with self.assertRaises(ValueError):
            resolve_driver("oracle")

    def test_placeholder(self):
        self.assertEqual(placeholder(POSTGRES), "%s")
        self.assertEqual(placeholder(MYSQL), "%s")
        self.assertEqual(placeholder(SQLITE), "?")

    def test_date_sql(self):
        self.assertEqual(date_sql("o.created_at", POSTGRES), "(o.created_at)::date")
        self.assertEqual(date_sql("o.created_at", MYSQL), "DATE(o.created_at)")
        self.assertEqual(date_sql("o.created_at", SQLITE), "DATE(o.created_at)")

    def test_date_bound_is_half_open(self):
        self.assertEqual(date_bound("2026-01-31"), "2026-01-31 00:00:00")
        self.assertEqual(date_bound("2026-01-31", end=True), "2026-02-01 00:00:00")
        self.assertEqual(date_bound("2026-12-31", end=True), "2027-01-01 00:00:00")

    def test_float_cast_sql(self):
        self.assertEqual(
            float_cast_sql("SUM(oi.quantity)", POSTGRES),
            "CAST(SUM(oi.quantity) AS DOUBLE PRECISION)",
        )
        self.assertEqual(
            float_cast_sql("SUM(oi.quantity)", MYSQL),
            "CAST(SUM(oi.quantity) AS DOUBLE)",
        )
        self.assertEqual(
            float_cast_sql("SUM(oi.quantity)", SQLITE),
            "CAST(SUM(oi.quantity) AS REAL)",
        )

    def test_json_cast_sql(self):
        self.assertEqual(json_cast_sql("%s", MYSQL), "%s")
        self.assertEqual(json_cast_sql("?", SQLITE), "?")
        self.assertEqual(json_cast_sql("%s", POSTGRES), "CAST(%s AS JSON)")

    def test_adapter_factory_does_not_connect(self):
        self.assertIsInstance(get_adapter(POSTGRES), PostgresAdapter)
        self.assertIsInstance(get_adapter(MYSQL), MySQLAdapter)
        self.assertIsInstance(get_adapter(SQLITE), SQLiteAdapter)

    def test_sqlite_adapter_accepts_memory_database(self):
        adapter = get_adapter(SQLITE, database=":memory:")
        self.assertEqual(adapter.driver, SQLITE)
        self.assertEqual(adapter.database, ":memory:")
        self.assertIsNone(adapter._connection)


if __name__ == "__main__":
    unittest.main()
