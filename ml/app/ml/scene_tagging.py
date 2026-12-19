from __future__ import annotations

import logging
import threading
from dataclasses import dataclass
from typing import Sequence, TypedDict

import numpy as np

from app.config import settings

log = logging.getLogger("ml_chege_photos.scene_tagging")


class SceneTagResult(TypedDict):
    tag: str
    category: str
    source: str
    confidence: float


@dataclass(frozen=True)
class TaxonomyLabel:
    tag: str
    category: str
    prompts: tuple[str, ...]


# Curated 72-label taxonomy complementing YOLOv8n's 80 COCO object classes.
# Each label averages 2-3 phrasing prompts into one normalized SigLIP vector
# for strong precision without creating redundant synonym tags in /explore.
SCENE_TAXONOMY: tuple[TaxonomyLabel, ...] = (
    # ── Geography & Nature (25) ─────────────────────────────────
    TaxonomyLabel("hills", "geography", ("a photo of rolling hills", "a scenic hillside landscape", "green hills and valleys")),
    TaxonomyLabel("mountains", "geography", ("a photo of tall mountains", "mountain peaks landscape", "a scenic mountain range")),
    TaxonomyLabel("beach", "geography", ("a photo of a sandy beach", "coastal shoreline beach view", "people relaxing on a beach")),
    TaxonomyLabel("ocean", "geography", ("a photo of the ocean sea", "open ocean water horizon", "waves on the sea")),
    TaxonomyLabel("lake", "geography", ("a photo of a calm lake", "scenic lakeside water view", "trees reflecting in a lake")),
    TaxonomyLabel("river", "geography", ("a photo of a flowing river", "a scenic river stream landscape", "riverbank and water")),
    TaxonomyLabel("waterfall", "geography", ("a photo of a waterfall", "cascading water down rocks", "scenic waterfall in nature")),
    TaxonomyLabel("forest", "geography", ("a photo of a dense forest", "woodland trees and foliage", "a walk through a green forest")),
    TaxonomyLabel("valley", "geography", ("a photo of a scenic valley", "wide green valley landscape", "valley between hills or mountains")),
    TaxonomyLabel("desert", "geography", ("a photo of a dry desert", "sand dunes and arid landscape", "desert terrain under the sun")),
    TaxonomyLabel("savannah", "geography", ("a photo of an African savannah", "open grassland plains with acacia trees", "wide savannah landscape")),
    TaxonomyLabel("farmland", "geography", ("a photo of agricultural farmland", "green crop fields and rural farm", "countryside pasture and farm")),
    TaxonomyLabel("garden", "geography", ("a photo of a lush garden", "backyard flower and plant garden", "botanical garden pathway")),
    TaxonomyLabel("flowers", "geography", ("a close-up photo of colorful flowers", "blooming flower bouquet or petals", "wildflowers in nature")),
    TaxonomyLabel("sunset", "geography", ("a photo of a colorful sunset", "orange and golden sky at sunset", "sun setting on the horizon")),
    TaxonomyLabel("sunrise", "geography", ("a photo of a morning sunrise", "early dawn sunlight over horizon", "golden hour sunrise sky")),
    TaxonomyLabel("night sky", "geography", ("a photo of the starry night sky", "moon and stars at night", "astrophotography night sky")),
    TaxonomyLabel("clouds", "geography", ("a photo of dramatic clouds in the sky", "blue sky with fluffy white clouds", "overcast cloudy sky")),
    TaxonomyLabel("rain", "geography", ("a photo taken in the rain", "raindrops on wet streets or windows", "rainy weather outdoor scene")),
    TaxonomyLabel("snow", "geography", ("a photo of snow-covered landscape", "winter snowfall and white snow", "snowy outdoor scene")),
    TaxonomyLabel("cityscape", "geography", ("a photo of a city cityscape", "urban buildings and downtown streets", "aerial or street view of a city")),
    TaxonomyLabel("rural village", "geography", ("a photo of a rural village", "countryside homes and village paths", "small rural town scenery")),
    TaxonomyLabel("bridge", "geography", ("a photo of a bridge over water or road", "architectural suspension or stone bridge", "scenic bridge structure")),
    TaxonomyLabel("road", "geography", ("a photo of an open road or highway", "scenic winding road through nature", "asphalt street stretching ahead")),
    TaxonomyLabel("skyline", "geography", ("a photo of a city skyline", "tall skyscrapers against the sky", "distant metropolitan skyline")),
    # ── Pets & Wildlife (12) ────────────────────────────────────
    TaxonomyLabel("dog", "pets", ("a photo of a dog", "a pet dog outdoors or indoors", "canine companion portrait")),
    TaxonomyLabel("cat", "pets", ("a photo of a cat", "a domestic house cat", "feline pet portrait")),
    TaxonomyLabel("puppy", "pets", ("a photo of a cute puppy", "a young baby dog puppy", "playful small puppy")),
    TaxonomyLabel("kitten", "pets", ("a photo of a cute kitten", "a small baby cat kitten", "playful fluffy kitten")),
    TaxonomyLabel("pet", "pets", ("a photo of a beloved household pet", "a person cuddling with a pet animal", "domestic animal companion")),
    TaxonomyLabel("bird", "pets", ("a photo of a bird", "wild bird perched or flying", "colorful bird in nature")),
    TaxonomyLabel("horse", "pets", ("a photo of a horse", "horses grazing or riding outdoors", "equine animal portrait")),
    TaxonomyLabel("wildlife", "pets", ("a photo of wild animals in nature", "wildlife photography in natural habitat", "wild animal outdoors")),
    TaxonomyLabel("safari", "pets", ("a photo from a wildlife safari", "elephants giraffes lions or zebras on safari", "game drive safari wildlife")),
    TaxonomyLabel("farm animal", "pets", ("a photo of farm animals", "cows goats sheep or chickens on a farm", "livestock grazing in a pasture")),
    TaxonomyLabel("fish", "pets", ("a photo of fish swimming", "colorful aquarium or underwater fish", "marine fish in water")),
    TaxonomyLabel("butterfly", "pets", ("a photo of a butterfly", "close-up butterfly on a flower", "colorful winged insect in nature")),
    # ── Moments & Activities (20) ───────────────────────────────
    TaxonomyLabel("family gathering", "moments", ("a photo of a family gathering", "family members smiling together", "relatives spending time together")),
    TaxonomyLabel("wedding", "moments", ("a photo of a wedding ceremony", "bride and groom wedding celebration", "wedding guests and reception")),
    TaxonomyLabel("birthday", "moments", ("a photo of a birthday party", "birthday cake with lit candles", "celebrating someone's birthday")),
    TaxonomyLabel("graduation", "moments", ("a photo of a graduation ceremony", "graduates wearing academic cap and gown", "celebrating school or university graduation")),
    TaxonomyLabel("party", "moments", ("a photo of a festive party", "friends celebrating at a party", "social celebration with music and lights")),
    TaxonomyLabel("dinner", "moments", ("a photo of a dinner meal", "plates of food served at a dinner table", "people enjoying dinner together")),
    TaxonomyLabel("restaurant", "moments", ("a photo inside a restaurant or cafe", "dining out at a restaurant table", "restaurant ambiance and food")),
    TaxonomyLabel("cooking", "moments", ("a photo of cooking food in a kitchen", "preparing ingredients or grilling food", "homemade meal being cooked")),
    TaxonomyLabel("coffee", "moments", ("a photo of a cup of coffee or tea", "latte art coffee mug on a table", "coffee shop drink")),
    TaxonomyLabel("hiking", "moments", ("a photo of hiking on a mountain trail", "hikers walking outdoors with backpacks", "scenic nature hiking path")),
    TaxonomyLabel("camping", "moments", ("a photo of camping outdoors", "camping tent and campfire in nature", "outdoor campsite adventure")),
    TaxonomyLabel("swimming", "moments", ("a photo of swimming in a pool or sea", "people swimming and splashing in water", "swimming pool leisure")),
    TaxonomyLabel("sports", "moments", ("a photo of playing sports", "athletic game on a field or court", "fitness workout or sporting match")),
    TaxonomyLabel("concert", "moments", ("a photo of a live music concert", "stage lights and crowd at a concert", "musicians performing live on stage")),
    TaxonomyLabel("travel", "moments", ("a photo from a vacation travel trip", "tourist sightseeing at a destination", "luggage or scenic travel memory")),
    TaxonomyLabel("road trip", "moments", ("a photo taken on a road trip", "view from a car driving on a scenic highway", "friends traveling by car")),
    TaxonomyLabel("shopping", "moments", ("a photo of shopping at a store or market", "retail mall shops or outdoor market stalls", "shopping bags and storefront")),
    TaxonomyLabel("working", "moments", ("a photo of working on a laptop at a desk", "person studying or working in an office", "workspace with computer and notebook")),
    TaxonomyLabel("selfie", "moments", ("a close-up selfie portrait of a person", "friends taking a smartphone selfie together", "handheld front-camera selfie")),
    TaxonomyLabel("group photo", "moments", ("a posed group photo of several people", "friends or colleagues standing together smiling", "large group portrait")),
    # ── Places & Documents (15) ─────────────────────────────────
    TaxonomyLabel("home interior", "places", ("a photo of a home living room interior", "cozy indoor house room furniture", "residential interior decor")),
    TaxonomyLabel("kitchen", "places", ("a photo of a home kitchen", "kitchen countertops stove and appliances", "indoor cooking space")),
    TaxonomyLabel("office", "places", ("a photo of an office workplace", "desks monitors and chairs in an office", "modern conference room or workspace")),
    TaxonomyLabel("church", "places", ("a photo of a church building", "Christian cathedral chapel or church interior", "church architecture and cross")),
    TaxonomyLabel("mosque", "places", ("a photo of a mosque building", "Islamic mosque dome and minarets", "mosque architecture and courtyard")),
    TaxonomyLabel("school", "places", ("a photo of a school or university campus", "classroom desks or academic building", "students on school grounds")),
    TaxonomyLabel("stadium", "places", ("a photo of a sports stadium", "large arena with tiered seating and pitch", "crowded stadium venue")),
    TaxonomyLabel("airport", "places", ("a photo at an airport terminal", "airplanes on the runway or boarding gate", "airport lounge and travel departure")),
    TaxonomyLabel("historic building", "places", ("a photo of a historic monument or castle", "ancient architecture landmark building", "heritage museum or historical site")),
    TaxonomyLabel("street", "places", ("a photo of a city street", "sidewalk storefronts and urban street scene", "pedestrians and buildings along a street")),
    TaxonomyLabel("park", "places", ("a photo of a public city park", "green lawn trees benches and park walkway", "outdoor recreational park")),
    TaxonomyLabel("receipt", "places", ("a photo of a printed paper receipt", "store purchase invoice or bill", "close-up thermal paper receipt")),
    TaxonomyLabel("document", "places", ("a photo of a printed text document", "paper form certificate or letter page", "scanned document page")),
    TaxonomyLabel("whiteboard", "places", ("a photo of a classroom or office whiteboard", "handwritten notes and diagrams on a whiteboard", "chalkboard or presentation slide")),
    TaxonomyLabel("screenshot", "places", ("a digital smartphone or computer screenshot", "mobile app interface or chat screenshot", "webpage or screen capture image")),
)

