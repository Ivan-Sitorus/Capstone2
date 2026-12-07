"""Import-boundary regression tests for T15 lazy imports.

Every check runs in a fresh subprocess so pytest's own imports cannot hide a
regression: if ``minepos_mining.api`` starts importing pandas/Prophet again, the
new process sees it. The heavy libraries are only allowed to load when a
function that actually needs them is called.

Run:  python -m pytest datamining/test_lazy_imports.py -q
"""

from __future__ import annotations

import json
import os
import subprocess
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
HEAVY_MODULES = ("pandas", "numpy", "sklearn", "prophet", "mlxtend", "matplotlib")

_API_PROBE = """
import json
import sys
import time

try:
    import resource
except ModuleNotFoundError:  # Windows CPython does not ship resource
    resource = None

started = time.perf_counter()
import minepos_mining.api as api
import_seconds = time.perf_counter() - started

started = time.perf_counter()
payload = api.health()
health_seconds = time.perf_counter() - started

print(json.dumps({
    "import_seconds": import_seconds,
    "health_seconds": health_seconds,
    "health": payload,
    "rss_kb": (
        resource.getrusage(resource.RUSAGE_SELF).ru_maxrss
        if resource is not None else 0
    ),
    "heavy_loaded": [
        name for name in %r if name in sys.modules
    ],
}))
""" % (HEAVY_MODULES,)

_MODULE_PROBE = """
import json
import sys

module_name, forbidden = sys.argv[1].split("|")
__import__(module_name)
loaded = [name for name in forbidden.split(",") if name in sys.modules]
print(json.dumps({"module": module_name, "loaded": loaded}))
"""


def _run_probe(*args: str) -> dict:
    env = dict(os.environ)
    python_path = os.pathsep.join((str(ROOT), str(ROOT / "datamining" / "src")))
    env["PYTHONPATH"] = python_path + (
        os.pathsep + env["PYTHONPATH"] if env.get("PYTHONPATH") else ""
    )
    completed = subprocess.run(
        [sys.executable, "-c", _MODULE_PROBE, *args]
        if args
        else [sys.executable, "-c", _API_PROBE],
        cwd=ROOT,
        env=env,
        text=True,
        capture_output=True,
        check=True,
    )
    return json.loads(completed.stdout.strip().splitlines()[-1])


class LazyImportTest(unittest.TestCase):
    def test_api_import_does_not_load_heavy_libraries(self):
        payload = _run_probe()

        self.assertEqual([], payload["heavy_loaded"])
        self.assertEqual(
            {"status": "ok", "service": "MinePOS Data Mining API"},
            payload["health"],
        )
        self.assertLess(payload["import_seconds"], 5.0)
        self.assertLess(payload["health_seconds"], 0.5)

    def test_pipeline_modules_do_not_import_their_heavy_dependency(self):
        cases = {
            "minepos_mining.pipelines.prediction": ("prophet", "sklearn", "matplotlib"),
            "minepos_mining.pipelines.prediksibaku": ("prophet", "sklearn", "matplotlib"),
            "minepos_mining.pipelines.association": ("mlxtend",),
            "minepos_mining.pipelines.bahanbaku": ("sklearn", "prophet", "mlxtend"),
            "minepos_mining.pipelines.kmeans_utils": ("sklearn",),
        }
        for module_name, forbidden in cases.items():
            with self.subTest(module=module_name):
                payload = _run_probe(
                    f"{module_name}|{','.join(forbidden)}"
                )
                self.assertEqual([], payload["loaded"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
