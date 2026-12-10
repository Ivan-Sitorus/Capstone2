"""Security and stateless-contract tests for the FastAPI data-mining service.

Run with:  python -m pytest datamining/test_api_security.py -q
(unittest style needs PYTHONPATH=datamining/src)

The tests never open a database connection. ``run_request`` is mocked except in
the dedicated stateless pipeline test module, so no K-Means/Prophet fit is
needed here.
"""

import importlib
import inspect
import os
import time
import unittest
from unittest import mock

try:
    from fastapi.testclient import TestClient
except ImportError:
    TestClient = None  # httpx (test-only) belum terpasang

from minepos_mining import api as mining_api
from minepos_mining.api.limits import MAX_REQUEST_BYTES, RATE_LIMIT_REQUESTS
from minepos_mining.api.routers import run as run_router
from minepos_mining.services import runner as run_service

API_KEY = "test-secret-key"
ALLOWED_ORIGIN = "https://admin.example.test"
DATASET = {
    "schema_version": 1,
    "total_transactions": 2,
    "rows": [
        {"Tanggal": "2026-01-01", "Nama Item": "Kopi", "Jumlah": 2, "Keuntungan": 10000},
        {"Tanggal": "2026-01-01", "Nama Item": "Roti", "Jumlah": 1, "Keuntungan": 5000},
        {"Tanggal": "2026-01-02", "Nama Item": "Kopi", "Jumlah": 3, "Keuntungan": 15000},
        {"Tanggal": "2026-01-02", "Nama Item": "Roti", "Jumlah": 2, "Keuntungan": 9000},
    ],
}
RUN_BODY = {
    "run_id": 7,
    "type": "clustering",
    "date_from": "2026-01-01",
    "date_to": "2026-01-31",
    "dataset": DATASET,
}
RESULT = {
    "payload_schema_version": 2,
    "summary": {
        "total_menu": 2,
        "total_ingredients": None,
        "best_k": 2,
        "silhouette_score": 0.5,
        "total_rules": None,
        "total_transactions": 2,
        "horizon_days": None,
    },
    "tables": {},
    "charts": {},
    "warnings": [],
}


