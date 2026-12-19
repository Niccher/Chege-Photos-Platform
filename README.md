# Chege Photos Platform

Self-hosted, privacy-first photo and video management backend with local multimodal AI intelligence, built on a stateless MinIO-primary container stack with zero cloud subscriptions or third-party AI APIs required by default.

| Attribute | Value |
| :--- | :--- |
| **Repository** | `Chege-Photos-Platform` (`https://github.com/Niccher/Chege-Photos-Platform`) |
| **Companion Client** | `Chege-Photos-App` (`https://github.com/Niccher/Chege-Photos-App`) |
| **Release / Status** | `v1.3.1` — Active Work in Progress (sized for ~1–20 users out of the box, scalable via Docker) |
| **Git History** | 171 commits (`2026-02-20` to `2026-12-13`) |
| **Active Branches** | `dev` (staging / PR target), `main` (stable releases) |
| **Core Stack** | Caddy 2, PHP 8.4.28 FPM (CodeIgniter 4 + Shield), Python 3.12 (FastAPI + PyTorch), MySQL 8.4, Redis 7, Qdrant `v1.13.4`, Chainguard MinIO, Dozzle `v8.12.2` |
| **License** | MIT (`LICENSE`) |

---

## 1. The Problem & Final Goal

Most people who want smart photo search ("beach sunset", "receipt from last month", "all photos of Dad") end up handing their entire personal photo and video library to a commercial cloud provider. Existing self-hosted galleries either skip modern AI features or bind uploaded files tightly to local host directories, making container upgrades, backups, and horizontal scaling fragile.

**Chege Photos Platform** solves both halves of that problem:

1. **Zero-Disk Stateless Media Storage:** Every uploaded photo, 5 GB video (`mp4`, `mov`, `webm`, `mkv`, `avi`), thumbnail, and AI model weight lives in private **MinIO S3** buckets (`chege-photos`, `chege-models`, `chege-backups`). Neither the web container nor the ML container needs permanent host media volumes.
2. **100% Local Multimodal AI:** A dedicated Python 3.12 FastAPI microservice runs **SigLIP** (768-d semantic search), **Florence-2** (dense captions and OCR), **Whisper Large-v3-Turbo** (video transcription on CPU `int8` or GPU `float16`), **InsightFace** (`buffalo_l` face detection plus HDBSCAN clustering), **YOLOv8n** (object detection), and **OpenNSFW** locally.
3. **Strict Multi-Tenant Isolation:** CodeIgniter Shield authentication and `user_id` scoping separate every family member or tenant across MySQL 8.4 rows, Qdrant vector payload filters, and private MinIO object prefixes.
4. **Strict Client Boundary:** The companion Android client ([Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App)) communicates exclusively with Caddy over `/api/v1/*` and never touches MySQL, Redis, Qdrant, MinIO, or FastAPI directly.

---

## 2. System Architecture

All external browser and Android traffic enters through **Caddy 2**, which handles local HTTPS (`https://chegephotos.local`), HTTP/3, and security headers before passing PHP requests over FastCGI (`:9000`) to `chege-photos-web`. Heavy AI work runs asynchronously through Redis and `chege-photos-ml`, keeping upload and gallery requests responsive.

```mermaid
flowchart LR
    Clients["Web Browser & Android App (HTTPS :443 / :11443)"] --> Caddy["chege-photos-caddy (Caddy 2 Reverse Proxy)"]

    subgraph Platform["Private Docker Network (chege-photos-net)"]
        Caddy -->|"php_fastcgi :9000"| Web["chege-photos-web (PHP 8.4.28 FPM + CI4 + Shield)"]
        Caddy -->|"/logs* (Basic Auth)"| Dozzle["chege-photos-dozzle (Dozzle v8.12.2)"]
        Web -->|"S3 Put/Stream"| MinIO[("chege-photos-minio (Private S3 Buckets)")]
        MinIO -->|"HTTP 206 Media"| Web
        Web -->|"SQL Metadata"| MySQL[("chege-photos-mysql (MySQL 8.4)")]
        MySQL -->|"Query Results"| Web
        Web -->|"Sessions & Jobs"| Redis[("chege-photos-redis (Redis 7)")]
        Web -->|"REST (ML_API_KEY)"| ML["chege-photos-ml (FastAPI + PyTorch :8000)"]
        Redis -->|"Queued Scans"| ML
        ML -->|"Fetch Media & Weights"| MinIO
        ML -->|"768-d & 512-d Vectors"| Qdrant[("chege-photos-qdrant (Qdrant v1.13.4)")]
        Qdrant -->|"Vector Matches"| ML
        ML -->|"Faces, Tags & Captions"| MySQL
    end
```

