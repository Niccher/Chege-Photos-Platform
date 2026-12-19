from __future__ import annotations

import uuid
import logging
from datetime import datetime, timezone
from typing import Optional
from threading import Lock
from pathlib import Path

import cv2
import numpy as np
from sqlalchemy.orm import Session
from sqlalchemy import text
from qdrant_client.models import PointStruct

from app.config import settings
from app.database import get_db, get_qdrant, FaceEncoding, Person
from app.models.db import PhotoScan, ScanJob, FaceCluster
from app.ml.loader import get_face_analysis, get_model_status
from app.ml.attributes import extract_attributes
from app.ml import clustering as ml_clustering

log = logging.getLogger("ml_chege_photos.scan")

UPLOADS_DIR = Path("/app/uploads")

_scan_lock = Lock()


def _require_models():
    if not get_model_status():
        raise RuntimeError("Models not loaded")
    return get_face_analysis()


def _read_photo(photo_path: str) -> np.ndarray:
    path_obj = Path(photo_path)
    if not path_obj.exists() or path_obj.stat().st_size == 0:
        raise ValueError(f"Photo file not found or empty at {photo_path}")

    img = cv2.imread(str(photo_path))
    if img is not None:
        return img

    # Fallback via PIL for formats not natively supported by OpenCV (e.g. HEIC, CMYK, etc.)
    try:
        from PIL import Image
        try:
            import pillow_heif
            pillow_heif.register_heif_opener()
        except ImportError:
            pass

        with Image.open(photo_path) as pil_img:
            rgb_img = pil_img.convert("RGB")
            return cv2.cvtColor(np.array(rgb_img), cv2.COLOR_RGB2BGR)
    except Exception as pil_err:
        raise ValueError(f"Could not decode image file at {photo_path}: {pil_err}")


