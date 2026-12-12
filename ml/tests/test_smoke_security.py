from __future__ import annotations

import tempfile
from pathlib import Path

import pytest
from fastapi.testclient import TestClient
from PIL import Image


def _build_lightweight_app():
    """Import FastAPI routers directly without triggering heavy GPU/model lifespan init."""
    from fastapi import Depends, FastAPI
    from app.auth import get_api_key
    from app.main import log_request_lifecycle, root_health
    from app.api.faces import router as faces_router
    from app.api.models import router as models_router
    from app.api.search import router as search_router

    app = FastAPI()
    app.middleware("http")(log_request_lifecycle)
    app.get("/health")(root_health)
    app.include_router(faces_router, dependencies=[Depends(get_api_key)])
    app.include_router(models_router, dependencies=[Depends(get_api_key)])
    app.include_router(search_router, dependencies=[Depends(get_api_key)])
    return app


@pytest.fixture(scope="module")
def client() -> TestClient:
    app = _build_lightweight_app()
    return TestClient(app)


def test_health_and_request_id_echo(client: TestClient):
    resp = client.get("/health", headers={"X-Request-ID": "trace-smoke-001"})
    assert resp.status_code == 200
    assert resp.json()["status"] == "ok"
    assert resp.headers.get("X-Request-ID") == "trace-smoke-001"


def test_protected_routes_reject_missing_or_wrong_api_key(client: TestClient):
    resp_missing = client.get("/api/v1/search/ocr", params={"query": "hello", "user_id": 1})
    assert resp_missing.status_code == 403

    resp_wrong = client.get(
        "/api/v1/search/ocr",
        params={"query": "hello", "user_id": 1},
        headers={"X-API-KEY": "wrong-key"},
    )
    assert resp_wrong.status_code == 403


def test_ocr_search_requires_user_id(client: TestClient):
    from app.config import settings

    resp = client.get(
        "/api/v1/search/ocr",
        params={"query": "invoice"},
        headers={"X-API-KEY": settings.ml_api_key},
    )
    assert resp.status_code == 422


def test_nsfw_detect_blocks_path_traversal(client: TestClient):
    from app.config import settings

    resp = client.post(
        "/api/v1/models/nsfw/detect",
        json={"photo_path": "/etc/passwd"},
        headers={"X-API-KEY": settings.ml_api_key},
    )
    assert resp.status_code == 400


def test_exif_transpose_image_loader():
    from app.ml.image_io import load_rgb_image

    # Create a 40x20 image with EXIF Orientation=6 (Rotate 90 CW -> should become 20x40)
    with tempfile.TemporaryDirectory() as tmpdir:
        img_path = Path(tmpdir) / "rotated.jpg"
        img = Image.new("RGB", (40, 20), color=(255, 0, 0))
        exif = img.getexif()
        exif[274] = 6  # Orientation tag = Rotate 90 CW
        img.save(img_path, format="JPEG", exif=exif)

        loaded = load_rgb_image(img_path)
        assert loaded.mode == "RGB"
        assert loaded.size == (20, 40)


def test_face_cluster_requires_positive_user_id(client: TestClient):
    from app.config import settings

    resp_missing = client.post(
        "/api/v1/faces/cluster",
        headers={"X-API-KEY": settings.ml_api_key},
    )
    assert resp_missing.status_code == 422

    resp_zero = client.post(
        "/api/v1/faces/cluster",
        params={"user_id": 0},
        headers={"X-API-KEY": settings.ml_api_key},
    )
    assert resp_zero.status_code == 422


def test_face_search_requires_positive_user_id(client: TestClient):
    from app.config import settings

    resp_missing = client.post(
        "/api/v1/faces/search",
        files={"file": ("probe.jpg", b"not-an-image", "image/jpeg")},
        headers={"X-API-KEY": settings.ml_api_key},
    )
    assert resp_missing.status_code == 422
