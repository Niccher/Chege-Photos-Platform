# Chege Photos Platform

[![Status](https://img.shields.io/badge/Status-Work_in_Progress-orange.svg)](CONTRIBUTING.md)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.4.28_FPM_%7C_CI4-777BB4.svg)](web)
[![Python](https://img.shields.io/badge/Python-3.12_%7C_FastAPI-3776AB.svg)](ml)
[![Docker](https://img.shields.io/badge/Docker-Compose_v2-2496ED.svg)](docker-compose.yml)
[![Companion App](https://img.shields.io/badge/Android_Client-Chege--Photos--App-3DDC84.svg)](https://github.com/Niccher/Chege-Photos-App)

> **Status: Active Work in Progress (WIP)** — Started as a personal **hobby project** sized for **families and small groups (~1–20 users)** out of the box, Chege Photos is architected with stateless compute, S3-compatible object storage (MinIO), and vector indexing (Qdrant) so it can **scale smoothly via Docker to larger multi-tenant deployments**. Fellow developers and contributors are warmly welcome — see [CONTRIBUTING.md](CONTRIBUTING.md)!

**Chege Photos Platform** is a self-hosted, privacy-first photo and video management backend with local multimodal AI intelligence — zero cloud subscriptions and zero third-party AI APIs by default.

**If you only need to deploy and run the platform, this page is enough.**  
Software engineers & contributors: see [docs/README.md](docs/README.md) and [AGENTS.md](AGENTS.md).

---

## Key Capabilities & Feature Matrix

| Capability | Details | Status |
| :--- | :--- | :---: |
| **Zero-Disk Stateless Media** | Authenticated uploads and HTTP 206 Range video streams go straight to private MinIO S3 buckets (`chege-photos`, `chege-models`, `chege-backups`) | Implemented |
| **Multimodal Local AI Pipeline** | SigLIP 768-d semantic search, Florence-2 dense captions & OCR, Whisper video transcripts (`int8` CPU / `float16` GPU), InsightFace clustering, YOLOv8n & OpenNSFW | Implemented |
| **Strict Multi-Tenant Isolation** | Shield authentication + strict `user_id` scoping across MySQL 8.4, Qdrant vector filters, and private MinIO prefixes | Implemented |
| **Dual-Mode Local Multi-App Dev** | `scripts/deploy.sh` (standard ports `80`/`443`) + `scripts/deploy-local.sh --slot 1..50` (`1<SLOT>xxx` collision-free ports) | Implemented |
| **Dynamic Secret Bootstrap** | `scripts/init-env.sh` auto-generates unique 24-hex secrets, 256-bit `encryption.key`, and Caddy bcrypt hashes (`chmod 600`) | Implemented |
| **Native Android Companion** | Pairs with [Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App) strictly over Caddy `/api/v1/*` | Implemented |

---

## High-Level Architecture

```mermaid
flowchart LR
    Clients["Web Browser & Android App\n(https://chegephotos.local or :11080/:11443)"] --> Caddy["chege-photos-caddy\nCaddy 2 Reverse Proxy & Local TLS"]

    subgraph Platform["Private Docker Network (chege-photos-net)"]
        Caddy -- "php_fastcgi :9000" --> Web["chege-photos-web\nPHP 8.4.28 FPM + CI4 + OPcache JIT"]
        Web <--> MinIO[("chege-photos-minio\nPrivate S3 Object Storage")]
        Web <--> MySQL[("chege-photos-mysql\nMySQL 8.4 Metadata")]
        Web <--> Redis[("chege-photos-redis\nSessions, Cache & ML Queue")]
        Web -- "REST / Queue" --> ML["chege-photos-ml (:8000)\nFastAPI · SigLIP · Florence-2 · Whisper\n(non-root appuser)"]
        ML <--> MinIO
        ML <--> Qdrant[("chege-photos-qdrant (:6333)\n768-d SigLIP + 512-d Face Vectors")]
        ML <--> Redis
        ML <--> MySQL
    end
```

1. **Ingress (`caddy` → `web`):** All browser and Android requests terminate TLS at `chege-photos-caddy` and route to stateless `chege-photos-web` via FastCGI (`:9000`).
2. **Client Isolation:** [Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App) communicates **exclusively** with `/api/v1/*` via Caddy — zero direct connections to `ml`, `redis`, `qdrant`, `mysql`, or `minio`.
3. **Async AI Pipeline (`web` → `redis` → `ml` → `qdrant`/`mysql`):** `web` enqueues jobs in `redis`; `ml` pulls media and weights from MinIO, writes tenant-scoped vectors (`user_id`) to `qdrant`, and persists captions, faces, and transcripts in `mysql`.

---

## Tech Stack Summary

| Layer | Technology | Role |
| :--- | :--- | :--- |
| **Edge Proxy** | Caddy 2 (`caddy:2-alpine`) | Local HTTPS (`https://chegephotos.local`), HTTP/3, reverse proxy & media streaming |
| **Web & API Gateway** | PHP 8.4.28 FPM + CodeIgniter 4 + Shield | Web dashboard, `/api/v1/*` mobile gateway, tenant scoping & MinIO streaming |
| **Multimodal AI / ML** | Python 3.12 + FastAPI + PyTorch (`ml/`) | SigLIP, Florence-2, Whisper, InsightFace, YOLOv8n, OpenNSFW |
| **Storage & Vector DB** | MinIO S3, MySQL 8.4, Qdrant (`v1.13.4`), Redis 7 | Private S3 buckets, relational metadata, HNSW vector search, sessions/queues |
| **Observability** | Dozzle (`v8.12.2`) | Live read-only container log viewer (`/logs*` behind Caddy basic auth) |

---

## Prerequisites

- **Git**, **Docker Engine 24+**, and **Docker Compose v2**
- *(Optional)* NVIDIA GPU + NVIDIA Container Toolkit — auto-detected by `scripts/deploy.sh`

---

## Quick Start & Local Multi-App Dev (`1<SLOT>xxx`)

### Option 1: Standalone / Production (Standard Ports `80` / `443`)

```bash
git clone https://github.com/Niccher/Chege-Photos-Platform.git chege-photos-platform
cd chege-photos-platform
bash scripts/deploy.sh
```

### Option 2: Local Multi-App Development (Deterministic Slot `1<SLOT>xxx` Ports)

Run multiple Docker platforms on one machine with zero port collisions:

```bash
bash scripts/deploy-local.sh            # Default Slot 1: HTTP :11080, HTTPS :11443, ML :11800
bash scripts/deploy-local.sh --fast     # Skip Docker image rebuild
bash scripts/deploy-local.sh --slot 3   # Use Slot 3 (13xxx host ports)
```

> **Dynamic `.env` Secrets:** Both scripts run `scripts/init-env.sh`, copying `.env.example` → `.env` (`chmod 600`) and generating unique credentials (`chege_<service>_<YYYY_MM_DD>_<24hex>`, 256-bit `encryption.key`, and Caddy bcrypt hash). Existing secrets are preserved on re-deploys.

### Common Operator Commands

```bash
bash scripts/deploy.sh --fast
docker compose exec -T web php spark ml:reindex-siglip
docker compose exec -T web php spark backup:minio
docker compose down
```

---

## Configuration & Ports Reference

| Core Container | Role | Production Port (`deploy.sh`) | Local Slot 1 (`deploy-local.sh`) |
| :--- | :--- | :--- | :--- |
| **`chege-photos-caddy`** | Edge Proxy & Local HTTPS | `:80` / `:443` (`https://chegephotos.local`) | `:11080` / `:11443` |
| **`chege-photos-web`** | PHP 8.4.28 FPM + CI4 | Internal `:9000` | Internal `:9000` |
| **`chege-photos-ml`** | FastAPI Multimodal AI | `127.0.0.1:8000` (`/docs`) | `127.0.0.1:11800` |
| **`chege-photos-minio`** | Private S3 Object Storage | `127.0.0.1:9000` / `:9001` | `127.0.0.1:11900` / `:11901` |
| **`chege-photos-qdrant`** | Vector Search Engine | `127.0.0.1:6333` (`/dashboard`) | `127.0.0.1:11333` |
| **`chege-photos-mysql`** | Relational Database | `127.0.0.1:3306` | `127.0.0.1:11306` |
| **`chege-photos-redis`** | Sessions, Cache & Queue | `127.0.0.1:6379` | `127.0.0.1:11379` |
| **`chege-photos-dozzle`** | Live Container Logs | `127.0.0.1:8888` | `127.0.0.1:11888` |

Full configuration guide: [docs/user/configuration.md](docs/user/configuration.md).

---

## Verification & Testing Commands

Run these checks locally before committing or opening a pull request:

```bash
# Web (CodeIgniter 4) validation & PHPUnit
composer --working-dir=web validate --no-check-publish
cd web && ./vendor/bin/phpunit && cd ..

# ML (FastAPI / Python) lint, typecheck & pytest
ruff check ml
mypy ml
pytest ml/tests

# Infra & documentation verification
docker compose config --quiet
python3 scripts/lint-docs.py
mkdocs build --strict
```

---

## Project Layout & Documentation Map

```text
Chege Photos Platform/
├── web/                  # CodeIgniter 4 (PHP 8.4.28 FPM) Web UI & Mobile REST Gateway
├── ml/                   # FastAPI (Python 3.12) Multimodal AI service (non-root appuser)
├── scripts/              # deploy.sh, deploy-local.sh, init-env.sh, download-models.sh, lint-docs.py
├── docs/                 # Architecture, threat model, scaling, ML model cards, ADRs
├── Caddyfile             # Reverse proxy, local TLS & security headers
├── docker-compose.yml    # Full 8-service stack on chege-photos-net
└── AGENTS.md             # Ground-truth ports, slots, boundaries & commands for AI agents
```

| Audience | Document |
| :--- | :--- |
| **Engineers (Start Here)** | [docs/README.md](docs/README.md) · [AGENTS.md](AGENTS.md) |
| **Architecture & Scaling** | [docs/architecture/overview.md](docs/architecture/overview.md) · [docs/architecture/deployment.md](docs/architecture/deployment.md) |
| **AI / ML & Threat Model** | [docs/services/ml.md](docs/services/ml.md) · [docs/architecture/threat-model.md](docs/architecture/threat-model.md) |
| **Paired Android Client** | [Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App) |
| **Governance & Releases** | [CONTRIBUTING.md](CONTRIBUTING.md) · [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) · [SECURITY.md](SECURITY.md) · [CHANGELOG.md](CHANGELOG.md) |

---

## Roadmap, Contributing & License

- **Scaling Path:** Raise `*_MEM_LIMIT` / attach GPU for vertical scaling, or run multiple stateless `web` and `ml` replicas behind Caddy + Redis for horizontal scaling — see [docs/architecture/deployment.md](docs/architecture/deployment.md).
- **License:** Released under the [MIT License](LICENSE).
