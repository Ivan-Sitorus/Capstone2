"""Generate canonical payload-v2 fixtures from the frozen golden outputs.

These fixtures are the cross-language parity artifact: the Python payload
builder produces them, and the Laravel test
``tests/Feature/Datamining/PythonPayloadParityTest.php`` passes each file
through ``App\\Support\\DataminingPayload``.

Run from the repository root::

    python datamining/make_v2_fixtures.py
"""

from __future__ import annotations

import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent
sys.path.insert(0, str(ROOT / "src"))

from minepos_mining.services.payload import build_payload

GOLDEN = ROOT / "fixtures" / "golden"
TARGET = ROOT / "fixtures" / "v2"

CASES = (
    ("clustering", "clustering", {"total_menu": 8, "total_transactions": 720}),
    (
        "prediction",
        "prediction",
        {
            "horizon_days": 2,
            "total_menu": 8,
            "total_transactions": 720,
        },
    ),
    ("association", "association", {"total_menu": 8, "total_transactions": 720}),
    (
        "clustering-bahan-baku",
        "clustering_bahan_baku",
        {"total_ingredients": 6, "total_transactions": 600},
    ),
    (
        "prediction-bahan-baku",
        "prediction_bahan_baku",
        {
            "horizon_days": 2,
            "total_ingredients": 6,
            "total_transactions": 600,
        },
    ),
)


def build() -> None:
    TARGET.mkdir(parents=True, exist_ok=True)

    for run_type, golden_name, context in CASES:
        result = json.loads((GOLDEN / f"{golden_name}.json").read_text())
        payload = build_payload(run_type, result, **context)
        target = TARGET / f"{run_type}.json"
        target.write_text(json.dumps(payload, ensure_ascii=False, indent=2) + "\n")
        print(f"[V2] {run_type}: {target.relative_to(ROOT)}")


if __name__ == "__main__":
    build()
