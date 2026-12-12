# Threat Model, Multi-Tenant Isolation & Data Governance

STRIDE security evaluation, network trust boundaries, multi-tenant data governance, and privacy-at-scale controls for **Chege Photos Platform**.

---

## 1. System Security Boundaries

Chege Photos Platform manages private user photos, facial biometrics, encrypted vault items, and authentication credentials. All backing services are bound strictly to `127.0.0.1` on the host and communicate over the isolated Docker network `chege-photos-net`:

```mermaid
flowchart LR
  subgraph Untrusted["Client Network (LAN / Internet)"]
    A["Android Companion App"]
    B["Web Browser"]
  end

  subgraph Edge["Edge Reverse Proxy"]
    C["chege-photos-caddy (:80 / :443)\nLocal HTTPS + /logs* Basic Auth"]
  end

  subgraph Internal["Private Docker Network (chege-photos-net)"]
    W["chege-photos-web (:9000)\nPHP 8.4.28 FPM"]
    M[("chege-photos-mysql (:3306)")]
    R[("chege-photos-redis (:6379)")]
    S[("chege-photos-minio (:9000)\nPrivate S3 Buckets")]
    ML["chege-photos-ml (:8000)\nFastAPI ML"]
    Q[("chege-photos-qdrant (:6333)\nVector DB")]
  end

  A -->|"REST /api/v1/ + Bearer"| C
  B -->|"HTTPS + Session Cookie"| C
  C -->|"php_fastcgi :9000"| W
  W -->|"SQL (user_id scoped)"| M
  W -->|"Sessions & Queue"| R
  W -->|"SigV4 Stream"| S
  W -->|"HTTP + X-API-KEY + user_id"| ML
  ML -->|"SigV4 Pull"| S
  ML -->|"user_id payload filter"| Q
```

---

## 2. STRIDE Threat Analysis

| Threat Category | Target Surface | Specific Threat Scenario | Code & Infrastructure Mitigation |
| :--- | :--- | :--- | :--- |
| **Spoofing** | Mobile Pairing & API Auth | Attacker on local Wi-Fi guesses pairing codes or replays tokens. | 6-digit pairing codes expire in 10 minutes with IP lockout (5 failures → 15 min) logged in `tbl_security_audit`. Bearer tokens are 64-char cryptographic random hex stored hashed in `tbl_personal_access_tokens`. |
| **Tampering** | File Uploads & Path Traversal | Uploading polyglot files or exploiting subpath traversal during media fetch. | Magic-byte MIME verification (`finfo_file`). `MediaFallback.php` decomposes paths via `explode('/', $path)` and sanitizes segments with `basename()`. |
| **Repudiation** | Vault Actions & Bulk Deletions | User or attacker modifies/deletes albums or attempts PIN brute force and denies it. | Auth failures, permission rejections, PIN attempts, and administrative wipes are recorded in `tbl_security_audit` with client IP and user agent. |
| **Information Disclosure** | Multi-Tenant Data, Vectors & Media | Tenant A accesses Tenant B's photos, thumbnails, or face clusters via IDOR, SQL leak, or unscoped vector search. | Every SQL query scopes `user_id = auth()->id()` inside `groupStart()`/`groupEnd()`. ML semantic search, face search, and HDBSCAN clustering enforce mandatory `user_id > 0` Qdrant `MatchValue` filters (HTTP 422 if omitted). MinIO buckets have zero anonymous access; all media streams through authenticated PHP. |
| **Denial of Service** | ML Inference & Large Uploads | Flooding raw video uploads or concurrent ML scans to exhaust host RAM. | Per-container `mem_limit` caps in `docker-compose.yml`, PHP upload limits, and asynchronous Redis queue decoupling (`chege:ml:scan:queue`). |
| **Elevation of Privilege** | Private Locked Vault & Logs | Standard user accesses locked vault items or Dozzle container logs without authorization. | Vault PINs are verified server-side in `Vault::unlock()` with a 15-minute inactivity timeout. Dozzle `/logs*` is protected by Caddy HTTPS + bcrypt `basic_auth`. |

---

## 3. Data Governance & Multi-Tenant Privacy at Scale

Designed for families (~1–20 users) by default and engineered to maintain strict tenant isolation as you scale to hundreds or thousands of users across Docker replicas:

### 1. Defense-in-Depth Tenant Isolation (No Data Mixups)
- **Relational Layer (MySQL):** Every photo, album, person, face encoding, and tag is bound to `user_id`. CodeIgniter 4 queries enclose OR conditions inside `groupStart()` / `groupEnd()` to prevent tenant filter bypass:
  ```php
  $photos = $photoModel->where('user_id', auth()->id())
      ->groupStart()
          ->where('is_favorite', 1)
          ->orWhere('is_archived', 0)
      ->groupEnd()
      ->findAll();
  ```
- **Vector Layer (Qdrant + FastAPI ML):** Every 768-d SigLIP and 512-d ArcFace point carries `"user_id": <int>` in its payload. `/api/v1/search/semantic`, `/api/v1/search/ocr`, `/api/v1/faces/search`, and `/api/v1/faces/cluster` require a positive `user_id` (`gt=0`, returning HTTP 422 if missing) and apply mandatory Qdrant `FieldCondition(key="user_id", match=MatchValue(value=user_id))`. Admin and CLI clustering (`Admin::triggerCluster()`, `php spark ml:cluster`) iterate strictly per `user_id` so faces never merge across tenants.
- **Object Storage Layer (MinIO S3):** All buckets (`chege-photos`, `chege-models`, `chege-backups`) are **private** (`mc anonymous set none`). Clients never receive raw anonymous bucket URLs; every download/thumbnail/video byte-range passes through authenticated PHP (`StorageManager::streamObject()`).

### 2. Secret Hygiene & Credential Lifecycle
- `.env.example` and `.env.local.example` contain only non-production placeholders.
- `scripts/deploy.sh` and `scripts/deploy-local.sh` automatically run `scripts/init-env.sh` to generate unique, per-install 96-bit credentials (`chege_<service>_<YYYY_MM_DD>_<24-char-random-hex>`) and a 256-bit CI4 `encryption.key`, storing `.env` with `chmod 600`.
- Inter-service Web → ML calls authenticate with `X-API-KEY` (rejecting missing/invalid keys with HTTP `403`).

### 3. Privacy When Scaling to Larger Deployments
- **Transport Encryption:** Always serve production traffic over HTTPS (Caddy TLS) and disable cleartext HTTP on untrusted networks.
- **Right to Erasure & Cascade Deletion:** Deleting a photo or user account must purge rows in MySQL, remove corresponding Qdrant vector points (`photo_id` / `user_id`), and delete original + thumbnail objects from `minio://chege-photos/`.
- **Backup Protection:** Cold backups streamed to `minio://chege-backups/` (`php spark backup:minio`) contain multi-tenant metadata and should be encrypted at rest (SSE-S3/KMS or client-side age/GPG encryption) when replicated offsite.
- **PII-Free Observability:** Container logs (`json-file`, capped at 20m × 5) never print raw secrets, vault PINs, or bearer tokens, and Dozzle is restricted behind Caddy HTTPS `basic_auth` or SSH tunneling.
