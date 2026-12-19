from __future__ import annotations

import uuid
import logging
from pathlib import Path

import cv2
import numpy as np
from fastapi import APIRouter, UploadFile, File, Form, Depends, HTTPException, Query, Header
from sqlalchemy.orm import Session
from qdrant_client.models import PointStruct

from sqlalchemy import text
from app.database import get_db, get_qdrant, FaceEncoding, Person
from app.models.db import PhotoScan, FaceCluster, FaceAnnotation
from app.config import settings
from app.ml.loader import get_face_analysis, get_model_status
from app.ml.attributes import extract_attributes
from app.ml import clustering as ml_clustering
from app.services.face import reclassify_face

log = logging.getLogger("ml_chege_photos.faces")
router = APIRouter(prefix="/api/v1/faces", tags=["faces"])

UPLOADS_DIR = Path("/app/uploads")


def _require_models():
    if not get_model_status():
        raise HTTPException(503, "Models not loaded")
    return get_face_analysis()


def _read_image(file: UploadFile) -> np.ndarray:
    contents = file.file.read()
    arr = np.frombuffer(contents, np.uint8)
    img = cv2.imdecode(arr, cv2.IMREAD_COLOR)
    if img is None:
        raise HTTPException(400, "Could not decode image")
    return img


def _face_to_dict(face, idx: int) -> dict:
    d = {
        "face_index": idx,
        "bbox": {
            "x": float(face.bbox[0]),
            "y": float(face.bbox[1]),
            "w": float(face.bbox[2] - face.bbox[0]),
            "h": float(face.bbox[3] - face.bbox[1]),
        },
        "detection_score": float(face.det_score),
        "landmarks": None,
        "embedding": None,
    }
    if face.kps is not None and face.kps.shape == (5, 2):
        d["landmarks"] = {
            "left_eye": {"x": float(face.kps[0, 0]), "y": float(face.kps[0, 1])},
            "right_eye": {"x": float(face.kps[1, 0]), "y": float(face.kps[1, 1])},
            "nose": {"x": float(face.kps[2, 0]), "y": float(face.kps[2, 1])},
            "left_mouth": {"x": float(face.kps[3, 0]), "y": float(face.kps[3, 1])},
            "right_mouth": {"x": float(face.kps[4, 0]), "y": float(face.kps[4, 1])},
        }
    if face.embedding is not None:
        d["embedding"] = face.embedding.astype(float).tolist()
    attrs = extract_attributes(face)
    d["age"] = attrs["age"]
    d["gender"] = attrs["gender"]
    d["emotion"] = attrs.get("emotion")
    return d


# ── Detection ───────────────────────────────────────────────────


@router.post("/detect")
async def detect_faces(file: UploadFile = File(...)):
    model = _require_models()
    img = _read_image(file)
    faces = model.get(img)
    return {
        "face_count": len(faces),
        "faces": [_face_to_dict(f, i) for i, f in enumerate(faces)],
    }


# ── Embed (from a face crop) ────────────────────────────────────


@router.post("/embed")
async def embed_face(file: UploadFile = File(...)):
    model = _require_models()
    img = _read_image(file)
    faces = model.get(img)
    if not faces:
        raise HTTPException(404, "No face detected")
    return {"embedding": faces[0].embedding.astype(float).tolist()}


# ── Encode (detect + embed + store in Qdrant + DB) ──────────────


def calculate_iou(boxA, boxB):
    xA = max(boxA[0], boxB[0])
    yA = max(boxA[1], boxB[1])
    xB = min(boxA[2], boxB[2])
    yB = min(boxA[3], boxB[3])

    interArea = max(0, xB - xA) * max(0, yB - yA)
    boxAArea = (boxA[2] - boxA[0]) * (boxA[3] - boxA[1])
    boxBAArea = (boxB[2] - boxB[0]) * (boxB[3] - boxB[1])

    unionArea = float(boxAArea + boxBAArea - interArea)
    if unionArea == 0:
        return 0.0
    return interArea / unionArea


