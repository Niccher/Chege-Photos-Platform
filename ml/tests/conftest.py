from __future__ import annotations

import os
import sys
from pathlib import Path

# Ensure `ml/` is importable when pytest runs from repo root or `ml/`
ML_ROOT = Path(__file__).resolve().parent.parent
if str(ML_ROOT) not in sys.path:
    sys.path.insert(0, str(ML_ROOT))

os.environ.setdefault("ML_API_KEY", "ci-test-ml-key")
os.environ.setdefault("DB_PASSWORD", "ci-test-db-password")
