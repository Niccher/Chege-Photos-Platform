# Chege Photos Platform

> **Status: Active Work in Progress (WIP)** — Started as a personal **hobby project** sized for **families and small groups (~1–20 users)** out of the box, Chege Photos is architected with stateless compute, S3-compatible object storage (MinIO), and vector indexing (Qdrant) so it can **scale smoothly via Docker to larger multi-tenant deployments**. Fellow developers and contributors are warmly welcome — see [CONTRIBUTING.md](CONTRIBUTING.md)!

**Chege Photos Platform** is a self-hosted, privacy-first photo and video management backend with local multimodal AI intelligence — zero cloud subscriptions and zero third-party AI APIs by default.

> **If you only need to deploy and run the platform, this page is enough.**  
> Software engineers & contributors: see [docs/README.md](docs/README.md) and [CONTRIBUTING.md](CONTRIBUTING.md).

---

## Tech Stack & Two-Repo Ecosystem

| Layer | Technology | What It Does |
| :--- | :--- | :--- |
| **Edge Proxy** | Caddy 2 (`caddy:2-alpine`) | Local HTTPS (`https://chegephotos.local`), HTTP/3, reverse proxy & zero-disk media streaming |
| **Web & API** | PHP 8.4.28 FPM + CodeIgniter 4 | Web dashboard, auth (Shield), REST API (`/api/v1/`), strict `user_id` tenant scoping & MinIO streaming |
| **AI / ML** | Python 3.12 + FastAPI + PyTorch | Local inference: SigLIP 768-d, Florence-2 captions/OCR, Whisper (`int8` CPU / `float16` GPU), InsightFace, YOLOv8n, OpenNSFW |
| **Storage & DB** | MinIO S3 · MySQL 8.4 · Qdrant · Redis 7 | Private S3 object store (`chege-photos`, `chege-models`, `chege-backups`), relational metadata, HNSW vectors & async queue |
| **Observability** | Dozzle v8 | Live read-only container log console (`/logs*` behind Caddy basic auth) |

**Companion Android Repo:** The native Kotlin / Jetpack Compose client lives in [Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App). For security, **clone and build the Android app locally in Android Studio** (no prebuilt third-party APKs). It talks **exclusively** to Caddy (`/api/v1/`).

---

## How Containers Interact

