#!/usr/bin/env bash
# =============================================================
# deploy-local.sh — Local / Multi-App Dev Deployment Pipeline
#                   for Chege Photos Platform (Monorepo)
#
# Designed to run alongside multiple other local Docker apps
# (~7+ projects) without host port collisions.
#
# Port-Slot Scheme (1<SLOT>xxx — default SLOT=1 -> 11xxx):
#   - HTTP (Web/API/Android) : 11080  (maps to container :80)
#   - HTTPS (Caddy Local TLS): 11443  (maps to container :443)
#   - ML FastAPI Service     : 11800  (maps to container :8000)
#   - MySQL 8.4 Database     : 11306  (maps to container :3306)
#   - Redis 7 Cache/Broker   : 11379  (maps to container :6379)
#   - Qdrant HTTP / gRPC     : 11333 / 11334
#   - MinIO S3 API / Console : 11900 / 11901
#   - Dozzle Log Viewer      : 11888  (maps to container :8080)
#
# Usage:
#   bash scripts/deploy-local.sh                # Default Slot 1 (11xxx)
#   bash scripts/deploy-local.sh --fast         # Skip image rebuild
#   bash scripts/deploy-local.sh --slot 3       # Use Slot 3 (13xxx)
#   bash scripts/deploy-local.sh --slot 1 --fast
#
# Production / Standalone (standard ports 80/443/3306/...):
#   bash scripts/deploy.sh
# =============================================================
set -euo pipefail

export DOCKER_BUILDKIT=1
export COMPOSE_DOCKER_CLI_BUILD=1

GREEN="\033[0;32m"; YELLOW="\033[1;33m"; RED="\033[0;31m"
CYAN="\033[0;36m"; BOLD="\033[1m"; RESET="\033[0m"

DEPLOY_START_TIME=$(date +%s)
ENV_FILE=".env.local"
SLOT=1
FAST_MODE=false

while [[ $# -gt 0 ]]; do
    case "$1" in
        --fast|--no-build)
            FAST_MODE=true
            shift
            ;;
        --slot)
            SLOT="${2:-1}"
            shift 2
            ;;
        --slot=*)
            SLOT="${1#*=}"
            shift
            ;;
        -h|--help)
            sed -n '2,29p' "$0"
            exit 0
            ;;
        *)
            echo -e "${RED}[FAIL]${RESET} Unknown argument: $1"
            echo "Usage: bash scripts/deploy-local.sh [--slot <1-50>] [--fast]"
            exit 1
            ;;
    esac
done

if ! [[ "$SLOT" =~ ^[0-9]+$ ]] || [ "$SLOT" -lt 1 ] || [ "$SLOT" -gt 50 ]; then
    echo -e "${RED}[FAIL]${RESET} --slot must be an integer between 1 and 50 (got: $SLOT)"
    exit 1
fi

log()     { echo -e "${GREEN}[OK]${RESET}   $1"; }
warn()    { echo -e "${YELLOW}[WARN]${RESET} $1"; }
err()     { echo -e "${RED}[FAIL]${RESET} $1"; exit 1; }
section() { echo -e "\n${CYAN}${BOLD}=== $1 ===${RESET}"; }

[ -f "docker-compose.yml" ] || err "Run from the repository root (where docker-compose.yml lives)."

# ── Compute Deterministic Port Block: 1<SLOT>xxx (or <10+SLOT>xxx) ──
# Slot 1 -> 11xxx, Slot 2 -> 12xxx, ..., Slot 7 -> 17xxx, Slot 10 -> 20xxx
PORT_BASE=$(( (10 + SLOT) * 1000 ))
HTTP_PORT=$((PORT_BASE + 80))
WEB_PORT=$HTTP_PORT
HTTPS_PORT=$((PORT_BASE + 443))
ML_PORT=$((PORT_BASE + 800))
DB_PORT=$((PORT_BASE + 306))
REDIS_PORT=$((PORT_BASE + 379))
QDRANT_HTTP_PORT=$((PORT_BASE + 333))
QDRANT_GRPC_PORT=$((PORT_BASE + 334))
MINIO_PORT=$((PORT_BASE + 900))
MINIO_CONSOLE_PORT=$((PORT_BASE + 901))
DOZZLE_PORT=$((PORT_BASE + 888))

# ── 1. Detect Local LAN IP (no external internet lookups) ─────
section "1. Detecting Local Network IP (Slot ${SLOT} -> ${PORT_BASE}..$((PORT_BASE + 999)))"
LAN_IP=$(hostname -I 2>/dev/null | awk '{print $1}' | tr -d '[:space:]' || true)
[ -z "$LAN_IP" ] && LAN_IP="127.0.0.1"
log "Local LAN IP : ${LAN_IP}"
log "Env File     : ${ENV_FILE} (leaves production .env untouched)"

