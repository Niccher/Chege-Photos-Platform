from __future__ import annotations

import logging

from sqlalchemy import (
    Column, Integer, String, Float, DateTime, ForeignKey, create_engine, Text,
)
from sqlalchemy.orm import sessionmaker, declarative_base, relationship
from sqlalchemy.sql import func
from qdrant_client import QdrantClient

from app.config import settings

log = logging.getLogger("ml_chege_photos.database")

# ── SQLAlchemy ──────────────────────────────────────────────────

engine = create_engine(settings.database_url, pool_pre_ping=True, pool_size=5)
SessionLocal = sessionmaker(autocommit=False, autoflush=False, bind=engine)
Base = declarative_base()


def get_db():
    db = SessionLocal()
    try:
        yield db
    finally:
        db.close()


def init_db():
    Base.metadata.create_all(bind=engine)


# ── Models ──────────────────────────────────────────────────────


class FaceEncoding(Base):
    __tablename__ = "tbl_face_encodings"

    id = Column(Integer, primary_key=True)
    photo_id = Column(Integer, nullable=False, index=True)
    person_id = Column(Integer, ForeignKey("tbl_people.id"), nullable=True, index=True)
    qdrant_point_id = Column(String(36), unique=True, nullable=False)
    bbox_x = Column(Float, nullable=False)
    bbox_y = Column(Float, nullable=False)
    bbox_w = Column(Float, nullable=False)
    bbox_h = Column(Float, nullable=False)
    landmark_left_eye_x = Column(Float, nullable=True)
    landmark_left_eye_y = Column(Float, nullable=True)
    landmark_right_eye_x = Column(Float, nullable=True)
    landmark_right_eye_y = Column(Float, nullable=True)
    landmark_nose_x = Column(Float, nullable=True)
    landmark_nose_y = Column(Float, nullable=True)
    landmark_left_mouth_x = Column(Float, nullable=True)
    landmark_left_mouth_y = Column(Float, nullable=True)
    landmark_right_mouth_x = Column(Float, nullable=True)
    landmark_right_mouth_y = Column(Float, nullable=True)
    detection_score = Column(Float, nullable=True)
    model_version = Column(String(255), nullable=True, index=True)   # e.g. "buffalo_l"
    face_image_path = Column(String(500), nullable=True)
    age = Column(Integer, nullable=True)
    gender = Column(String(10), nullable=True)
    emotion = Column(String(50), nullable=True)
    created_at = Column(DateTime, server_default=func.now())

    person = relationship("Person", back_populates="faces",
                          foreign_keys=[person_id])


class Person(Base):
    __tablename__ = "tbl_people"

    id = Column(Integer, primary_key=True)
    user_id = Column(Integer, nullable=True, index=True)
    name = Column(String(255), nullable=True)
    thumbnail_face_id = Column(Integer, ForeignKey("tbl_face_encodings.id"), nullable=True)
    cluster_label = Column(Integer, nullable=True)
    created_at = Column(DateTime, server_default=func.now())
    updated_at = Column(DateTime, server_default=func.now(), onupdate=func.now())

    faces = relationship("FaceEncoding", back_populates="person",
                         foreign_keys=[FaceEncoding.person_id])


class PhotoTag(Base):
    __tablename__ = "tbl_photo_tags"

    id = Column(Integer, primary_key=True)
    photo_id = Column(Integer, nullable=False, index=True)
    tag = Column(String(100), nullable=False, index=True)
    category = Column(String(32), nullable=False, default="objects", server_default="objects", index=True)
    source = Column(String(32), nullable=False, default="yolov8n", server_default="yolov8n", index=True)
    confidence = Column(Float, nullable=False)
    created_at = Column(DateTime, server_default=func.now())


# ── Qdrant ──────────────────────────────────────────────────────

_qdrant_client: QdrantClient | None = None


def get_qdrant() -> QdrantClient:
    global _qdrant_client
    if _qdrant_client is None:
        import warnings
        with warnings.catch_warnings():
            warnings.simplefilter("ignore")
            _qdrant_client = QdrantClient(
                host=settings.effective_qdrant_host,
                port=settings.effective_qdrant_port,
                prefer_grpc=False,
            )
    return _qdrant_client


def ensure_qdrant_collection():
    client = get_qdrant()
    collections = client.get_collections().collections
    existing = {c.name for c in collections}

    from qdrant_client.models import VectorParams, Distance, PayloadSchemaType

    if settings.qdrant_collection not in existing:
        client.create_collection(
            collection_name=settings.qdrant_collection,
            vectors_config=VectorParams(size=512, distance=Distance.COSINE),
        )

    # Ensure photo_embeddings matches SigLIP 768-d vector size (clean cutover, no legacy 512-d CLIP)
    target_photo_dim = int(getattr(settings, "siglip_vector_size", 768))
    if settings.qdrant_photo_collection in existing:
        try:
            col_info = client.get_collection(settings.qdrant_photo_collection)
            current_dim = getattr(col_info.config.params.vectors, "size", None)
            if current_dim is not None and int(current_dim) != target_photo_dim:
                client.delete_collection(settings.qdrant_photo_collection)
                existing.discard(settings.qdrant_photo_collection)
        except Exception:
            pass

    if settings.qdrant_photo_collection not in existing:
        client.create_collection(
            collection_name=settings.qdrant_photo_collection,
            vectors_config=VectorParams(size=target_photo_dim, distance=Distance.COSINE),
        )

    centroids_col = settings.qdrant_collection + "_centroids"
    if centroids_col not in existing:
        try:
            client.create_collection(
                collection_name=centroids_col,
                vectors_config=VectorParams(size=512, distance=Distance.COSINE),
            )
        except Exception as exc:
            log.debug("Centroids collection creation skipped or already exists: %s", exc)

    # Ensure payload indexes for high-speed multi-tenant isolation and fast deletion
    for col in (settings.qdrant_collection, settings.qdrant_photo_collection):
        for field in ("user_id", "photo_id"):
            try:
                client.create_payload_index(
                    collection_name=col,
                    field_name=field,
                    field_schema=PayloadSchemaType.INTEGER,
                )
            except Exception as exc:
                log.debug("Payload index %s on %s skipped or already exists: %s", field, col, exc)

    try:
        client.create_payload_index(
            collection_name=centroids_col,
            field_name="user_id",
            field_schema=PayloadSchemaType.INTEGER,
        )
    except Exception as exc:
        log.debug("Payload index user_id on centroids skipped or already exists: %s", exc)
