"""Forecast horizon, item-filter, and data-sufficiency tests.

Run:  python -m pytest datamining/test_forecast_pipeline.py -q
The pipeline tests use the frozen parity fixtures. Dataset filtering is tested
without a database: the service is stateless and receives bounded rows.
"""

from __future__ import annotations

import unittest

import pandas as pd

from datamining.make_parity_fixtures import load_ingredients, load_sales
from minepos_mining.datasets import normalize_dataset
from minepos_mining.pipelines import prediction, prediksibaku
from minepos_mining.services.runner import prepare_dataset, run_pipeline_for


def _sales_dataset() -> dict:
    frame = load_sales()
    rows = [
        {
            "Tanggal": row["Tanggal"].date().isoformat(),
            "Nama Item": row["Nama Item"],
            "Jumlah": float(row["Jumlah"]),
            "Keuntungan": float(row["Keuntungan"]),
        }
        for _, row in frame.iterrows()
    ]
    return {
        "schema_version": 1,
        "total_transactions": 120,
        "rows": rows,
    }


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


class BoundedDatasetTest(unittest.TestCase):
    def test_dataset_must_be_an_object_with_rows(self):
        with self.assertRaisesRegex(ValueError, "dataset"):
            normalize_dataset("clustering", None)
        with self.assertRaisesRegex(ValueError, "rows"):
            normalize_dataset("clustering", {"schema_version": 1})

    def test_dataset_rejects_missing_required_column(self):
        dataset = {
            "schema_version": 1,
            "rows": [{"Tanggal": "2026-01-01", "Nama Item": "Kopi", "Jumlah": 1}],
        }
        with self.assertRaisesRegex(ValueError, "Keuntungan"):
            normalize_dataset("clustering", dataset)

    def test_dataset_rejects_more_than_the_row_cap(self):
        dataset = {"schema_version": 1, "rows": [{}] * 20_001}
        with self.assertRaisesRegex(ValueError, "20000"):
            normalize_dataset("clustering", dataset)

    def test_date_filter_bounds_the_dataset_before_pipeline(self):
        frame, metadata = prepare_dataset(
            "clustering",
            _sales_dataset(),
            date_from="2026-01-10",
            date_to="2026-01-12",
        )

        self.assertEqual(
            {pd.Timestamp("2026-01-10"), pd.Timestamp("2026-01-11"), pd.Timestamp("2026-01-12")},
            set(frame["Tanggal"]),
        )
        self.assertEqual(120, metadata["total_transactions"])

    def test_run_pipeline_for_uses_the_supplied_dataset(self):
        dataset = _sales_dataset()
        dataset["rows"] = [
            row
            for row in dataset["rows"]
            if row["Tanggal"] in {"2026-01-01", "2026-01-02", "2026-01-03"}
            and row["Nama Item"] in {"Menu 00", "Menu 01"}
        ]
        result = run_pipeline_for(
            "prediction",
            dataset,
            date_from="2026-01-01",
            date_to="2026-01-03",
            horizon_days=2,
            menu_ids=[1, 2],
        )

        self.assertEqual(2, result["total_menu"])
        self.assertEqual(2, len(result["predictions"]))


if __name__ == "__main__":
    unittest.main(verbosity=2)