---

## 3. Containers, Services & Integration

The Compose stack (`docker-compose.yml`) defines 8 long-running containers plus the one-shot `chege-photos-minio-init` bootstrapper on the private `chege-photos-net` network.

| Container | Image / Build | Internal Port | Prod Port (`deploy.sh`) | Local Slot 1 (`deploy-local.sh`) | Responsibility |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `chege-photos-caddy` | `caddy:2-alpine` | `80`, `443` | `:80`, `:443` | `:11080`, `:11443` | Edge reverse proxy, local TLS (`https://chegephotos.local`), HTTP/3, Dozzle auth gate |
| `chege-photos-web` | `./web/Dockerfile` | `9000` (FPM) | Internal only | Internal only | CodeIgniter 4 web UI, Shield auth, `/api/v1/*` mobile gateway, chunked MinIO uploads, HTTP 206 video streaming |
| `chege-photos-ml` | `./ml/Dockerfile` | `8000` | `127.0.0.1:8000` | `127.0.0.1:11800` | FastAPI multimodal AI worker (`appuser`): SigLIP, Florence-2, Whisper, InsightFace, YOLOv8n, OpenNSFW |
| `chege-photos-mysql` | `mysql:8.4` | `3306` | `127.0.0.1:3306` | `127.0.0.1:11306` | Primary relational database (`db_chege_photos`) with strict SQL mode and 2s slow-query logging (`1536m` limit) |
| `chege-photos-redis` | `redis:7-alpine` | `6379` | `127.0.0.1:6379` | `127.0.0.1:11379` | AOF-enabled (`256mb`, `volatile-lru`) session store, response cache, and ML scan queue broker |
| `chege-photos-qdrant` | `qdrant/qdrant:v1.13.4` | `6333`, `6334` | `127.0.0.1:6333` / `:6334` | `127.0.0.1:11333` / `:11334` | HNSW vector database for 768-d SigLIP semantic vectors and 512-d InsightFace face embeddings (`1g` limit) |
| `chege-photos-minio` | `cgr.dev/chainguard/minio:latest` | `9000`, `9001` | `127.0.0.1:9000` / `:9001` | `127.0.0.1:11900` / `:11901` | Private S3 object store (`chege-photos`, `chege-models`, `chege-backups`) (`512m` limit) |
| `chege-photos-minio-init` | `cgr.dev/chainguard/minio-client:latest-dev` | None (one-shot) | None | None | Provisions the 3 buckets, locks anonymous thumbnail access (`none`), applies 24h incomplete multipart abort ILM |
| `chege-photos-dozzle` | `amir20/dozzle:v8.12.2` | `8080` | `127.0.0.1:8888` | `127.0.0.1:11888` | Read-only live container log viewer exposed via `/logs*` behind Caddy basic auth |

---

## 4. How It Works Under the Hood

### Stateless Upload & Ephemeral ML Media Access
When a user uploads a photo or a large video (up to 5 GB, chunked at `8 MiB` above the `10 MiB` threshold with up to 2 concurrent uploads per user and a 24-hour session TTL), `chege-photos-web` streams bytes directly into `minio://chege-photos/` and records metadata in `tbl_photos`.

When `chege-photos-ml` processes a photo (`ml/app/services/scan.py`), it never expects a shared host folder. Instead, `ml/app/services/storage.py` sanitizes the relative key against directory traversal, computes an AWS SigV4 signature (`AWS4-HMAC-SHA256`), fetches the media into an ephemeral scratch path under `/tmp/chege_ml_media`, decodes standard formats via OpenCV or HEIC/CMYK via Pillow + `pillow_heif`, and discards temporary scratch files afterward.

### Model Weights Cached in MinIO (`chege-models`)
AI model weights are managed through `ml/app/services/model_store.py` and `ml/app/api/models.py`. Rather than baking multi-gigabyte weights into Docker images, `scripts/download-models.sh` and `ml/scripts/download_all_models.py` populate `minio://chege-models/` using `boto3` path-style S3v4 requests. On startup or on-demand via `POST /api/v1/models/download`, the ML container pulls missing weights into `ML_MODELS_CACHE_DIR` and reports real-time disk inventory through `GET /api/v1/models/inventory`.

