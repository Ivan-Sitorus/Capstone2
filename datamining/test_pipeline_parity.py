"""Before/after parity check for the frozen data-mining snapshot.

The golden JSON in ``fixtures/golden`` was produced by the pipelines *before*
Wave 3a performance work (see ``make_parity_golden.py``). This test runs the
same frozen dataset through the current pipelines and asserts that every
business field is unchanged.

Rules:
- values present in the golden file must exist in the new output;
- strings/ints must match exactly;
- floats are compared with an absolute tolerance;
- Prophet confidence-interval bounds (``batas_bawah``/``batas_atas``) are
  stochastic Monte-Carlo samples and are not business fields, so they are
  skipped;
- new fields (7/30-day aggregates) are allowed and validated for consistency.

Run:  python -m pytest datamining/test_pipeline_parity.py -q
"""

from __future__ import annotations

import datetime as dt
import json
import math
import unittest

import numpy as np
from pathlib import Path

from datamining.make_parity_fixtures import load_ingredients, load_orders, load_sales
from minepos_mining.pipelines import association, bahanbaku, prediksibaku, prediction

try:
    from minepos_mining.pipelines import clustering as mining_api
except Exception as exc:  # pragma: no cover
    mining_api = None
    API_IMPORT_ERROR = exc
else:
    API_IMPORT_ERROR = None

GOLDEN_DIR = Path(__file__).resolve().parent / "fixtures" / "golden"
STOCHASTIC_KEYS = {"batas_bawah", "batas_atas"}


def _jsonable(value):
    """Mirror the golden writer so Timestamp/numpy scalars compare fairly."""
    if isinstance(value, dict):
        return {str(key): _jsonable(item) for key, item in value.items()}
    if isinstance(value, (list, tuple)):
        return [_jsonable(item) for item in value]
    if isinstance(value, (dt.datetime, dt.date)):
        return value.isoformat()
    if type(value).__name__ in {"Timestamp", "Timedelta"}:
        return value.isoformat()
    if isinstance(value, np.integer):
        return int(value)
    if isinstance(value, np.floating):
        return float(value)
    return value


def _assert_matches(test: unittest.TestCase, expected, actual, path: str = "$",
                    tol: float = 1e-6) -> None:
    if isinstance(expected, dict):
        test.assertIsInstance(actual, dict, f"{path}: expected object")
        for key, value in expected.items():
            if key in STOCHASTIC_KEYS:
                continue
            test.assertIn(key, actual, f"{path}.{key}: missing in new output")
            _assert_matches(test, value, actual[key], f"{path}.{key}", tol)
        return

    if isinstance(expected, list):
        test.assertIsInstance(actual, list, f"{path}: expected list")
        test.assertEqual(len(expected), len(actual), f"{path}: length changed")
        for index, (exp, act) in enumerate(zip(expected, actual)):
            _assert_matches(test, exp, act, f"{path}[{index}]", tol)
        return

    if isinstance(expected, bool):
        test.assertIs(actual, expected, f"{path}: boolean changed")
        return

    if isinstance(expected, (int, float)):
        test.assertIsInstance(actual, (int, float), f"{path}: expected number")
        if isinstance(expected, float) or isinstance(actual, float):
            test.assertTrue(
                math.isclose(float(expected), float(actual), rel_tol=tol, abs_tol=tol),
                f"{path}: {expected!r} != {actual!r}",
            )
        else:
            test.assertEqual(expected, actual, f"{path}: integer changed")
        return

    test.assertEqual(expected, actual, f"{path}: value changed")


def _canonical_association(payload: dict) -> dict:
    """Order-independent copy for tie-heavy association output.

    Rules/frequent itemsets can tie on lift/support; the membership and the
    metrics are the business result, not the arbitrary order pandas picks.
    """
    payload = json.loads(json.dumps(payload))
    payload["rules"] = sorted(
        payload.get("rules", []),
        key=lambda row: (row.get("menu_pertama", ""), row.get("menu_kedua", "")),
    )
    payload["freq_1_itemsets"] = sorted(
        payload.get("freq_1_itemsets", []),
        key=lambda row: row.get("item", ""),
    )
    payload["freq_2_itemsets"] = sorted(
        payload.get("freq_2_itemsets", []),
        key=lambda row: row.get("items", ""),
    )
    return payload


class SnapshotParityTest(unittest.TestCase):
    def _golden(self, name: str) -> dict:
        return json.loads((GOLDEN_DIR / f"{name}.json").read_text())

    def test_clustering_menu(self):
        if mining_api is None:
            self.skipTest(f"issue: datamining-api-import; expires: 2026-12-31; clustering module unavailable: {API_IMPORT_ERROR}")
        actual = _jsonable(mining_api.run_pipeline(load_sales()))
        _assert_matches(self, self._golden("clustering"), actual)

    def test_prediction_menu(self):
        actual = _jsonable(prediction.run_prediction_pipeline(load_sales()))
        _assert_matches(self, self._golden("prediction"), actual)

        for row in actual["predictions"]:
            self.assertGreaterEqual(row["forecast_7d"], row["total_forecast"])
            self.assertGreaterEqual(row["forecast_30d"], row["forecast_7d"])

    def test_association_menu(self):
        actual = _jsonable(association.run_association_pipeline(load_orders()))
        _assert_matches(
            self,
            _canonical_association(self._golden("association")),
            _canonical_association(actual),
        )

    def test_clustering_ingredients(self):
        actual = _jsonable(bahanbaku.run_bahan_baku_pipeline(load_ingredients()))
        _assert_matches(self, self._golden("clustering_bahan_baku"), actual)

    def test_prediction_ingredients(self):
        actual = _jsonable(prediksibaku.run_prediction_pipeline_bahan_baku(load_ingredients()))
        _assert_matches(self, self._golden("prediction_bahan_baku"), actual)

        for row in actual["predictions"]:
            self.assertGreaterEqual(row["forecast_7d"], row["total_forecast"])
            self.assertGreaterEqual(row["forecast_30d"], row["forecast_7d"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