def process_photo_pipeline_sync(
    photo_id: int,
    scan_faces: bool,
    scan_tags: bool,
    scan_clip: bool,
    db: Session,
    webapp_url: str | None = None,
    scan_nsfw: bool = True,
    scan_caption: bool = True,
    scan_audio: bool = False,
) -> dict:
    model = _require_models() if scan_faces else None

    if webapp_url:
        settings.set_dynamic_webapp_url(webapp_url)

    from app.config import settings as _cfg
    _db_schema = _cfg.effective_db_name
    try:
        photo = db.execute(
            text(f"SELECT id, path, user_id, ignore_faces FROM `{_db_schema}`.tbl_photos WHERE id = :pid"),
            {"pid": photo_id},
        ).fetchone()
        ignore_faces = bool(photo.ignore_faces) if hasattr(photo, "ignore_faces") else bool(photo[3])
    except Exception:
        photo = db.execute(
            text(f"SELECT id, path, user_id FROM `{_db_schema}`.tbl_photos WHERE id = :pid"),
            {"pid": photo_id},
        ).fetchone()
        ignore_faces = False

    if not photo:
        raise HTTPException(404, "Photo not found")
    user_id = photo.user_id if hasattr(photo, "user_id") else (photo[2] if len(photo) > 2 else None)

    if ignore_faces:
        scan_faces = False
        try:
            db.execute(
                text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_face = 1 WHERE id = :pid"),
                {"pid": photo_id}
            )
        except Exception as exc:
            log.warning("Failed to update scanned_face on ignore_faces for photo %s: %s", photo_id, exc)

    from app.services.storage import EPHEMERAL_SCRATCH_BASE, resolve_photo_path
    photo_path = resolve_photo_path(photo.path, webapp_url=webapp_url)

    if not photo_path.exists() or photo_path.stat().st_size == 0:
        raise HTTPException(404, f"Media file not found or empty at {photo_path}")

    # Video / Audio path: transcribe with Whisper Large-v3-Turbo and clean up ephemeral /tmp file
    if scan_audio:
        import json
        try:
            from app.ml import transcription, semantic_search
            tx = transcription.transcribe_media(str(photo_path))
            transcript_text = tx.get("transcript", "")
            segments_json = json.dumps(tx.get("segments", []))
            db.execute(
                text(
                    f"""
                    UPDATE `{_db_schema}`.tbl_photos
                    SET audio_transcript = :tx,
                        transcript_segments = :segs,
                        scanned_audio = 1
                    WHERE id = :pid
                    """
                ),
                {"tx": transcript_text, "segs": segments_json, "pid": photo_id},
            )
            if transcript_text:
                try:
                    tx_vec = semantic_search.encode_text(transcript_text[:500])
                    qdrant = get_qdrant()
                    qdrant.upsert(
                        collection_name=settings.qdrant_photo_collection,
                        points=[PointStruct(
                            id=str(uuid.uuid4()),
                            vector=tx_vec,
                            payload={
                                "photo_id": photo_id,
                                "user_id": int(user_id) if user_id is not None else None,
                                "modality": "audio_transcript",
                            },
                        )],
                    )
                except Exception as q_err:
                    log.warning("Failed indexing video transcript vector for media %d: %s", photo_id, q_err)
            db.commit()
            return {"photo_id": photo_id, "face_count": 0, "faces": [], "transcript_len": len(transcript_text)}
        finally:
            try:
                if photo_path.exists() and photo_path.is_relative_to(EPHEMERAL_SCRATCH_BASE.resolve()):
                    photo_path.unlink(missing_ok=True)
            except Exception:
                pass

    from app.services.scan import _read_photo
    try:
        img = _read_photo(str(photo_path))
    except Exception as img_err:
        try:
            if photo_path.exists() and photo_path.is_relative_to(EPHEMERAL_SCRATCH_BASE.resolve()):
                photo_path.unlink(missing_ok=True)
        except Exception:
            pass
        log.error("Could not decode image file at %s: %s", photo_path, img_err)
        raise HTTPException(400, f"Could not decode image file at {photo_path}: {img_err}")

    results = []

    # 1. Faces Scan
    if scan_faces:
        all_faces = model.get(img)

        # Non-face filtering: skip low-confidence detections and tiny crops
        # that are likely false positives (patterns, paintings, icons).
        MIN_DET_SCORE = settings.face_det_thresh
        MIN_FACE_PX   = 30  # minimum face width/height in pixels
        faces = []
        for f in all_faces:
            w = float(f.bbox[2] - f.bbox[0])
            h = float(f.bbox[3] - f.bbox[1])
            if float(f.det_score) >= MIN_DET_SCORE and w >= MIN_FACE_PX and h >= MIN_FACE_PX:
                faces.append(f)
            else:
                log.debug(
                    "Skipping false-positive face: score=%.3f w=%.0f h=%.0f",
                    float(f.det_score), w, h
                )

        qdrant = get_qdrant()

        # Load existing FaceEncoding records for this photo
        existing_encodings = db.query(FaceEncoding).filter(FaceEncoding.photo_id == photo_id).all()

        matched_existing_ids = set()

        for i, face in enumerate(faces):
            new_box = [float(face.bbox[0]), float(face.bbox[1]), float(face.bbox[2]), float(face.bbox[3])]

            best_iou = 0.0
            best_match = None

            for old_fe in existing_encodings:
                if old_fe.id in matched_existing_ids:
                    continue
                old_box = [
                    old_fe.bbox_x,
                    old_fe.bbox_y,
                    old_fe.bbox_x + old_fe.bbox_w,
                    old_fe.bbox_y + old_fe.bbox_h
                ]
                iou = calculate_iou(new_box, old_box)
                if iou > best_iou:
                    best_iou = iou
                    best_match = old_fe

            # Matching threshold 0.50
            if best_match and best_iou >= 0.50:
                fe = best_match
                matched_existing_ids.add(fe.id)
                point_id = fe.qdrant_point_id
            else:
                point_id = str(uuid.uuid4())
                fe = FaceEncoding(
                    photo_id=photo_id,
                    qdrant_point_id=point_id
                )
                db.add(fe)

            fe.bbox_x = float(face.bbox[0])
            fe.bbox_y = float(face.bbox[1])
            fe.bbox_w = float(face.bbox[2] - face.bbox[0])
            fe.bbox_h = float(face.bbox[3] - face.bbox[1])

            fe.landmark_left_eye_x = float(face.kps[0, 0]) if face.kps is not None else None
            fe.landmark_left_eye_y = float(face.kps[0, 1]) if face.kps is not None else None
            fe.landmark_right_eye_x = float(face.kps[1, 0]) if face.kps is not None else None
            fe.landmark_right_eye_y = float(face.kps[1, 1]) if face.kps is not None else None
            fe.landmark_nose_x = float(face.kps[2, 0]) if face.kps is not None else None
            fe.landmark_nose_y = float(face.kps[2, 1]) if face.kps is not None else None
            fe.landmark_left_mouth_x = float(face.kps[3, 0]) if face.kps is not None else None
            fe.landmark_left_mouth_y = float(face.kps[3, 1]) if face.kps is not None else None
            fe.landmark_right_mouth_x = float(face.kps[4, 0]) if face.kps is not None else None
            fe.landmark_right_mouth_y = float(face.kps[4, 1]) if face.kps is not None else None
            fe.detection_score = float(face.det_score)
            fe.model_version    = settings.face_model_pack  # track which model produced this embedding

            attrs = extract_attributes(face)
            if not fe.id or not fe.gender:
                fe.gender = attrs["gender"]
            if not fe.id or not fe.age:
                fe.age = attrs["age"]
            if not fe.id or not fe.emotion:
                fe.emotion = attrs.get("emotion")

            db.flush()

            # Upsert vector
            qdrant.upsert(
                collection_name=settings.qdrant_collection,
                points=[
                    PointStruct(
                        id=point_id,
                        vector=face.embedding.astype(float).tolist(),
                        payload={
                            "photo_id": photo_id,
                            "user_id": int(user_id) if user_id is not None else None,
                            "face_index": i,
                            "bbox": _face_to_dict(face, i)["bbox"],
                            "detection_score": float(face.det_score),
                        },
                    )
                ],
            )

            results.append({
                "face_id": fe.id,
                "qdrant_point_id": point_id,
                "bbox": _face_to_dict(face, i)["bbox"],
                "detection_score": float(face.det_score),
                "embedding": face.embedding.astype(float).tolist(),
            })

        # Delete any old FaceEncoding records that were NOT matched
        for old_fe in existing_encodings:
            if old_fe.id not in matched_existing_ids:
                db.delete(old_fe)
                try:
                    qdrant.delete(
                        collection_name=settings.qdrant_collection,
                        points_selector=[old_fe.qdrant_point_id]
                    )
                except Exception as q_exc:
                    log.warning(f"Could not delete point {old_fe.qdrant_point_id} from Qdrant: {q_exc}")

        db.execute(
            text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_face = 1 WHERE id = :pid"),
            {"pid": photo_id}
        )

    # 2. Object Detection (YOLOv8)
    if scan_tags:
        try:
            from app.ml import object_detection
            from app.database import PhotoTag
            tags = object_detection.detect_objects(str(photo_path))
            # Only replace YOLO tags so manual user tags and SigLIP scene tags are preserved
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
            db.execute(
                text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_tag = 1 WHERE id = :pid"),
                {"pid": photo_id}
            )
        except Exception as exc:
            log.error("Object detection failed for photo %d: %s", photo_id, exc)

    # 3. Semantic Search (SigLIP 768-d) + Zero-Shot Scene/Geography Tagging
    if scan_clip:
        try:
            from app.ml import semantic_search
            siglip_emb = semantic_search.encode_image(str(photo_path))
            qdrant = get_qdrant()
            qdrant.upsert(
                collection_name=settings.qdrant_photo_collection,
                points=[PointStruct(
                    id=str(uuid.uuid4()),
                    vector=siglip_emb,
                    payload={
                        "photo_id": photo_id,
                        "user_id": int(user_id) if user_id is not None else None,
                        "model": settings.siglip_model_name,
                    }
                )]
            )
            # Reuse the 768-d embedding immediately for <1ms zero-shot scene/geography tagging
            if scan_tags:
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
            try:
                db.execute(
                    text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_clip = 1, embedding_model = :em WHERE id = :pid"),
                    {"em": settings.siglip_model_name, "pid": photo_id}
                )
            except Exception:
                db.execute(
                    text(f"UPDATE `{_db_schema}`.tbl_photos SET scanned_clip = 1 WHERE id = :pid"),
                    {"pid": photo_id}
                )
        except Exception as exc:
            log.error("SigLIP embedding failed for photo %d: %s", photo_id, exc)

    # 3b. Dense Captioning & OCR (Microsoft Florence-2)
    if scan_caption:
        try:
            from app.ml import florence
            fl_res = florence.analyze_image(str(photo_path))
            ai_caption = fl_res.get("caption", "")
            fl_ocr = fl_res.get("ocr_text", "")
            try:
                db.execute(
                    text(
                        f"""
                        UPDATE `{_db_schema}`.tbl_photos
                        SET ai_caption = :cap,
                            ocr_text = CASE WHEN :ocr != '' THEN :ocr ELSE ocr_text END,
                            scanned_caption = 1,
                            scanned_ocr = 1
                        WHERE id = :pid
                        """
                    ),
                    {"cap": ai_caption, "ocr": fl_ocr, "pid": photo_id},
                )
            except Exception as cap_db_err:
                log.debug("Florence-2 columns not yet migrated: %s", cap_db_err)
        except Exception as exc:
            log.error("Florence-2 analysis failed for photo %d: %s", photo_id, exc)

    # 4. Sensitive Content Moderation (NSFW / Intimate)
    if scan_nsfw:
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
                log.debug("Fallback to basic columns (nsfw_details not yet migrated): %s", db_col_err)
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
        except Exception as exc:
            log.error("NSFW sensitivity analysis failed for photo %d: %s", photo_id, exc)

    db.commit()
    try:
        if photo_path.exists() and photo_path.is_relative_to(EPHEMERAL_SCRATCH_BASE.resolve()):
            photo_path.unlink(missing_ok=True)
    except Exception:
        pass
    return {"photo_id": photo_id, "face_count": len(results), "faces": results}