_cache_lock = threading.Lock()
_cached_text_matrix: np.ndarray | None = None
_cached_logit_scale: float = 115.0
_cached_logit_bias: float = -12.9


def get_taxonomy_summary() -> list[dict[str, str]]:
    """Return serializable metadata for all configured SigLIP scene taxonomy labels."""
    return [{"tag": item.tag, "category": item.category} for item in SCENE_TAXONOMY]


def _ensure_prompt_cache() -> tuple[np.ndarray, float, float]:
    """
    Lazily encodes all taxonomy prompts once with SigLIP's text encoder and caches
    an L2-normalized (N, D) float32 matrix plus SigLIP's learned logit_scale & logit_bias.
    """
    global _cached_text_matrix, _cached_logit_scale, _cached_logit_bias

    if _cached_text_matrix is not None:
        return _cached_text_matrix, _cached_logit_scale, _cached_logit_bias

    with _cache_lock:
        if _cached_text_matrix is not None:
            return _cached_text_matrix, _cached_logit_scale, _cached_logit_bias

        import torch
        from app.ml.semantic_search import get_siglip_model_and_processor

        model, processor = get_siglip_model_and_processor()
        device = next(model.parameters()).device

        # Flatten all prompt variations so we encode them in a single batched pass
        flat_prompts: list[str] = []
        slices: list[tuple[int, int]] = []
        for item in SCENE_TAXONOMY:
            start = len(flat_prompts)
            flat_prompts.extend(item.prompts)
            slices.append((start, len(flat_prompts)))

        all_vecs: list[np.ndarray] = []
        batch_size = 64
        for idx in range(0, len(flat_prompts), batch_size):
            batch = flat_prompts[idx : idx + batch_size]
            inputs = processor(text=batch, return_tensors="pt", padding="max_length", truncation=True)
            inputs = {k: v.to(device) for k, v in inputs.items()}
            with torch.no_grad():
                feats = model.get_text_features(**inputs)
                if hasattr(feats, "pooler_output"):
                    feats = feats.pooler_output
                feats = feats / feats.norm(dim=-1, keepdim=True).clamp(min=1e-12)
            all_vecs.append(feats.detach().cpu().numpy().astype(np.float32))

        prompt_matrix = np.concatenate(all_vecs, axis=0)

        # Average prompt variations per label and re-normalize to unit length
        label_vecs = np.zeros((len(SCENE_TAXONOMY), prompt_matrix.shape[1]), dtype=np.float32)
        for i, (start, end) in enumerate(slices):
            mean_vec = prompt_matrix[start:end].mean(axis=0)
            norm = float(np.linalg.norm(mean_vec))
            label_vecs[i] = mean_vec / max(norm, 1e-12)

        scale = 115.0
        bias = -12.9
        if hasattr(model, "logit_scale") and model.logit_scale is not None:
            scale = float(model.logit_scale.detach().exp().cpu().item())
        if hasattr(model, "logit_bias") and model.logit_bias is not None:
            bias = float(model.logit_bias.detach().cpu().item())

        _cached_text_matrix = label_vecs
        _cached_logit_scale = scale
        _cached_logit_bias = bias
        log.info(
            "Cached SigLIP scene taxonomy (%d labels, %d prompts, scale=%.2f, bias=%.2f).",
            len(SCENE_TAXONOMY),
            len(flat_prompts),
            scale,
            bias,
        )
        return _cached_text_matrix, _cached_logit_scale, _cached_logit_bias