### Multimodal Local AI Pipeline Breakdown

| Pipeline Component | Module (`ml/app/ml/`) | Output & Backing Store |
| :--- | :--- | :--- |
| **SigLIP Semantic Search** | `semantic_search.py` | 768-d image/text vectors stored in Qdrant with `user_id` payload filters |
| **Florence-2 Captions & OCR** | `florence.py`, `ocr.py` | Dense natural-language captions and extracted text stored in MySQL |
| **Whisper Large-v3-Turbo** | `transcription.py` | Video audio transcripts (`int8` on CPU, `float16` on CUDA GPU) |
| **InsightFace & HDBSCAN** | `loader.py`, `attributes.py`, `clustering.py` | 512-d face vectors in Qdrant, 5 landmarks + age/gender/emotion in `tbl_face_encodings`, clusters in `tbl_people` |
| **YOLOv8n Object Detection** | `object_detection.py` | Object and scene tags with confidence scores in `tbl_photo_tags` |
| **OpenNSFW Safety Classifier** | `nsfw.py` | Sensitive-media flags computed locally with zero external API calls |

### Face Clustering, Semantic Indexing & Vector Hygiene
1. **Detection & Embeddings:** `process_single_photo()` extracts face bounding boxes, five facial landmarks (eyes, nose, mouth corners), age, gender, emotion, and 512-d vectors using InsightFace (`buffalo_l`), storing structured rows in `tbl_face_encodings` and vectors in Qdrant.
2. **HDBSCAN Clustering:** `ml/app/services/face.py` scrolls face vectors from Qdrant and runs HDBSCAN (`ml_clustering.run_hdbscan`) to group faces into `tbl_people` clusters while leaving noise points (`label == -1`) unassigned.
3. **Orphan Reconciliation:** Because photos can be soft-deleted (`deleted_at IS NOT NULL`) or permanently removed from MySQL, `POST /api/v1/maintenance/reconcile-vectors` (`ml/app/api/maintenance.py`) loads all active `tbl_photos.id` values, scrolls both the photo-embedding and face-embedding Qdrant collections in 250-point pages, and purges orphaned vectors in 100-point batches (with a `dry_run=true` audit mode).
4. **Fail-Fast Security & Traceable Logs:** `ml/app/main.py` refuses to start if `ML_API_KEY` is empty, runs DB/Qdrant/model warm-up asynchronously so Uvicorn binds promptly, and attaches a validated `request_id` context variable to every plain or JSON log line.
5. **FastAPI Route Surface:** `ml/app/api/` cleanly divides internal endpoints across `health.py`, `scan.py`, `faces.py`, `clusters.py`, `search.py`, `models.py`, `metrics.py`, `config.py`, and `maintenance.py`.

---

## 5. Repository Structure & Git Branches

```text
Chege Photos Platform/
├── Caddyfile                     # Reverse proxy, local HTTPS, HTTP/3 & Dozzle basic auth
├── docker-compose.yml            # Full 8-service + minio-init stack on chege-photos-net
├── docker-compose.dev.yml        # Development overrides
├── docker-compose.gpu.yml        # NVIDIA CUDA override (ML_DEVICE=cuda, Whisper float16)
├── mkdocs.yml                    # MkDocs Material engineering documentation site
├── VERSION                       # Single-source semantic version (v1.3.1)
├── AGENTS.md                     # Ground-truth ports, slots, boundaries & verification commands
├── docs/                         # ADRs (0001, 0002, 0004), OpenAPI specs, architecture, runbooks
├── scripts/
│   ├── deploy.sh                 # Production/standalone deploy (ports 80/443 + GPU auto-detect)
│   ├── deploy-local.sh           # Multi-app dev deploy using 1<SLOT>xxx deterministic ports
│   ├── init-env.sh               # Dynamic secret generator (.env chmod 600)
│   ├── download-models.sh        # Pre-downloads AI weights into MinIO chege-models
│   ├── lint-docs.py              # Markdown & doc consistency linter
│   └── logs.sh                   # Quick log tail helper
├── web/                          # CodeIgniter 4 (PHP 8.4.28 FPM) UI, Shield auth & /api/v1/* gateway
│   ├── app/                      # Controllers, Commands (MigrateStorageStructure), Views, Config
│   └── public/                   # Front controller & static assets
└── ml/                           # FastAPI (Python 3.12) multimodal AI microservice
    ├── Dockerfile                # Hardened non-root appuser container image
    ├── alembic.ini               # SQLAlchemy/Alembic database migration config
    ├── app/
    │   ├── main.py               # FastAPI lifespan, request-ID JSON logging, router wiring
    │   ├── auth.py               # ML_API_KEY authentication checks
    │   ├── database.py           # SQLAlchemy models (FaceEncoding, Person, PhotoTag) & Qdrant client
    │   ├── api/                  # health, faces, scan, clusters, search, models, metrics, config, maintenance
    │   ├── ml/                   # attributes, clustering, florence, loader, manifest, nsfw, object_detection, ocr, queue, semantic_search, transcription
    │   └── services/             # face.py, model_store.py, scan.py, storage.py
    ├── scripts/                  # download_all_models.py
    └── tests/                    # conftest.py, test_smoke_security.py
```