def process_photo_pipeline_queued(
    photo_id: int,
    scan_faces: bool,
    scan_tags: bool,
    scan_clip: bool,
    webapp_url: str | None = None,
    scan_nsfw: bool = True,
    scan_caption: bool = True,
    scan_audio: bool = False,
):
    from app.database import SessionLocal
    from datetime import datetime, timezone
    db = SessionLocal()
    try:
        scan = db.query(PhotoScan).filter(PhotoScan.photo_id == photo_id).first()
        if not scan:
            scan = PhotoScan(photo_id=photo_id, status="processing", started_at=datetime.now(timezone.utc))
            db.add(scan)
        else:
            scan.status = "processing"
            scan.started_at = datetime.now(timezone.utc)
            scan.error_message = None
        db.commit()

        result = process_photo_pipeline_sync(
            photo_id=photo_id,
            scan_faces=scan_faces,
            scan_tags=scan_tags,
            scan_clip=scan_clip,
            db=db,
            webapp_url=webapp_url,
            scan_nsfw=scan_nsfw,
            scan_caption=scan_caption,
            scan_audio=scan_audio,
        )

        scan.status = "completed"
        scan.face_count = result.get("face_count", 0)
        scan.completed_at = datetime.now(timezone.utc)
        scan.error_message = None
        db.commit()
    except Exception as e:
        err_msg = str(e)
        log.error("Failed to run queued photo pipeline for photo %d: %s", photo_id, err_msg, exc_info=True)
        try:
            scan = db.query(PhotoScan).filter(PhotoScan.photo_id == photo_id).first()
            if scan:
                scan.status = "failed"
                scan.error_message = err_msg
                scan.completed_at = datetime.now(timezone.utc)
                db.commit()
        except Exception as db_err:
            log.error("Failed to persist failure status for photo %d: %s", photo_id, db_err)
    finally:
        db.close()


@router.post("/encode")
async def encode_photo(
    photo_id: int = Form(...),
    scan_faces: bool = Form(True),
    scan_tags: bool = Form(True),
    scan_clip: bool = Form(True),
    scan_nsfw: bool = Form(True),
    scan_caption: bool = Form(True),
    scan_audio: bool = Form(False),
    async_task: bool = Form(False),
    webapp_url: str | None = Form(None),
    x_webapp_url: str | None = Header(None, alias="X-Webapp-Url"),
    db: Session = Depends(get_db),
):
    target_webapp = webapp_url or x_webapp_url
    if target_webapp:
        settings.set_dynamic_webapp_url(target_webapp)

    if async_task:
        from app.ml.queue import ml_job_queue
        await ml_job_queue.add_job(
            process_photo_pipeline_queued,
            photo_id=photo_id,
            scan_faces=scan_faces,
            scan_tags=scan_tags,
            scan_clip=scan_clip,
            webapp_url=target_webapp,
            scan_nsfw=scan_nsfw,
            scan_caption=scan_caption,
            scan_audio=scan_audio,
        )
        return {"status": "queued", "photo_id": photo_id}
    else:
        return process_photo_pipeline_sync(
            photo_id=photo_id,
            scan_faces=scan_faces,
            scan_tags=scan_tags,
            scan_clip=scan_clip,
            db=db,
            webapp_url=target_webapp,
            scan_nsfw=scan_nsfw,
            scan_caption=scan_caption,
            scan_audio=scan_audio,
        )


