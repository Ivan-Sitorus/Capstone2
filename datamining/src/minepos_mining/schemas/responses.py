"""Response shapes for the data-mining API.

``TypedDict`` is erased at runtime, so these declarations document the payload
without filtering fields out of the JSON that Laravel already consumes.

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


class RunFailed(TypedDict):
    status: str
    run_id: int
    message: str
