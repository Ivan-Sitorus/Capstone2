"""Environment configuration for the stateless data-mining service.

Only the shared API secret and the CORS allowlist are runtime configuration.
There are no database settings: Laravel owns the database and sends a bounded
dataset with each request.

Side effects: reads environment variables; :func:`prepare_runtime` also loads a
local ``.env`` file and silences library warnings once at startup.
"""

from __future__ import annotations

import os
import warnings
from typing import Mapping, Optional

from dotenv import load_dotenv

API_KEY_ENV = "DATAMINING_API_KEY"
CORS_ORIGINS_ENV = "DATAMINING_ALLOWED_ORIGINS"


def prepare_runtime() -> None:
    """Load ``.env`` and silence library warnings once per process."""
    warnings.filterwarnings("ignore")
    load_dotenv()


def csv_env(name: str) -> list[str]:
    """Baca daftar dipisah koma dari env; nilai kosong berarti daftar kosong."""
    raw = os.getenv(name, "")
    return [item.strip() for item in raw.split(",") if item.strip()]


def expected_api_key() -> Optional[str]:
    value = (os.getenv(API_KEY_ENV) or "").strip()
    return value or None


def provided_api_key(headers: Mapping[str, str]) -> Optional[str]:
    """Read the shared secret from ``X-API-Key`` or ``Authorization: Bearer``."""
    header_key = (headers.get("x-api-key") or "").strip()
    if header_key:
        return header_key

    scheme, _, token = (headers.get("authorization") or "").partition(" ")
    if scheme.lower() == "bearer" and token.strip():
        return token.strip()

    return None
