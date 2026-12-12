# Runbook: Graceful Restart & Container Recovery

Procedures for stopping, updating, restarting, and recovering **Chege Photos Platform** containers without losing user media, MinIO objects, or database records.

---

## 1. Graceful Container Restart

When applying environment variable updates in `.env` or reloading `Caddyfile`:

```bash
# Gracefully stop containers (allows in-flight HTTP requests and MySQL flushes to complete)
docker compose stop

# Restart containers
docker compose start

# Verify health status (use :11080 if running via deploy-local.sh Slot 1)
docker compose ps
curl -I http://localhost/api/v1/health
```

---

## 2. Rebuild Without Volume Loss

When updating PHP/Python dependencies or pulling new git commits, rebuild container images while preserving named Docker volumes (`chege-photos-mysql`, `chege-photos-minio`, `chege-photos-qdrant`, `chege-photos-redis`):

```bash
# Rebuild images without cache
docker compose build --no-cache

# Recreate containers with new image
docker compose up -d

# Check startup logs
docker compose logs -f web caddy
```

> [!CAUTION]
> Never run `docker compose down -v` on production environments! The `-v` flag deletes all attached persistent volumes, destroying MySQL records, Qdrant vectors, and MinIO object storage.

---

## 3. MySQL Deadlock Recovery

If MySQL hangs on startup or reports InnoDB errors after an abrupt power outage:

```bash
# Check MySQL container status
docker compose logs --tail=100 mysql

# If InnoDB recovery is needed, temporarily enable recovery mode in docker-compose.yml:
# command: --innodb-force-recovery=1

# Once database starts, dump tables immediately, revert the setting, and restart:
docker compose exec mysql mysqldump -u root -p db_chege_photos > emergency_dump.sql
```

---

## 4. Emergency Cache Clear & Reload (Safe Reset)

To purge temporary CodeIgniter caches and reload Caddy configuration while keeping media and database intact:

```bash
# Clear CodeIgniter writable caches inside the web container
docker compose exec -T web php spark cache:clear

# Reload Caddy configuration without dropping active connections
docker compose exec -T caddy caddy reload --config /etc/caddy/Caddyfile
```
