"""Numeric pipelines: K-Means, Prophet, and FP-Growth.

Submodules are loaded on demand so that importing the API never pulls in
pandas, scikit-learn, Prophet, or mlxtend.

Side effects: none at import time.
"""

from __future__ import annotations

import importlib


def load(name: str):
    """Import one pipeline submodule by its short name."""
    return importlib.import_module(f".{name}", __name__)


__all__ = ["load"]
