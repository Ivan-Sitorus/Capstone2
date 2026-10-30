"""Read/write access to the POS tables used by the data-mining service.

SQL lives here, not in the API layer. Side effects: database reads and the
single ``datamining_runs`` update performed by :mod:`runs`.
"""
