# Chege Photos Platform

> **Status: Active Work in Progress (WIP)** — Started as a personal **hobby project**, Chege Photos is architected with stateless compute, S3-compatible object storage (MinIO), and vector indexing (Qdrant) so it can **scale smoothly from a personal collection to large multi-terabyte libraries**. Fellow developers and curious contributors are warmly welcome — see [CONTRIBUTING.md](CONTRIBUTING.md)!

**Chege Photos Platform** is a self-hosted, privacy-first photo and video management backend with local multimodal AI intelligence — zero cloud subscriptions and zero third-party AI APIs.

> **If you only need to deploy and run the platform, this page is enough.**  
> Software engineers & contributors: see [docs/README.md](docs/README.md) and [CONTRIBUTING.md](CONTRIBUTING.md).

---

## Tech Stack & Two-Repo Ecosystem

| Layer | Technology | What It Does |
| :--- | :--- | :--- |
| **Edge Proxy** | Caddy 2 (`caddy:2-alpine`) | Local HTTPS (`https://chegephotos.local`), HTTP/3, reverse proxy & zero-disk media streaming |
| **Web & API** | PHP 8.4.28 FPM + CodeIgniter 4 | Web dashboard, auth (Shield), REST API (`/api/v1/`), and MinIO object streaming |
| **AI / ML** | Python 3.12 + FastAPI + PyTorch | Local inference: SigLIP 768-d search, Florence-2 captions/OCR, Whisper video transcripts, InsightFace, YOLOv8n, OpenNSFW |
| **Storage & DB** | MinIO S3 · MySQL 8.4 · Qdrant · Redis 7 | Primary object store (`chege-photos`, `chege-models`, `chege-backups`), relational metadata, HNSW vectors, and cache/queue |
| **Observability** | Dozzle v8 | Live read-only container log console (`/logs*` behind Caddy basic auth) |

**Companion Repository:** The native Kotlin / Jetpack Compose Android client lives in [Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App). It communicates **exclusively** with this platform via `/api/v1/` over Caddy (`:80` / `:443` or local dev `:11080` / `:11443`) and has zero direct access to ML, MySQL, Redis, Qdrant, or MinIO.

---

## How Containers Interact

```mermaid
flowchart TB
    Clients["Web Browser & Android App\n(https://chegephotos.local or HTTP :80)"]
    Caddy["chege-photos-caddy (:80 / :443)\nCaddy 2 Reverse Proxy + Local TLS"]
    Web["chege-photos-web (:9000)\nPHP 8.4.28 FPM + OPcache JIT"]
    ML["chege-photos-ml (:8000)\nFastAPI + SigLIP + Florence-2 + Whisper"]
    MinIO["chege-photos-minio (:9000/:9001)\nPrimary S3 Object Storage"]
    MySQL["chege-photos-mysql (:3306)\nMySQL 8.4 Metadata"]
    Redis["chege-photos-redis (:6379)\nSessions, Cache & ML Queue"]
    Qdrant["chege-photos-qdrant (:6333)\n768-d SigLIP + 512-d Face Vectors"]

    Clients --> Caddy
    Caddy -- php_fastcgi --> Web
    Web <--> MinIO
    Web <--> MySQL
    Web <--> Redis
    Web --> ML
    ML <--> MinIO
    ML <--> Qdrant
    ML <--> Redis
    ML <--> MySQL
```

1. **Ingress (`caddy` → `web`):** All browser and Android requests hit `chege-photos-caddy`, which terminates TLS and forwards dynamic routes to `chege-photos-web` over FastCGI (`:9000`).
2. **Zero-Disk Media (`web` ↔ `minio`):** Uploads stream directly into `minio://chege-photos/` and playback streams back with HTTP 206 Range support — no host media volume required.
3. **Async AI Pipeline (`web` → `redis` → `ml` → `qdrant` / `mysql`):** `web` enqueues scan jobs in `redis` and returns immediately; `ml` pulls media and weights (`minio://chege-models/`), writes embeddings to `qdrant`, and persists captions, faces, and transcripts in `mysql`.