def _sigmoid(x: np.ndarray) -> np.ndarray:
    clipped = np.clip(x, -40.0, 40.0)
    return 1.0 / (1.0 + np.exp(-clipped))


def score_vectors_against_matrix(
    image_vectors: np.ndarray,
    text_matrix: np.ndarray,
    logit_scale: float,
    logit_bias: float,
    threshold: float | None = None,
    max_tags: int | None = None,
) -> list[list[SceneTagResult]]:
    """
    Pure numpy multi-label scorer: maps a (B, D) batch of image vectors to
    calibrated per-label probabilities using SigLIP's sigmoid head.
    """
    thresh = settings.scene_tag_threshold if threshold is None else float(threshold)
    cap = settings.scene_tag_max_per_photo if max_tags is None else int(max_tags)

    vecs = np.asarray(image_vectors, dtype=np.float32)
    if vecs.ndim == 1:
        vecs = vecs.reshape(1, -1)

    norms = np.linalg.norm(vecs, axis=1, keepdims=True)
    vecs = vecs / np.maximum(norms, 1e-12)

    logits = (vecs @ text_matrix.T) * float(logit_scale) + float(logit_bias)
    probs = _sigmoid(logits)

    batch_results: list[list[SceneTagResult]] = []
    for row in probs:
        candidates = np.where(row >= thresh)[0]
        if candidates.size == 0:
            batch_results.append([])
            continue

        # Sort highest confidence first and enforce per-photo tag cap
        ordered = candidates[np.argsort(row[candidates])[::-1]]
        if cap > 0:
            ordered = ordered[:cap]

        tags: list[SceneTagResult] = []
        for idx in ordered:
            item = SCENE_TAXONOMY[int(idx)]
            tags.append({
                "tag": item.tag,
                "category": item.category,
                "source": "siglip",
                "confidence": round(float(row[int(idx)]), 4),
            })
        batch_results.append(tags)

    return batch_results


