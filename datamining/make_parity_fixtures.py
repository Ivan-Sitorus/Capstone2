"""Generate the frozen parity dataset used by the data-mining tests.

The dataset is deliberately small (fast Prophet fits) but structured like the
real POS data: several menus, daily orders with 1-3 items per order, occasional
spikes, and sparse ingredient usage.

Run once and commit the resulting CSV files:

    cd datamining && python make_parity_fixtures.py

Do not regenerate after the optimisation work has started: the CSV is the
"before" snapshot that lets us compare pipelines across code changes.
"""

from pathlib import Path

import numpy as np
import pandas as pd

FIXTURE_DIR = Path(__file__).resolve().parent / "fixtures"


def _menu_names(n: int) -> list[str]:
    return [f"Menu {i:02d}" for i in range(n)]


def make_orders(seed: int = 20261029, n_menus: int = 8, n_days: int = 60,
                orders_per_day: int = 12) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    dates = pd.date_range("2026-01-01", periods=n_days, freq="D")
    menus = _menu_names(n_menus)
    prices = {menu: int(rng.integers(10_000, 30_000)) for menu in menus}
    costs = {menu: int(prices[menu] * rng.uniform(0.35, 0.65)) for menu in menus}

    rows: list[dict] = []
    for day in dates:
        for order_index in range(orders_per_day):
            order_id = f"ORD-{day:%Y%m%d}-{order_index:03d}"
            basket_size = int(rng.integers(1, 4))
            chosen = rng.choice(menus, size=basket_size, replace=False).tolist()
            for menu in chosen:
                quantity = int(rng.integers(1, 5))
                # Lonjakan sesekali agar jalur pembatasan IQR teruji.
                if rng.random() < 0.04:
                    quantity = int(rng.integers(30, 60))
                rows.append({
                    "Tanggal": day,
                    "Order_id": order_id,
                    "Nama Item": menu,
                    "Jumlah": quantity,
                    "Keuntungan": (prices[menu] - costs[menu]) * quantity,
                })

    return pd.DataFrame(rows)


def make_ingredients(seed: int = 20261030, n_ingredients: int = 6,
                     n_days: int = 60) -> pd.DataFrame:
    rng = np.random.default_rng(seed)
    dates = pd.date_range("2026-01-01", periods=n_days, freq="D")
    names = [f"Bahan {i:02d}" for i in range(n_ingredients)]
    units = ["gram", "ml", "pcs", "gram", "ml", "pcs"]

    rows: list[dict] = []
    for index, name in enumerate(names):
        for day in dates[index % 4:]:
            if rng.random() < 0.35:
                continue
            used = float(rng.integers(0, 30))
            if rng.random() < 0.05:
                used = float(rng.integers(300, 600))
            rows.append({
                "Tanggal": day,
                "Bahan_Baku": name,
                "Unit": units[index % len(units)],
                "Jumlah_Digunakan": used,
            })

    return pd.DataFrame(rows)


def build() -> tuple[pd.DataFrame, pd.DataFrame]:
    FIXTURE_DIR.mkdir(parents=True, exist_ok=True)
    orders = make_orders()
    ingredients = make_ingredients()

    orders.to_csv(FIXTURE_DIR / "parity_orders.csv", index=False)
    ingredients.to_csv(FIXTURE_DIR / "parity_ingredients.csv", index=False)

    return orders, ingredients


def load() -> tuple[pd.DataFrame, pd.DataFrame]:
    """Load the frozen CSV files and normalise their dtypes."""
    orders = pd.read_csv(FIXTURE_DIR / "parity_orders.csv", parse_dates=["Tanggal"])
    ingredients = pd.read_csv(
        FIXTURE_DIR / "parity_ingredients.csv", parse_dates=["Tanggal"]
    )
    return orders, ingredients


def load_orders() -> pd.DataFrame:
    orders, _ = load()
    return orders


def load_ingredients() -> pd.DataFrame:
    _, ingredients = load()
    return ingredients


def load_sales() -> pd.DataFrame:
    """Aggregate order rows into the shape returned by fetch_order_data()."""
    orders, _ = load()
    return (
        orders.groupby(["Tanggal", "Nama Item"], as_index=False)
        .agg(Jumlah=("Jumlah", "sum"), Keuntungan=("Keuntungan", "sum"))
        .sort_values(["Tanggal", "Nama Item"])
        .reset_index(drop=True)
    )


if __name__ == "__main__":
    orders, ingredients = build()
    print(f"[FIXTURE] orders rows={len(orders)} -> {FIXTURE_DIR / 'parity_orders.csv'}")
    print(
        f"[FIXTURE] ingredients rows={len(ingredients)} -> "
        f"{FIXTURE_DIR / 'parity_ingredients.csv'}"
    )
