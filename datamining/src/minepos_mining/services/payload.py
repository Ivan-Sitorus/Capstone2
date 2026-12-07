"""Build the canonical payload v2 returned by ``POST /run``.

The contract is owned by Laravel ``App\\Support\\DataminingPayload`` (P4-04):

* ``payload_schema_version`` is exactly ``2``;
* ``summary`` always has the six canonical scalar keys plus ``horizon_days``;
* ``tables`` is an object of named, bounded row sets with scalar/null values;
* ``charts`` is an object of data-only Chart.js-like specs;
* ``warnings`` is a list of strings.

No files, images, base64, callbacks, or JavaScript values are produced. The
builders convert the legacy pipeline dictionaries into that contract and bound
tables (500 rows, 100 rules), chart points (365), and chart series (20).

Side effects: none.
"""

from __future__ import annotations

import json
import math
from datetime import date, datetime
from typing import Any, Iterable, Optional

PAYLOAD_SCHEMA_VERSION = 2

MAX_CANONICAL_BYTES = 256 * 1024
MAX_PAYLOAD_BYTES = 1024 * 1024
MAX_ROWS_PER_TABLE = 500
MAX_RULES = 100
MAX_POINTS_PER_SERIES = 365
MAX_SERIES_PER_CHART = 20

SUMMARY_KEYS = (
    "total_menu",
    "total_ingredients",
    "best_k",
    "silhouette_score",
    "total_rules",
    "total_transactions",
)

_DEFAULT_OPTIONS = {"responsive": True}


def _scalar(value: Any) -> Any:
    if value is None or isinstance(value, (str, bool, int)):
        return value
    if isinstance(value, float):
        return value if math.isfinite(value) else None
    if isinstance(value, (datetime, date)):
        return value.isoformat()
    if hasattr(value, "item") and callable(value.item):
        return _scalar(value.item())
    if hasattr(value, "isoformat") and callable(value.isoformat):
        try:
            return value.isoformat()
        except (TypeError, ValueError):
            return None
    return None


def _number(value: Any) -> Optional[float]:
    if isinstance(value, bool):
        return None
    if isinstance(value, (int, float)):
        return float(value) if math.isfinite(float(value)) else None
    if hasattr(value, "item") and callable(value.item):
        return _number(value.item())
    return None


def _rows(rows: Any, limit: int = MAX_ROWS_PER_TABLE) -> list[dict]:
    if not isinstance(rows, list):
        return []

    clean: list[dict] = []
    for row in rows:
        if not isinstance(row, dict) or not row:
            continue
        scalar_row = {}
        for key, value in row.items():
            if not isinstance(key, str) or key == "":
                continue
            scalar_value = _scalar(value)
            if scalar_value is None and value is not None:
                continue
            scalar_row[key] = scalar_value
        if scalar_row:
            clean.append(scalar_row)
        if len(clean) >= limit:
            break
    return clean


def _chart(
    chart_type: str,
    labels: Iterable[Any],
    datasets: Iterable[dict],
    options: Optional[dict] = None,
    *,
    allow_overflow: bool = False,
) -> dict:
    clean_labels = [_scalar(label) for label in labels]
    clean_labels = [label for label in clean_labels if isinstance(label, (str, int, float))][
        :MAX_POINTS_PER_SERIES
    ]

    clean_datasets = []
    for dataset in datasets:
        if not isinstance(dataset, dict):
            continue
        raw_data = dataset.get("data", [])
        if not isinstance(raw_data, (list, tuple)):
            raw_data = []
        data = [_number(point) for point in raw_data][: len(clean_labels)]
        if len(data) < len(clean_labels):
            data.extend([None] * (len(clean_labels) - len(data)))
        clean_dataset = {
            "label": str(dataset.get("label") or "Data"),
            "data": data,
        }
        unit = _scalar(dataset.get("unit"))
        if isinstance(unit, str) and unit:
            clean_dataset["unit"] = unit[:64]
        series_key = _scalar(dataset.get("series_key"))
        if isinstance(series_key, str) and series_key:
            clean_dataset["series_key"] = series_key[:64]
        clean_datasets.append(clean_dataset)

    if not allow_overflow:
        clean_datasets = clean_datasets[:MAX_SERIES_PER_CHART]

    return {
        "type": chart_type,
        "labels": clean_labels,
        "datasets": clean_datasets,
        "options": dict(
            _DEFAULT_OPTIONS
            if not isinstance(options, dict)
            else options
        ),
    }


