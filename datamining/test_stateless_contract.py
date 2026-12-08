"""Stateless API contract, payload v2 parity, and no-DB-adapter guards.

Run:  python -m pytest datamining/test_stateless_contract.py -q

The API test sends a bounded fixture dataset and runs a real K-Means pipeline.
The payload parity test uses the frozen golden pipeline outputs and checks the
same v2 shape that Laravel ``App\\Support\\DataminingPayload`` enforces.
"""

from __future__ import annotations

import ast
import json
import os
import unittest
from pathlib import Path

import pandas as pd

try:
    from fastapi.testclient import TestClient
except ImportError:
    TestClient = None

from datamining.make_parity_fixtures import load_sales
from minepos_mining.services.payload import (  # noqa: E402
    MAX_CANONICAL_BYTES,
    MAX_POINTS_PER_SERIES,
    MAX_SERIES_PER_CHART,
    PAYLOAD_SCHEMA_VERSION,
    build_payload,
)

ROOT = Path(__file__).resolve().parent
SRC = ROOT / "src" / "minepos_mining"
GOLDEN = ROOT / "fixtures" / "golden"
SUMMARY_KEYS = {
    "total_menu",
    "total_ingredients",
    "best_k",
    "silhouette_score",
    "total_rules",
    "total_transactions",
    "horizon_days",
}
TOP_LEVEL_KEYS = {
    "payload_schema_version",
    "summary",
    "tables",
    "charts",
    "warnings",
}
CHART_KEYS = {"type", "labels", "datasets", "options"}
DATASET_KEYS = {"label", "data", "unit", "series_key"}
FORBIDDEN_KEY_SEGMENTS = {
    "path",
    "file",
    "filename",
    "image",
    "base64",
    "png",
    "svg",
    "bytes",
    "width",
    "height",
    "mime",
    "blob",
    "disk",
    "storage",
    "callback",
    "formatter",
    "rawjs",
    "javascript",
}


def _fixture_dataset(menus=3, days=60) -> dict:
    frame = load_sales()
    frame = frame[frame["Nama Item"].isin([f"Menu {index:02d}" for index in range(menus)])]
    frame = frame[frame["Tanggal"] < frame["Tanggal"].min() + pd.Timedelta(days=days)]
    rows = [
        {
            "Tanggal": row["Tanggal"].date().isoformat(),
            "Nama Item": row["Nama Item"],
            "Jumlah": float(row["Jumlah"]),
            "Keuntungan": float(row["Keuntungan"]),
        }
        for _, row in frame.iterrows()
    ]
    return {"schema_version": 1, "total_transactions": 120, "rows": rows}


def _walk_keys(value, path=""):
    if isinstance(value, dict):
        for key, item in value.items():
            yield key, path
            yield from _walk_keys(item, f"{path}.{key}")
    elif isinstance(value, list):
        for index, item in enumerate(value):
            yield from _walk_keys(item, f"{path}[{index}]")


def _walk_strings(value):
    if isinstance(value, dict):
        for item in value.values():
            yield from _walk_strings(item)
    elif isinstance(value, list):
        for item in value:
            yield from _walk_strings(item)
    elif isinstance(value, str):
        yield value