@router.post("/encode-batch")
async def encode_batch_photos(
    photo_ids: list[int] = Form(...),
    scan_faces: bool = Form(True),
    scan_tags: bool = Form(True),
    scan_clip: bool = Form(True),
    scan_nsfw: bool = Form(True),
    webapp_url: str | None = Form(None),
    x_webapp_url: str | None = Header(None, alias="X-Webapp-Url"),
):
    """Enqueues multiple photos in a single rapid request."""
    from app.ml.queue import ml_job_queue
    target_webapp = webapp_url or x_webapp_url
    if target_webapp:
        settings.set_dynamic_webapp_url(target_webapp)

    queued_count = 0
    for pid in photo_ids:
        await ml_job_queue.add_job(
            process_photo_pipeline_queued,
            photo_id=pid,
            scan_faces=scan_faces,
            scan_tags=scan_tags,
            scan_clip=scan_clip,
            webapp_url=target_webapp,
            scan_nsfw=scan_nsfw,
        )
        queued_count += 1

    return {
        "status": "success",
        "queued": queued_count,
        "total": len(photo_ids),
        "message": f"Queued {queued_count} photos for parallel background scanning.",
    }


# ── Search ──────────────────────────────────────────────────────


@router.post("/search")
async def search_faces(
    file: UploadFile = File(...),
    limit: int = Query(20, ge=1, le=100),
    user_id: int = Query(..., gt=0, description="Required user ID for strict multi-tenant face isolation"),
    min_det_score: float = Query(0.85, description="Minimum RetinaFace detection score to consider"),
    db: Session = Depends(get_db),
):
    model = _require_models()
    img = _read_image(file)
    faces = model.get(img)
    if not faces:
        raise HTTPException(404, "No face detected")

    # Non-face filtering: only accept high-confidence detections
    confident_faces = [f for f in faces if float(f.det_score) >= min_det_score]
    if not confident_faces:
        raise HTTPException(404, f"No face with detection score ≥ {min_det_score} found (got scores: {[round(float(f.det_score), 3) for f in faces]})")

    query_vec = confident_faces[0].embedding.astype(float).tolist()
    qdrant = get_qdrant()

    # Enforce mandatory user_id filter for strict cross-tenant privacy
    from qdrant_client.models import Filter, FieldCondition, MatchValue
    query_filter = Filter(
        must=[
            FieldCondition(
                key="user_id",
                match=MatchValue(value=user_id)
            )
        ]
    )

    hits = qdrant.search(
        collection_name=settings.qdrant_collection,
        query_vector=query_vec,
        query_filter=query_filter,
        limit=limit,
        with_payload=True,
    )

    results = []
    for hit in hits:
        payload = hit.payload or {}
        fe = db.query(FaceEncoding).filter(
            FaceEncoding.qdrant_point_id == hit.id
        ).first()
        person_name = None
        if fe and fe.person and fe.person.name:
            person_name = fe.person.name

        results.append({
            "score": hit.score,
            "qdrant_point_id": hit.id,
            "photo_id": payload.get("photo_id"),
            "bbox": payload.get("bbox"),
            "person_name": person_name,
        })

    return {"query_embedding": query_vec, "results": results}


# ── Clustering ──────────────────────────────────────────────────