def _split_series_chart(name: str, spec: dict) -> dict[str, dict]:
    """Split any chart above 20 series into snake_case suffixed charts."""
    datasets = spec.get("datasets", [])
    if len(datasets) <= MAX_SERIES_PER_CHART:
        return {name: spec}

    charts: dict[str, dict] = {}
    for index in range(0, len(datasets), MAX_SERIES_PER_CHART):
        suffix = index // MAX_SERIES_PER_CHART + 1
        charts[f"{name}_{suffix}"] = {
            "type": spec["type"],
            "labels": spec["labels"],
            "datasets": datasets[index : index + MAX_SERIES_PER_CHART],
            "options": spec["options"],
        }
    return charts


def _merge_charts(*chart_maps: dict[str, dict]) -> dict[str, dict]:
    merged: dict[str, dict] = {}
    for chart_map in chart_maps:
        for name, spec in chart_map.items():
            if name not in merged:
                merged[name] = spec
    return merged


def _summary(
    *,
    total_menu: Optional[int] = None,
    total_ingredients: Optional[int] = None,
    best_k: Optional[int] = None,
    silhouette_score: Optional[float] = None,
    total_rules: Optional[int] = None,
    total_transactions: Optional[int] = None,
    horizon_days: Optional[int] = None,
) -> dict:
    return {
        "total_menu": total_menu,
        "total_ingredients": total_ingredients,
        "best_k": best_k,
        "silhouette_score": silhouette_score,
        "total_rules": total_rules,
        "total_transactions": total_transactions,
        "horizon_days": horizon_days,
    }


def _as_int(value: Any, default: Optional[int] = 0) -> Optional[int]:
    number = _number(value)
    if number is None:
        return default
    return int(number)


def _as_float(value: Any) -> Optional[float]:
    return _number(value)


def _warnings(*items: str) -> list[str]:
    return [item for item in items if item]


def _prediction_tables(result: dict, ingredient: bool) -> dict:
    name_key = "nama_bahan_baku" if ingredient else "nama_menu"
    scalar_keys = (
        name_key,
        "satuan",
        "model",
        "mae",
        "rmse",
        "mape",
        "smape",
        "total_forecast",
        "forecast_7d",
        "forecast_30d",
    )
    predictions = [
        {key: row[key] for key in scalar_keys if key in row}
        for row in result.get("predictions", [])
        if isinstance(row, dict)
    ]

    feature_importance = []
    for row in result.get("feature_importance", []):
        if not isinstance(row, dict):
            continue
        if ingredient:
            row = {
                "item": row.get("bahan") or row.get("item"),
                **{
                    key: value
                    for key, value in row.items()
                    if key not in ("bahan", "item")
                },
            }
        feature_importance.append(row)

    tables = {
        "predictions": _rows(predictions),
        "summary_table": _rows(result.get("summary_table")),
        "feature_importance": _rows(feature_importance),
        "preprocessing_logs": _rows(result.get("preprocessing_logs")),
    }

    backtest = result.get("backtest")
    if isinstance(backtest, dict):
        tables["backtest"] = _rows([backtest], limit=1)

    return tables


def _forecast_dataset_names(result: dict, ingredient: bool) -> str:
    return "nama_bahan_baku" if ingredient else "nama_menu"


