"""``POST /run`` — stateless data-mining compute.

The body carries a bounded ``dataset`` supplied by Laravel. The handler
validates it, runs one pipeline in the threadpool (sync ``def``), and returns
the canonical payload v2. It never reads or writes a database row and never
emits chart images/files.

Side effects: none.
"""

from __future__ import annotations

from typing import Optional

from fastapi import APIRouter, Body, Depends, HTTPException, Response

from ...schemas.requests import parse_run_request
from ...schemas.responses import RunAccepted
from ...services import runner
from ..dependencies import require_api_key

router = APIRouter()


@router.post("/run", dependencies=[Depends(require_api_key)])
def run(
    response: Response,
    payload: Optional[dict] = Body(default=None),
) -> RunAccepted:
    try:
        request = parse_run_request(payload)
    except ValueError as exc:
        raise HTTPException(status_code=400, detail=str(exc)) from exc

    response.headers["X-Datamining-Cache-Key"] = request.cache_key

    try:
        result = runner.run_request(
            request.run_type,
            request.dataset,
            request.date_from,
            request.date_to,
            horizon_days=request.horizon_days,
            menu_ids=request.menu_ids,
            ingredient_ids=request.ingredient_ids,
        )
    except ValueError as exc:
        # Data-sufficiency / dataset errors are actionable client errors; the
        # Laravel job maps the message onto datamining_runs.error.
        raise HTTPException(status_code=422, detail=str(exc)) from exc

    return {"status": "ok", "run_id": request.run_id, "payload": result}