# ── 2. Prepare .env.local ─────────────────────────────────────
section "2. Writing ${ENV_FILE} (Development Mode, Isolated Ports)"
if [ -f ".env.local.example" ]; then
    bash scripts/init-env.sh --env-file "$ENV_FILE" --template .env.local.example
else
    bash scripts/init-env.sh --env-file "$ENV_FILE" --template .env.example
fi

set_env() {
    local K="$1"
    local V
    V=$(echo "$2" | head -n1 | tr -d '\r\n')
    python3 - "$ENV_FILE" "$K" "$V" <<'PYSET'
import sys
from pathlib import Path
p, k, v = Path(sys.argv[1]), sys.argv[2], sys.argv[3]
lines = p.read_text(encoding="utf-8").splitlines() if p.exists() else []
out, done = [], False
for line in lines:
    s = line.strip()
    if not s.startswith("#") and s.startswith(f"{k}="):
        if not done:
            out.append(f"{k}={v}")
            done = True
    else:
        out.append(line)
if not done:
    out.append(f"{k}={v}")
p.write_text("\n".join(out) + "\n", encoding="utf-8")
PYSET
}

get_env() {
    local K="$1" DEFAULT="$2"
    local VAL
    VAL=$(grep -E "^${K}\s*=" "$ENV_FILE" 2>/dev/null | head -n1 | cut -d'=' -f2- | tr -d '[:space:]' || true)
    echo "${VAL:-$DEFAULT}"
}

set_env "WEB_PORT" "$WEB_PORT"
set_env "HTTP_PORT" "$HTTP_PORT"
set_env "HTTPS_PORT" "$HTTPS_PORT"
set_env "ML_PORT" "$ML_PORT"
set_env "DB_PORT" "$DB_PORT"
set_env "REDIS_PORT" "$REDIS_PORT"
set_env "QDRANT_HTTP_PORT" "$QDRANT_HTTP_PORT"
set_env "QDRANT_GRPC_PORT" "$QDRANT_GRPC_PORT"
set_env "MINIO_PORT" "$MINIO_PORT"
set_env "MINIO_CONSOLE_PORT" "$MINIO_CONSOLE_PORT"
set_env "DOZZLE_PORT" "$DOZZLE_PORT"
set_env "CI_ENVIRONMENT" "development"
set_env "app.baseURL" "http://localhost:${HTTP_PORT}/"

MINIO_ROOT_USER=$(get_env "MINIO_ROOT_USER" "chege_minio_admin")
MINIO_ROOT_PASSWORD=$(get_env "MINIO_ROOT_PASSWORD" "")
S3_BUCKET=$(get_env "S3_BUCKET" "chege-photos")

log "HTTP / Android API : :${HTTP_PORT}  |  HTTPS (Caddy) : :${HTTPS_PORT}"
log "ML FastAPI         : :${ML_PORT}  |  Dozzle Logs   : :${DOZZLE_PORT}"
log "MySQL / Redis      : :${DB_PORT} / :${REDIS_PORT}"
log "Qdrant             : :${QDRANT_HTTP_PORT} / :${QDRANT_GRPC_PORT}"
log "MinIO API/Console  : :${MINIO_PORT} / :${MINIO_CONSOLE_PORT}"

# ── 3. GPU Auto-Detection & Compose Wrapper ───────────────────
section "3. Hardware Probe & Compose Configuration"
COMPOSE_FILES=(-f docker-compose.yml -f docker-compose.dev.yml)
WHISPER_DEVICE="cpu"
WHISPER_COMPUTE_TYPE="int8"
ML_DEVICE="cpu"
TORCH_INDEX_URL="https://download.pytorch.org/whl/cpu"

if command -v nvidia-smi >/dev/null 2>&1 && nvidia-smi >/dev/null 2>&1; then
    if docker info 2>/dev/null | grep -qi "nvidia"; then
        WHISPER_DEVICE="cuda"
        WHISPER_COMPUTE_TYPE="float16"
        ML_DEVICE="cuda"
        TORCH_INDEX_URL="https://download.pytorch.org/whl/cu124"
        [ -f "docker-compose.gpu.yml" ] && COMPOSE_FILES+=(-f docker-compose.gpu.yml)
        log "NVIDIA GPU detected -> GPU mode (cuda / float16)"
    fi
else
    log "CPU mode active (int8)"
fi
export WHISPER_DEVICE WHISPER_COMPUTE_TYPE ML_DEVICE TORCH_INDEX_URL

dc() {
    docker compose --env-file "$ENV_FILE" "${COMPOSE_FILES[@]}" "$@"
}

# ── 4. Stop Previous Chege Photos Containers & Check Port Free ─
section "4. Stopping Previous Containers & Checking Port Conflicts"
dc down --remove-orphans 2>&1 | tail -3 || true