def _forecast_chart(result: dict, ingredient: bool, *, name: str) -> dict[str, dict]:
    predictions = [
        row for row in result.get("predictions", []) if isinstance(row, dict)
    ]
    if not predictions:
        return {}

    labels = [
        day.get("tanggal")
        for day in predictions[0].get("forecast", [])
        if isinstance(day, dict)
    ]
    if not labels:
        return {}

    name_key = _forecast_dataset_names(result, ingredient)
    datasets = []
    for row in predictions:
        daily = row.get("forecast", [])
        if not isinstance(daily, list):
            continue
        data = [
            day.get("prediksi") if isinstance(day, dict) else None for day in daily
        ]
        unit = row.get("satuan") or ("unit" if not ingredient else None)
        dataset = {
            "label": str(row.get(name_key) or "Item"),
            "data": data,
        }
        if isinstance(unit, str) and unit:
            dataset["unit"] = unit
        datasets.append(dataset)

    if not datasets:
        return {}

    return _split_series_chart(
        name,
        _chart("line", labels, datasets, allow_overflow=True),
    )


def _feature_chart(result: dict, ingredient: bool) -> dict[str, dict]:
    rows = [
        row for row in result.get("feature_importance", []) if isinstance(row, dict)
    ]
    if not rows:
        return {}

    label_key = "bahan" if ingredient else "item"
    labels = [row.get(label_key, "Item") for row in rows]
    datasets = [
        {
            "label": "Weekday",
            "data": [row.get("Weekday") for row in rows],
        },
        {
            "label": "Weekend",
            "data": [row.get("Weekend") for row in rows],
        },
    ]

    return _split_series_chart(
        "feature_importance", _chart("bar", labels, datasets)
    )


def _accuracy_chart(result: dict, ingredient: bool) -> dict[str, dict]:
    rows = [
        row for row in result.get("summary_table", []) if isinstance(row, dict)
    ]
    if not rows:
        return {}

    label_key = "nama_bahan_baku" if ingredient else "nama_menu"
    labels = [row.get(label_key, "Item") for row in rows]
    datasets = [
        {"label": "MAPE", "data": [row.get("mape") for row in rows], "unit": "%"},
        {"label": "SMAPE", "data": [row.get("smape") for row in rows], "unit": "%"},
    ]

    return _split_series_chart(
        "forecast_accuracy", _chart("bar", labels, datasets)
    )


def _prediction_payload(
    result: dict,
    *,
    ingredient: bool,
    horizon_days: int,
    total_transactions: Optional[int],
    count_key: str,
    count_value: int,
) -> dict:
    summary = _summary(
        total_menu=count_value if count_key == "total_menu" else None,
        total_ingredients=count_value if count_key == "total_ingredients" else None,
        total_transactions=total_transactions,
        horizon_days=horizon_days,
    )

    chart_name = "forecast_ingredients" if ingredient else "forecast_all"
    charts = _merge_charts(
        _forecast_chart(result, ingredient, name=chart_name),
        _feature_chart(result, ingredient),
        _accuracy_chart(result, ingredient),
    )

    if ingredient:
        # The all-items chart keeps the 44-series default behaviour required
        # by P4-04: split into <=20-series panel charts, never one oversized
        # chart. The forecast chart above is the primary bounded view.
        charts = _merge_charts(
            _forecast_chart(result, True, name="all_items"),
            charts,
        )

    tables = _prediction_tables(result, ingredient)

    return _payload(
        summary=summary,
        tables=tables,
        charts=charts,
        warnings=_warnings(
            "Angka adalah perkiraan dari pola historis, bukan jaminan."
            if not ingredient
            else "Perkiraan memakai pola pemakaian historis; lonjakan mendadak tidak terhitung.",
            "Payload hanya berisi data; grafik dirender dari chart spec JSON.",
        ),
    )