### Git Branch Workflow & Milestone History
- **`main`**: Stable release branch reflecting verified milestones (from `v1.3.0` to `v1.3.1`).
- **`dev`**: Active integration and staging branch (`current_branch`). Open all feature branches and Pull Requests against `dev`, then merge `dev` into `main` for releases.

| Date | Commit | Milestone |
| :--- | :--- | :--- |
| `2026-02-20` | `b5e1ae7` | Initial photo upload and gallery listing prototype |
| `2026-09-03` | `cfc1441` | Expanded upload limit to 5 GB with video presets (`mp4`, `mov`, `webm`, `mkv`, `avi`) |
| `2026-10-22` | `107fd1b` | Added Dozzle basic authentication support and secure tunneling guidance |
| `2026-10-22` | `43318ae` | Established single-source versioning (`v1.3.0`), `CHANGELOG`, and architecture showcase |
| `2026-11-23` | `37bd8a0` | Migrated to MinIO-primary stateless stack, Caddy 2 + PHP 8.4.28 FPM, and SigLIP/Florence-2/Whisper |
| `2026-12-10` | `3b346d1` | Hardened platform security, fixed Web/ML crashes, added logging and Compose prod/dev split |
| `2026-12-12` | `d96daf4` | Enforced multi-tenant isolation, dynamic secrets, and scaling/governance docs (`v1.3.1`) |
| `2026-12-13` | `97638f7` | Migrated agent ground truth to `AGENTS.md` and expanded platform README |

---

## 6. Prerequisites & Configuration

### System Prerequisites
- **Git**, **Docker Engine 24+**, and **Docker Compose v2**
- **CPU Host:** Works out of the box (Whisper runs in `int8` CPU mode; memory caps default to `1536m` MySQL, `1g` Qdrant, `512m` MinIO, `384m` Redis)
- **Optional GPU Host:** NVIDIA GPU with NVIDIA Container Toolkit — automatically detected by `scripts/deploy.sh`, which overlays `docker-compose.gpu.yml` (`ML_DEVICE=cuda`, `WHISPER_DEVICE=cuda`, `WHISPER_COMPUTE_TYPE=float16`)

### Dynamic Environment Bootstrap
Do not hand-write weak passwords. Both deployment scripts invoke `scripts/init-env.sh`, which copies `.env.example` to `.env` (`chmod 600`) and fills every placeholder with unique credentials (`chege_<service>_<YYYY_MM_DD>_<24hex>`), a 256-bit `encryption.key`, and a Caddy bcrypt hash for Dozzle. Re-running `init-env.sh` preserves existing secrets so persistent volumes stay readable.

### Key Configuration Variables

