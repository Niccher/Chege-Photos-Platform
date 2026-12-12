# Configuration & Dynamic Secret Reference

Complete reference of environment variables, `.env.example` placeholder storage, and automatic credential generation for **Chege Photos Platform**.

---

## 1. How `.env.example` & Dynamic Key Generation Work

- **Template Files (`.env.example` & `.env.local.example`):** Committed to Git solely as configuration schemas containing **safe, non-production placeholder values**. Real passwords and `.env` / `.env.local` files are gitignored and must never be committed.
- **Automatic Provisioning (`scripts/init-env.sh`):** Both `bash scripts/deploy.sh` (production) and `bash scripts/deploy-local.sh` (local Slot 1..50 dev) automatically invoke `scripts/init-env.sh`:
  1. Copies `.env.example` → `.env` (or `.env.local.example` → `.env.local`) with `chmod 600` if missing.
  2. Detects any empty or sample placeholder secret and replaces it with a unique, date-stamped, 96-bit random credential:
     ```text
     chege_<service>_<YYYY_MM_DD>_<24-char-random-hex>
     ```
     *(e.g., `chege_mysql_2026_12_12_9f3a8c1d4b7e2051a6c9e4f2`)*
  3. Generates a 256-bit CodeIgniter `encryption.key` (`hex2bin:<64hex>`) and a bcrypt hash for Caddy `/logs*` basic auth.
  4. Prints newly generated credentials **once** on fresh install and **preserves existing secrets on re-deploys** (unless `--force` is explicitly passed).

---

## 2. Application & Core Settings

| Variable | Default | Description |
| :--- | :--- | :--- |
| `APP_DOMAIN` | `chegephotos.local` | Primary Caddy HTTPS domain (`tls internal` or public Let's Encrypt domain). |
| `CI_ENVIRONMENT` | `production` | Framework mode: `development` (verbose errors) or `production`. |
| `app.baseURL` | `http://localhost/` | Public root URL of the web application (must end with `/`). |
| `app.forceGlobalSecureRequests` | `false` | Redirects all HTTP traffic to HTTPS when `true`. |
| `encryption.key` | *Auto-generated* | 256-bit `hex2bin:` key provisioned by `scripts/init-env.sh`. |

---

## 3. Database & Cache (MySQL 8.4 & Redis 7)

| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_HOST` / `DB_PORT` | `mysql` / `3306` | Internal MySQL hostname and host-published port (`11306` in Slot 1). |
| `DB_NAME` / `DB_USER` | `db_chege_photos` / `root` | Relational database name and user. |
| `DB_ROOT_PASSWORD` | *Auto-generated* | Provisioned dynamically by `scripts/init-env.sh`. |
| `REDIS_HOST` / `REDIS_PORT` | `redis` / `6379` | Redis cache, session store, and async ML queue broker (`11379` in Slot 1). |

---

## 4. Machine Learning & Vector Store (FastAPI + Qdrant)

| Variable | Default | Description |
| :--- | :--- | :--- |
| `ML_URL` | `http://ml:8000` | Internal FastAPI ML endpoint (point to a dedicated GPU host when scaling). |
| `ML_API_KEY` | *Auto-generated* | Shared secret sent via `X-API-KEY` header between `web` and `ml`. |
| `QDRANT_HOST` / `QDRANT_HTTP_PORT` | `qdrant` / `6333` | Qdrant vector DB host and port (`11333` in Slot 1). |
| `SIGLIP_MODEL_NAME` | `google/siglip-base-patch16-224` | 768-d semantic visual search model. |
| `FLORENCE_MODEL_NAME` | `microsoft/Florence-2-base` | Dense captioning and OCR model. |
| `WHISPER_MODEL_NAME` | `large-v3-turbo` | Video speech transcription model (`faster-whisper`). |
| `WHISPER_DEVICE` / `WHISPER_COMPUTE_TYPE` | `cpu` / `int8` | Auto-promoted to `cuda` / `float16` when NVIDIA GPU is detected. |
| `ML_DEVICE` / `ML_IDLE_UNLOAD_SEC` | `cpu` / `300` | PyTorch device and idle model unload timeout (seconds). |

---

## 5. Private Object Storage (MinIO / S3)

| Variable | Default | Description |
| :--- | :--- | :--- |
| `STORAGE_DRIVER` | `minio` | Active storage driver (`minio` / S3-compatible). |
| `S3_ENDPOINT` | `http://minio:9000` | Internal MinIO or external S3/R2 endpoint. |
| `S3_BUCKET` / `S3_MODELS_BUCKET` / `S3_BACKUPS_BUCKET` | `chege-photos` / `chege-models` / `chege-backups` | Private S3 buckets for user media, AI weights, and cold backups. |
| `MINIO_ROOT_USER` / `S3_ACCESS_KEY` | `chege_minio_admin` | MinIO/S3 access key ID. |
| `MINIO_ROOT_PASSWORD` / `S3_SECRET_KEY` | *Auto-generated* | Provisioned dynamically and kept synchronized by `scripts/init-env.sh`. |

---

## 6. Container Scaling Limits & Observability

| Variable | Default | Description |
| :--- | :--- | :--- |
| `WEB_MEM_LIMIT` / `ML_MEM_LIMIT` | `1g` / `6g` | Memory caps for stateless compute containers (raise when scaling vertically). |
| `MYSQL_MEM_LIMIT` / `QDRANT_MEM_LIMIT` / `MINIO_MEM_LIMIT` | `1536m` / `1g` / `512m` | Memory caps for stateful data engines. |
| `DOZZLE_PORT` | `8888` | Host port bound to `127.0.0.1` (`11888` in Slot 1). |
| `CADDY_LOGS_USER` / `CADDY_LOGS_PASSWORD_HASH` | `admin` / *Auto-generated* | Caddy HTTPS `basic_auth` credentials for `/logs*`. |
| `ADMIN_PASSWORD` / `SUPERADMIN_PASSWORD` | *Auto-generated* | Seeded initial admin credentials (printed once on fresh install). |