@router.post("/cluster")
async def cluster_faces(
    mode: str = Query(
        "incremental",
        description="'incremental' = centroid fast-assign then HDBSCAN only if threshold exceeded; 'full' = always full HDBSCAN",
    ),
    min_cluster_size: int | None = Query(None, description="HDBSCAN min_cluster_size override"),
    min_samples: int | None = Query(None, description="HDBSCAN min_samples override"),
    user_id: int = Query(..., gt=0, description="Required user ID for strict multi-tenant face clustering"),
    db: Session = Depends(get_db),
):
    qdrant = get_qdrant()
    vectors, point_ids = ml_clustering.scroll_all_vectors(qdrant, settings.qdrant_collection, user_id=user_id)

    # ── Load pinned annotations (Human-in-the-Loop) ─────────────
    # 'confirm' annotations are hard constraints: the face stays pinned to its
    # person and is excluded from HDBSCAN re-assignment entirely.
    if user_id is not None:
        pinned_confirm_rows = db.execute(
            text(
                "SELECT fa.face_encoding_id, fa.person_id "
                "FROM tbl_face_annotations fa "
                "JOIN tbl_face_encodings fe ON fa.face_encoding_id = fe.id "
                "JOIN tbl_photos ph ON fe.photo_id = ph.id "
                "WHERE fa.action = 'confirm' AND ph.user_id = :uid"
            ),
            {"uid": user_id}
        ).fetchall()
    else:
        pinned_confirm_rows = db.execute(
            text(
                "SELECT fa.face_encoding_id, fa.person_id "
                "FROM tbl_face_annotations fa WHERE fa.action = 'confirm'"
            )
        ).fetchall()
    pinned_face_ids: dict[int, int] = {r[0]: r[1] for r in pinned_confirm_rows}

    # 'reject' annotations: face must NOT be assigned to a specific person.
    if user_id is not None:
        reject_rows = db.execute(
            text(
                "SELECT fa.face_encoding_id, fa.person_id "
                "FROM tbl_face_annotations fa "
                "JOIN tbl_face_encodings fe ON fa.face_encoding_id = fe.id "
                "JOIN tbl_photos ph ON fe.photo_id = ph.id "
                "WHERE fa.action = 'reject' AND ph.user_id = :uid"
            ),
            {"uid": user_id}
        ).fetchall()
    else:
        reject_rows = db.execute(
            text(
                "SELECT fa.face_encoding_id, fa.person_id "
                "FROM tbl_face_annotations fa WHERE fa.action = 'reject'"
            )
        ).fetchall()
    # Maps face_encoding_id -> set of forbidden person_ids
    rejected_persons: dict[int, set[int]] = {}
    for r in reject_rows:
        rejected_persons.setdefault(r[0], set()).add(r[1])

    # Apply confirmed pins first — set person_id directly, skip HDBSCAN for these
    pinned_qdrant_ids: set[str] = set()
    for fe_db_id, person_id in pinned_face_ids.items():
        fe = db.query(FaceEncoding).filter(FaceEncoding.id == fe_db_id).first()
        if fe:
            fe.person_id = person_id
            pinned_qdrant_ids.add(fe.qdrant_point_id)
    if pinned_face_ids:
        db.commit()

    # ── 1. Fetch unlocked faces (unassigned or with unnamed person, not pinned) ─
    if user_id is not None:
        unlocked_rows = db.execute(
            text(
                "SELECT fe.qdrant_point_id, fe.id FROM tbl_face_encodings fe "
                "JOIN tbl_photos ph ON fe.photo_id = ph.id "
                "LEFT JOIN tbl_people p ON fe.person_id = p.id "
                "WHERE ph.user_id = :uid AND (fe.person_id IS NULL OR p.name IS NULL OR p.name = '')"
            ),
            {"uid": user_id}
        ).fetchall()
    else:
        unlocked_rows = db.execute(
            text(
                "SELECT fe.qdrant_point_id, fe.id FROM tbl_face_encodings fe "
                "LEFT JOIN tbl_people p ON fe.person_id = p.id "
                "WHERE (fe.person_id IS NULL OR p.name IS NULL OR p.name = '')"
            )
        ).fetchall()
    unlocked_ids = {r[0] for r in unlocked_rows if r[0] not in pinned_qdrant_ids}

    # ── 2. Incremental fast-assign via centroid proximity ────────
    incremental_assigned = 0
    if mode == "incremental":
        new_vectors = [v for v, pid in zip(vectors, point_ids) if pid in unlocked_ids]
        new_pids    = [pid for pid in point_ids if pid in unlocked_ids]

        if new_vectors:
            assignments = ml_clustering.assign_new_faces(
                qdrant, new_vectors, new_pids,
                confidence_threshold=settings.incremental_centroid_threshold,
                user_id=user_id,
            )
            for pid, person_id in assignments.items():
                if person_id is None:
                    continue
                fe = db.query(FaceEncoding).filter(
                    FaceEncoding.qdrant_point_id == pid
                ).first()
                if not fe:
                    continue
                # Honour reject annotations
                if fe.id in rejected_persons and person_id in rejected_persons[fe.id]:
                    continue
                fe.person_id = person_id
                unlocked_ids.discard(pid)   # no longer needs full HDBSCAN
                incremental_assigned += 1

            db.commit()

    # ── 3. Decide whether to run full HDBSCAN ────────────────────
    remaining_unlocked = len(unlocked_ids)
    run_full = (
        mode == "full"
        or remaining_unlocked >= settings.incremental_unassigned_trigger
    )

    if not run_full:
        return {
            "mode": mode,
            "user_id": user_id,
            "total_faces": len(vectors),
            "incremental_assigned": incremental_assigned,
            "unassigned_remaining": remaining_unlocked,
            "full_hdbscan_run": False,
            "message": (
                f"Incremental assignment complete. "
                f"{remaining_unlocked} face(s) pending full sweep "
                f"(trigger={settings.incremental_unassigned_trigger})."
            ),
        }

    # ── 4. Full HDBSCAN on remaining unlocked faces ──────────────
    filtered_vectors  = [v for v, pid in zip(vectors, point_ids) if pid in unlocked_ids]
    filtered_pids     = [pid for pid in point_ids if pid in unlocked_ids]

    if not filtered_vectors:
        return {
            "mode": mode,
            "user_id": user_id,
            "total_faces": len(vectors),
            "incremental_assigned": incremental_assigned,
            "unassigned_remaining": 0,
            "full_hdbscan_run": True,
            "clusters": 0,
            "noise": 0,
            "assigned": 0,
            "message": "No unlocked faces remain for HDBSCAN",
        }

    # Detach face encodings from unnamed persons before deleting them to satisfy foreign keys
    if user_id is not None:
        db.execute(
            text(
                "UPDATE tbl_face_encodings fe "
                "JOIN tbl_photos ph ON fe.photo_id = ph.id "
                "JOIN tbl_people p ON fe.person_id = p.id "
                "SET fe.person_id = NULL "
                "WHERE ph.user_id = :uid AND (p.name IS NULL OR p.name = '')"
            ),
            {"uid": user_id}
        )
        db.execute(
            text(
                "DELETE p FROM tbl_people p "
                "WHERE (p.name IS NULL OR p.name = '') "
                "AND (p.user_id = :uid OR p.user_id IS NULL)"
            ),
            {"uid": user_id}
        )
    else:
        db.execute(text("UPDATE tbl_face_encodings fe JOIN tbl_people p ON fe.person_id = p.id SET fe.person_id = NULL WHERE p.name IS NULL OR p.name = ''"))
        db.execute(text("DELETE FROM tbl_people WHERE name IS NULL OR name = ''"))
    db.commit()

    result    = ml_clustering.run_hdbscan(filtered_vectors, min_cluster_size, min_samples)
    labels    = result["labels"]
    n_clusters = result["n_clusters"]
    noise      = result["noise"]

    if n_clusters == 0:
        return {
            "mode": mode,
            "user_id": user_id,
            "total_faces": len(vectors),
            "incremental_assigned": incremental_assigned,
            "full_hdbscan_run": True,
            "clusters": 0,
            "noise": noise,
            "assigned": 0,
            "message": "Not enough faces to cluster" if noise == len(filtered_vectors) else "All faces are noise",
        }

    unique_labels = set(labels) - {-1}
    label_to_person: dict[int, int] = {}
    for lbl in unique_labels:
        person = Person(cluster_label=int(lbl), user_id=user_id)
        db.add(person)
        db.flush()
        label_to_person[lbl] = person.id

    hdbscan_assigned = 0
    for pid, lbl in zip(filtered_pids, labels):
        if lbl == -1:
            continue
        fe = db.query(FaceEncoding).filter(FaceEncoding.qdrant_point_id == pid).first()
        if not fe:
            continue
        candidate_person = label_to_person[lbl]
        # Honour reject annotations
        if fe.id in rejected_persons and candidate_person in rejected_persons[fe.id]:
            continue
        fe.person_id = candidate_person
        hdbscan_assigned += 1

    db.commit()

    centroids = ml_clustering.compute_centroids(filtered_vectors, labels)
    ml_clustering.store_centroids(centroids, label_to_person, user_id=user_id)

    return {
        "mode": mode,
        "user_id": user_id,
        "total_faces": len(vectors),
        "pinned_faces": len(pinned_face_ids),
        "incremental_assigned": incremental_assigned,
        "full_hdbscan_run": True,
        "unlocked_faces": len(filtered_vectors),
        "clusters": n_clusters,
        "noise": noise,
        "assigned": hdbscan_assigned,
        "centroids_stored": len(centroids),
    }


