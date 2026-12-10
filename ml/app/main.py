from __future__ import annotations

import contextvars
import json
import logging
import re
import time
import uuid
from contextlib import asynccontextmanager
from datetime import datetime, timezone

from fastapi import FastAPI
from starlette.requests import Request
from starlette.responses import Response

from app.config import settings
from app.database import ensure_qdrant_collection, init_db, get_db
from sqlalchemy import text
import asyncio

from app.api.health import router as health_router
from app.api.faces import router as faces_router
from app.api.scan import router as scan_router
from app.api.clusters import router as clusters_router
from app.api.search import router as search_router
from app.api.models import router as models_router
from app.api.metrics import router as metrics_router
from app.api.config import router as config_router
from app.api.maintenance import router as maintenance_router
from app.ml.loader import load_models, get_model_status
from app.ml.semantic_search import load_clip_model
from app.ml import clustering as ml_clustering
from app.services.scan import cleanup_stale_scans
import app.models.db  # noqa: F401 — register models on Base before init_db()

request_id_ctx: contextvars.ContextVar[str] = contextvars.ContextVar("request_id", default="-")
_REQ_ID_RE = re.compile(r"^[A-Za-z0-9_-]{4,64}$")


class _RequestIdFilter(logging.Filter):
    def filter(self, record: logging.LogRecord) -> bool:
        record.request_id = request_id_ctx.get("-")
        return True


class _JsonLogFormatter(logging.Formatter):
    def format(self, record: logging.LogRecord) -> str:
        payload = {
            "ts": datetime.fromtimestamp(record.created, tz=timezone.utc).isoformat(),
            "level": record.levelname,
            "logger": record.name,
            "req": getattr(record, "request_id", "-"),
            "msg": record.getMessage(),
        }
        if record.exc_info:
            payload["exc"] = self.formatException(record.exc_info)
        return json.dumps(payload, ensure_ascii=False)


def _configure_logging() -> None:
    root_logger = logging.getLogger()
    level = getattr(logging, settings.log_level.upper(), logging.INFO)
    root_logger.setLevel(level)

    handler = logging.StreamHandler()
    handler.addFilter(_RequestIdFilter())
    if settings.log_format.lower() == "json":
        handler.setFormatter(_JsonLogFormatter())
    else:
        handler.setFormatter(
            logging.Formatter("%(asctime)s  %(levelname)-8s  [req=%(request_id)s]  %(name)s  %(message)s")
        )

    root_logger.handlers.clear()
    root_logger.addHandler(handler)


_configure_logging()
log = logging.getLogger("ml_chege_photos")


@asynccontextmanager
async def lifespan(app: FastAPI):
    log.info("Starting ML Chege Photos service ...")

    if not settings.ml_api_key:
        raise RuntimeError("ML_API_KEY must be set in the environment before starting the ML service.")

    app.state.models_loaded = False
    app.state.qdrant_ready = False
    app.state.db_ready = False

    # ── Background initialization (prevents blocking Uvicorn port binding) ──
    async def init_services_background():
        # ── DB tables ───────────────────────────────────────────
        try:
            await asyncio.to_thread(init_db)
            log.info("Database tables ensured")
            app.state.db_ready = True
        except Exception as exc:
            log.warning("Could not init DB tables: %s", exc)

        # ── Qdrant collections ──────────────────────────────────
        try:
            await asyncio.to_thread(ensure_qdrant_collection)
            await asyncio.to_thread(ml_clustering.ensure_collections)
            log.info("Qdrant collections ready (main + centroids)")
            app.state.qdrant_ready = True
        except Exception as exc:
            log.warning("Qdrant not available on startup: %s", exc)

        # ── Models ──────────────────────────────────────────────
        try:
            await asyncio.to_thread(load_models)
            app.state.models_loaded = get_model_status()
            log.info("Face analysis models loaded: %s", app.state.models_loaded)
        except Exception as exc:
            log.warning("Models not loaded on startup: %s", exc)

        # ── NSFW Detector ───────────────────────────────────────
        try:
            from app.ml.nsfw import get_detector
            await asyncio.to_thread(get_detector, settings.nsfw_model_name)
            log.info("NSFW detector preloaded (%s)", settings.nsfw_model_name)
        except Exception as exc:
            log.warning("NSFW detector not preloaded on startup: %s", exc)

    asyncio.create_task(init_services_background())


    # ── Stale cleanup task ───────────────────────────────────────
    async def stale_cleanup_loop():
        while True:
            await asyncio.sleep(60)
            try:
                cleanup_stale_scans(max_age_sec=settings.scan_stale_timeout_sec)
            except Exception as exc:
                log.warning("Stale cleanup error: %s", exc)

    task = asyncio.create_task(stale_cleanup_loop())

    from app.ml.queue import ml_job_queue
    await ml_job_queue.start()

    yield

    await ml_job_queue.stop()
    task.cancel()
    log.info("Shutting down ML Chege Photos service ...")


