# Deployment & Docker Scaling Architecture

Production, local multi-app development, and tiered Docker scaling blueprints for **Chege Photos Platform**.

---

## 1. Production / Standalone Deployment (`scripts/deploy.sh`)

Designed for self-hosted Linux servers, homelabs, or private VPS instances (Ubuntu 22.04 / 24.04, Debian 12) serving **families and small groups (~1–20 users)** out of the box:

- **Caddy 2 (`chege-photos-caddy`)**: Reverse proxy, local HTTPS (`https://chegephotos.local` via `tls internal`), HTTP/3, and zero-disk streaming (Ports `80` / `443`).
- **WebApp (`chege-photos-web`)**: CodeIgniter 4 on PHP 8.4.28 FPM + OPcache JIT (Internal Port `9000`).
- **ML Microservice (`chege-photos-ml`)**: FastAPI vision, OCR, captioning, and audio transcription service (`127.0.0.1:8000`).
- **MinIO Object Storage (`chege-photos-minio` + `minio-init`)**: Private S3 storage for `chege-photos`, `chege-models`, and `chege-backups` (`127.0.0.1:9000` / `:9001`).
- **MySQL 8.4 (`chege-photos-mysql`)**: Relational metadata, users, photos, albums, captions, and transcripts (`127.0.0.1:3306`).
- **Redis 7 (`chege-photos-redis`)**: Sessions, cache, and async ML scan queue (`127.0.0.1:6379`).
- **Qdrant (`chege-photos-qdrant`)**: 768-d SigLIP + 512-d ArcFace HNSW vector engine (`127.0.0.1:6333` / `:6334`).
- **Dozzle (`chege-photos-dozzle`)**: Real-time read-only container log console (`127.0.0.1:8888`, exposed at `/logs*` behind Caddy basic auth).

One-click deployment (automatically runs `scripts/init-env.sh` to generate unique dynamic secrets and auto-detects NVIDIA GPU via `docker-compose.gpu.yml`):
```bash
bash scripts/deploy.sh
```

Fast restart without rebuilding images:
```bash
bash scripts/deploy.sh --fast
```

---

## 2. Local Multi-App Development (`scripts/deploy-local.sh`)

When running multiple Docker stacks side-by-side on a single workstation, use deterministic slot ports (`1<SLOT>xxx`, default Slot 1 = `11xxx`) via `.env.local` and `docker-compose.dev.yml`:

```bash
bash scripts/deploy-local.sh            # Slot 1: HTTP :11080, HTTPS :11443, MySQL :11306, ML :11800
bash scripts/deploy-local.sh --fast     # Skip image rebuild
bash scripts/deploy-local.sh --slot 3   # Isolate on Slot 3 (13xxx)
```

Internal container-to-container ports remain unchanged on `chege-photos-net`.

---

## 3. Tiered Docker Scaling Blueprint

| Tier | Target Users | Topology | Key Docker Adjustments |
| :--- | :--- | :--- | :--- |
| **Tier 1: Household / Family (Default)** | **1 – 20 users** | Single host (`docker-compose.yml`), 8–16 GB RAM, CPU or 1x consumer GPU | Default memory caps (`WEB 1g`, `ML 6g`, `MYSQL 1.5g`, `QDRANT 1g`, `MINIO 512m`) |
| **Tier 2: Vertical Scaling** | **20 – 100+ users** | Larger single VM / bare-metal host (32–64 GB RAM + NVIDIA GPU) | Raise `*_MEM_LIMIT` in `.env`, enable `docker-compose.gpu.yml` (CUDA `float16`), increase PHP-FPM `pm.max_children` & InnoDB buffer pool |
| **Tier 3: Horizontal & Multi-Host** | **100s – 1,000s of users** | Multi-container replicas + dedicated GPU/storage nodes | Scale stateless `web` and `ml` replicas; externalize MinIO/S3, MySQL, and Qdrant |

### How Horizontal Scaling Works in Docker
1. **Stateless Web Replicas (`web`):** Because `chege-photos-web` stores zero local media (MinIO-primary) and keeps sessions in Redis, you can scale PHP-FPM horizontally (`docker compose up -d --scale web=3`) behind Caddy's `php_fastcgi` load balancing (removing `container_name` on scaled services or deploying via Docker Swarm / Kubernetes).
2. **Stateless ML Worker Pool (`ml`):** Multiple `ml` replicas (`--scale ml=2` or dedicated GPU servers pointed to via `ML_URL`) consume jobs concurrently from the shared Redis `BLPOP` queue (`chege:ml:scan:queue`) with zero duplicate work and pull weights from `minio://chege-models/`.
3. **Data & Storage Tier Scaling:**
   - **Object Storage:** Swap single-node MinIO for distributed multi-node MinIO or managed S3/R2/GCS by updating `S3_ENDPOINT` and credentials — zero application code changes.
   - **Relational DB:** Move MySQL to a managed primary + read-replica topology (`DB_HOST`).
   - **Vector DB:** Enable Qdrant distributed/sharded cluster mode with HNSW memory-mapped (`mmap`) storage for millions of embeddings.

> **Privacy at Scale:** Horizontal scaling never relaxes tenant boundaries — every replica enforces strict `user_id` scoping in MySQL, mandatory `user_id` Qdrant payload filtering, and authenticated MinIO streaming. See [Threat Model & Data Governance](threat-model.md).

---

## 4. Two-Tier Logging & Observability

### Tier 1: Container Stdout/Stderr & Host CLI (`scripts/logs.sh`)
- **Log Rotation**: Hard-capped in `docker-compose.yml` (`json-file`, max `20m` x 5 files per container).
- **Host CLI Diagnostics**:
  ```bash
  bash scripts/logs.sh            # Live tail across all containers
  bash scripts/logs.sh web        # Tail a specific service (web, ml, caddy, minio)
  bash scripts/logs.sh --errors   # Scan for errors and tracebacks
  bash scripts/logs.sh --dump     # Export diagnostic bundle
  ```

### Tier 2: Real-Time Visual Log Inspection (Dozzle)
- Bound to `127.0.0.1:8888` (or `11888` in Slot 1) and proxied over HTTPS at `/logs*` with Caddy `basic_auth`.
- Mounts `/var/run/docker.sock:ro` with split-screen live search and low memory overhead (`128m` cap).
