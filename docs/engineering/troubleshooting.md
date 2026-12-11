# Engineering Troubleshooting Guide

Diagnostic procedures for common compiler, runtime extension, and framework issues encountered during local development of **Chege Photos Platform**.

---

## 1. Missing Required PHP Extensions

When running `web/` bare-metal without Docker, CodeIgniter 4 may fail on missing modules:

```bash
# Ubuntu / Debian install command for required PHP 8.4 extensions:
sudo apt install php8.4-fpm php8.4-intl php8.4-mysqli php8.4-gd php8.4-zip \
  php8.4-exif php8.4-curl php8.4-mbstring php8.4-xml
```

* **Symptoms**: `Call to undefined function intl_is_failure()` or blank pages during boot.
* **Fix**: Ensure all extensions above are enabled in `/etc/php/8.4/fpm/php.ini` and `/etc/php/8.4/cli/php.ini`, then restart `php8.4-fpm`.

---

## 2. Caddy Reverse Proxy & PHP-FPM Routing Issues

If navigating to routes returns `502 Bad Gateway` or `404 Not Found`:

```bash
# Validate Caddyfile syntax
docker compose exec -T caddy caddy validate --config /etc/caddy/Caddyfile

# Inspect Caddy and PHP-FPM logs
docker compose logs --tail=50 caddy web

# Reload Caddy after editing Caddyfile
docker compose exec -T caddy caddy reload --config /etc/caddy/Caddyfile
```

---

## 3. Database Migration State Desynchronization

If `php spark migrate` reports that a migration failed or table already exists:

```bash
# Check current migration batch and history
docker compose exec -T web php spark migrate:status

# To roll back the last batch:
docker compose exec -T web php spark migrate:rollback

# To reset all migrations and re-run (DESTRUCTIVE - wipes dev tables):
docker compose exec -T web php spark migrate:refresh
```

---

## 4. `writable/` Directory Permissions

CodeIgniter requires write access to local logs and temporary cache files inside `web/writable/`:

```bash
chmod -R 775 web/writable/
```