# ── Cluster Auto-Tuning & Quality Optimization ─────────────────


@router.post("/autotune")
def autotune_clustering(
    db: Session = Depends(get_db),
):
    """
    Analyzes existing face vectors in Qdrant and determines the mathematically
    optimal HDBSCAN hyperparameters using Silhouette Analysis and noise balance.
    """
    vectors, _ = ml_clustering.scroll_all_vectors(get_qdrant(), settings.qdrant_collection)
    if not vectors:
        return {
            "status": "empty",
            "message": "No face vectors found in database. Scan some photos first.",
            "recommended_min_cluster_size": settings.hdbscan_min_cluster_size,
            "recommended_min_samples": settings.hdbscan_min_samples,
            "silhouette_score": 0.0,
            "n_clusters": 0,
            "noise_ratio": 0.0,
            "total_vectors_analyzed": 0,
            "top_candidates": []
        }

    return ml_clustering.autotune_hdbscan(vectors)


@router.post("/simulate")
def simulate_clustering(
    min_cluster_size: int = Query(..., ge=1, le=50, description="Hypothetical HDBSCAN min_cluster_size"),
    min_samples: int = Query(..., ge=1, le=50, description="Hypothetical HDBSCAN min_samples"),
    db: Session = Depends(get_db),
):
    """
    Runs a dry-run HDBSCAN clustering pass on current face vectors without modifying MySQL or Qdrant.
    Returns projected Person clusters, noise count, and Silhouette quality score.
    """
    vectors, _ = ml_clustering.scroll_all_vectors(get_qdrant(), settings.qdrant_collection)
    n = len(vectors)
    if n == 0:
        return {
            "status": "empty",
            "projected_people": 0,
            "projected_noise": 0,
            "noise_ratio": 0.0,
            "silhouette_score": 0.0,
            "total_faces": 0,
            "warning": "No faces scanned yet."
        }

    res = ml_clustering.run_hdbscan(vectors, min_cluster_size, min_samples)
    quality = ml_clustering.evaluate_clustering_quality(vectors, res["labels"])

    warning = None
    if min_samples == 1:
        warning = "min_samples=1 is prone to cluster bleeding (falsely merging distinct people)."

    return {
        "status": "success",
        "min_cluster_size": min_cluster_size,
        "min_samples": min_samples,
        "projected_people": res["n_clusters"],
        "projected_noise": res["noise"],
        "noise_ratio": quality["noise_ratio"],
        "silhouette_score": quality["silhouette_score"],
        "total_faces": n,
        "advisory": warning
    }


# ── Get faces by photo ──────────────────────────────────────────


@router.get("/by-photo/{photo_id}")
def get_faces_by_photo(
    photo_id: int,
    db: Session = Depends(get_db),
):
    faces = db.query(FaceEncoding).filter(
        FaceEncoding.photo_id == photo_id
    ).order_by(FaceEncoding.id).all()

    results = []
    for fe in faces:
        person_name = fe.person.name if fe.person and fe.person.name else None
        results.append({
            "face_id": fe.id,
            "photo_id": fe.photo_id,
            "person_id": fe.person_id,
            "person_name": person_name,
            "qdrant_point_id": fe.qdrant_point_id,
            "bbox": {
                "x": fe.bbox_x,
                "y": fe.bbox_y,
                "w": fe.bbox_w,
                "h": fe.bbox_h,
            },
            "landmarks": {
                "left_eye": {"x": fe.landmark_left_eye_x, "y": fe.landmark_left_eye_y},
                "right_eye": {"x": fe.landmark_right_eye_x, "y": fe.landmark_right_eye_y},
                "nose": {"x": fe.landmark_nose_x, "y": fe.landmark_nose_y},
                "left_mouth": {"x": fe.landmark_left_mouth_x, "y": fe.landmark_left_mouth_y},
                "right_mouth": {"x": fe.landmark_right_mouth_x, "y": fe.landmark_right_mouth_y},
            } if fe.landmark_left_eye_x else None,
            "detection_score": fe.detection_score,
            "age": fe.age,
            "gender": fe.gender,
            "created_at": str(fe.created_at) if fe.created_at else None,
        })

    return {"photo_id": photo_id, "face_count": len(results), "faces": results}


# ── Persons ─────────────────────────────────────────────────────


@router.get("/persons")
def list_persons(
    db: Session = Depends(get_db),
):
    persons = db.query(Person).order_by(Person.id).all()
    results = []
    for p in persons:
        face_count = db.query(FaceEncoding).filter(
            FaceEncoding.person_id == p.id
        ).count()
        results.append({
            "id": p.id,
            "name": p.name,
            "cluster_label": p.cluster_label,
            "face_count": face_count,
            "thumbnail_face_id": p.thumbnail_face_id,
            "created_at": str(p.created_at) if p.created_at else None,
        })
    return {"persons": results}


@router.put("/persons/{person_id}")
def update_person(
    person_id: int,
    name: str = Form(None),
    thumbnail_face_id: int = Form(None),
    db: Session = Depends(get_db),
):
    person = db.query(Person).filter(Person.id == person_id).first()
    if not person:
        raise HTTPException(404, "Person not found")
    if name is not None:
        person.name = name
    if thumbnail_face_id is not None:
        face = db.query(FaceEncoding).filter(
            FaceEncoding.id == thumbnail_face_id,
            FaceEncoding.person_id == person_id,
        ).first()
        if not face:
            raise HTTPException(400, "Face does not belong to this person")
        person.thumbnail_face_id = thumbnail_face_id
    db.commit()
    return {"id": person.id, "name": person.name, "thumbnail_face_id": person.thumbnail_face_id}


@router.post("/persons/merge")
def merge_persons(
    source_person_id: int = Form(...),
    target_person_id: int = Form(...),
    db: Session = Depends(get_db),
):
    if source_person_id == target_person_id:
        raise HTTPException(400, "Cannot merge a person with itself")
    source = db.query(Person).filter(Person.id == source_person_id).first()
    target = db.query(Person).filter(Person.id == target_person_id).first()
    if not source or not target:
        raise HTTPException(404, "Person not found")

    db.query(FaceEncoding).filter(
        FaceEncoding.person_id == source_person_id
    ).update({"person_id": target_person_id})
    db.delete(source)
    db.commit()
    return {"merged_into": target_person_id, "deleted_person": source_person_id}


