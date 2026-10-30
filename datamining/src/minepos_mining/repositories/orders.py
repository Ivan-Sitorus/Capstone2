"""Order-level reads for the menu pipelines.

Side effects: opens one database connection per call and closes it again.
"""

from __future__ import annotations

from typing import Optional

from ..db import date_bound, date_sql, float_cast_sql, get_adapter, placeholder


def fetch_order_data(date_from: Optional[str] = None,
                     date_to:   Optional[str] = None,
                     menu_ids: Optional[list[int]] = None) -> pd.DataFrame:
    import pandas as pd
    ph = placeholder()
    date_expr = date_sql("o.created_at")
    where_clauses = ["o.status = 'completed'"]
    params: list = []

    if date_from and date_from.strip():
        where_clauses.append(f"o.created_at >= {ph}")
        params.append(date_bound(date_from))
    if date_to and date_to.strip():
        where_clauses.append(f"o.created_at < {ph}")
        params.append(date_bound(date_to, end=True))
    if menu_ids:
        id_placeholders = ", ".join([ph] * len(menu_ids))
        where_clauses.append(f"m.id IN ({id_placeholders})")
        params.extend(menu_ids)

    where_sql = " AND ".join(where_clauses)

    sql = f"""
        SELECT
            {date_expr}                                                  AS "Tanggal",
            m.name                                                      AS "Nama Item",
            {float_cast_sql("SUM(oi.quantity)")}                                     AS "Jumlah",
            {float_cast_sql("SUM(oi.subtotal - COALESCE(oi.cost_price, 0) * oi.quantity)")} AS "Keuntungan"
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN menus  m ON m.id = oi.menu_id
        WHERE {where_sql}
        GROUP BY {date_expr}, m.name
        ORDER BY {date_expr} ASC
    """

    adapter = get_adapter()
    try:
        rows = adapter.execute(sql, params or [])
    finally:
        adapter.close()

    df = pd.DataFrame([dict(r) for r in rows])
    if not df.empty:
        df["Tanggal"] = pd.to_datetime(df["Tanggal"])
    return df


def fetch_association_data(date_from: Optional[str] = None,
                           date_to:   Optional[str] = None) -> pd.DataFrame:
    import pandas as pd

    ph = placeholder()
    date_expr = date_sql("o.created_at")
    where_clauses = ["o.status = 'completed'"]
    params: list = []

    if date_from and date_from.strip():
        where_clauses.append(f"o.created_at >= {ph}")
        params.append(date_bound(date_from))
    if date_to and date_to.strip():
        where_clauses.append(f"o.created_at < {ph}")
        params.append(date_bound(date_to, end=True))

    where_sql = " AND ".join(where_clauses)

    sql = f"""
        SELECT
            {date_expr}   AS "Tanggal",
            o.order_code         AS "Order_id",
            m.name               AS "Nama Item"
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN menus  m ON m.id = oi.menu_id
        WHERE {where_sql}
    """

    adapter = get_adapter()
    try:
        rows = adapter.execute(sql, params or [])
    finally:
        adapter.close()

    df = pd.DataFrame([dict(r) for r in rows])
    if not df.empty:
        df["Tanggal"] = pd.to_datetime(df["Tanggal"])
    return df