def _clustering_payload(
    result: dict,
    *,
    ingredient: bool,
    total_transactions: Optional[int],
    count_value: int,
) -> dict:
    if ingredient:
        clusters = []
        cluster_members = []
        for cluster in result.get("clusters", []):
            if not isinstance(cluster, dict):
                continue
            clusters.append(
                {
                    "Klaster": cluster.get("klaster"),
                    "count": cluster.get("count"),
                    "total_usage": cluster.get("total_usage"),
                    "avg_usage": cluster.get("avg_usage"),
                }
            )
            for member in cluster.get("ingredients", []):
                if not isinstance(member, dict):
                    continue
                cluster_members.append(
                    {
                        "Klaster": cluster.get("klaster"),
                        "Nama Bahan Baku": member.get("name"),
                        "Satuan": member.get("unit"),
                        "Jumlah": member.get("jumlah"),
                    }
                )

        tables = {
            "table_rows": _rows(result.get("table_rows")),
            "rata_rata_table": _rows(result.get("rata_rata_table")),
            "clusters": _rows(clusters),
            "cluster_ingredients": _rows(cluster_members),
            "preprocessing_logs": _rows(result.get("preprocessing_logs")),
        }

        summary = _summary(
            total_ingredients=count_value,
            best_k=_as_int(result.get("best_k"), None),
            silhouette_score=_as_float(result.get("silhouette_score")),
            total_transactions=total_transactions,
        )

        labels = [
            f"Klaster {row.get('Klaster')}" for row in _rows(result.get("rata_rata_table"))
        ]
        values = [
            row.get("Rata-rata Jumlah Penggunaan")
            for row in _rows(result.get("rata_rata_table"))
        ]
        cluster_average_chart = _split_series_chart(
            "cluster_averages",
            _chart(
                "bar",
                labels,
                [{"label": "Rata-rata pemakaian", "data": values, "unit": "unit"}],
            ),
        )
    else:
        tables = {
            "table_rows": _rows(result.get("table_rows")),
            "cluster_summary": _rows(result.get("cluster_summary")),
            "kategorisasi_rows": _rows(result.get("kategorisasi_rows")),
            "preprocessing_logs": _rows(result.get("preprocessing_logs")),
        }

        summary = _summary(
            total_menu=count_value,
            best_k=_as_int(result.get("best_k"), None),
            silhouette_score=_as_float(result.get("silhouette_score")),
            total_transactions=total_transactions,
        )

        cluster_rows = _rows(result.get("cluster_summary"))
        cluster_average_chart = _split_series_chart(
            "cluster_averages",
            _chart(
                "bar",
                [f"Klaster {row.get('Klaster')}" for row in cluster_rows],
                [
                    {
                        "label": "Rata-rata penjualan",
                        "data": [
                            row.get("Rata-rata Jumlah Penjualan")
                            for row in cluster_rows
                        ],
                        "unit": "unit",
                    }
                ],
            ),
        )

    elbow = result.get("elbow") if isinstance(result.get("elbow"), dict) else {}
    silhouette = (
        result.get("silhouette_curve")
        if isinstance(result.get("silhouette_curve"), dict)
        else {}
    )

    charts = _merge_charts(
        cluster_average_chart,
        _split_series_chart(
            "elbow",
            _chart(
                "line",
                elbow.get("k", []),
                [{"label": "Inertia", "data": elbow.get("inertia", [])}],
            ),
        )
        if elbow
        else {},
        _split_series_chart(
            "silhouette_curve",
            _chart(
                "line",
                silhouette.get("k", []),
                [{"label": "Silhouette score", "data": silhouette.get("score", [])}],
            ),
        )
        if silhouette
        else {},
    )

    return _payload(
        summary=summary,
        tables=tables,
        charts=charts,
        warnings=_warnings(
            "Pengelompokan bergantung pada rentang tanggal dan pola data yang dipilih.",
            "Payload hanya berisi data; grafik dirender dari chart spec JSON.",
        ),
    )