def classify_embedding(
    image_vector: Sequence[float] | np.ndarray,
    threshold: float | None = None,
    max_tags: int | None = None,
) -> list[SceneTagResult]:
    """Classify a single 768-d SigLIP image embedding into zero-shot scene/geography/pet/moment tags."""
    text_matrix, scale, bias = _ensure_prompt_cache()
    vec = np.asarray(image_vector, dtype=np.float32)
    if vec.ndim != 1 or vec.shape[0] != text_matrix.shape[1]:
        log.warning(
            "Skipping SigLIP scene tagging due to vector dim mismatch: got %s, expected (%d,)",
            vec.shape,
            text_matrix.shape[1],
        )
        return []
    return score_vectors_against_matrix(
        vec.reshape(1, -1),
        text_matrix=text_matrix,
        logit_scale=scale,
        logit_bias=bias,
        threshold=threshold,
        max_tags=max_tags,
    )[0]


def classify_embeddings_batch(
    image_vectors: Sequence[Sequence[float]] | np.ndarray,
    threshold: float | None = None,
    max_tags: int | None = None,
) -> list[list[SceneTagResult]]:
    """Classify a batch of 768-d SigLIP embeddings in a single matrix multiply."""
    if len(image_vectors) == 0:
        return []
    text_matrix, scale, bias = _ensure_prompt_cache()
    arr = np.asarray(image_vectors, dtype=np.float32)
    if arr.ndim != 2 or arr.shape[1] != text_matrix.shape[1]:
        raise ValueError(f"Expected (B, {text_matrix.shape[1]}) vectors, got {arr.shape}")
    return score_vectors_against_matrix(
        arr,
        text_matrix=text_matrix,
        logit_scale=scale,
        logit_bias=bias,
        threshold=threshold,
        max_tags=max_tags,
    )