class ApiStatelessTest(unittest.TestCase):
    def setUp(self):
        if TestClient is None:
            self.skipTest("issue: datamining-api-httpx; expires: 2027-03-31; httpx belum terpasang; pip install httpx untuk mengaktifkan tes API.")
        from minepos_mining import api as mining_api

        self._previous_key = os.environ.get("DATAMINING_API_KEY")
        os.environ["DATAMINING_API_KEY"] = "test-secret"
        self.client = TestClient(mining_api.create_app())

    def tearDown(self):
        if self._previous_key is None:
            os.environ.pop("DATAMINING_API_KEY", None)
        else:
            os.environ["DATAMINING_API_KEY"] = self._previous_key

    def test_fixture_dataset_returns_v2_payload_without_database(self):
        response = self.client.post(
            "/run",
            headers={"X-API-Key": "test-secret"},
            json={
                "run_id": 41,
                "type": "clustering",
                "date_from": "2026-01-01",
                "date_to": "2026-02-28",
                "fingerprint": "fixture",
                "code_version": "test",
                "dataset": _fixture_dataset(),
            },
        )

        self.assertEqual(200, response.status_code, response.text)
        body = response.json()
        self.assertEqual("ok", body["status"])
        self.assertEqual(41, body["run_id"])
        payload = body["payload"]

        self.assertEqual(TOP_LEVEL_KEYS, set(payload))
        self.assertEqual(PAYLOAD_SCHEMA_VERSION, payload["payload_schema_version"])
        self.assertEqual(SUMMARY_KEYS, set(payload["summary"]))
        self.assertEqual(3, payload["summary"]["total_menu"])
        self.assertIsInstance(payload["summary"]["best_k"], int)
        self.assertGreaterEqual(payload["summary"]["best_k"], 1)
        self.assertIsInstance(payload["summary"]["total_transactions"], int)
        self.assertIn("X-Datamining-Cache-Key", response.headers)

        self._assert_data_only(payload)

    def test_missing_dataset_is_rejected(self):
        response = self.client.post(
            "/run",
            headers={"X-API-Key": "test-secret"},
            json={"run_id": 41, "type": "clustering"},
        )

        self.assertEqual(400, response.status_code)
        self.assertIn("dataset", response.json()["detail"])

    def _assert_data_only(self, payload: dict) -> None:
        encoded = json.dumps(payload)
        lowered = encoded.lower()
        for needle in ("data:image", "<svg", "base64", ".png", ".svg"):
            self.assertNotIn(needle, lowered)

        for key, path in _walk_keys(payload):
            segments = [segment for segment in key.lower().replace("-", "_").split("_") if segment]
            self.assertFalse(
                FORBIDDEN_KEY_SEGMENTS.intersection(segments),
                f"forbidden key {path}.{key}",
            )

        for value in _walk_strings(payload):
            self.assertFalse(value.startswith("iVBORw0KGgo"))
            self.assertFalse(value.startswith("PHN2Zy"))