```mermaid
flowchart TB
    Clients["Web Browser & Android App\n(https://chegephotos.local or HTTP :80)"]
    Caddy["chege-photos-caddy (:80 / :443)\nCaddy 2 Reverse Proxy + Local TLS"]
    Web["chege-photos-web (:9000)\nPHP 8.4.28 FPM + OPcache JIT"]
    ML["chege-photos-ml (:8000)\nFastAPI + SigLIP + Florence-2 + Whisper"]
    MinIO["chege-photos-minio (:9000/:9001)\nPrivate S3 Object Storage"]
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

1. **Ingress (`caddy` → `web`):** All browser and Android requests terminate TLS at `chege-photos-caddy` and route to stateless `chege-photos-web` via FastCGI (`:9000`).
2. **Private Zero-Disk Media (`web` ↔ `minio`):** Authenticated uploads and HTTP 206 Range streams flow through PHP to private MinIO buckets — no host media mounts and no anonymous bucket access.
3. **Async AI Pipeline (`web` → `redis` → `ml` → `qdrant` / `mysql`):** `web` enqueues jobs in `redis`; `ml` pulls media and weights from MinIO, writes tenant-scoped vectors (`user_id`) to `qdrant`, and stores captions, faces, and transcripts in `mysql`.

---

## Quick Start (Docker Compose & Dynamic Secrets)

### 1. Prerequisites
- Git, Docker Engine 24+ & Docker Compose v2
- *(Optional)* NVIDIA GPU + NVIDIA Container Toolkit — auto-detected by `scripts/deploy.sh`

### 2. Clone & Deploy
> Use `git clone` (recommended for updates) or download a versioned source `.zip` from GitHub Releases (`v1.3.x`).

**Production / Standalone (standard ports `80` / `443` / `3306`):**
```bash
git clone https://github.com/Niccher/Chege-Photos-Platform.git chege-photos-platform
cd chege-photos-platform
bash scripts/deploy.sh
```

**Local Multi-App Development (isolated Slot 1 `11xxx` ports — zero host port collisions):**
```bash
bash scripts/deploy-local.sh            # HTTP :11080, HTTPS :11443, MySQL :11306, ML :11800
bash scripts/deploy-local.sh --fast     # Skip image rebuild
bash scripts/deploy-local.sh --slot 3   # Optional: pick another slot (13xxx)
```

**Dynamic `.env` & Secret Generation:** You do **not** need to hand-edit passwords. Both deploy scripts automatically run `scripts/init-env.sh`, which copies `.env.example` (safe non-production placeholders) to `.env` (`chmod 600`) and replaces every placeholder with a unique per-install secret (`chege_<service>_<YYYY_MM_DD>_<24-char-random-hex>` for MySQL, MinIO/S3, ML API key, Admin, SuperAdmin, 256-bit `encryption.key`, and Caddy bcrypt hash). Existing secrets are preserved on re-deploys.

---

## Running Services & Ports

| Container | Role | Production Port | Local Slot 1 (`deploy-local.sh`) |
| :--- | :--- | :--- | :--- |
| `chege-photos-caddy` | Reverse Proxy & Local HTTPS | `:80` / `:443` (`https://chegephotos.local`) | `:11080` / `:11443` |
| `chege-photos-web` | PHP 8.4.28 FPM + OPcache JIT | Internal `:9000` | Internal `:9000` |
| `chege-photos-ml` | FastAPI Multimodal AI Service | `127.0.0.1:8000` (`/docs`) | `127.0.0.1:11800` |
| `chege-photos-minio` | Private S3 Object Storage | `127.0.0.1:9000` / `:9001` | `127.0.0.1:11900` / `:11901` |
| `chege-photos-qdrant` | Vector Search Engine | `127.0.0.1:6333` (`/dashboard`) | `127.0.0.1:11333` |
| `chege-photos-mysql` | Relational Database | `127.0.0.1:3306` | `127.0.0.1:11306` |
| `chege-photos-redis` | Sessions, Cache & Job Broker | `127.0.0.1:6379` | `127.0.0.1:11379` |
| `chege-photos-dozzle` | Live Container Log Viewer | `127.0.0.1:8888` | `127.0.0.1:11888` |

---

## Scaling, Privacy & Common Commands

- **Family Default (~1–20 users) → Multi-Tenant Scale:** Raise `*_MEM_LIMIT` / attach GPU for vertical scaling, or run multiple stateless `web` and `ml` replicas behind Caddy + Redis for horizontal scaling — see [docs/architecture/deployment.md](docs/architecture/deployment.md) and [docs/architecture/threat-model.md](docs/architecture/threat-model.md).
- **Operator Commands:** `bash scripts/deploy.sh --fast` · `docker compose exec -T web php spark ml:reindex-siglip` · `docker compose exec -T web php spark backup:minio` · `docker compose down`

---

## Documentation & Governance
- **Engineering Handbook:** [docs/README.md](docs/README.md) · **Architecture:** [docs/architecture/overview.md](docs/architecture/overview.md) · **Scaling & Deploy:** [docs/architecture/deployment.md](docs/architecture/deployment.md)
- **AI / ML & Quantization:** [docs/services/ml.md](docs/services/ml.md) · **Privacy & Data Governance:** [docs/architecture/threat-model.md](docs/architecture/threat-model.md) · **Config & Secrets:** [docs/user/configuration.md](docs/user/configuration.md)
- **Contributing:** [CONTRIBUTING.md](CONTRIBUTING.md) · **Code of Conduct:** [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) · **Security:** [SECURITY.md](SECURITY.md) · **License:** [MIT](LICENSE)