def process_single_photo(photo_id: int, db: Session) -> dict:
    from app.ml.manifest import ensure_all_models_ready
    ensure_all_models_ready()
    model = _require_models()

    from app.config import settings as _cfg
    _db_schema = _cfg.effective_db_name
    user_id = None
    try:
        photo = db.execute(
            text(f"SELECT id, path, ignore_faces, user_id FROM `{_db_schema}`.tbl_photos WHERE id = :pid"),
            {"pid": photo_id},
        ).fetchone()
        ignore_faces = bool(photo.ignore_faces) if hasattr(photo, "ignore_faces") else bool(photo[2])
        raw_uid = photo.user_id if hasattr(photo, "user_id") else (photo[3] if len(photo) > 3 else None)
        user_id = int(raw_uid) if raw_uid is not None else None
    except Exception:
        try:
            photo = db.execute(
                text(f"SELECT id, path, user_id FROM `{_db_schema}`.tbl_photos WHERE id = :pid"),
                {"pid": photo_id},
            ).fetchone()
            ignore_faces = False
            raw_uid = photo.user_id if hasattr(photo, "user_id") else (photo[2] if len(photo) > 2 else None)
            user_id = int(raw_uid) if raw_uid is not None else None
        except Exception:
            photo = db.execute(
                text(f"SELECT id, path FROM `{_db_schema}`.tbl_photos WHERE id = :pid"),
                {"pid": photo_id},
            ).fetchone()
            ignore_faces = False

    if not photo:
        raise ValueError(f"Photo {photo_id} not found")

    from app.services.storage import resolve_photo_path
    photo_path = resolve_photo_path(photo.path)

    if not photo_path.exists() or photo_path.stat().st_size == 0:
        raise ValueError(f"Photo file not found or empty at {photo_path}")

    try:
        img = _read_photo(str(photo_path))
    except Exception as img_err:
        log.error("Failed to decode photo %s at %s: %s", photo_id, photo_path, img_err)
        raise ValueError(f"Could not decode image for photo {photo_id}: {img_err}")
    if ignore_faces:
        faces = []
        try:
            db.execute(
                text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_face = 1 WHERE id = :pid"),
                {"pid": photo_id}
            )
        except Exception as exc:
            log.warning("Failed to update scanned_face for photo %s: %s", photo_id, exc)
    else:
        faces = model.get(img)

    qdrant = get_qdrant()
    results = []

    for i, face in enumerate(faces):
        point_id = str(uuid.uuid4())
        embedding = face.embedding.astype(float).tolist()

        qdrant.upsert(
            collection_name=settings.qdrant_collection,
            points=[PointStruct(
                id=point_id,
                vector=embedding,
                payload={
                    "photo_id": photo_id,
                    "user_id": user_id,
                    "face_index": i,
                    "bbox": {
                        "x": float(face.bbox[0]),
                        "y": float(face.bbox[1]),
                        "w": float(face.bbox[2] - face.bbox[0]),
                        "h": float(face.bbox[3] - face.bbox[1]),
                    },
                    "detection_score": float(face.det_score),
                },
            )],
        )

        attrs = extract_attributes(face)
        fe = FaceEncoding(
            photo_id=photo_id,
            qdrant_point_id=point_id,
            bbox_x=float(face.bbox[0]),
            bbox_y=float(face.bbox[1]),
            bbox_w=float(face.bbox[2] - face.bbox[0]),
            bbox_h=float(face.bbox[3] - face.bbox[1]),
            landmark_left_eye_x=float(face.kps[0, 0]) if face.kps is not None else None,
            landmark_left_eye_y=float(face.kps[0, 1]) if face.kps is not None else None,
            landmark_right_eye_x=float(face.kps[1, 0]) if face.kps is not None else None,
            landmark_right_eye_y=float(face.kps[1, 1]) if face.kps is not None else None,
            landmark_nose_x=float(face.kps[2, 0]) if face.kps is not None else None,
            landmark_nose_y=float(face.kps[2, 1]) if face.kps is not None else None,
            landmark_left_mouth_x=float(face.kps[3, 0]) if face.kps is not None else None,
            landmark_left_mouth_y=float(face.kps[3, 1]) if face.kps is not None else None,
            landmark_right_mouth_x=float(face.kps[4, 0]) if face.kps is not None else None,
            landmark_right_mouth_y=float(face.kps[4, 1]) if face.kps is not None else None,
            detection_score=float(face.det_score),
            age=attrs["age"],
            gender=attrs["gender"],
            emotion=attrs.get("emotion"),
        )
        db.add(fe)
        db.flush()
        results.append({
            "face_id": fe.id,
            "qdrant_point_id": point_id,
            "detection_score": float(face.det_score),
        })

    # ── Semantic Search (SigLIP) + Zero-Shot Scene/Geography Tagging ──
    siglip_emb = None
    try:
        from app.ml import semantic_search
        siglip_emb = semantic_search.encode_image(str(photo_path))
        qdrant.upsert(
            collection_name=settings.qdrant_photo_collection,
            points=[PointStruct(
                id=str(uuid.uuid4()),
                vector=siglip_emb,
                payload={
                    "photo_id": photo_id,
                    "user_id": user_id,
                }
            )]
        )
    except Exception as exc:
        log.warning("CLIP embedding failed for photo %d: %s. Re-verifying model...", photo_id, exc)
        try:
            ensure_all_models_ready()
            from app.ml import semantic_search
            siglip_emb = semantic_search.encode_image(str(photo_path))
            qdrant.upsert(
                collection_name=settings.qdrant_photo_collection,
                points=[PointStruct(
                    id=str(uuid.uuid4()),
                    vector=siglip_emb,
                    payload={
                        "photo_id": photo_id,
                        "user_id": user_id,
                    }
                )]
            )
            log.info("CLIP embedding succeeded on retry for photo %d", photo_id)
        except Exception as retry_exc:
            log.error("CLIP embedding retry failed for photo %d: %s", photo_id, retry_exc)

    if siglip_emb is not None:
        try:
            from app.ml import scene_tagging
            from app.database import PhotoTag
            scene_tags = scene_tagging.classify_embedding(siglip_emb)
            db.query(PhotoTag).filter(
                PhotoTag.photo_id == photo_id,
                PhotoTag.source == "siglip",
            ).delete(synchronize_session=False)
            for st in scene_tags:
                db.add(
                    PhotoTag(
                        photo_id=photo_id,
                        tag=str(st["tag"]),
                        category=str(st["category"]),
                        source="siglip",
                        confidence=float(st["confidence"]),
                    )
                )
        except Exception as scene_exc:
            log.warning("SigLIP scene tagging failed for photo %d: %s", photo_id, scene_exc)

    # ── Object Detection (YOLOv8) ──
    try:
        from app.ml import object_detection
        from app.database import PhotoTag
        tags = object_detection.detect_objects(str(photo_path))
        # Clear only old YOLO tags so manual and SigLIP tags are preserved
        db.query(PhotoTag).filter(
            PhotoTag.photo_id == photo_id,
            PhotoTag.source == "yolov8n",
        ).delete(synchronize_session=False)
        for t in tags:
            pt = PhotoTag(
                photo_id=photo_id,
                tag=t["tag"],
                category=t.get("category", "objects"),
                source="yolov8n",
                confidence=t["confidence"],
            )
            db.add(pt)
    except Exception as exc:
        log.warning("Object detection failed for photo %d: %s. Re-verifying model...", photo_id, exc)
        try:
            ensure_all_models_ready()
            from app.ml import object_detection
            from app.database import PhotoTag
            tags = object_detection.detect_objects(str(photo_path))
            db.query(PhotoTag).filter(
                PhotoTag.photo_id == photo_id,
                PhotoTag.source == "yolov8n",
            ).delete(synchronize_session=False)
            for t in tags:
                pt = PhotoTag(
                    photo_id=photo_id,
                    tag=t["tag"],
                    category=t.get("category", "objects"),
                    source="yolov8n",
                    confidence=t["confidence"],
                )
                db.add(pt)
            log.info("Object detection succeeded on retry for photo %d", photo_id)
        except Exception as retry_exc:
            log.error("Object detection retry failed for photo %d: %s", photo_id, retry_exc)

    # ── In-Image Text Search (OCR) ──
    try:
        from app.ml import ocr
        extracted_text = ocr.extract_text_from_image(str(photo_path))
        from app.config import settings as _cfg
        _db_schema = _cfg.effective_db_name
        if extracted_text:
            db.execute(
                text(f"UPDATE `{_db_schema}`.tbl_photos SET ocr_text = :txt, scanned_ocr = 1 WHERE id = :pid"),
                {"txt": extracted_text, "pid": photo_id}
            )
        else:
            db.execute(
                text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_ocr = 1 WHERE id = :pid"),
                {"pid": photo_id}
            )
    except Exception as ocr_err:
        log.warning("OCR text extraction failed for photo %d: %s", photo_id, ocr_err)

    # ── Sensitive Content Moderation (NSFW / Intimate) ──
    try:
        from app.ml import nsfw
        nsfw_res = nsfw.predict_nsfw(str(photo_path))
        nsfw_score = float(nsfw_res.get("nsfw_score", 0.0))
        is_nsfw = bool(nsfw_res.get("is_nsfw", False))
        auto_vault = 1 if getattr(settings, "auto_vault_nsfw", True) else 0
        import json
        details_json = json.dumps(nsfw_res)
        try:
            db.execute(
                text(
                    f"""
                    UPDATE `{_db_schema}`.tbl_photos 
                    SET is_nsfw = :is_nsfw, 
                        nsfw_score = :score, 
                        nsfw_details = :details,
                        scanned_nsfw = 1,
                        is_vault = CASE WHEN (:auto_vault = 1 AND :is_nsfw = 1) THEN 1 ELSE is_vault END,
                        vault_locked_at = CASE WHEN (:auto_vault = 1 AND :is_nsfw = 1 AND vault_locked_at IS NULL) THEN NOW() ELSE vault_locked_at END
                    WHERE id = :pid
                    """
                ),
                {"is_nsfw": 1 if is_nsfw else 0, "score": nsfw_score, "details": details_json, "auto_vault": auto_vault, "pid": photo_id}
            )
        except Exception as db_col_err:
            log.debug("Fallback to basic columns in scan.py: %s", db_col_err)
            db.execute(
                text(
                    f"""
                    UPDATE `{_db_schema}`.tbl_photos 
                    SET is_nsfw = :is_nsfw, 
                        nsfw_score = :score, 
                        scanned_nsfw = 1,
                        is_vault = CASE WHEN (:auto_vault = 1 AND :is_nsfw = 1) THEN 1 ELSE is_vault END,
                        vault_locked_at = CASE WHEN (:auto_vault = 1 AND :is_nsfw = 1 AND vault_locked_at IS NULL) THEN NOW() ELSE vault_locked_at END
                    WHERE id = :pid
                    """
                ),
                {"is_nsfw": 1 if is_nsfw else 0, "score": nsfw_score, "auto_vault": auto_vault, "pid": photo_id}
            )
    except Exception as nsfw_err:
        log.warning("NSFW sensitivity analysis failed for photo %d: %s", photo_id, nsfw_err)

    # Mark photo as fully scanned in tbl_photos
    try:
        from app.config import settings as _cfg
        _db_schema = _cfg.effective_db_name
        db.execute(
            text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_face = 1, scanned_tag = 1, scanned_clip = 1, scanned_ocr = 1, scanned_nsfw = 1 WHERE id = :pid"),
            {"pid": photo_id}
        )
    except Exception as upd_err:
        log.warning("Could not update scanned flags in tbl_photos for photo %d: %s", photo_id, upd_err)

    db.commit()
    return {"face_count": len(results), "faces": results}


