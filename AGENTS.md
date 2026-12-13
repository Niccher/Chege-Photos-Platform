# Chege Photos Platform — Agent Ground Truth

## Stack & Layout
- **Role:** Unified backend platform monorepo containing WebApp gateway, ML microservice, and Docker orchestration.
- **Layout:**
  - `web/`: CodeIgniter 4 (PHP 8.4 FPM) Web UI, Admin portal, and Mobile REST API gateway (fronted by Caddy 2).
  - `ml/`: FastAPI (>= 3.12) computer vision & semantic embedding microservice (port `8000`).
  - `scripts/`: `deploy.sh`, `deploy-local.sh` (default Slot 1 `11xxx`), `download-models.sh`, `init-env.sh`, `lint-docs.py`, `logs.sh`.
  - `docs/`: Platform architecture & runbooks (`mkdocs.yml`).

## System Boundaries (Two-Repo Arrangement)
- **Core Services (`docker-compose.yml`):** `caddy`, `web`, `ml`, `mysql`, `redis`, `qdrant`, `minio` (+ `minio-init`), `dozzle` on `chege-photos-net`.
- **Standard Ports (`scripts/deploy.sh`):** Caddy `80`/`443`, ML `8000`, MySQL `3306`, Redis `6379`, Qdrant `6333`/`6334`, MinIO `9000`/`9001`, Dozzle `8888`.
- **Local Multi-App Dev (`scripts/deploy-local.sh --slot 1..50`, default Slot 1):** HTTP `11080`, HTTPS `11443`, ML `11800`, MySQL `11306`, Redis `11379`, Qdrant `11333`/`11334`, MinIO `11900`/`11901`, Dozzle `11888`.
- **Client Isolation:** `Chege_Photos_App` communicates **exclusively** with WebApp `/api/v1/*` via Caddy — ZERO direct connections to `ml`, `redis`, `qdrant`, or `minio`.
- **Stateless Media:** MinIO-primary object storage (`minio://chege-photos/`, `minio://chege-models/`, `minio://chege-backups/`) — no host media volume mounts.

## Verification Commands (Run Before Finishing)
- **Web (CI4):** `composer --working-dir=web validate --no-check-publish` and `cd web && ./vendor/bin/phpunit`
- **ML (Python):** `ruff check ml`, `mypy ml`, `pytest ml/tests`
- **Infra & Docs:** `docker compose config --quiet`, `python3 scripts/lint-docs.py`, `mkdocs build --strict`
