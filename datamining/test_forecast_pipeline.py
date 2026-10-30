"""Forecast horizon, item-filter, and data-sufficiency tests.

Run with:  python -m unittest datamining.test_forecast_pipeline
The pipeline tests use the frozen parity fixtures; the filter tests use a
throwaway SQLite database so no shared database is touched.
"""

from __future__ import annotations

import os
import sqlite3
import tempfile
import unittest
from unittest import mock

import pandas as pd

try:
    from datamining import api as mining_api
    from datamining import prediction, prediksibaku
    from datamining.make_parity_fixtures import load_ingredients, load_sales
except ImportError:  # when run from inside datamining/
    import api as mining_api  # type: ignore
    import prediction  # type: ignore
    import prediksibaku  # type: ignore
    from make_parity_fixtures import load_ingredients, load_sales  # type: ignore


class ForecastPipelineTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        sales = load_sales()
        cls.two_menus = sales[sales["Nama Item"].isin(["Menu 00", "Menu 01"])].copy()
        ingredients = load_ingredients()
        cls.one_ingredient = ingredients[ingredients["Bahan_Baku"] == "Bahan 00"].copy()

    def test_menu_forecast_returns_daily_rows_for_requested_horizon(self):
        result = prediction.run_prediction_pipeline(self.two_menus, horizon_days=7)

        self.assertEqual(7, result["horizon_days"])
        self.assertEqual(7, result["forecast_days"])
        for row in result["predictions"]:
            self.assertEqual(7, len(row["forecast"]))
            dates = [pd.Timestamp(day["tanggal"]) for day in row["forecast"]]
            self.assertEqual(1, (dates[1] - dates[0]).days)
        self.assertEqual(2, result["backtest"]["items"])
        self.assertIn("mae", result["backtest"])

    def test_default_horizon_keeps_the_two_day_contract(self):
        result = prediction.run_prediction_pipeline(self.two_menus)

        self.assertEqual(2, result["forecast_days"])
        self.assertEqual(2, len(result["predictions"][0]["forecast"]))

    def test_selected_menu_with_too_few_days_raises_a_clear_error(self):
        short = self.two_menus[
            self.two_menus["Tanggal"] < self.two_menus["Tanggal"].min() + pd.Timedelta(days=2)
        ]
        with self.assertRaisesRegex(ValueError, "butuh minimal 3 hari"):
            prediction.run_prediction_pipeline(short, strict_items=True)

    def test_ingredient_forecast_returns_daily_rows_and_backtest(self):
        result = prediksibaku.run_prediction_pipeline_bahan_baku(
            self.one_ingredient, horizon_days=3
        )

        self.assertEqual(3, result["forecast_days"])
        self.assertEqual(3, len(result["predictions"][0]["forecast"]))
        self.assertEqual(1, result["backtest"]["items"])

    def test_selected_ingredient_with_too_few_days_raises_a_clear_error(self):
        short = self.one_ingredient[
            self.one_ingredient["Tanggal"]
            < self.one_ingredient["Tanggal"].min() + pd.Timedelta(days=2)
        ]
        with self.assertRaisesRegex(ValueError, "butuh minimal 3 hari"):
            prediksibaku.run_prediction_pipeline_bahan_baku(short, strict_items=True)


class FetchFilterTest(unittest.TestCase):
    def setUp(self):
        self.tmpdir = tempfile.TemporaryDirectory()
        self.db_path = os.path.join(self.tmpdir.name, "filters.sqlite")
        self.addCleanup(self.tmpdir.cleanup)
        self.env = mock.patch.dict(
            os.environ,
            {"DB_DRIVER": "sqlite", "DB_DATABASE": self.db_path},
            clear=False,
        )
        self.env.start()
        self.addCleanup(self.env.stop)
        self._seed()

    def _seed(self):
        conn = sqlite3.connect(self.db_path)
        try:
            conn.executescript(
                """
                CREATE TABLE menus (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
                CREATE TABLE orders (
                    id INTEGER PRIMARY KEY,
                    order_code TEXT NOT NULL,
                    status TEXT NOT NULL,
                    created_at TEXT NOT NULL
                );
                CREATE TABLE order_items (
                    id INTEGER PRIMARY KEY,
                    order_id INTEGER NOT NULL,
                    menu_id INTEGER NOT NULL,
                    quantity INTEGER NOT NULL,
                    subtotal REAL NOT NULL,
                    cost_price REAL NOT NULL
                );
                CREATE TABLE ingredients (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL,
                    unit TEXT NOT NULL
                );
                CREATE TABLE menu_ingredients (
                    id INTEGER PRIMARY KEY,
                    menu_id INTEGER NOT NULL,
                    ingredient_id INTEGER NOT NULL,
                    quantity_used REAL NOT NULL
                );
                INSERT INTO menus VALUES (1, 'Kopi'), (2, 'Roti');
                INSERT INTO ingredients VALUES (1, 'Biji Kopi', 'gram'), (2, 'Tepung', 'gram');
                INSERT INTO menu_ingredients VALUES (1, 1, 1, 10), (2, 2, 2, 20);
                INSERT INTO orders VALUES
                    (1, 'ORD-1', 'completed', '2026-01-01 10:00:00'),
                    (2, 'ORD-2', 'completed', '2026-01-02 10:00:00'),
                    (3, 'ORD-3', 'pending',   '2026-01-02 11:00:00');
                INSERT INTO order_items VALUES
                    (1, 1, 1, 2, 20000, 5000),
                    (2, 1, 2, 1, 15000, 4000),
                    (3, 2, 1, 3, 30000, 7500),
                    (4, 3, 2, 9, 90000, 36000);
                """
            )
            conn.commit()
        finally:
            conn.close()

    def test_menu_filter_limits_order_rows_to_selected_ids(self):
        frame = mining_api.fetch_order_data("2026-01-01", "2026-01-31", menu_ids=[2])
        self.assertEqual({"Roti"}, set(frame["Nama Item"]))

    def test_no_filter_keeps_all_completed_menus(self):
        frame = mining_api.fetch_order_data("2026-01-01", "2026-01-31")
        self.assertEqual({"Kopi", "Roti"}, set(frame["Nama Item"]))

    def test_ingredient_filter_limits_rows_to_selected_ids(self):
        frame = mining_api.fetch_ingredient_data(
            "2026-01-01", "2026-01-31", ingredient_ids=[1]
        )
        self.assertEqual({"Biji Kopi"}, set(frame["Bahan_Baku"]))


if __name__ == "__main__":
    unittest.main(verbosity=2)