@router.post("/discard-photo-faces")
def discard_photo_faces(
    body: dict,
    db: Session = Depends(get_db),
):
    """
    Purges all detected face encodings and Qdrant face vectors for the given photo(s),
    and cleans up any orphaned people/clusters.
    Does NOT delete photo tags, CLIP vectors, or the photo itself.
    """
    photo_ids = body.get("photo_ids")
    if not photo_ids and "photo_id" in body:
        photo_ids = [body["photo_id"]]

    if not photo_ids:
        raise HTTPException(400, "photo_id or photo_ids list required")

    photo_ids = [int(pid) for pid in photo_ids if str(pid).isdigit()]

    faces = db.query(FaceEncoding).filter(
        FaceEncoding.photo_id.in_(photo_ids)
    ).all()

    qdrant_points = [f.qdrant_point_id for f in faces if f.qdrant_point_id]
    person_ids = list({f.person_id for f in faces if f.person_id is not None})

    # 1. Delete face vectors from Qdrant by photo_id payload filter and explicit points
    qdrant = get_qdrant()
    from qdrant_client.models import Filter, FieldCondition, MatchAny, FilterSelector
    try:
        qdrant.delete(
            collection_name=settings.qdrant_collection,
            points_selector=FilterSelector(
                filter=Filter(
                    must=[FieldCondition(key="photo_id", match=MatchAny(any=photo_ids))]
                )
            ),
        )
    except Exception as exc:
        log.warning("Could not delete face points by payload from Qdrant: %s", exc)

    for pid in qdrant_points:
        try:
            qdrant.delete(
                collection_name=settings.qdrant_collection,
                points_selector=[pid],
            )
        except Exception as exc:
            log.warning("Could not delete face point %s from Qdrant: %s", pid, exc)

    # 2. Delete face encodings from MySQL
    deleted_faces = db.query(FaceEncoding).filter(
        FaceEncoding.photo_id.in_(photo_ids)
    ).delete(synchronize_session=False)

    # 3. Clean up orphaned persons and their clusters
    deleted_persons = 0
    centroid_points_removed = 0
    for pid in person_ids:
        remaining = db.query(FaceEncoding).filter(
            FaceEncoding.person_id == pid
        ).count()
        if remaining == 0:
            clusters = db.query(FaceCluster).filter(FaceCluster.person_id == pid).all()
            for c in clusters:
                if c.centroid_point_id:
                    try:
                        qdrant.delete(
                            collection_name=settings.qdrant_collection + "_centroids",
                            points_selector=[c.centroid_point_id],
                        )
                        centroid_points_removed += 1
                    except Exception as exc:
                        log.warning("Failed to delete centroid %s from Qdrant: %s", c.centroid_point_id, exc)
            db.query(FaceCluster).filter(FaceCluster.person_id == pid).delete()
            db.query(Person).filter(Person.id == pid).delete()
            deleted_persons += 1

    # 4. Mark photos as ignore_faces = 1, scanned_face = 1
    try:
        from app.config import settings as _cfg
        _db_schema = _cfg.effective_db_name
        pids_str = ",".join(str(int(pid)) for pid in photo_ids)
        db.execute(
            text(f"UPDATE `{_db_schema}`.tbl_photos SET ignore_faces = 1, scanned_face = 1 WHERE id IN ({pids_str})")
        )
    except Exception as exc:
        log.warning("Could not update ignore_faces in database: %s", exc)

    db.commit()

    return {
        "status": "success",
        "message": f"Discarded {deleted_faces} face(s) across {len(photo_ids)} photo(s)",
        "deleted_faces": deleted_faces,
        "deleted_persons": deleted_persons,
        "qdrant_points_removed": len(qdrant_points),
        "centroid_points_removed": centroid_points_removed,
    }


@router.post("/delete-by-photo-ids")
def delete_by_photo_ids(
    body: dict,
    db: Session = Depends(get_db),
):
    photo_ids = body.get("photo_ids", [])
    if not photo_ids:
        raise HTTPException(400, "photo_ids list required")

    photo_ids = [int(pid) for pid in photo_ids if str(pid).isdigit()]
    if not photo_ids:
        raise HTTPException(400, "valid integer photo_ids required")

    faces = db.query(FaceEncoding).filter(
        FaceEncoding.photo_id.in_(photo_ids)
    ).all()

    qdrant_points = [f.qdrant_point_id for f in faces]
    person_ids = list({f.person_id for f in faces if f.person_id is not None})

    # Delete from Qdrant
    qdrant = get_qdrant()
    from qdrant_client.models import Filter, FieldCondition, MatchAny, FilterSelector

    # 1. Delete face vectors by photo_id payload filter (guaranteed cleanup even if DB rows were missing)
    try:
        qdrant.delete(
            collection_name=settings.qdrant_collection,
            points_selector=FilterSelector(
                filter=Filter(
                    must=[
                        FieldCondition(
                            key="photo_id",
                            match=MatchAny(any=photo_ids)
                        )
                    ]
                )
            )
        )
    except Exception as exc:
        log.warning("Failed to delete face vectors by photo_id payload: %s", exc)

    # 2. Also delete by explicit point IDs if known
    for pid in qdrant_points:
        if pid:
            try:
                qdrant.delete(
                    collection_name=settings.qdrant_collection,
                    points_selector=[pid],
                )
            except Exception as exc:
                log.warning("Failed to delete point %s from Qdrant: %s", pid, exc)

    # Delete face encodings
    deleted_faces = db.query(FaceEncoding).filter(
        FaceEncoding.photo_id.in_(photo_ids)
    ).delete(synchronize_session=False)

    # Delete orphaned persons (and their clusters)
    deleted_persons = 0
    centroid_points_removed = 0
    for pid in person_ids:
        remaining = db.query(FaceEncoding).filter(
            FaceEncoding.person_id == pid
        ).count()
        if remaining == 0:
            clusters = db.query(FaceCluster).filter(FaceCluster.person_id == pid).all()
            for c in clusters:
                if c.centroid_point_id:
                    try:
                        qdrant.delete(
                            collection_name=settings.qdrant_collection + "_centroids",
                            points_selector=[c.centroid_point_id],
                        )
                        centroid_points_removed += 1
                    except Exception as exc:
                        log.warning("Failed to delete centroid %s from Qdrant: %s", c.centroid_point_id, exc)
            db.query(FaceCluster).filter(FaceCluster.person_id == pid).delete()
            db.query(Person).filter(Person.id == pid).delete()
            deleted_persons += 1

    # Delete photo tags
    try:
        from app.database import PhotoTag
        db.query(PhotoTag).filter(PhotoTag.photo_id.in_(photo_ids)).delete(synchronize_session=False)
    except Exception as exc:
        log.warning("Failed to delete photo tags: %s", exc)

    # 3. Delete photo embeddings (CLIP vectors) from Qdrant
    try:
        qdrant.delete(
            collection_name=settings.qdrant_photo_collection,
            points_selector=FilterSelector(
                filter=Filter(
                    must=[
                        FieldCondition(
                            key="photo_id",
                            match=MatchAny(any=photo_ids)
                        )
                    ]
                )
            )
        )
    except Exception as exc:
        log.warning("Failed to delete photo embeddings by photo_id payload: %s", exc)

    # Delete photo scans
    deleted_scans = db.query(PhotoScan).filter(
        PhotoScan.photo_id.in_(photo_ids)
    ).delete(synchronize_session=False)

    db.commit()

    return {
        "deleted_faces": deleted_faces,
        "deleted_persons": deleted_persons,
        "deleted_scans": deleted_scans,
        "qdrant_points_removed": len(qdrant_points),
        "centroid_points_removed": centroid_points_removed,
    }