def scan_photo(photo_id: int) -> PhotoScan:
    db = next(get_db())
    try:
        scan = db.query(PhotoScan).filter(PhotoScan.photo_id == photo_id).first()
        if not scan:
            scan = PhotoScan(photo_id=photo_id, status="pending")
            db.add(scan)
            db.commit()
            db.refresh(scan)

        scan.status = "processing"
        scan.started_at = datetime.now(timezone.utc)
        scan.error_message = None
        db.commit()

        result = process_single_photo(photo_id, db)

        scan.status = "completed"
        scan.face_count = result["face_count"]
        scan.completed_at = datetime.now(timezone.utc)
        scan.error_message = None
        db.commit()

        return scan
    except Exception as exc:
        scan = db.query(PhotoScan).filter(PhotoScan.photo_id == photo_id).first()
        if scan:
            scan.status = "failed"
            scan.error_message = str(exc)
            scan.completed_at = datetime.now(timezone.utc)
            db.commit()
        log.error("Scan failed for photo %d: %s", photo_id, exc)
        raise
    finally:
        db.close()


def create_scan_job(photo_ids: Optional[list[int]] = None) -> ScanJob:
    db = next(get_db())
    try:
        if photo_ids:
            total = len(photo_ids)
        else:
            from app.config import settings as _cfg
            _db_schema = _cfg.effective_db_name
            total = db.execute(
                text(f"SELECT COUNT(*) FROM `{_db_schema}`.tbl_photos WHERE (mime_type LIKE 'image/%' OR mime_type IS NULL) AND deleted_at IS NULL")
            ).scalar()

        job = ScanJob(status="pending", total_photos=total)
        db.add(job)
        db.commit()
        db.refresh(job)
        return job
    finally:
        db.close()


