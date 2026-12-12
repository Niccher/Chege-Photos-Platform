#!/usr/bin/env bash
# ==============================================================================
# Chege Photos Platform — Standardized Per-Install Credential Initializer
#
# Usage:
#   bash scripts/init-env.sh [--env-file .env] [--template .env.example] [--force]
#
# Behaviour:
#   - Creates --env-file from --template if missing (chmod 600).
#   - For each secret key, generates a unique, high-entropy credential in the
#     format:  chege_<service>_<YYYY_MM_DD>_<24-char-random-hex>
#     ONLY when the key is missing, empty, or still equals a sample placeholder.
#   - Safe on re-deploys: never overwrites already-provisioned secrets unless
#     --force is explicitly supplied (protects initialized MySQL/MinIO volumes).
#   - Prints newly generated credentials ONCE on fresh install.
# ==============================================================================
set -euo pipefail

ENV_FILE=".env"
TEMPLATE_FILE=".env.example"
FORCE=0

while [[ $# -gt 0 ]]; do
    case "$1" in
        --env-file)
            ENV_FILE="${2:?--env-file requires a path}"
            shift 2
            ;;
        --template)
            TEMPLATE_FILE="${2:?--template requires a path}"
            shift 2
            ;;
        --force)
            FORCE=1
            shift
            ;;
        -h|--help)
            sed -n '2,18p' "$0"
            exit 0
            ;;
        *)
            echo "Unknown option: $1" >&2
            exit 1
            ;;
    esac
done

if [ ! -f "$ENV_FILE" ]; then
    if [ -f "$TEMPLATE_FILE" ]; then
        cp "$TEMPLATE_FILE" "$ENV_FILE"
        chmod 600 "$ENV_FILE"
        echo "[init-env] Created ${ENV_FILE} from ${TEMPLATE_FILE} (mode 600)."
    else
        echo "[init-env] ERROR: ${ENV_FILE} does not exist and template ${TEMPLATE_FILE} was not found." >&2
        exit 1
    fi
else
    chmod 600 "$ENV_FILE" 2>/dev/null || true
fi

python3 - "$ENV_FILE" "$FORCE" <<'PYEOF'
import datetime
import os
import secrets
import shutil
import subprocess
import sys
from pathlib import Path

env_path = Path(sys.argv[1])
force = sys.argv[2] == "1"
today = datetime.date.today().strftime("%Y_%m_%d")

PLACEHOLDERS = {
    "",
    "root_password",
    "chege_db_pass_2026_dec",
    "my_super_secret_shared_token_key_123!",
    "chege_ml_key_2026_dec",
    "minio_password123",
    "minio_password_2026_dec",
    "admin_password",
    "Admin@2024!",
    "Admin_2026_Dec!",
    "SuperAdmin@2024!",
    "SuperAdmin_2026_Dec!",
    "$2a$12$jlYmW3escTXeiFwhAQUkS.L68vcpiWYSuijlWrUqXMghLT6xMgUl6",
    "'$2a$12$jlYmW3escTXeiFwhAQUkS.L68vcpiWYSuijlWrUqXMghLT6xMgUl6'",
}


def gen_secret(service: str) -> str:
    return f"chege_{service}_{today}_{secrets.token_hex(12)}"


def hash_bcrypt_for_caddy(plaintext: str) -> str:
    # 1. Prefer PHP password_hash (fast, zero Docker pull required)
    if shutil.which("php"):
        res = subprocess.run(
            ["php", "-r", "echo password_hash($argv[1], PASSWORD_BCRYPT, ['cost' => 12]);", plaintext],
            capture_output=True,
            text=True,
            check=False,
        )
        if res.returncode == 0 and res.stdout.strip().startswith("$2"):
            h = res.stdout.strip()
            # Caddy/Go bcrypt accepts $2a$ universally
            if h.startswith("$2y$"):
                h = "$2a$" + h[4:]
            return h

    # 2. Fallback to Python bcrypt module if installed
    try:
        import bcrypt  # type: ignore

        return bcrypt.hashpw(plaintext.encode("utf-8"), bcrypt.gensalt(rounds=12)).decode("utf-8")
    except Exception:
        pass

    # 3. Fallback to Caddy container if Docker is available
    if shutil.which("docker"):
        res = subprocess.run(
            ["docker", "run", "--rm", "caddy:2-alpine", "caddy", "hash-password", "--plaintext", plaintext],
            capture_output=True,
            text=True,
            check=False,
        )
        if res.returncode == 0 and res.stdout.strip().startswith("$2"):
            return res.stdout.strip()

    raise RuntimeError("Could not generate bcrypt hash (neither php, python bcrypt, nor docker caddy available).")


