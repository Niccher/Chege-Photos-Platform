from __future__ import annotations

import logging
from pathlib import Path

import numpy as np
from PIL import Image, ImageOps

log = logging.getLogger("ml_chege_photos.image_io")

try:
    import pillow_heif

    pillow_heif.register_heif_opener()
except Exception:
    pass


def load_rgb_image(path: str | Path) -> Image.Image:
    """
    Open an image file safely, apply EXIF orientation transpose, convert to RGB,
    and close the underlying file handle immediately.
    """
    with Image.open(path) as raw:
        transposed = ImageOps.exif_transpose(raw)
        return transposed.convert("RGB")


def load_bgr_array(path: str | Path) -> np.ndarray:
    """
    Load an image as an EXIF-corrected OpenCV BGR numpy array (H, W, 3).
    """
    rgb = np.asarray(load_rgb_image(path), dtype=np.uint8)
    return rgb[:, :, ::-1].copy()