def run_scan_job(job_id: int):
    with _scan_lock:
        db = next(get_db())
        try:
            job = db.query(ScanJob).filter(ScanJob.id == job_id).first()
            if not job:
                log.error("ScanJob %d not found", job_id)
                return

            job.status = "processing"
            db.commit()

            from app.config import settings as _cfg
            _db_schema = _cfg.effective_db_name
            photos = db.execute(
                text(f"SELECT id FROM `{_db_schema}`.tbl_photos WHERE (mime_type LIKE 'image/%' OR mime_type IS NULL) AND deleted_at IS NULL ORDER BY id")
            ).fetchall()

            for row in photos:
                pid = row[0]
                existing = db.query(PhotoScan).filter(
                    PhotoScan.photo_id == pid, PhotoScan.status == "completed"
                ).first()
                if existing:
                    continue

                try:
                    scan_photo(pid)
                    job.processed += 1
                except Exception:
                    job.failed += 1

                db.commit()

            job.status = "completed"
            job.completed_at = datetime.now(timezone.utc)
            db.commit()
            log.info("ScanJob %d complete: %d processed, %d failed", job_id, job.processed, job.failed)

        except Exception as exc:
            job = db.query(ScanJob).filter(ScanJob.id == job_id).first()
            if job:
                job.status = "failed"
                job.error_message = str(exc)
                job.completed_at = datetime.now(timezone.utc)
                db.commit()
            log.error("ScanJob %d failed: %s", job_id, exc)
        finally:
            db.close()


def cleanup_stale_scans(max_age_sec: int = 300) -> dict:
    db = next(get_db())
    reaped_scans = 0
    reaped_jobs = 0
    try:
        cutoff = datetime.now(timezone.utc).replace(tzinfo=None)
        stale = db.query(PhotoScan).filter(
            PhotoScan.status == "processing",
            PhotoScan.started_at.isnot(None),
        ).all()
        for s in stale:
            age = (cutoff - s.started_at).total_seconds() if s.started_at else 0
            if age > max_age_sec:
                s.status = "failed"
                s.error_message = "Stale — timed out after %ds" % max_age_sec
                s.completed_at = cutoff
                reaped_scans += 1
                log.warning("Marked stale PhotoScan %d for photo %d", s.id, s.photo_id)
        db.commit()

        stale_jobs = db.query(ScanJob).filter(
            ScanJob.status == "processing",
            ScanJob.created_at.isnot(None),
        ).all()
        for j in stale_jobs:
            age = (cutoff - j.created_at).total_seconds() if j.created_at else 0
            if age > max_age_sec:
                j.status = "failed"
                j.error_message = "Stale — timed out after %ds" % max_age_sec
                j.completed_at = cutoff
                reaped_jobs += 1
                log.warning("Marked stale ScanJob %d", j.id)
        db.commit()
        return {"reaped_scans": reaped_scans, "reaped_jobs": reaped_jobs}
    finally:
        db.close()