raw_lines = env_path.read_text(encoding="utf-8").splitlines()


def read_key(lines: list[str], key: str) -> str | None:
    prefix = f"{key}="
    for line in lines:
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if stripped.startswith(prefix):
            return stripped[len(prefix) :].strip()
    return None


def set_key(lines: list[str], key: str, value: str) -> list[str]:
    prefix = f"{key}="
    updated = False
    out: list[str] = []
    for line in lines:
        stripped = line.strip()
        if not stripped.startswith("#") and stripped.startswith(prefix):
            if not updated:
                out.append(f"{key}={value}")
                updated = True
        else:
            out.append(line)
    if not updated:
        out.append(f"{key}={value}")
    return out


def needs_generation(val: str | None) -> bool:
    if force or val is None:
        return True
    cleaned = val.strip().strip("'").strip('"')
    return cleaned in PLACEHOLDERS or val.strip() in PLACEHOLDERS


generated_summary: list[tuple[str, str]] = []

# 1. Standard per-service secrets
secret_specs = [
    ("DB_ROOT_PASSWORD", "mysql"),
    ("ML_API_KEY", "mlkey"),
    ("MINIO_ROOT_PASSWORD", "minio"),
    ("ADMIN_PASSWORD", "admin"),
    ("SUPERADMIN_PASSWORD", "superadmin"),
]

minio_pass_generated: str | None = None
for key, svc in secret_specs:
    current = read_key(raw_lines, key)
    if needs_generation(current):
        new_val = gen_secret(svc)
        raw_lines = set_key(raw_lines, key, new_val)
        generated_summary.append((key, new_val))
        if key == "MINIO_ROOT_PASSWORD":
            minio_pass_generated = new_val

# 2. Keep S3_SECRET_KEY aligned with MINIO_ROOT_PASSWORD when STORAGE_DRIVER=minio and S3_SECRET_KEY is placeholder
storage_driver = (read_key(raw_lines, "STORAGE_DRIVER") or "minio").strip().strip("'").strip('"')
s3_secret_current = read_key(raw_lines, "S3_SECRET_KEY")
if storage_driver == "minio" and (needs_generation(s3_secret_current) or minio_pass_generated is not None):
    minio_pass_final = read_key(raw_lines, "MINIO_ROOT_PASSWORD") or ""
    if minio_pass_final:
        raw_lines = set_key(raw_lines, "S3_SECRET_KEY", minio_pass_final)

# 3. CodeIgniter 4 256-bit encryption.key
enc_current = read_key(raw_lines, "encryption.key")
if force or enc_current is None or enc_current.strip() == "":
    enc_val = f"hex2bin:{secrets.token_hex(32)}"
    raw_lines = set_key(raw_lines, "encryption.key", enc_val)
    generated_summary.append(("encryption.key", "<generated 256-bit hex2bin key>"))

# 4. Caddy HTTPS /logs* basic_auth bcrypt hash
logs_hash_current = read_key(raw_lines, "CADDY_LOGS_PASSWORD_HASH")
if needs_generation(logs_hash_current):
    logs_plain = gen_secret("logs")
    logs_hash = hash_bcrypt_for_caddy(logs_plain)
    raw_lines = set_key(raw_lines, "CADDY_LOGS_PASSWORD_HASH", f"'{logs_hash}'")
    logs_user = read_key(raw_lines, "CADDY_LOGS_USER") or "admin"
    generated_summary.append((f"CADDY_LOGS ({logs_user} @ /logs)", logs_plain))

if generated_summary:
    env_path.write_text("\n".join(raw_lines) + "\n", encoding="utf-8")
    os.chmod(env_path, 0o600)
    print(f"[init-env] Provisioned {len(generated_summary)} unique credential(s) in {env_path}:")
    for k, v in generated_summary:
        print(f"  - {k}: {v}")
    print("[init-env] Save these credentials in your password manager (they will not be printed on re-deploys).")
else:
    print(f"[init-env] {env_path} already has provisioned credentials — preserving existing secrets.")
PYEOF