from fastapi import Depends
from app.auth import get_api_key

app = FastAPI(
    title="ML Chege Photos",
    description="Face detection, embedding, clustering, and attribute classification service.",
    version="0.2.0",
    lifespan=lifespan,
    docs_url="/docs" if settings.ml_enable_docs else None,
    redoc_url="/redoc" if settings.ml_enable_docs else None,
    openapi_url="/openapi.json" if settings.ml_enable_docs else None,
)


@app.middleware("http")
async def log_request_lifecycle(request: Request, call_next):
    start_time = time.perf_counter()
    method = request.method
    path = request.url.path
    client_ip = request.client.host if request.client else "unknown"
    is_probe = path in ("/health", "/", "/metrics")

    incoming_req_id = (request.headers.get("X-Request-ID") or "").strip()
    req_id = incoming_req_id if _REQ_ID_RE.match(incoming_req_id) else uuid.uuid4().hex[:16]
    token = request_id_ctx.set(req_id)

    try:
        response: Response = await call_next(request)
        response.headers["X-Request-ID"] = req_id
        duration_ms = (time.perf_counter() - start_time) * 1000

        # Suppress repetitive healthy probes to avoid log bloat, but log if slow (>250ms)
        if not is_probe or duration_ms > 250:
            status_code = response.status_code
            if status_code >= 500:
                log.error("%s %s -> %s (%.2fms) [%s]", method, path, status_code, duration_ms, client_ip)
            elif status_code >= 400:
                log.warning("%s %s -> %s (%.2fms) [%s]", method, path, status_code, duration_ms, client_ip)
            else:
                log.info("%s %s -> %s (%.2fms) [%s]", method, path, status_code, duration_ms, client_ip)

        return response
    except Exception as exc:
        duration_ms = (time.perf_counter() - start_time) * 1000
        log.exception(
            "Unhandled Exception on %s %s after %.2fms [%s]: %s",
            method, path, duration_ms, client_ip, exc
        )
        raise
    finally:
        request_id_ctx.reset(token)

@app.get("/health", tags=["health"])
def root_health():
    return {"status": "ok", "service": "ML Chege Photos"}


@app.get("/", tags=["health"])
def root_index():
    return {"status": "ok", "service": "ML Chege Photos", "version": "0.2.0"}


app.include_router(health_router)
app.include_router(metrics_router)
app.include_router(faces_router, dependencies=[Depends(get_api_key)])
app.include_router(scan_router, dependencies=[Depends(get_api_key)])
app.include_router(clusters_router, dependencies=[Depends(get_api_key)])
app.include_router(search_router, dependencies=[Depends(get_api_key)])
app.include_router(models_router, dependencies=[Depends(get_api_key)])
app.include_router(config_router, dependencies=[Depends(get_api_key)])
app.include_router(maintenance_router, dependencies=[Depends(get_api_key)])
