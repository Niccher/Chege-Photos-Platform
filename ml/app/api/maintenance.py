from __future__ import annotations

import logging
from typing import Set
from fastapi import APIRouter, Depends, HTTPException, Query
from sqlalchemy.orm import Session
from sqlalchemy import text

from app.config import settings
from app.database import get_db, get_qdrant, PhotoTag

log = logging.getLogger("ml_chege_photos.maintenance")
router = APIRouter(prefix="/api/v1/maintenance", tags=["maintenance"])


@router.get("/scene-taxonomy")
def get_scene_taxonomy():
    """Returns the active SigLIP zero-shot scene/geography/pets/moments taxonomy."""
    from app.ml.scene_tagging import get_taxonomy_summary

    items = get_taxonomy_summary()
    counts: dict[str, int] = {}
    for item in items:
        cat = item["category"]
        counts[cat] = counts.get(cat, 0) + 1

    return {
        "status": "success",
        "total_labels": len(items),
        "category_counts": counts,
        "threshold": settings.scene_tag_threshold,
        "max_per_photo": settings.scene_tag_max_per_photo,
        "labels": items,
    }


@router.post("/backfill-scene-tags")
def backfill_scene_tags(
    dry_run: bool = Query(False, description="If True, score embeddings without writing to MySQL"),
    user_id: int | None = Query(None, gt=0, description="Optional user_id filter"),
    threshold: float | None = Query(None, ge=0.01, le=0.99, description="Optional SigLIP probability threshold"),
    max_tags: int | None = Query(None, ge=1, le=20, description="Optional max scene tags per photo"),
    db: Session = Depends(get_db),
):
    """
    Backfills SigLIP zero-shot scene/geography/pets/moments tags directly from existing
    768-d vectors stored in Qdrant `photo_embeddings` — zero MinIO image downloads.
    """
    from qdrant_client.models import FieldCondition, Filter, MatchValue
    from app.ml.scene_tagging import classify_embeddings_batch

    qdrant = get_qdrant()
    _db_schema = settings.effective_db_name

    # Fetch active non-deleted photo IDs from MySQL
    try:
        if user_id is not None:
            rows = db.execute(
                text(f"SELECT id FROM `{_db_schema}`.tbl_photos WHERE deleted_at IS NULL AND user_id = :uid"),
                {"uid": user_id},
            ).fetchall()
        else:
            rows = db.execute(
                text(f"SELECT id FROM `{_db_schema}`.tbl_photos WHERE deleted_at IS NULL")
            ).fetchall()
        active_photo_ids: Set[int] = {int(r[0]) for r in rows}
    except Exception as exc:
        log.error("Failed to fetch active photos for scene tag backfill: %s", exc)
        raise HTTPException(500, f"Failed to query MySQL active photos: {exc}")

    scroll_filter = None
    if user_id is not None:
        scroll_filter = Filter(must=[FieldCondition(key="user_id", match=MatchValue(value=user_id))])

    seen_photo_ids: Set[int] = set()
    photos_scored = 0
    photos_tagged = 0
    tags_written = 0
    skipped_audio = 0
    category_totals: dict[str, int] = {}
    offset = None

    try:
        while True:
            records, next_offset = qdrant.scroll(
                collection_name=settings.qdrant_photo_collection,
                scroll_filter=scroll_filter,
                limit=250,
                offset=offset,
                with_payload=True,
                with_vectors=True,
            )
            if not records:
                break

            batch_pids: list[int] = []
            batch_vecs: list[list[float]] = []

            for point in records:
                payload = point.payload or {}
                if payload.get("modality") == "audio_transcript":
                    skipped_audio += 1
                    continue
                raw_pid = payload.get("photo_id")
                if raw_pid is None:
                    continue
                pid = int(raw_pid)
                if pid not in active_photo_ids or pid in seen_photo_ids:
                    continue
                vec = point.vector
                if not isinstance(vec, list) or len(vec) != settings.siglip_vector_size:
                    continue
                seen_photo_ids.add(pid)
                batch_pids.append(pid)
                batch_vecs.append(vec)

            if batch_pids:
                scored_batch = classify_embeddings_batch(
                    batch_vecs,
                    threshold=threshold,
                    max_tags=max_tags,
                )
                photos_scored += len(batch_pids)

                if not dry_run:
                    db.query(PhotoTag).filter(
                        PhotoTag.photo_id.in_(batch_pids),
                        PhotoTag.source == "siglip",
                    ).delete(synchronize_session=False)

                for pid, tags in zip(batch_pids, scored_batch):
                    if tags:
                        photos_tagged += 1
                    for t in tags:
                        cat = str(t["category"])
                        category_totals[cat] = category_totals.get(cat, 0) + 1
                        tags_written += 1
                        if not dry_run:
                            db.add(
                                PhotoTag(
                                    photo_id=pid,
                                    tag=str(t["tag"]),
                                    category=cat,
                                    source="siglip",
                                    confidence=float(t["confidence"]),
                                )
                            )

                if not dry_run:
                    db.commit()

            if next_offset is None:
                break
            offset = next_offset
    except HTTPException:
        raise
    except Exception as exc:
        db.rollback()
        log.error("Scene tag backfill failed: %s", exc, exc_info=True)
        raise HTTPException(500, f"Scene tag backfill failed: {exc}")

    return {
        "status": "success",
        "dry_run": dry_run,
        "photos_scored": photos_scored,
        "photos_tagged": photos_tagged,
        "tags_written": tags_written,
        "skipped_audio_vectors": skipped_audio,
        "category_totals": category_totals,
    }