class ApiSecurityTest(unittest.TestCase):
    def setUp(self):
        if TestClient is None:
            self.skipTest("issue: datamining-api-httpx; expires: 2027-03-31; httpx belum terpasang; pip install httpx untuk mengaktifkan tes API.")

        self._previous_key = os.environ.get("DATAMINING_API_KEY")
        self._previous_origins = os.environ.get("DATAMINING_ALLOWED_ORIGINS")
        os.environ["DATAMINING_API_KEY"] = API_KEY
        os.environ.pop("DATAMINING_ALLOWED_ORIGINS", None)
        self.client = TestClient(mining_api.app)

    def tearDown(self):
        for name, previous in (
            ("DATAMINING_API_KEY", self._previous_key),
            ("DATAMINING_ALLOWED_ORIGINS", self._previous_origins),
        ):
            if previous is None:
                os.environ.pop(name, None)
            else:
                os.environ[name] = previous
        importlib.reload(mining_api)

    def _reloaded_client(self, origins):
        env = {k: v for k, v in os.environ.items() if k != "DATAMINING_ALLOWED_ORIGINS"}
        if origins is not None:
            env["DATAMINING_ALLOWED_ORIGINS"] = origins
        with mock.patch.dict(os.environ, env, clear=True):
            importlib.reload(mining_api)
        return TestClient(mining_api.app)

    def _post_run(self, body=None, headers=None):
        return self.client.post(
            "/run", json=RUN_BODY if body is None else body, headers=headers or {}
        )

    def test_run_without_api_key_is_rejected_before_pipeline(self):
        with mock.patch.object(run_service, "run_request") as compute:
            response = self._post_run()

        self.assertEqual(401, response.status_code)
        compute.assert_not_called()

    def test_run_with_wrong_api_key_is_forbidden(self):
        with mock.patch.object(run_service, "run_request") as compute:
            response = self._post_run(headers={"X-API-Key": "wrong-key"})

        self.assertEqual(403, response.status_code)
        compute.assert_not_called()

    def test_run_accepts_bearer_token_and_returns_payload_v2(self):
        with mock.patch.object(
            run_service, "run_request", return_value=RESULT
        ) as compute:
            response = self._post_run(headers={"Authorization": f"Bearer {API_KEY}"})

        self.assertEqual(200, response.status_code)
        self.assertEqual(
            {"status": "ok", "run_id": 7, "payload": RESULT}, response.json()
        )
        compute.assert_called_once()
        self.assertIn("X-Datamining-Cache-Key", response.headers)

    def test_run_accepts_x_api_key_header(self):
        with mock.patch.object(run_service, "run_request", return_value=RESULT):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(200, response.status_code)

    def test_run_fails_closed_when_secret_is_not_configured(self):
        os.environ.pop("DATAMINING_API_KEY", None)

        response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(503, response.status_code)

    def test_oversized_body_is_rejected_with_413_before_pipeline(self):
        oversized = b"{" + b"x" * (MAX_REQUEST_BYTES + 1) + b"}"
        with mock.patch.object(run_service, "run_request") as compute:
            response = self.client.post(
                "/run",
                content=oversized,
                headers={
                    "X-API-Key": API_KEY,
                    "Content-Type": "application/json",
                },
            )

        self.assertEqual(413, response.status_code)
        self.assertIn(
            f"maksimal {MAX_REQUEST_BYTES // (1024 * 1024)} MiB",
            response.json()["detail"],
        )
        compute.assert_not_called()

    def test_oversized_body_without_key_is_still_rejected_by_auth_first(self):
        oversized = b"{" + b"x" * (MAX_REQUEST_BYTES + 1) + b"}"
        response = self.client.post(
            "/run",
            content=oversized,
            headers={"Content-Type": "application/json"},
        )

        self.assertEqual(401, response.status_code)
        self.assertEqual(
            "API key wajib dikirim lewat X-API-Key atau Authorization: Bearer.",
            response.json()["detail"],
        )

    def test_chunked_body_is_rejected_with_411(self):
        def chunks():
            yield b"{}"

        with mock.patch.object(run_service, "run_request") as compute:
            response = self.client.post(
                "/run",
                content=chunks(),
                headers={
                    "X-API-Key": API_KEY,
                    "Content-Type": "application/json",
                },
            )

        self.assertEqual(411, response.status_code)
        self.assertIn("Content-Length", response.json()["detail"])
        compute.assert_not_called()

    def test_burst_above_rate_limit_returns_429_with_retry_after(self):
        headers = {"X-API-Key": API_KEY}
        with mock.patch.object(run_service, "run_request", return_value=RESULT):
            for attempt in range(RATE_LIMIT_REQUESTS):
                response = self._post_run(headers=headers)
                self.assertEqual(200, response.status_code, f"request {attempt + 1}")

            blocked = self._post_run(headers=headers)

        self.assertEqual(429, blocked.status_code)
        self.assertIn("Batas permintaan data mining", blocked.json()["detail"])
        retry_after = blocked.headers.get("Retry-After")
        self.assertIsNotNone(retry_after)
        self.assertGreaterEqual(int(retry_after), 1)

    def test_rate_limit_buckets_are_per_forwarded_client(self):
        with mock.patch.object(run_service, "run_request", return_value=RESULT):
            for _ in range(RATE_LIMIT_REQUESTS):
                response = self._post_run(
                    headers={
                        "X-API-Key": API_KEY,
                        "X-Forwarded-For": "203.0.113.10",
                    }
                )
                self.assertEqual(200, response.status_code)

            blocked = self._post_run(
                headers={
                    "X-API-Key": API_KEY,
                    "X-Forwarded-For": "203.0.113.10",
                }
            )
            other_client = self._post_run(
                headers={
                    "X-API-Key": API_KEY,
                    "X-Forwarded-For": "203.0.113.11",
                }
            )

        self.assertEqual(429, blocked.status_code)
        self.assertEqual(200, other_client.status_code)

    def test_unauthenticated_traffic_does_not_consume_the_rate_budget(self):
        for _ in range(RATE_LIMIT_REQUESTS * 2):
            self.assertEqual(401, self._post_run().status_code)

        with mock.patch.object(run_service, "run_request", return_value=RESULT):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(200, response.status_code)

    def test_run_id_must_be_a_json_integer(self):
        for bad_run_id in ("7", 7.0, True, None, 0, -1):
            with self.subTest(run_id=bad_run_id):
                body = {**RUN_BODY, "run_id": bad_run_id}
                with mock.patch.object(run_service, "run_request") as compute:
                    response = self._post_run(
                        body=body, headers={"X-API-Key": API_KEY}
                    )

                self.assertEqual(400, response.status_code)
                compute.assert_not_called()

    def test_unknown_run_type_is_rejected_before_pipeline(self):
        body = {**RUN_BODY, "type": "drop-table"}
        with mock.patch.object(run_service, "run_request") as compute:
            response = self._post_run(body=body, headers={"X-API-Key": API_KEY})

        self.assertEqual(400, response.status_code)
        compute.assert_not_called()

    def test_missing_dataset_is_rejected_before_pipeline(self):
        body = {key: value for key, value in RUN_BODY.items() if key != "dataset"}
        with mock.patch.object(run_service, "run_request") as compute:
            response = self._post_run(body=body, headers={"X-API-Key": API_KEY})

        self.assertEqual(400, response.status_code)
        self.assertIn("dataset", response.json()["detail"])
        compute.assert_not_called()

    def test_dataset_over_row_cap_is_rejected_before_pipeline(self):
        too_many = {
            "schema_version": 1,
            "rows": [
                {
                    "Tanggal": "2026-01-01",
                    "Nama Item": "Kopi",
                    "Jumlah": 1,
                    "Keuntungan": 1000,
                }
            ]
            * 20_001,
        }
        with mock.patch.object(run_service, "run_request") as compute:
            response = self._post_run(
                body={**RUN_BODY, "dataset": too_many},
                headers={"X-API-Key": API_KEY},
            )

        self.assertEqual(400, response.status_code)
        self.assertIn("20000", response.json()["detail"])
        compute.assert_not_called()

    def test_pipeline_failure_returns_actionable_422(self):
        with mock.patch.object(
            run_service,
            "run_request",
            side_effect=ValueError("Data terlalu sedikit: butuh minimal 3 hari transaksi."),
        ):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(422, response.status_code)
        self.assertIn("butuh minimal 3 hari", response.json()["detail"])

    def test_health_is_public_and_fast(self):
        started = time.monotonic()
        response = self.client.get("/health")
        elapsed = time.monotonic() - started

        self.assertEqual(200, response.status_code)
        self.assertEqual("ok", response.json()["status"])
        self.assertLess(elapsed, 2.0)

    def test_run_handler_runs_in_threadpool_not_on_event_loop(self):
        self.assertFalse(inspect.iscoroutinefunction(run_router.run))

    def test_cors_rejects_origin_outside_allowlist(self):
        client = self._reloaded_client(None)
        response = client.options(
            "/run",
            headers={
                "Origin": "https://evil.example",
                "Access-Control-Request-Method": "POST",
                "Access-Control-Request-Headers": "x-api-key",
            },
        )

        self.assertNotIn("access-control-allow-origin", response.headers)

    def test_cors_allows_configured_origin_only(self):
        client = self._reloaded_client(ALLOWED_ORIGIN)
        allowed = client.options(
            "/run",
            headers={
                "Origin": ALLOWED_ORIGIN,
                "Access-Control-Request-Method": "POST",
                "Access-Control-Request-Headers": "x-api-key",
            },
        )
        blocked = client.options(
            "/run",
            headers={
                "Origin": "https://evil.example",
                "Access-Control-Request-Method": "POST",
            },
        )

        self.assertEqual(200, allowed.status_code)
        self.assertEqual(
            ALLOWED_ORIGIN, allowed.headers.get("access-control-allow-origin")
        )
        self.assertNotIn("access-control-allow-origin", blocked.headers)


if __name__ == "__main__":
    unittest.main()
