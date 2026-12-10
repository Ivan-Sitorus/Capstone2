"""FastAPI application factory — MinePOS Data Mining API.

Endpoints:
  GET  /health  — cek status server (publik, tanpa I/O database)
  POST /run     — hitung payload v2 dari dataset bounded yang dikirim Laravel

Keamanan:
  POST /run wajib mengirim shared secret dari env DATAMINING_API_KEY lewat
  header ``X-API-Key`` atau ``Authorization: Bearer <secret>``. Bila server
  tidak dikonfigurasi, endpoint menolak semua permintaan (fail-closed).
  Middleware juga menolak body >20 MiB (413) dan membatasi 10 permintaan/menit
  per klien per instance (429 dengan Retry-After); batas itu per container,
  bukan global. CORS hanya mengizinkan origin dari env DATAMINING_ALLOWED_ORIGINS.

Import berat (pandas, scikit-learn, Prophet, mlxtend) sengaja ditunda sampai
fungsi yang memakainya dipanggil. ``GET /health`` dan startup uvicorn cukup
memuat FastAPI; pipeline hanya membayar biaya import saat benar-benar jalan.

Side effects: reads environment variables and builds the app on call.
"""

from __future__ import annotations

from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware

from ..config import CORS_ORIGINS_ENV, csv_env, prepare_runtime
from .limits import (
    MAX_REQUEST_BYTES,
    FixedWindowRateLimiter,
    MiningRequestGuardMiddleware,
)
from .routers import health, run as run_router


def create_app() -> FastAPI:
    """Build a FastAPI app from the current environment."""
    prepare_runtime()

    app = FastAPI(title="MinePOS — Data Mining API", version="2.0.0")
    # Guard the public POST /run before FastAPI buffers the body. Added before
    # CORS so CORS stays the outermost middleware and can decorate 4xx replies.
    # The limiter lives on this app, so each worker/container has its own
    # budget; a global limit needs the Vercel edge/WAF (docs/deployment/vercel.md).
    app.add_middleware(
        MiningRequestGuardMiddleware,
        max_request_bytes=MAX_REQUEST_BYTES,
        rate_limiter=FixedWindowRateLimiter(),
    )
    # Allowlist eksplisit: tanpa env, tidak ada origin yang diizinkan (bukan "*").
    # Laravel memanggil API server-ke-server; CORS hanya untuk klien browser.
    app.add_middleware(
        CORSMiddleware,
        allow_origins=csv_env(CORS_ORIGINS_ENV),
        allow_credentials=False,
        allow_methods=["GET", "POST"],
        allow_headers=["Content-Type", "X-API-Key", "Authorization"],
    )
    app.include_router(health.router)
    app.include_router(run_router.router)
    return app