| Variable | Default / Source | Purpose |
| :--- | :--- | :--- |
| `CI_ENVIRONMENT` | `production` | CodeIgniter runtime mode inside `chege-photos-web` |
| `DB_NAME`, `DB_ROOT_PASSWORD` | `db_chege_photos` / generated | MySQL 8.4 schema and root password |
| `ML_URL`, `ML_API_KEY` | `http://ml:8000` / generated | Internal FastAPI endpoint and shared secret key |
| `STORAGE_DRIVER`, `S3_ENDPOINT` | `minio` / `http://minio:9000` | Stateless MinIO-primary object storage target |
| `S3_BUCKET`, `S3_MODELS_BUCKET`, `S3_BACKUPS_BUCKET` | `chege-photos`, `chege-models`, `chege-backups` | Private S3 bucket names provisioned by `minio-init` |
| `UPLOAD_CHUNK_SIZE_BYTES` | `8388608` (8 MiB) | Multipart chunk size for large photo/video uploads |
| `UPLOAD_CHUNK_THRESHOLD_BYTES` | `10485760` (10 MiB) | File size above which chunked uploads activate |
| `UPLOAD_MAX_CONCURRENT_PER_USER` | `2` | Per-user concurrent upload throttle |
| `UPLOAD_SESSION_TTL_SEC` | `86400` (24 hours) | Expiry window matching MinIO's 24h multipart abort ILM |
| `MYSQL_MEM_LIMIT`, `QDRANT_MEM_LIMIT`, `MINIO_MEM_LIMIT`, `REDIS_MEM_LIMIT` | `1536m`, `1g`, `512m`, `384m` | Container memory caps tuned for small hosts and vertical scaling |

---

## 7. Running Locally

### Option A: Deterministic Multi-App Local Dev (`1<SLOT>xxx` Ports)
Use `scripts/deploy-local.sh` when running multiple Docker stacks on the same workstation without port collisions (`--slot 1..50`, default Slot `1`):

```bash
git clone https://github.com/Niccher/Chege-Photos-Platform.git chege-photos-platform
cd chege-photos-platform

# Default Slot 1: HTTP :11080, HTTPS :11443, ML :11800, MinIO :11900/:11901, Qdrant :11333
bash scripts/deploy-local.sh

# Skip image rebuild on subsequent iterations
bash scripts/deploy-local.sh --fast

# Or pick another slot (e.g., Slot 3 -> 13080/13443/13800...)
bash scripts/deploy-local.sh --slot 3
```

### Option B: Standard Standalone Ports (`80` / `443`)

```bash
bash scripts/deploy.sh
# Fast restart without rebuilding Docker images:
bash scripts/deploy.sh --fast
```

### Pre-Download AI Weights (Optional)
To warm `minio://chege-models/` ahead of your first photo scan:

```bash
bash scripts/download-models.sh
```

Verify the services are reachable:
- Web UI: `https://chegephotos.local` (or `https://localhost:11443` in Slot 1)
- ML Swagger docs: `http://127.0.0.1:8000/docs` (or `http://127.0.0.1:11800/docs` in Slot 1)
- Qdrant dashboard: `http://127.0.0.1:6333/dashboard` (or `http://127.0.0.1:11333/dashboard`)
- MinIO console: `http://127.0.0.1:9001` (or `http://127.0.0.1:11901`)

---

## 8. Production Deployment & Operations

### Deploying with Auto-Detected GPU Acceleration
`scripts/deploy.sh` checks for an NVIDIA GPU + Container Toolkit and merges `docker-compose.gpu.yml` automatically when available, switching `ML_DEVICE` and `WHISPER_DEVICE` to `cuda` with `WHISPER_COMPUTE_TYPE=float16`.

### Routine Operator Commands

```bash
# Re-index all library media into SigLIP 768-d Qdrant vectors
docker compose exec -T web php spark ml:reindex-siglip

# Trigger a MinIO-backed backup snapshot into chege-backups
docker compose exec -T web php spark backup:minio

# Audit orphaned Qdrant vectors (dry run first, then purge)
curl -X POST "http://127.0.0.1:8000/api/v1/maintenance/reconcile-vectors?dry_run=true" \
  -H "X-API-Key: $ML_API_KEY"

# Inspect live container logs via CLI or Dozzle (/logs*)
bash scripts/logs.sh

# Stop cleanly while keeping named Docker volumes intact
docker compose down
```

### Scaling Path
- **Vertical Scaling:** Raise `MYSQL_MEM_LIMIT`, `QDRANT_MEM_LIMIT`, `MINIO_MEM_LIMIT`, and `REDIS_MEM_LIMIT` in `.env`, and attach a CUDA GPU via `docker-compose.gpu.yml`.
- **Horizontal Scaling:** Because `chege-photos-web` and `chege-photos-ml` hold zero permanent media state on local disk, additional web or ML worker replicas can sit behind Caddy and share Redis, MySQL, Qdrant, and MinIO. See `docs/architecture/deployment.md` for topology details.