if command -v ss >/dev/null 2>&1; then
    COLLISIONS=()
    for P in "$HTTP_PORT" "$HTTPS_PORT" "$ML_PORT" "$DB_PORT" "$REDIS_PORT" "$QDRANT_HTTP_PORT" "$QDRANT_GRPC_PORT" "$MINIO_PORT" "$MINIO_CONSOLE_PORT" "$DOZZLE_PORT"; do
        if ss -tln 2>/dev/null | awk '{print $4}' | grep -qE "(:|\\.)${P}$"; then
            COLLISIONS+=("$P")
        fi
    done
    if [ "${#COLLISIONS[@]}" -gt 0 ]; then
        warn "Host ports already in use: ${COLLISIONS[*]}"
        warn "Try another slot: bash scripts/deploy-local.sh --slot $((SLOT + 1))"
    else
        log "All Slot ${SLOT} ports (${PORT_BASE}..$((PORT_BASE + 999))) are free on host"
    fi
fi

# ── 5. Build & Start Containers ───────────────────────────────
section "5. Starting Local Dev Stack (Slot ${SLOT})"
if $FAST_MODE; then
    log "Fast mode active (skipping image rebuild)..."
else
    dc build web
    dc build --build-arg TORCH_INDEX_URL="${TORCH_INDEX_URL}" ml
fi

dc up -d mysql redis qdrant minio minio-init dozzle

# Wait for MySQL
printf "   Waiting for MySQL"
MYSQL_HEALTHY=false
for i in $(seq 1 30); do
    if [ "$(docker inspect --format='{{.State.Health.Status}}' chege-photos-mysql 2>/dev/null || echo missing)" = "healthy" ]; then
        echo ""
        log "MySQL 8.4 is healthy (host :${DB_PORT})"
        MYSQL_HEALTHY=true
        break
    fi
    printf "."
    sleep 2
done
$MYSQL_HEALTHY || { echo ""; warn "MySQL health check timed out"; }

dc up -d web caddy ml

# ── 6. Migrations & Health Checks ─────────────────────────────
section "6. Migrations & Readiness Verification"
if $MYSQL_HEALTHY; then
    dc exec -T web php spark migrate --all 2>&1 \
        && log "Database migrations applied" \
        || warn "Migrations completed with notices"
    dc exec -T web php spark db:seed SystemDefaultSeeder 2>&1 || true
fi

printf "   Waiting for WebApp (:${HTTP_PORT})"
WEB_READY=false
for i in $(seq 1 30); do
    CODE=$(curl -s -o /dev/null -w "%{http_code}" "http://localhost:${HTTP_PORT}/" 2>/dev/null || echo "000")
    if [[ "$CODE" =~ ^(200|301|302|307|403)$ ]]; then
        echo ""
        log "Caddy + PHP-FPM responding (HTTP ${CODE})"
        WEB_READY=true
        break
    fi
    printf "."
    sleep 2
done
$WEB_READY || { echo ""; warn "WebApp did not respond in time. Check: docker compose --env-file ${ENV_FILE} logs caddy web"; }

# ── 7. Summary ────────────────────────────────────────────────
ELAPSED=$(( $(date +%s) - DEPLOY_START_TIME ))
section "7. Local Dev Stack Ready (${ELAPSED}s)"
dc ps
echo ""
echo -e "  ${BOLD}WebApp (HTTPS)       :${RESET}  https://chegephotos.local:${HTTPS_PORT}"
echo -e "  ${BOLD}WebApp (HTTP)        :${RESET}  http://localhost:${HTTP_PORT}"
echo -e "  ${BOLD}REST API Health      :${RESET}  http://localhost:${HTTP_PORT}/api/v1/health"
echo -e "  ${BOLD}ML Swagger Docs      :${RESET}  http://localhost:${ML_PORT}/docs"
echo -e "  ${BOLD}Qdrant Dashboard     :${RESET}  http://localhost:${QDRANT_HTTP_PORT}/dashboard"
echo -e "  ${BOLD}MinIO S3 / Console   :${RESET}  http://localhost:${MINIO_PORT}  |  http://localhost:${MINIO_CONSOLE_PORT} (${MINIO_ROOT_USER})"
echo -e "  ${BOLD}Dozzle Logs          :${RESET}  http://localhost:${DOZZLE_PORT}"
echo -e "  ${BOLD}MySQL / Redis        :${RESET}  localhost:${DB_PORT}  |  localhost:${REDIS_PORT}"
echo ""
echo -e "${BOLD}Android App Connection (Chege_Photos_App -> Server Settings):${RESET}"
echo -e "  - Android Emulator   : ${GREEN}http://10.0.2.2:${HTTP_PORT}${RESET}"
echo -e "  - Physical Phone LAN : ${GREEN}http://${LAN_IP}:${HTTP_PORT}${RESET}"
echo -e "  - Local HTTPS        : ${GREEN}https://chegephotos.local:${HTTPS_PORT}${RESET}"
echo ""
echo -e "  Stop local stack     : ${CYAN}docker compose --env-file ${ENV_FILE} down${RESET}"
echo ""