def _association_payload(
    result: dict,
    *,
    total_menu: int,
    total_transactions: Optional[int],
) -> dict:
    tables = {
        "rules": _rows(result.get("rules"), limit=MAX_RULES),
        "freq_1_itemsets": _rows(result.get("freq_1_itemsets")),
        "freq_2_itemsets": _rows(result.get("freq_2_itemsets")),
        "preprocessing_logs": _rows(result.get("preprocessing_logs")),
    }

    freq_rows = _rows(result.get("freq_1_itemsets"))
    frequent_items_chart = _split_series_chart(
        "frequent_items",
        _chart(
            "bar",
            [row.get("item", "Item") for row in freq_rows],
            [
                {
                    "label": "Jumlah kemunculan",
                    "data": [row.get("jumlah_kemunculan") for row in freq_rows],
                }
            ],
        ),
    )

    rule_rows = _rows(result.get("rules"), limit=MAX_RULES)
    rules_chart = _split_series_chart(
        "association_lift",
        _chart(
            "bar",
            [
                f"{row.get('menu_pertama', '?')} → {row.get('menu_kedua', '?')}"
                for row in rule_rows
            ],
            [{"label": "Lift", "data": [row.get("lift") for row in rule_rows]}],
        ),
    )

    summary = _summary(
        total_menu=total_menu,
        total_ingredients=0,
        total_rules=_as_int(result.get("total_rules"), 0),
        total_transactions=total_transactions
        if total_transactions is not None
        else _as_int(result.get("total_transactions"), 0),
    )

    return _payload(
        summary=summary,
        tables=tables,
        charts=_merge_charts(frequent_items_chart, rules_chart),
        warnings=_warnings(
            "Asosiasi menunjukkan kebersamaan, bukan sebab-akibat.",
            "Payload hanya berisi data; grafik dirender dari chart spec JSON.",
        ),
    )


def _payload(
    *,
    summary: dict,
    tables: dict,
    charts: dict,
    warnings: list[str],
) -> dict:
    payload = {
        "payload_schema_version": PAYLOAD_SCHEMA_VERSION,
        "summary": summary,
        "tables": tables,
        "charts": charts,
        "warnings": warnings[:100],
    }
    _assert_budget(payload)
    return payload


def _encoded_size(value: Any) -> int:
    return len(
        json.dumps(
            value,
            ensure_ascii=False,
            separators=(",", ":"),
            default=str,
        ).encode("utf-8")
    )


def _assert_budget(payload: dict) -> None:
    canonical_size = _encoded_size(
        {
            "summary": payload["summary"],
            "tables": payload["tables"],
            "charts": payload["charts"],
        }
    )
    if canonical_size >= MAX_CANONICAL_BYTES:
        raise ValueError(
            "Payload summary + tables + charts melebihi batas 256 KB."
        )

    if _encoded_size(payload) >= MAX_PAYLOAD_BYTES:
        raise ValueError("Payload data mining melebihi batas 1 MiB.")


def build_payload(
    run_type: str,
    result: dict,
    *,
    horizon_days: Optional[int] = None,
    total_menu: Optional[int] = None,
    total_ingredients: Optional[int] = None,
    total_transactions: Optional[int] = None,
) -> dict:
    """Convert a legacy pipeline result into the canonical v2 payload.

    ``total_menu``/``total_ingredients`` are derived from the dataset by the
    runner; ``total_transactions`` comes from the dataset metadata.
    """
    if not isinstance(result, dict):
        raise ValueError("Pipeline mengembalikan hasil yang tidak valid.")

    if result.get("status") == "error":
        raise ValueError(str(result.get("message") or "Pipeline data mining gagal."))

    if run_type == "association":
        return _association_payload(
            result,
            total_menu=int(total_menu or 0),
            total_transactions=total_transactions,
        )

    if run_type == "clustering":
        return _clustering_payload(
            result,
            ingredient=False,
            total_transactions=total_transactions,
            count_value=int(total_menu or result.get("total_menu") or 0),
        )

    if run_type == "clustering-bahan-baku":
        return _clustering_payload(
            result,
            ingredient=True,
            total_transactions=total_transactions,
            count_value=int(
                total_ingredients or result.get("total_ingredients") or 0
            ),
        )

    if run_type == "prediction":
        return _prediction_payload(
            result,
            ingredient=False,
            horizon_days=int(horizon_days or result.get("horizon_days") or 2),
            total_transactions=total_transactions,
            count_key="total_menu",
            count_value=int(total_menu or result.get("total_menu") or 0),
        )

    if run_type == "prediction-bahan-baku":
        return _prediction_payload(
            result,
            ingredient=True,
            horizon_days=int(horizon_days or result.get("horizon_days") or 2),
            total_transactions=total_transactions,
            count_key="total_ingredients",
            count_value=int(
                total_ingredients or result.get("total_ingredients") or 0
            ),
        )

    raise ValueError(f"Tipe data mining tidak dikenal: {run_type}")
