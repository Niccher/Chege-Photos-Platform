# Deployment Architecture

Production and local multi-app deployment blueprints for **Chege Photos Platform** using Docker Compose, Caddy 2, PHP 8.4.28 FPM, MinIO, and FastAPI ML.

---

## 1. Production / Standalone Deployment (`scripts/deploy.sh`)

Designed for self-hosted Linux servers, homelabs, or private VPS instances (Ubuntu 22.04 / 24.04, Debian 12):

- **Caddy 2 (`chege-photos-caddy`)**: Reverse proxy, local HTTPS (`https://chegephotos.local` via `tls internal`), HTTP/3, and zero-disk streaming (Ports `80` / `443`).
- **WebApp (`chege-photos-web`)**: CodeIgniter 4 on PHP 8.4.28 FPM + OPcache JIT (Internal Port `9000`).
- **ML Microservice (`chege-photos-ml`)**: FastAPI vision, OCR, captioning, and audio transcription service (`127.0.0.1:8000`).
- **MinIO Object Storage (`chege-photos-minio` + `minio-init`)**: Primary S3 storage for `chege-photos`, `chege-models`, and `chege-backups` (`127.0.0.1:9000` / `:9001`).
- **MySQL 8.4 (`chege-photos-mysql`)**: Relational metadata, users, photos, albums, captions, and transcripts (`127.0.0.1:3306`).
- **Redis 7 (`chege-photos-redis`)**: Sessions, cache, and async ML scan queue (`127.0.0.1:6379`).
- **Qdrant (`chege-photos-qdrant`)**: 768-d SigLIP + 512-d ArcFace HNSW vector engine (`127.0.0.1:6333` / `:6334`).
- **Dozzle (`chege-photos-dozzle`)**: Real-time read-only container log console (`127.0.0.1:8888`, exposed at `/logs*` behind Caddy basic auth).

One-click deployment (auto-detects NVIDIA GPU and applies `docker-compose.gpu.yml` when available):
```bash
cp .env.example .env
# Set strong passwords and ML_API_KEY
bash scripts/deploy.sh
```

Fast restart without rebuilding images:
```bash
bash scripts/deploy.sh --fast
```

---

## 2. Local Multi-App Development (`scripts/deploy-local.sh`)

When running multiple Docker stacks side-by-side on a single developer workstation, use deterministic slot ports (`1<SLOT>xxx`, default Slot 1 = `11xxx`) via `.env.local` and `docker-compose.dev.yml`:

```bash
bash scripts/deploy-local.sh            # Slot 1: HTTP :11080, HTTPS :11443, MySQL :11306, ML :11800
bash scripts/deploy-local.sh --fast     # Skip image rebuild
bash scripts/deploy-local.sh --slot 3   # Isolate on Slot 3 (13xxx)
```

Internal container-to-container ports remain unchanged on `chege-photos-net`.

---

## 3. Scaling Path

Although started as a hobby project, the stack is separated into stateless compute and scalable data tiers:
- **Stateless Web & ML**: No host media/model mounts; scale horizontally or move `ml` onto a dedicated GPU host (`ML_URL`).
- **Object Storage**: Swap local MinIO for multi-node MinIO or any S3-compatible object store by changing `S3_ENDPOINT` and credentials.
- **Vector & Relational Tiers**: Qdrant uses HNSW + memory-mapped storage; MySQL and Redis run on dedicated volumes with bounded memory limits.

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