---

## Quick Start (Docker Compose)

### 1. Prerequisites
- Docker Engine 24+ & Docker Compose v2
- *(Optional)* NVIDIA GPU + NVIDIA Container Toolkit — auto-detected by `scripts/deploy.sh`

### 2. Deploy
**Production / Standalone (standard ports `80` / `443` / `3306`):**
```bash
git clone https://github.com/Niccher/Chege-Photos-Platform.git chege-photos-platform
cd chege-photos-platform
cp .env.example .env   # Set strong passwords and ML_API_KEY
bash scripts/deploy.sh
```

**Local Multi-App Development (isolated Slot 1 `11xxx` ports — zero host port collisions):**
```bash
bash scripts/deploy-local.sh            # HTTP :11080, HTTPS :11443, MySQL :11306, ML :11800
bash scripts/deploy-local.sh --fast     # Skip image rebuild
bash scripts/deploy-local.sh --slot 3   # Optional: pick another slot (13xxx)
```
`scripts/deploy.sh` auto-detects GPU/CPU, builds `chege-photos-web` and `chege-photos-ml`, starts stateful engines (`mysql`, `redis`, `qdrant`, `minio`), initializes S3 buckets and model weights, starts `chege-photos-caddy`, and runs migrations and health checks.

---

## Running Services & Ports

| Container | Role | Production Port | Local Slot 1 (`deploy-local.sh`) |
| :--- | :--- | :--- | :--- |
| `chege-photos-caddy` | Reverse Proxy & Local HTTPS | `:80` / `:443` (`https://chegephotos.local`) | `:11080` / `:11443` |
| `chege-photos-web` | PHP 8.4.28 FPM + OPcache JIT | Internal `:9000` | Internal `:9000` |
| `chege-photos-ml` | FastAPI Multimodal AI Service | `127.0.0.1:8000` (`/docs`) | `127.0.0.1:11800` |
| `chege-photos-minio` | Primary S3 Object Storage | `127.0.0.1:9000` / `:9001` | `127.0.0.1:11900` / `:11901` |
| `chege-photos-qdrant` | Vector Search Engine | `127.0.0.1:6333` (`/dashboard`) | `127.0.0.1:11333` |
| `chege-photos-mysql` | Relational Database | `127.0.0.1:3306` | `127.0.0.1:11306` |
| `chege-photos-redis` | Sessions, Cache & Job Broker | `127.0.0.1:6379` | `127.0.0.1:11379` |
| `chege-photos-dozzle` | Live Container Log Viewer | `127.0.0.1:8888` | `127.0.0.1:11888` |

---

## Common Operator Commands

```bash
bash scripts/deploy.sh --fast                                # Fast restart without rebuild
docker compose exec -T web php spark ml:reindex-siglip       # Re-index library AI metadata
docker compose exec -T web php spark backup:minio            # Stream MySQL + Qdrant backups to MinIO
bash scripts/download-models.sh --verify                     # Verify AI weights in minio://chege-models/
docker compose down                                          # Stop stack cleanly
```

---

## Documentation & Governance
- **Engineering Handbook:** [docs/README.md](docs/README.md) · **Architecture:** [docs/architecture/overview.md](docs/architecture/overview.md) · **Storage & Vectors:** [docs/architecture/data-and-storage.md](docs/architecture/data-and-storage.md)
- **AI / ML Pipeline:** [docs/services/ml.md](docs/services/ml.md) · **Backup & Restore:** [docs/runbooks/backup-and-restore.md](docs/runbooks/backup-and-restore.md)
- **Contributing:** [CONTRIBUTING.md](CONTRIBUTING.md) · **Code of Conduct:** [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) · **Security:** [SECURITY.md](SECURITY.md) · **License:** [MIT](LICENSE)