@router.post("/reconcile-vectors")
def reconcile_vectors(
    dry_run: bool = Query(False, description="If True, only audit without deleting orphaned vectors"),
    db: Session = Depends(get_db),
):
    """Audits and purges orphaned Qdrant points whose source photos in MySQL are either
    permanently deleted or soft-deleted (deleted_at IS NOT NULL).
    """
    qdrant = get_qdrant()
    _db_schema = settings.effective_db_name

    # 1. Fetch all active photo IDs from MySQL into a fast lookup set
    try:
        active_rows = db.execute(
            text(f"SELECT id FROM `{_db_schema}`.tbl_photos WHERE deleted_at IS NULL")
        ).fetchall()
        active_photo_ids: Set[int] = {int(r[0]) for r in active_rows}
    except Exception as exc:
        log.error("Failed to fetch active photos from MySQL: %s", exc)
        raise HTTPException(500, f"Failed to query MySQL active photos: {exc}")

    # ── Reconcile CLIP photo embeddings ─────────────────────────────
    photo_col = settings.qdrant_photo_collection
    total_photo_vecs = 0
    orphan_photo_point_ids = []
    offset = None

    try:
        while True:
            records, next_offset = qdrant.scroll(
                collection_name=photo_col,
                limit=250,
                offset=offset,
                with_payload=True,
                with_vectors=False,
            )
            for p in records:
                total_photo_vecs += 1
                payload = p.payload or {}
                pid = payload.get("photo_id")
                if pid is None or int(pid) not in active_photo_ids:
                    orphan_photo_point_ids.append(p.id)
            if next_offset is None:
                break
            offset = next_offset
    except Exception as exc:
        log.warning("Could not scroll photo_embeddings collection: %s", exc)

    deleted_photo_orphans = 0
    if not dry_run and orphan_photo_point_ids:
        for chunk in [orphan_photo_point_ids[i:i + 100] for i in range(0, len(orphan_photo_point_ids), 100)]:
            try:
                qdrant.delete(
                    collection_name=photo_col,
                    points_selector=chunk,
                )
                deleted_photo_orphans += len(chunk)
            except Exception as exc:
                log.error("Failed to delete chunk of photo orphan vectors: %s", exc)

    # ── Reconcile Face embeddings ──────────────────────────────────
    face_col = settings.qdrant_collection
    total_face_vecs = 0
    orphan_face_point_ids = []
    offset = None

    try:
        while True:
            records, next_offset = qdrant.scroll(
                collection_name=face_col,
                limit=250,
                offset=offset,
                with_payload=True,
                with_vectors=False,
            )
            for p in records:
                total_face_vecs += 1
                payload = p.payload or {}
                pid = payload.get("photo_id")
                if pid is None or int(pid) not in active_photo_ids:
                    orphan_face_point_ids.append(p.id)
            if next_offset is None:
                break
            offset = next_offset
    except Exception as exc:
        log.warning("Could not scroll face_embeddings collection: %s", exc)

    deleted_face_orphans = 0
    if not dry_run and orphan_face_point_ids:
        for chunk in [orphan_face_point_ids[i:i + 100] for i in range(0, len(orphan_face_point_ids), 100)]:
            try:
                qdrant.delete(
                    collection_name=face_col,
                    points_selector=chunk,
                )
                deleted_face_orphans += len(chunk)
            except Exception as exc:
                log.error("Failed to delete chunk of face orphan vectors: %s", exc)

    # ── Reconcile Person Centroids ─────────────────────────────────
    centroid_col = settings.qdrant_collection + "_centroids"
    total_centroids = 0
    orphan_centroid_point_ids = []
    offset = None

    try:
        active_person_rows = db.execute(
            text(f"SELECT DISTINCT person_id FROM `{_db_schema}`.tbl_face_encodings WHERE person_id IS NOT NULL")
        ).fetchall()
        active_person_ids = {int(r[0]) for r in active_person_rows}
    except Exception:
        active_person_ids = set()

    try:
        while True:
            records, next_offset = qdrant.scroll(
                collection_name=centroid_col,
                limit=250,
                offset=offset,
                with_payload=True,
                with_vectors=False,
            )
            for p in records:
                total_centroids += 1
                payload = p.payload or {}
                person_id = payload.get("person_id")
                if person_id is None or int(person_id) not in active_person_ids:
                    orphan_centroid_point_ids.append(p.id)
            if next_offset is None:
                break
            offset = next_offset
    except Exception:
        pass

    deleted_centroid_orphans = 0
    if not dry_run and orphan_centroid_point_ids:
        for chunk in [orphan_centroid_point_ids[i:i + 100] for i in range(0, len(orphan_centroid_point_ids), 100)]:
            try:
                qdrant.delete(
                    collection_name=centroid_col,
                    points_selector=chunk,
                )
                deleted_centroid_orphans += len(chunk)
            except Exception:
                pass

    return {
        "status": "success",
        "dry_run": dry_run,
        "photo_embeddings": {
            "total_scanned": total_photo_vecs,
            "orphans_found": len(orphan_photo_point_ids),
            "orphans_deleted": deleted_photo_orphans,
        },
        "face_embeddings": {
            "total_scanned": total_face_vecs,
            "orphans_found": len(orphan_face_point_ids),
            "orphans_deleted": deleted_face_orphans,
        },
        "centroids": {
            "total_scanned": total_centroids,
            "orphans_found": len(orphan_centroid_point_ids),
            "orphans_deleted": deleted_centroid_orphans,
        },
    }
