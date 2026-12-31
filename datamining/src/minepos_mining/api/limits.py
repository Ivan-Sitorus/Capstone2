"""Request guards for the public ``POST /run`` endpoint.

The mining service is reachable through the public Vercel ``/mining`` prefix and
is protected only by the shared ``X-API-Key`` secret. Two bounds keep a leaked
key (or brute-force traffic) from turning one container instance into an
unbounded CPU/memory sink:

* a hard request-body cap, aligned with the 16 MiB ``MAX_DATASET_BYTES``
  contract in :mod:`minepos_mining.datasets`;
* a fixed-window request budget per client IP.

The guard is an ASGI middleware, not a FastAPI dependency, because FastAPI
reads and buffers the request body *before* it resolves dependencies. The
middleware checks the API key first (fail closed), then the declared body size,
then the rate budget — all from headers, without reading the body. Unauthenticated
traffic is therefore rejected with 401/403 before any body buffering, and a
missing server secret still fails closed with 503.

Chunked bodies are rejected with 411 instead of being buffered: without a
``Content-Length`` the application cannot enforce a cap before reading. Laravel
(Guzzle) always sends ``Content-Length`` for this JSON endpoint.

The rate limiter deliberately keeps its windows in process memory. It is a
**per container instance** limit, not a global one: Vercel may run N instances,
so the effective fleet budget is N times the configured value, and a restart or
cold start resets every window. That is bounded and useful against a single
abusive client, but a global limit requires a platform-level limit such as
the Vercel edge/WAF or a reverse proxy.

Side effects: the limiter stores one small window entry per recently seen
client in memory; entries expire after ``RATE_LIMIT_WINDOW_SECONDS``.
"""

from __future__ import annotations

import math
import threading
import time
from dataclasses import dataclass
from typing import Optional

from fastapi import HTTPException, Request
from starlette.responses import JSONResponse
from starlette.types import ASGIApp, Receive, Scope, Send

from .dependencies import require_api_key

# 16 MiB is the accepted dataset budget (``datasets.MAX_DATASET_BYTES``); the
# remaining 4 MiB covers the request envelope and JSON escaping/whitespace, so
# a body that the pipeline can legitimately accept is never rejected here.
MAX_REQUEST_BYTES = 20 * 1024 * 1024

# One interactive mining run takes roughly 1-7 seconds of CPU. Ten starts per
# minute per client is far above normal admin usage while still bounding a
# single abusive client to one run every six seconds on average.
RATE_LIMIT_REQUESTS = 10
RATE_LIMIT_WINDOW_SECONDS = 60.0

# Bound the in-memory client table even if a caller rotates (or spoofs) client
# addresses. At ~100 bytes per entry this is well under 1 MiB.
_MAX_TRACKED_CLIENTS = 4096
_PRUNE_EVERY = 256


@dataclass(slots=True)
class _Window:
    """One fixed-window counter."""

    expires_at: float
    count: int


class FixedWindowRateLimiter:
    """Thread-safe fixed-window limiter keyed by an arbitrary client string.

    ``check`` returns ``None`` when the request is allowed, or the number of
    whole seconds until the current window expires (>= 1) when it is not.
    """

    def __init__(
        self,
        limit: int = RATE_LIMIT_REQUESTS,
        window_seconds: float = RATE_LIMIT_WINDOW_SECONDS,
        clock=time.monotonic,
    ) -> None:
        if limit < 1:
            raise ValueError("limit harus >= 1")
        if window_seconds <= 0:
            raise ValueError("window_seconds harus > 0")

        self._limit = limit
        self._window_seconds = window_seconds
        self._clock = clock
        self._lock = threading.Lock()
        self._windows: dict[str, _Window] = {}
        self._calls = 0

    def check(self, key: str) -> Optional[int]:
        now = self._clock()
        with self._lock:
            self._calls += 1
            if self._calls % _PRUNE_EVERY == 0 or len(self._windows) >= _MAX_TRACKED_CLIENTS:
                self._prune(now)

            window = self._windows.get(key)
            if window is None or now >= window.expires_at:
                if len(self._windows) >= _MAX_TRACKED_CLIENTS:
                    # Keep the table bounded even when every entry belongs to a
                    # client that is still inside its window.
                    self._windows.pop(next(iter(self._windows)))
                self._windows[key] = _Window(
                    expires_at=now + self._window_seconds,
                    count=1,
                )
                return None

            if window.count >= self._limit:
                return max(1, math.ceil(window.expires_at - now))

            window.count += 1
            return None

    def _prune(self, now: float) -> None:
        expired = [
            key for key, window in self._windows.items() if now >= window.expires_at
        ]
        for key in expired:
            del self._windows[key]


