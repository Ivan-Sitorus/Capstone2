"""Security regression tests for the FastAPI data-mining service.

Run with:  python -m pytest datamining/test_api_security.py -q
(unittest style needs PYTHONPATH=datamining/src)

The database layer and pipelines are replaced with fakes, so the tests never
open a connection and never run K-Means/Prophet.
"""

import importlib
import inspect
import os
import tempfile
import time
import unittest
from unittest import mock

try:
    from fastapi.testclient import TestClient
except ImportError:
    TestClient = None  # httpx (test-only) belum terpasang

from minepos_mining import api as mining_api
from minepos_mining.api.routers import run as run_router
from minepos_mining.db import get_adapter as get_connection
from minepos_mining.repositories import runs as run_store
from minepos_mining.services import runner as run_service

API_KEY = "test-secret-key"
ALLOWED_ORIGIN = "https://admin.example.test"
RUN_BODY = {
    "run_id": 7,
    "type": "clustering",
    "date_from": "2026-01-01",
    "date_to": "2026-01-31",
}
RUNNING_ROW = {"id": 7, "type": "clustering", "status": "running"}
MINE_RESULT = {"status": "success", "total_menu": 2}


class ApiSecurityTest(unittest.TestCase):
    def setUp(self):
        if TestClient is None:
            self.skipTest("httpx belum terpasang; pip install httpx untuk tes API.")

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
        return self.client.post("/run", json=RUN_BODY if body is None else body, headers=headers or {})

    def test_run_without_api_key_is_rejected_before_db_lookup(self):
        with mock.patch.object(run_store, "fetch_run") as fetch:
            response = self._post_run()

        self.assertEqual(401, response.status_code)
        fetch.assert_not_called()

    def test_run_with_wrong_api_key_is_forbidden(self):
        with mock.patch.object(run_store, "fetch_run") as fetch:
            response = self._post_run(headers={"X-API-Key": "wrong-key"})

        self.assertEqual(403, response.status_code)
        fetch.assert_not_called()

    def test_run_accepts_bearer_token(self):
        with (
            mock.patch.object(run_store, "fetch_run", return_value=dict(RUNNING_ROW)),
            mock.patch.object(run_service, "run_pipeline_for", return_value=MINE_RESULT),
            mock.patch.object(run_store, "update_run", return_value=True) as update,
        ):
            response = self._post_run(headers={"Authorization": f"Bearer {API_KEY}"})

        self.assertEqual(200, response.status_code)
        self.assertEqual({"status": "ok", "run_id": 7}, response.json())
        update.assert_called_once_with(
            7, "completed", payload=MINE_RESULT, expected_status="running"
        )

    def test_run_accepts_x_api_key_header(self):
        with (
            mock.patch.object(run_store, "fetch_run", return_value=dict(RUNNING_ROW)),
            mock.patch.object(run_service, "run_pipeline_for", return_value=MINE_RESULT),
            mock.patch.object(run_store, "update_run", return_value=True),
        ):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(200, response.status_code)

    def test_run_fails_closed_when_secret_is_not_configured(self):
        os.environ.pop("DATAMINING_API_KEY", None)

        response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(503, response.status_code)

    def test_run_id_must_be_a_json_integer(self):
        for bad_run_id in ("7", 7.0, True, None, 0, -1):
            with self.subTest(run_id=bad_run_id):
                body = {**RUN_BODY, "run_id": bad_run_id}
                with mock.patch.object(run_store, "fetch_run") as fetch:
                    response = self._post_run(body=body, headers={"X-API-Key": API_KEY})

                self.assertEqual(400, response.status_code)
                fetch.assert_not_called()

    def test_run_id_must_exist(self):
        with mock.patch.object(run_store, "fetch_run", return_value=None):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(404, response.status_code)

    def test_run_type_must_match_stored_run(self):
        stored = {**RUNNING_ROW, "type": "prediction"}
        with (
            mock.patch.object(run_store, "fetch_run", return_value=stored),
            mock.patch.object(run_service, "run_pipeline_for") as pipeline,
        ):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(409, response.status_code)
        pipeline.assert_not_called()

    def test_completed_run_cannot_be_overwritten(self):
        stored = {**RUNNING_ROW, "status": "completed"}
        with (
            mock.patch.object(run_store, "fetch_run", return_value=stored),
            mock.patch.object(run_service, "run_pipeline_for") as pipeline,
            mock.patch.object(run_store, "update_run") as update,
        ):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(409, response.status_code)
        pipeline.assert_not_called()
        update.assert_not_called()

    def test_unknown_run_type_is_rejected_before_db_lookup(self):
        body = {**RUN_BODY, "type": "drop-table"}
        with mock.patch.object(run_store, "fetch_run") as fetch:
            response = self._post_run(body=body, headers={"X-API-Key": API_KEY})

        self.assertEqual(400, response.status_code)
        fetch.assert_not_called()

    def test_pipeline_failure_marks_run_failed(self):
        with (
            mock.patch.object(run_store, "fetch_run", return_value=dict(RUNNING_ROW)),
            mock.patch.object(
                run_service, "run_pipeline_for", side_effect=ValueError("Tidak ada data.")
            ),
            mock.patch.object(run_store, "update_run", return_value=True) as update,
        ):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(200, response.status_code)
        self.assertEqual("error", response.json()["status"])
        self.assertEqual(7, response.json()["run_id"])
        update.assert_called_once()
        self.assertEqual("failed", update.call_args.args[1])
        self.assertEqual("running", update.call_args.kwargs["expected_status"])

    def test_update_race_returns_conflict(self):
        with (
            mock.patch.object(run_store, "fetch_run", return_value=dict(RUNNING_ROW)),
            mock.patch.object(run_service, "run_pipeline_for", return_value=MINE_RESULT),
            mock.patch.object(run_store, "update_run", return_value=False),
        ):
            response = self._post_run(headers={"X-API-Key": API_KEY})

        self.assertEqual(409, response.status_code)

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
        self.assertEqual(ALLOWED_ORIGIN, allowed.headers.get("access-control-allow-origin"))
        self.assertNotIn("access-control-allow-origin", blocked.headers)


