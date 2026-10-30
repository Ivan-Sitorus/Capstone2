"""FastAPI dependencies shared by the routers.

Side effects: none; the check reads the current environment per request.
"""

from __future__ import annotations

import hmac

from fastapi import HTTPException, Request

from ..config import expected_api_key, provided_api_key


def require_api_key(request: Request) -> None:
    """Tolak permintaan tanpa shared secret yang valid."""
    expected = expected_api_key()
    if expected is None:
        # Fail-closed: service yang tidak punya secret tidak boleh menerima run.
        raise HTTPException(
            status_code=503,
            detail="DATAMINING_API_KEY belum dikonfigurasi pada server data mining.",
        )

    provided = provided_api_key(request.headers)
    if provided is None:
        raise HTTPException(
            status_code=401,
            detail="API key wajib dikirim lewat X-API-Key atau Authorization: Bearer.",
            headers={"WWW-Authenticate": "Bearer"},
        )

    if not hmac.compare_digest(provided, expected):
        raise HTTPException(status_code=403, detail="API key tidak valid.")
