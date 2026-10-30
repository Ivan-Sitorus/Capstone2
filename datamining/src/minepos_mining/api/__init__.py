"""FastAPI application for the data-mining service.

The app is built on import so ``uvicorn minepos_mining.api:app`` works and so
reloading this module re-reads the environment (CORS allowlist, API key).

Side effects: none beyond reading environment variables.
"""

from .main import create_app
from .routers.health import health

app = create_app()

__all__ = ["app", "create_app", "health"]