class RunStoreTest(unittest.TestCase):
    """Run storage guards against a real throwaway SQLite database."""

    def setUp(self):
        self.tmpdir = tempfile.TemporaryDirectory()
        self.db_path = os.path.join(self.tmpdir.name, "runs.sqlite")
        self.env = mock.patch.dict(
            os.environ,
            {"DB_DRIVER": "sqlite", "DB_DATABASE": self.db_path},
            clear=False,
        )
        self.env.start()
        self.addCleanup(self.tmpdir.cleanup)
        self.addCleanup(self.env.stop)
        self._create_schema()

    def _create_schema(self):
        conn = get_connection()
        try:
            conn.execute(
                """
                CREATE TABLE datamining_runs (
                    id INTEGER PRIMARY KEY,
                    type TEXT NOT NULL,
                    status TEXT NOT NULL,
                    payload TEXT NULL,
                    error TEXT NULL,
                    updated_at TEXT NULL
                )
                """
            )
            conn.execute(
                "INSERT INTO datamining_runs (id, type, status) VALUES (7, 'clustering', 'running')"
            )
            conn.commit()
        finally:
            conn.close()

    def test_fetch_run_returns_stored_row(self):
        row = run_store.fetch_run(7)

        self.assertEqual({"id": 7, "type": "clustering", "status": "running"}, row)
        self.assertIsNone(run_store.fetch_run(999))

    def test_completed_run_is_not_overwritten_by_late_writer(self):
        first = run_store.update_run(
            7, "completed", payload={"n": 1}, expected_status="running"
        )
        second = run_store.update_run(
            7, "completed", payload={"n": 2}, expected_status="running"
        )

        self.assertTrue(first)
        self.assertFalse(second)
        self.assertEqual("completed", run_store.fetch_run(7)["status"])


if __name__ == "__main__":
    unittest.main()
