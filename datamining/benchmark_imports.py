"""Measure FastAPI data-mining import cost in a fresh process.

The benchmark answers two questions for T15:

1. How long does ``import minepos_mining.api`` take?
2. How much resident memory (peak RSS) does that import leave behind?
3. Which heavy libraries did the import pull in?

Each run is a separate subprocess so one import cannot warm the next run's
``sys.modules`` cache. The script only uses the standard library, so it also
works in the slim runtime image where pytest/httpx are not installed.

Usage (inside the runtime image)::

    python datamining/benchmark_imports.py
    python datamining/benchmark_imports.py --repeat 7 --json

The output is deterministic in shape; wall-clock and RSS values naturally
vary with the host and are reported as median/min/max.
"""

from __future__ import annotations

import argparse
import json
import os
import statistics
import subprocess
import sys
from pathlib import Path

HEAVY_MODULES = ("pandas", "numpy", "sklearn", "prophet", "mlxtend", "matplotlib")

_CHILD = r"""
import importlib
import json
import resource
import sys
import time

module_name = sys.argv[1]
started = time.perf_counter()
module = importlib.import_module(module_name)
elapsed = time.perf_counter() - started

health_ms = None
health = getattr(module, "health", None)
if callable(health):
    started = time.perf_counter()
    health()
    health_ms = (time.perf_counter() - started) * 1000

print(json.dumps({
    "import_seconds": elapsed,
    "rss_kb": resource.getrusage(resource.RUSAGE_SELF).ru_maxrss,
    "health_ms": health_ms,
    "heavy_loaded": [
        name for name in sys.argv[2].split(",") if name in sys.modules
    ],
}))
"""


def _repo_root() -> Path:
    return Path(__file__).resolve().parent.parent


def _child_env() -> dict[str, str]:
    root = _repo_root()
    python_path = os.pathsep.join((str(root), str(root / "datamining" / "src")))
    env = dict(os.environ)
    env["PYTHONPATH"] = python_path + (
        os.pathsep + env["PYTHONPATH"] if env.get("PYTHONPATH") else ""
    )
    return env


def _run_once(module: str) -> dict:
    completed = subprocess.run(
        [sys.executable, "-c", _CHILD, module, ",".join(HEAVY_MODULES)],
        cwd=_repo_root(),
        env=_child_env(),
        text=True,
        capture_output=True,
        check=True,
    )
    payload = json.loads(completed.stdout.strip().splitlines()[-1])
    payload["heavy_loaded"] = list(payload["heavy_loaded"])
    return payload


def _summarize(samples: list[dict]) -> dict:
    imports = [sample["import_seconds"] for sample in samples]
    rss = [sample["rss_kb"] for sample in samples]
    health = [
        sample["health_ms"] for sample in samples if sample["health_ms"] is not None
    ]
    return {
        "runs": len(samples),
        "import_seconds": {
            "median": statistics.median(imports),
            "min": min(imports),
            "max": max(imports),
        },
        "rss_kb": {
            "median": int(statistics.median(rss)),
            "min": min(rss),
            "max": max(rss),
        },
        "health_ms": (
            {"median": statistics.median(health), "min": min(health), "max": max(health)}
            if health
            else None
        ),
        "heavy_loaded": sorted(set(samples[0]["heavy_loaded"])),
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--module", default="minepos_mining.api")
    parser.add_argument("--repeat", type=int, default=5)
    parser.add_argument("--json", action="store_true", help="print JSON only")
    args = parser.parse_args(argv)

    samples = [_run_once(args.module) for _ in range(max(1, args.repeat))]
    summary = _summarize(samples)
    summary["module"] = args.module
    summary["python"] = sys.version.split()[0]

    if args.json:
        print(json.dumps(summary, indent=2, sort_keys=True))
        return 0

    imported = summary["import_seconds"]
    rss = summary["rss_kb"]
    print(f"module          : {summary['module']}")
    print(f"python          : {summary['python']}")
    print(f"runs            : {summary['runs']}")
    print(
        f"import seconds  : median {imported['median']:.3f} "
        f"(min {imported['min']:.3f}, max {imported['max']:.3f})"
    )
    print(
        f"peak RSS        : median {rss['median']} KiB "
        f"(min {rss['min']}, max {rss['max']})"
    )
    if summary["health_ms"]:
        health = summary["health_ms"]
        print(f"health() ms     : median {health['median']:.3f}")
    print(
        "heavy loaded    : "
        + (", ".join(summary["heavy_loaded"]) if summary["heavy_loaded"] else "(none)")
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
