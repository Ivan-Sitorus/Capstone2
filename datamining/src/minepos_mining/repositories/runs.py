"""Read/write access to ``datamining_runs``.

Laravel creates the row and polls it; the Python service fills in the result.
The update is a compare-and-set so a late writer cannot overwrite a run that
another request already finished.

Side effects: opens one database connection per call and writes one row on
:func:`update_run`.
"""

from __future__ import annotations

import json
from typing import Optional

from ..db import get_adapter, placeholder

RUN_STATUS_RUNNING = "running"


def fetch_run(run_id: int) -> Optional[dict]:
    """Ambil baris run yang akan diisi; None bila id tidak ada."""
    ph = placeholder()
    adapter = get_adapter()
    try:
        rows = adapter.execute(
            f"SELECT id, type, status FROM datamining_runs WHERE id = {ph}",
            (run_id,),
        )
    finally:
        adapter.close()
    return dict(rows[0]) if rows else None


def update_run(
    run_id: int,
    status: str,
    payload: Optional[dict] = None,
    error: Optional[str] = None,
    *,
    expected_status: Optional[str] = None,
) -> bool:
    """Update satu baris run; False bila guard ``expected_status`` gagal.

    ``expected_status`` mencegah hasil menimpa run yang sudah selesai/dibatalkan
    oleh permintaan lain (compare-and-set di level SQL).
    """
    ph = placeholder()
    where = f"id = {ph}"
    params: list = [status, json.dumps(payload, default=str) if payload is not None else None, error, run_id]
    if expected_status is not None:
        where += f" AND status = {ph}"
        params.append(expected_status)

    adapter = get_adapter()
    try:
        cursor = adapter.cursor()
        try:
            cursor.execute(
                f"""UPDATE datamining_runs
                   SET status = {ph},
                       payload = {ph},
                       error = {ph},
                       updated_at = CURRENT_TIMESTAMP
                   WHERE {where}""",
                params,
            )
            adapter.commit()
            return cursor.rowcount > 0
        finally:
            cursor.close()
    finally:
        adapter.close()
