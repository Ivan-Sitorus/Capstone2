"""Forecast option rules, cache key, backtest, and API handler tests.

Run with:  python -m unittest datamining.test_forecast_selection
No database or Prophet fit is used here; the API handler is called directly.
"""

from __future__ import annotations

import json
import unittest
from pathlib import Path
from unittest import mock

try:
    from datamining import api as mining_api
    from datamining.backtest import aggregate_backtests, summarize_holdout
    from datamining.cache_key import build_cache_key
    from datamining.selection import (
        MAX_SELECTED_ITEMS,
        minimum_history_days,
        normalize_horizon_days,
        normalize_selection,
    )
except ImportError:  # when run from inside datamining/
    import api as mining_api  # type: ignore
    from backtest import aggregate_backtests, summarize_holdout  # type: ignore
    from cache_key import build_cache_key  # type: ignore
    from selection import (  # type: ignore
        MAX_SELECTED_ITEMS,
        minimum_history_days,
        normalize_horizon_days,
        normalize_selection,
    )


class SelectionRulesTest(unittest.TestCase):
    def test_horizon_defaults_to_two_days(self):
        self.assertEqual(2, normalize_horizon_days(None))

    def test_horizon_accepts_one_through_seven(self):
        for days in range(1, 8):
            with self.subTest(days=days):
                self.assertEqual(days, normalize_horizon_days(days))

    def test_horizon_rejects_out_of_range_and_non_integer(self):
        for value in (0, 8, -1, True, "7", 7.0):
            with self.subTest(value=value):
                with self.assertRaises(ValueError):
                    normalize_horizon_days(value)

    def test_selection_deduplicates_but_rejects_more_than_ten_items(self):
        self.assertEqual([3, 1], normalize_selection([3, 1, 3]))
        with self.assertRaises(ValueError):
            normalize_selection(list(range(1, MAX_SELECTED_ITEMS + 2)))

    def test_selection_rejects_non_positive_and_non_integer_ids(self):
        for value in ([0], [-2], [True], ["2"], [2.0], {"menu": 1}):
            with self.subTest(value=value):
                with self.assertRaises(ValueError):
                    normalize_selection(value)

    def test_minimum_history_grows_with_horizon(self):
        self.assertEqual(3, minimum_history_days(2))
        self.assertEqual(8, minimum_history_days(7))


class CacheKeyTest(unittest.TestCase):
    def test_default_key_keeps_legacy_shape(self):
        key = build_cache_key(
            "prediction", "2026-01-01", "2026-01-31",
            fingerprint="fp", code_version="3a",
        )
        self.assertEqual("datamining:prediction:2026-01-01:2026-01-31:fp:3a", key)

    def test_selection_order_does_not_change_the_key(self):
        first = build_cache_key(
            "prediction", "2026-01-01", "2026-01-31", menu_ids=[3, 1], fingerprint="fp"
        )
        second = build_cache_key(
            "prediction", "2026-01-01", "2026-01-31", menu_ids=[1, 3], fingerprint="fp"
        )
        self.assertEqual(first, second)

    def test_selection_fingerprint_and_code_version_change_the_key(self):
        base = build_cache_key("prediction", "2026-01-01", "2026-01-31", menu_ids=[1])
        self.assertNotEqual(
            base, build_cache_key("prediction", "2026-01-01", "2026-01-31", menu_ids=[2])
        )
        self.assertNotEqual(
            base,
            build_cache_key(
                "prediction", "2026-01-01", "2026-01-31", menu_ids=[1], fingerprint="new"
            ),
        )
        self.assertNotEqual(
            base,
            build_cache_key(
                "prediction", "2026-01-01", "2026-01-31", menu_ids=[1], code_version="next"
            ),
        )

    def test_horizon_changes_the_key(self):
        two = build_cache_key("prediction", "2026-01-01", "2026-01-31", horizon_days=2)
        seven = build_cache_key("prediction", "2026-01-01", "2026-01-31", horizon_days=7)
        self.assertNotEqual(two, seven)
        self.assertIn("days=7", seven)

    def test_ingredient_and_menu_selection_cannot_be_combined(self):
        with self.assertRaises(ValueError):
            build_cache_key(
                "prediction", "2026-01-01", "2026-01-31",
                menu_ids=[1], ingredient_ids=[2],
            )

    def test_matches_the_shared_laravel_cache_key_vectors(self):
        """The PHP runner reads the same fixture, so key formats cannot drift."""
        vectors = json.loads(
            (Path(__file__).parent / "fixtures" / "cache_key_vectors.json").read_text()
        )
        for vector in vectors:
            with self.subTest(vector["name"]):
                self.assertEqual(
                    vector["expected"],
                    build_cache_key(
                        vector["type"],
                        vector["date_from"],
                        vector["date_to"],
                        menu_ids=vector["menu_ids"],
                        ingredient_ids=vector["ingredient_ids"],
                        horizon_days=vector["horizon_days"],
                        fingerprint=vector["fingerprint"],
                        code_version=vector["code_version"],
                    ),
                )