class PayloadParityTest(unittest.TestCase):
    def _golden(self, name: str) -> dict:
        return json.loads((GOLDEN / f"{name}.json").read_text())

    def _assert_contract(self, payload: dict, run_type: str) -> None:
        self.assertEqual(TOP_LEVEL_KEYS, set(payload))
        self.assertEqual(PAYLOAD_SCHEMA_VERSION, payload["payload_schema_version"])
        self.assertEqual(SUMMARY_KEYS, set(payload["summary"]))

        for key in ("total_menu", "total_ingredients", "best_k", "total_rules"):
            value = payload["summary"][key]
            self.assertTrue(value is None or (isinstance(value, int) and value >= 0))

        self.assertTrue(
            payload["summary"]["silhouette_score"] is None
            or -1 <= payload["summary"]["silhouette_score"] <= 1
        )
        self.assertIsInstance(payload["summary"]["total_transactions"], int)
        self.assertGreaterEqual(payload["summary"]["total_transactions"], 0)

        if run_type in ("prediction", "prediction-bahan-baku"):
            self.assertIsInstance(payload["summary"]["horizon_days"], int)
            self.assertGreaterEqual(payload["summary"]["horizon_days"], 1)
        else:
            self.assertIsNone(payload["summary"]["horizon_days"])

        self.assertLess(
            len(
                json.dumps(
                    {
                        "summary": payload["summary"],
                        "tables": payload["tables"],
                        "charts": payload["charts"],
                    },
                    separators=(",", ":"),
                ).encode()
            ),
            MAX_CANONICAL_BYTES,
        )

        for name, rows in payload["tables"].items():
            self.assertRegex(name, r"^[a-z][a-z0-9_]{0,63}$")
            self.assertIsInstance(rows, list)
            self.assertLessEqual(len(rows), 100 if name == "rules" else 500)
            for row in rows:
                self.assertIsInstance(row, dict)
                for column, value in row.items():
                    self.assertIsInstance(column, str)
                    self.assertTrue(
                        value is None or isinstance(value, (str, int, float, bool)),
                        f"non-scalar table value in {name}.{column}",
                    )

        for name, spec in payload["charts"].items():
            self.assertRegex(name, r"^[a-z][a-z0-9_]{0,63}$")
            self.assertEqual(CHART_KEYS, set(spec))
            self.assertIn(spec["type"], {
                "line", "bar", "area", "pie", "doughnut", "radar",
                "polarArea", "scatter", "bubble",
            })
            self.assertLessEqual(len(spec["labels"]), MAX_POINTS_PER_SERIES)
            self.assertLessEqual(len(spec["datasets"]), MAX_SERIES_PER_CHART)
            for dataset in spec["datasets"]:
                self.assertTrue({"label", "data"}.issubset(dataset))
                self.assertTrue(set(dataset).issubset(DATASET_KEYS))
                self.assertEqual(len(spec["labels"]), len(dataset["data"]))

    def test_menu_clustering_parity(self):
        payload = build_payload(
            "clustering",
            self._golden("clustering"),
            total_menu=8,
            total_transactions=720,
        )
        self._assert_contract(payload, "clustering")
        self.assertIn("table_rows", payload["tables"])
        self.assertIn("cluster_summary", payload["tables"])
        self.assertIn("cluster_averages", payload["charts"])

    def test_menu_prediction_parity(self):
        payload = build_payload(
            "prediction",
            self._golden("prediction"),
            horizon_days=2,
            total_menu=8,
            total_transactions=720,
        )
        self._assert_contract(payload, "prediction")
        self.assertIn("predictions", payload["tables"])
        self.assertIn("summary_table", payload["tables"])
        self.assertIn("forecast_all", payload["charts"])
        self.assertTrue(
            all("forecast" not in row for row in payload["tables"]["predictions"])
        )

    def test_association_parity(self):
        payload = build_payload(
            "association",
            self._golden("association"),
            total_menu=8,
            total_transactions=720,
        )
        self._assert_contract(payload, "association")
        self.assertIn("rules", payload["tables"])
        self.assertIn("freq_1_itemsets", payload["tables"])
        self.assertIn("frequent_items", payload["charts"])

    def test_ingredient_clustering_parity(self):
        payload = build_payload(
            "clustering-bahan-baku",
            self._golden("clustering_bahan_baku"),
            total_ingredients=6,
            total_transactions=600,
        )
        self._assert_contract(payload, "clustering-bahan-baku")
        self.assertIn("table_rows", payload["tables"])
        self.assertIn("rata_rata_table", payload["tables"])

    def test_ingredient_prediction_parity_and_all_items_split(self):
        result = self._golden("prediction_bahan_baku")
        # Real installations can have 44+ ingredients; the payload must split
        # all_items into <=20-series panel charts instead of one oversized chart.
        base = result["predictions"][0]
        result = dict(result)
        result["predictions"] = []
        for index in range(44):
            row = dict(base)
            row["nama_bahan_baku"] = f"Bahan {index:02d}"
            row["forecast"] = [
                {**day, "prediksi": float(index + 1)} for day in base["forecast"]
            ]
            result["predictions"].append(row)

        payload = build_payload(
            "prediction-bahan-baku",
            result,
            horizon_days=2,
            total_ingredients=44,
            total_transactions=600,
        )
        self._assert_contract(payload, "prediction-bahan-baku")

        all_items_charts = [
            name for name in payload["charts"] if name.startswith("all_items")
        ]
        self.assertEqual(
            ["all_items_1", "all_items_2", "all_items_3"], all_items_charts
        )
        for name in all_items_charts:
            self.assertLessEqual(
                len(payload["charts"][name]["datasets"]), MAX_SERIES_PER_CHART
            )


class NoDatabaseAdapterTest(unittest.TestCase):
    def test_api_path_has_no_database_adapter_imports(self):
        forbidden = ("psycopg2", "pymysql", "sqlite3", "libsql", "turso")
        offenders = []
        for path in SRC.rglob("*.py"):
            source = path.read_text(encoding="utf-8").lower()
            for needle in forbidden:
                if needle in source:
                    offenders.append(f"{path.relative_to(SRC)}: {needle}")
        self.assertEqual([], offenders)

    def test_database_and_repository_packages_do_not_exist(self):
        self.assertFalse((SRC / "db").exists())
        self.assertFalse((SRC / "repositories").exists())

    def test_no_python_module_imports_the_removed_db_layers(self):
        offenders = []
        for path in SRC.rglob("*.py"):
            tree = ast.parse(path.read_text(encoding="utf-8"), filename=str(path))
            for node in ast.walk(tree):
                names = []
                if isinstance(node, ast.Import):
                    names = [alias.name for alias in node.names]
                elif isinstance(node, ast.ImportFrom) and node.module:
                    names = [node.module]
                for name in names:
                    if name.startswith(
                        ("minepos_mining.db", "minepos_mining.repositories")
                    ):
                        offenders.append(f"{path.relative_to(SRC)}: {name}")
        self.assertEqual([], offenders)


if __name__ == "__main__":
    unittest.main(verbosity=2)
