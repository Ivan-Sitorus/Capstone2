"""Response shapes for the stateless data-mining API.

``TypedDict`` is erased at runtime, so these declarations document the payload
without filtering fields out of the JSON that Laravel consumes.

The service returns the canonical payload v2 inside ``payload``; it never
returns PNG/SVG/base64 chart files and never mutates a run row.

Side effects: none.
"""

from __future__ import annotations

from typing import TypedDict


class HealthResponse(TypedDict):
    status: str
    service: str


class RunAccepted(TypedDict):
    status: str
    run_id: int
    payload: dict


class RunFailed(TypedDict):
    status: str
    message: str
