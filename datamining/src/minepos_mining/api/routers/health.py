"""Health check used by Docker, CI, and the Laravel runner.

Side effects: none; no database access, so the check stays fast even while a
pipeline is running in the threadpool.
"""

from __future__ import annotations

from fastapi import APIRouter

from ...schemas.responses import HealthResponse

router = APIRouter()


@router.get("/health")
def health() -> HealthResponse:
    return {"status": "ok", "service": "MinePOS Data Mining API"}
