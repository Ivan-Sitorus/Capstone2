"""``POST /run`` — execute one queue row created by Laravel.

Sync ``def`` on purpose: FastAPI runs it in the threadpool so a long Prophet
fit never blocks the event loop or ``/health``.

Side effects: reads POS tables, writes one ``datamining_runs`` row, and sets
the ``X-Datamining-Cache-Key`` response header.
"""

from __future__ import annotations

from typing import Optional, Union

from fastapi import APIRouter, Body, Depends, HTTPException, Response

from ...repositories import runs
from ...schemas.requests import as_text, parse_run_request
from ...schemas.responses import RunAccepted, RunFailed
from ...services import runner
from ..dependencies import require_api_key

router = APIRouter()


@router.post("/run", dependencies=[Depends(require_api_key)])
def run(response: Response, payload: Optional[dict] = Body(default=None)) -> Union[RunAccepted, RunFailed]:
    try:
        request = parse_run_request(payload)
    except ValueError as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc

    response.headers["X-Datamining-Cache-Key"] = request.cache_key

    run_row = runs.fetch_run(request.run_id)
    if run_row is None:
        raise HTTPException(status_code=404, detail="Run data mining tidak ditemukan.")

    if as_text(run_row.get("type")) != request.run_type:
        raise HTTPException(status_code=409, detail="Tipe run tidak sesuai dengan data run.")

    if as_text(run_row.get("status")) != runs.RUN_STATUS_RUNNING:
        raise HTTPException(status_code=409, detail="Run sudah diproses; hasil tidak boleh ditimpa.")

    try:
        result = runner.run_pipeline_for(
            request.run_type,
            request.date_from,
            request.date_to,
            horizon_days=request.horizon_days,
            menu_ids=request.menu_ids,
            ingredient_ids=request.ingredient_ids,
        )
    except Exception as e:
        runs.update_run(
            request.run_id,
            "failed",
            error=str(e)[:2000],
            expected_status=runs.RUN_STATUS_RUNNING,
        )
        return {"status": "error", "run_id": request.run_id, "message": str(e)}

    if not runs.update_run(
        request.run_id,
        "completed",
        payload=result,
        expected_status=runs.RUN_STATUS_RUNNING,
    ):
        raise HTTPException(
            status_code=409,
            detail="Run tidak lagi berstatus berjalan; hasil tidak disimpan.",
        )

    return {"status": "ok", "run_id": request.run_id}
