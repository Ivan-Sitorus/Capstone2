FROM python:3.15.1-slim

WORKDIR /app

COPY datamining/requirements.txt .

# Build tools needed to compile prophet/scipy wheels when no prebuilt wheel matches.
RUN apt-get update \
    && apt-get install -y --no-install-recommends build-essential \
    && pip install --no-cache-dir -r requirements.txt \
    && apt-get purge -y --auto-remove build-essential \
    && rm -rf /var/lib/apt/lists/*

COPY datamining/ ./datamining/

# Jalankan sebagai non-root. Service ini stateless: tidak membuka koneksi DB,
# tidak menyimpan kredensial, dan hanya menghitung payload v2 dari dataset yang
# dikirim Laravel.
RUN useradd --create-home --uid 10001 appuser \
    && chown -R appuser:appuser /app

# src layout; PYTHONPATH keeps the image on plain requirements (no build step).
ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONPATH=/app/datamining/src \
    HOME=/tmp

USER appuser

EXPOSE 8001

CMD ["uvicorn", "minepos_mining.api:app", "--host", "0.0.0.0", "--port", "8001"]