---

## 9. Testing & Troubleshooting

### Pre-Commit Verification Suite

```bash
# 1. Web (CodeIgniter 4) package validation & unit tests
composer --working-dir=web validate --no-check-publish
cd web && ./vendor/bin/phpunit && cd ..

# 2. ML (Python 3.12 / FastAPI) lint, static typing & pytest
ruff check ml
mypy ml
pytest ml/tests

# 3. Docker Compose & MkDocs verification
docker compose config --quiet
python3 scripts/lint-docs.py
mkdocs build --strict
```

### Common Troubleshooting Checks
- **ML container exits immediately on startup:** Confirm `ML_API_KEY` is populated in `.env`. `ml/app/main.py` intentionally raises `RuntimeError` if `ML_API_KEY` is blank.
- **MinIO buckets missing or thumbnail 403 errors:** Re-run `docker compose up -d minio-init` to ensure `chege-photos`, `chege-models`, and `chege-backups` exist and check `S3_ACCESS_KEY` / `S3_SECRET_KEY` match `MINIO_ROOT_USER` / `MINIO_ROOT_PASSWORD`.
- **HEIC photos failing to decode in ML:** Ensure `pillow_heif` is installed in the ML image (`ml/requirements.txt`) so `_read_photo()` can fall back from OpenCV to Pillow cleanly.
- **Stale search hits for deleted photos:** Run `POST /api/v1/maintenance/reconcile-vectors?dry_run=false` to remove orphaned Qdrant points whose MySQL `tbl_photos` rows were soft-deleted or purged.
- **Port conflict on `80`/`443` locally:** Use `bash scripts/deploy-local.sh --slot 2` instead of `scripts/deploy.sh` so all host ports shift cleanly to `12xxx`.

---

## 10. Companion Repositories & License

### Paired Client & Boundary Contract
- **Android Companion Client:** [Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App) — Native Android gallery, offline sync, and backup client pairing strictly over Caddy `/api/v1/*` with zero direct exposure to FastAPI, MySQL, Redis, Qdrant, or MinIO.

### Engineering Documentation & ADRs

| Topic | Documentation Path |
| :--- | :--- |
| **Engineer Entrypoint & Agent Rules** | `docs/README.md`, `AGENTS.md` |
| **Architecture Decision Records** | `docs/adr/0001-hybrid-qr-numeric-pairing.md`, `docs/adr/0002-unified-feed-aggregation.md`, `docs/adr/0004-decoupled-microservice-ml.md` |
| **API Specifications** | `docs/api/contract.md`, `docs/api/openapi.yaml`, `docs/api/ml-openapi.yaml` |
| **Architecture & Threat Model** | `docs/architecture/overview.md`, `docs/architecture/communication.md`, `docs/architecture/data-and-storage.md`, `docs/architecture/deployment.md`, `docs/architecture/threat-model.md` |
| **Service Guides** | `docs/services/codeigniter.md`, `docs/services/fastapi.md`, `docs/services/ml.md` |
| **Operational Runbooks** | `docs/runbooks/backup-and-restore.md`, `docs/runbooks/restart.md` |
| **User Guides** | `docs/user/setup-and-run.md`, `docs/user/configuration.md`, `docs/user/troubleshooting.md` |
| **Engineering & Testing** | `docs/engineering/local-development.md`, `docs/engineering/database.md`, `docs/engineering/testing.md`, `docs/engineering/security.md`, `docs/engineering/release.md` |

### Contributing, Governance & License
- **Community & Security:** See `CONTRIBUTING.md`, `CODE_OF_CONDUCT.md`, `SECURITY.md`, and `CHANGELOG.md`.
- **Single-Source Versioning:** Current release version is tracked in `VERSION` (`v1.3.1`).
- **License:** Released under the **MIT License** (`LICENSE`).

### Quick Reference — Named Docker Volumes & Network
- **Bridge Network:** `chege-photos-net` (DNS aliases: `mysql`/`shared-mysql`, `redis`, `qdrant`/`ml-qdrant`, `minio`, `web`, `ml`)
- **Persistent Volumes:** `chege-photos-mysql`, `chege-photos-redis`, `chege-photos-qdrant`, `chege-photos-minio` (zero host media bind mounts required)
- **Log Rotation:** JSON file driver capped at `20m` x `5` files per container (`x-logging`) to prevent unbounded host disk growth.
