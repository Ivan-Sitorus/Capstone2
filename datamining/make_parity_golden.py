"""Write canonical pipeline output for the frozen parity dataset.

This is the "before" snapshot used by ``test_pipeline_parity.py``. It must be
generated *before* changing a pipeline. Re-running it after an optimisation
would defeat the purpose, so the script refuses to overwrite an existing file
unless ``--force`` is passed.

    cd datamining
    python make_parity_golden.py
"""

from __future__ import annotations

import argparse
import datetime as dt
import json
import math
from pathlib import Path

import numpy as np

# Dev script: make the src package importable without an install step.
sys.path.insert(0, str(Path(__file__).resolve().parent / "src"))
sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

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


def _to_builtin(value):
    """Recursively convert numpy/pandas scalars to plain JSON types."""
    if isinstance(value, dict):
        return {str(key): _to_builtin(item) for key, item in value.items()}
    if isinstance(value, (list, tuple)):
        return [_to_builtin(item) for item in value]
    if isinstance(value, (dt.datetime, dt.date)):
        return value.isoformat()
    if type(value).__name__ in {"Timestamp", "Timedelta"}:
        return value.isoformat()
    if isinstance(value, (np.integer,)):
        return int(value)
    if isinstance(value, (np.floating,)):
        value = float(value)
    if isinstance(value, float):
        if math.isnan(value) or math.isinf(value):
            return None
        return value
    return value


def _clustering():
    if mining_api is None:
        raise RuntimeError(f"Could not import api.py: {API_IMPORT_ERROR}")
    return mining_api.run_pipeline(load_sales())


RUNNERS = {
    "clustering": _clustering,
    "prediction": lambda: prediction.run_prediction_pipeline(load_sales()),
    "association": lambda: association.run_association_pipeline(load_orders()),
    "clustering_bahan_baku": lambda: bahanbaku.run_bahan_baku_pipeline(load_ingredients()),
    "prediction_bahan_baku": lambda: prediksibaku.run_prediction_pipeline_bahan_baku(
        load_ingredients()
    ),
}


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--force", action="store_true", help="Overwrite existing golden files.")
    args = parser.parse_args(argv)

    GOLDEN_DIR.mkdir(parents=True, exist_ok=True)

    for name, runner in RUNNERS.items():
        target = GOLDEN_DIR / f"{name}.json"
        if target.exists() and not args.force:
            print(f"[SKIP] {target} already exists (pass --force to overwrite)")
            continue

        print(f"[RUN] {name} ...", flush=True)
        result = _to_builtin(runner())
        target.write_text(json.dumps(result, indent=2, sort_keys=True))
        print(f"[GOLDEN] {target}")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