@router.post("/{face_id}/reclassify")
def reclassify_face_endpoint(
    face_id: int,
    db: Session = Depends(get_db),
):
    try:
        result = reclassify_face(face_id, db)
        return {"status": "success", "data": result}
    except ValueError as exc:
        raise HTTPException(400, str(exc))


@router.delete("/reset")
def reset_faces(
    db: Session = Depends(get_db),
):
    db.query(FaceEncoding).delete()
    db.query(Person).delete()
    db.commit()

    qdrant = get_qdrant()
    collections = qdrant.get_collections().collections
    existing = {c.name for c in collections}
    if settings.qdrant_collection in existing:
        qdrant.delete_collection(collection_name=settings.qdrant_collection)

    from qdrant_client.models import VectorParams, Distance
    qdrant.create_collection(
        collection_name=settings.qdrant_collection,
        vectors_config=VectorParams(size=512, distance=Distance.COSINE),
    )

    ml_clustering.clear_centroids()
    return {"status": "success", "message": "All face data deleted, Qdrant collection recreated"}


@router.get("/unassigned")
def unassigned_faces(
    db: Session = Depends(get_db),
):
    faces = db.query(FaceEncoding).filter(
        FaceEncoding.person_id.is_(None)
    ).order_by(FaceEncoding.id).all()
    return {
        "face_count": len(faces),
        "faces": [
            {
                "face_id": f.id,
                "photo_id": f.photo_id,
                "bbox": {"x": f.bbox_x, "y": f.bbox_y, "w": f.bbox_w, "h": f.bbox_h},
                "detection_score": f.detection_score,
            }
            for f in faces
        ],
    }


# ── Human-in-the-Loop Refinements ────────────────────────────────

@router.post("/{face_id}/annotate")
def annotate_face(
    face_id: int,
    person_id: int = Form(...),
    action: str = Form(..., description="'confirm' to lock face to person; 'reject' to disallow the assignment"),
    annotated_by: int | None = Form(None),
    db: Session = Depends(get_db),
):
    if action not in ("confirm", "reject"):
        raise HTTPException(400, "Action must be either 'confirm' or 'reject'")

    fe = db.query(FaceEncoding).filter(FaceEncoding.id == face_id).first()
    if not fe:
        raise HTTPException(404, "FaceEncoding not found")

    person = db.query(Person).filter(Person.id == person_id).first()
    if not person:
        raise HTTPException(404, "Person not found")

    # Check if this annotation already exists
    ann = db.query(FaceAnnotation).filter(
        FaceAnnotation.face_encoding_id == face_id,
        FaceAnnotation.person_id == person_id
    ).first()

    if not ann:
        ann = FaceAnnotation(
            face_encoding_id=face_id,
            person_id=person_id,
            action=action,
            annotated_by=annotated_by
        )
        db.add(ann)
    else:
        ann.action = action
        ann.annotated_by = annotated_by

    # For confirm, immediately update the face's person_id mapping
    if action == "confirm":
        fe.person_id = person_id
    elif action == "reject" and fe.person_id == person_id:
        # If rejected, unassign it if it was assigned to this person
        fe.person_id = None

    db.commit()
    return {
        "status": "success",
        "face_id": face_id,
        "person_id": person_id,
        "action": action,
        "assigned_person_id": fe.person_id,
    }


@router.delete("/{face_id}/annotate/{person_id}")
def remove_annotation(
    face_id: int,
    person_id: int,
    db: Session = Depends(get_db),
):
    ann = db.query(FaceAnnotation).filter(
        FaceAnnotation.face_encoding_id == face_id,
        FaceAnnotation.person_id == person_id
    ).first()

    if not ann:
        raise HTTPException(404, "Annotation not found")

    db.delete(ann)
    db.commit()
    return {"status": "success", "message": "Annotation removed successfully"}


@router.get("/{face_id}/annotations")
def get_face_annotations(
    face_id: int,
    db: Session = Depends(get_db),
):
    annotations = db.query(FaceAnnotation).filter(FaceAnnotation.face_encoding_id == face_id).all()
    return {
        "face_id": face_id,
        "annotations": [
            {
                "person_id": a.person_id,
                "action": a.action,
                "annotated_by": a.annotated_by,
                "created_at": str(a.created_at) if a.created_at else None,
            }
            for a in annotations
        ]
    }


@router.post("/{face_id}/metadata")
def update_face_metadata(
    face_id: int,
    gender: str | None = Form(None),
    age: int | None = Form(None),
    emotion: str | None = Form(None),
    db: Session = Depends(get_db),
):
    fe = db.query(FaceEncoding).filter(FaceEncoding.id == face_id).first()
    if not fe:
        raise HTTPException(404, "Face not found")

    if gender is not None:
        fe.gender = gender if gender not in ("", "null") else None
    if age is not None:
        fe.age = age
    if emotion is not None:
        fe.emotion = emotion if emotion not in ("", "null") else None

    db.commit()
    return {
        "status": "success",
        "face_id": face_id,
        "gender": fe.gender,
        "age": fe.age,
        "emotion": fe.emotion,
    }