class BacktestTest(unittest.TestCase):
    def test_backtest_uses_the_last_seven_observations(self):
        actual = [100.0] * 10 + [10.0, 20.0, 30.0, 40.0, 50.0, 60.0, 70.0]
        predicted = [0.0] * 10 + [20.0, 20.0, 30.0, 30.0, 50.0, 50.0, 70.0]
        result = summarize_holdout(actual, predicted, 7)

        self.assertTrue(result["ok"])
        self.assertEqual(7, result["n_test"])
        self.assertAlmostEqual(4.29, result["mae"], places=2)

    def test_backtest_skips_when_the_test_split_is_too_short(self):
        result = summarize_holdout([1.0, 2.0], [1.0, 2.0], 7)
        self.assertFalse(result["ok"])

    def test_aggregate_counts_evaluated_and_skipped_items(self):
        summary = aggregate_backtests([
            {"ok": True, "mae": 1.0, "rmse": 1.0, "mape": 10.0, "smape": 10.0},
            {"ok": False},
        ])
        self.assertEqual(2, summary["items"])
        self.assertEqual(1, summary["evaluated"])
        self.assertEqual(1, summary["skipped"])
        self.assertEqual(1.0, summary["mae"])



class ApiOptionsTest(unittest.TestCase):
    RUN_ROW = {"id": 7, "type": "prediction", "status": "running"}
    RESULT = {"status": "success", "total_menu": 2}

    def _call(self, extra=None):
        body = {
            "run_id": 7,
            "type": "prediction",
            "date_from": "2026-01-01",
            "date_to": "2026-01-31",
        }
        body.update(extra or {})
        response = mock.Mock()
        response.headers = {}
        self.fetch = mock.Mock(return_value=dict(self.RUN_ROW))
        with (
            mock.patch.object(mining_api, "_fetch_run", self.fetch),
            mock.patch.object(mining_api, "_run_pipeline_for", return_value=self.RESULT) as pipeline,
            mock.patch.object(mining_api, "_update_run", return_value=True),
        ):
            result = mining_api.run(response, body)
        return result, response, pipeline

    def test_handler_passes_horizon_and_deduplicated_selection_to_pipeline(self):
        result, response, pipeline = self._call(
            {"horizon_days": 7, "menu_ids": [3, 1, 3], "fingerprint": "fp"}
        )

        self.assertEqual({"status": "ok", "run_id": 7}, result)
        pipeline.assert_called_once_with(
            "prediction",
            "2026-01-01",
            "2026-01-31",
            horizon_days=7,
            menu_ids=[3, 1],
            ingredient_ids=[],
        )
        cache_key = response.headers["X-Datamining-Cache-Key"]
        self.assertIn("menus=1,3", cache_key)
        self.assertIn("days=7", cache_key)
        self.assertIn("fp", cache_key)

    def test_handler_rejects_more_than_ten_selected_items_before_db(self):
        with self.assertRaises(mining_api.HTTPException) as raised:
            self._call({"menu_ids": list(range(1, 12))})
        self.assertEqual(400, raised.exception.status_code)
        self.fetch.assert_not_called()

    def test_handler_rejects_invalid_horizon_before_db(self):
        with self.assertRaises(mining_api.HTTPException) as raised:
            self._call({"horizon_days": 8})
        self.assertEqual(400, raised.exception.status_code)
        self.fetch.assert_not_called()

    def test_handler_rejects_mixed_item_kinds_before_db(self):
        with self.assertRaises(mining_api.HTTPException) as raised:
            self._call({"menu_ids": [1], "ingredient_ids": [2]})
        self.assertEqual(400, raised.exception.status_code)
        self.fetch.assert_not_called()


if __name__ == "__main__":
    unittest.main(verbosity=2)


if __name__ == "__main__":
    unittest.main(verbosity=2)
