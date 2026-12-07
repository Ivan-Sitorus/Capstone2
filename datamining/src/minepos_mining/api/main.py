"""FastAPI application factory — MinePOS Data Mining API.

Endpoints:
  GET  /health  — cek status server (publik, tanpa I/O database)
  POST /run     — hitung payload v2 dari dataset bounded yang dikirim Laravel

Keamanan:
  POST /run wajib mengirim shared secret dari env DATAMINING_API_KEY lewat
  header ``X-API-Key`` atau ``Authorization: Bearer <secret>``. Bila server
  tidak dikonfigurasi, endpoint menolak semua permintaan (fail-closed).
  CORS hanya mengizinkan origin dari env DATAMINING_ALLOWED_ORIGINS.

Import berat (pandas, scikit-learn, Prophet, mlxtend) sengaja ditunda sampai
fungsi yang memakainya dipanggil. ``GET /health`` dan startup uvicorn cukup
memuat FastAPI; pipeline hanya membayar biaya import saat benar-benar jalan.

Side effects: reads environment variables and builds the app on call.
"""

from __future__ import annotations

from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware

from ..config import CORS_ORIGINS_ENV, csv_env, prepare_runtime
from .routers import health, run as run_router


def create_app() -> FastAPI:
    """Build a FastAPI app from the current environment."""
    prepare_runtime()

    app = FastAPI(title="MinePOS — Data Mining API", version="2.0.0")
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
