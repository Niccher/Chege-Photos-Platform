from __future__ import annotations

import numpy as np
from fastapi import Depends, FastAPI
from fastapi.testclient import TestClient


def test_scene_taxonomy_structure_and_counts():
    from app.ml.scene_tagging import SCENE_TAXONOMY, get_taxonomy_summary

    assert len(SCENE_TAXONOMY) == 72

    tags = [item.tag for item in SCENE_TAXONOMY]
    assert len(tags) == len(set(tags)), "Duplicate tags found in SCENE_TAXONOMY"

    counts: dict[str, int] = {}
    for item in SCENE_TAXONOMY:
        assert item.category in {"geography", "pets", "moments", "places"}
        assert len(item.prompts) >= 2
        counts[item.category] = counts.get(item.category, 0) + 1

    assert counts == {"geography": 25, "pets": 12, "moments": 20, "places": 15}
    summary = get_taxonomy_summary()
    assert len(summary) == 72
    assert {"tag": "hills", "category": "geography"} in summary


def test_score_vectors_against_matrix_calibrates_and_caps():
    from app.ml.scene_tagging import SCENE_TAXONOMY, score_vectors_against_matrix

    n_labels = len(SCENE_TAXONOMY)
    dim = 16
    rng = np.random.default_rng(42)

    # Construct unit-norm synthetic label vectors where indices 0 ("hills") and 25 ("dog")
    # align strongly with our test image vector while others are orthogonal/random.
    text_matrix = np.zeros((n_labels, dim), dtype=np.float32)
    for i in range(n_labels):
        v = rng.normal(size=dim).astype(np.float32)
        v[0] = 0.0
        v[1] = 0.0
        text_matrix[i] = v / max(float(np.linalg.norm(v)), 1e-12)

    text_matrix[0] = np.eye(1, dim, 0, dtype=np.float32)[0]   # hills
    text_matrix[25] = np.eye(1, dim, 1, dtype=np.float32)[0]  # dog

    # Image vector aligns strongly with both hills (0.75) and dog (0.66)
    img_vec = np.zeros((1, dim), dtype=np.float32)
    img_vec[0, 0] = 0.75
    img_vec[0, 1] = 0.66

    results = score_vectors_against_matrix(
        img_vec,
        text_matrix=text_matrix,
        logit_scale=10.0,
        logit_bias=-5.0,
        threshold=0.5,
        max_tags=4,
    )
    assert len(results) == 1
    matched = results[0]
    assert [m["tag"] for m in matched] == ["hills", "dog"]
    assert matched[0]["category"] == "geography"
    assert matched[1]["category"] == "pets"
    assert all(m["source"] == "siglip" for m in matched)
    assert float(matched[0]["confidence"]) > float(matched[1]["confidence"])


def test_yolo_pet_category_mapping():
    from app.ml.object_detection import classify_yolo_category

    assert classify_yolo_category("dog") == "pets"
    assert classify_yolo_category("cat") == "pets"
    assert classify_yolo_category("bird") == "pets"
    assert classify_yolo_category("car") == "objects"
    assert classify_yolo_category("laptop") == "objects"


def test_maintenance_scene_taxonomy_endpoint_auth_and_payload():
    from app.api.maintenance import router as maintenance_router
    from app.auth import get_api_key
    from app.config import settings

    app = FastAPI()
    app.include_router(maintenance_router, dependencies=[Depends(get_api_key)])
    client = TestClient(app)

    unauth = client.get("/api/v1/maintenance/scene-taxonomy")
    assert unauth.status_code == 403

    unauth_backfill = client.post("/api/v1/maintenance/backfill-scene-tags")
    assert unauth_backfill.status_code == 403

    resp = client.get(
        "/api/v1/maintenance/scene-taxonomy",
        headers={"X-API-KEY": settings.ml_api_key},
    )
    assert resp.status_code == 200
    body = resp.json()
    assert body["status"] == "success"
    assert body["total_labels"] == 72
    assert body["category_counts"]["geography"] == 25
    assert body["category_counts"]["pets"] == 12
