"""Ingredient reads for the bahan-baku pipelines.

Side effects: opens one database connection per call and closes it again.
"""

from __future__ import annotations

from typing import Optional

from ..db import date_bound, date_sql, float_cast_sql, get_adapter, placeholder


def fetch_ingredient_data(date_from: Optional[str] = None,
                          date_to:   Optional[str] = None,
                          ingredient_ids: Optional[list[int]] = None) -> pd.DataFrame:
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
    if ingredient_ids:
        id_placeholders = ", ".join([ph] * len(ingredient_ids))
        where_clauses.append(f"i.id IN ({id_placeholders})")
        params.extend(ingredient_ids)

    where_sql = " AND ".join(where_clauses)

    sql = f"""
        SELECT
            {date_expr}                          AS "Tanggal",
            i.name                                      AS "Bahan_Baku",
            i.unit                                      AS "Unit",
            {float_cast_sql("SUM(oi.quantity * mi.quantity_used)")}  AS "Jumlah_Digunakan"
        FROM order_items oi
        JOIN orders o ON o.id = oi.order_id
        JOIN menu_ingredients mi ON mi.menu_id = oi.menu_id
        JOIN ingredients i ON i.id = mi.ingredient_id
        WHERE {where_sql}
        GROUP BY {date_expr}, i.id, i.name, i.unit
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