def client_key(request: Request) -> str:
    """Identify the caller without trusting arbitrary amounts of header data.

    Vercel overwrites ``X-Forwarded-For`` at the edge, so the first hop is the
    public client address in deployment. Locally (and for direct container
    access, which Vercel does not expose publicly) the header is caller
    controlled; that only weakens the limiter for someone who can already reach
    the container, not for the public deployment path.
    """
    forwarded = (request.headers.get("x-forwarded-for") or "").split(",", 1)[0]
    host = forwarded.strip() or (request.client.host if request.client else "")
    return host[:128] or "unknown"


def _reject(exc: HTTPException) -> JSONResponse:
    return JSONResponse(
        status_code=exc.status_code,
        content={"detail": exc.detail},
        headers=exc.headers,
    )


class MiningRequestGuardMiddleware:
    """Bound ``POST /run`` before FastAPI buffers the body.

    Order inside the guard:
    1. API key (401/403, or 503 when the server secret is unset);
    2. body size (411 when length is undeclared/chunked, 413 above the cap);
    3. per-client fixed-window rate limit (429 with ``Retry-After``).
    """

    def __init__(
        self,
        app: ASGIApp,
        *,
        max_request_bytes: int = MAX_REQUEST_BYTES,
        rate_limiter: Optional[FixedWindowRateLimiter] = None,
    ) -> None:
        self.app = app
        self.max_request_bytes = max_request_bytes
        self.rate_limiter = rate_limiter or FixedWindowRateLimiter()

    async def __call__(self, scope: Scope, receive: Receive, send: Send) -> None:
        if not self._guarded(scope):
            await self.app(scope, receive, send)
            return

        request = Request(scope)
        try:
            require_api_key(request)
            self._check_body_size(request)
            self._check_rate_limit(request)
        except HTTPException as exc:
            response = _reject(exc)
            await response(scope, receive, send)
            return

        await self.app(scope, receive, send)

    @staticmethod
    def _guarded(scope: Scope) -> bool:
        path = scope.get("path") or ""
        return (
            scope.get("type") == "http"
            and scope.get("method") == "POST"
            and path.rstrip("/").endswith("/run")
        )

    def _check_body_size(self, request: Request) -> None:
        # Chunked bodies have no declared size; require Content-Length so the
        # cap is enforced without buffering an unknown amount of data.
        if request.headers.get("transfer-encoding"):
            raise HTTPException(
                status_code=411,
                detail="POST /run wajib memakai Content-Length; body chunked ditolak.",
            )

        declared = request.headers.get("content-length")
        if declared is None:
            raise HTTPException(
                status_code=411,
                detail="POST /run wajib memakai Content-Length.",
            )

        try:
            size = int(declared)
        except ValueError as exc:
            raise HTTPException(
                status_code=400,
                detail="Header Content-Length tidak valid.",
            ) from exc

        if size < 0:
            raise HTTPException(
                status_code=400,
                detail="Header Content-Length tidak valid.",
            )

        if size > self.max_request_bytes:
            raise HTTPException(
                status_code=413,
                detail=(
                    "Body permintaan maksimal "
                    f"{self.max_request_bytes // (1024 * 1024)} MiB."
                ),
            )

    def _check_rate_limit(self, request: Request) -> None:
        retry_after = self.rate_limiter.check(client_key(request))
        if retry_after is not None:
            raise HTTPException(
                status_code=429,
                detail=(
                    "Batas permintaan data mining tercapai; coba lagi setelah "
                    "Retry-After."
                ),
                headers={"Retry-After": str(retry_after)},
            )
