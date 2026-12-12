# AI & Machine Learning Microservice (`chege-photos-ml`)

The ML microservice (`ml/`) runs Python 3.12 + FastAPI + `ffmpeg`, pulling all model weights on demand from **`minio://chege-models/`** into ephemeral `/tmp/chege_models` and processing media from **`minio://chege-photos/`** via ephemeral `/tmp/chege_ml_media`.

---

## Multimodal Pipeline Diagram

```mermaid
flowchart LR
    Queue["Redis List\nchege:ml:scan:queue"] --> Worker["FastAPI Async Worker Pool\n(BLPOP + ThreadPool)"]
    Worker --> Fetch["SigV4 Fetch from MinIO\n-> /tmp/chege_ml_media"]
    Fetch --> Split{"Media Type"}

    Split -- Photo --> Faces["InsightFace buffalo_l\n(512-d ArcFace -> Qdrant)"]
    Split -- Photo --> YOLO["YOLOv8n ONNX\n(80 COCO Object Tags -> MySQL)"]
    Split -- Photo --> SigLIP["google/siglip-base-patch16-224\n(768-d Vectors -> Qdrant)"]
    Split -- Photo --> Florence["Microsoft Florence-2-base\n(<MORE_DETAILED_CAPTION> + <OCR> -> MySQL)"]
    Split -- Photo --> NSFW["OpenNSFW ONNX\n(Moderation / Auto-Vault -> MySQL)"]

    Split -- Video --> Whisper["Whisper Large-v3-Turbo\n(ffmpeg + faster-whisper -> MySQL + Qdrant)"]

    Faces & YOLO & SigLIP & Florence & NSFW & Whisper --> Cleanup["unlink(/tmp/chege_ml_media/*)"]
```

---

## Active Model Inventory & Quantization Defaults

| Capability | Default Model | Precision / Quantization | MinIO Key (`chege-models`) | Runtime |
| :--- | :--- | :--- | :--- | :--- |
| **Face Detection & Recognition** | InsightFace `buffalo_l` (`det_10g.onnx`, `w600k_r50.onnx`) | FP32 ONNX | `insightface/buffalo_l/` | ONNX Runtime (CUDA / CPU) |
| **Semantic Visual Search** | `google/siglip-base-patch16-224` | FP32 (CPU) / FP16 (CUDA) | `siglip/google--siglip-base-patch16-224/` | PyTorch (`ML_DEVICE`) |
| **Dense Captioning & OCR** | `microsoft/Florence-2-base` (~230M params) | FP32 (CPU) / FP16 (CUDA) | `florence2/microsoft--Florence-2-base/` | PyTorch (`attn_implementation="eager"`) |
| **Video Speech Transcription** | `Whisper Large-v3-Turbo` (CTranslate2) | **`int8` (CPU default)** / **`float16` (CUDA)** | `whisper/large-v3-turbo/` | `faster-whisper` |
| **Object Tagging** | YOLOv8 Nano (`yolov8n.onnx`, ~3.2M params) | FP32 ONNX | `yolo/yolov8n.onnx` | OpenCV DNN |
| **Safety Moderation** | OpenNSFW ResNet-50 (`open_nsfw.onnx`) | FP32 ONNX | `nsfw/open_nsfw.onnx` | OpenCV DNN / ONNX |

### Why These Defaults & Tradeoffs of Larger Models / Less Quantization
- **Why `int8` & `base`/`nano` defaults:** A family server (1–20 users) often runs CPU-only with 8–16 GB host RAM (`ML_MEM_LIMIT=6g`). Running Whisper in `int8` cuts RAM usage by ~50% and doubles CPU throughput with minimal word-error-rate loss, while `Florence-2-base`, `SigLIP-base`, and `YOLOv8n` keep cold-start and per-photo latency practical on CPU.
- **Benefits of Larger Parameters & Higher Precision (GPU / High-RAM Hosts):**
  - Upgrading `WHISPER_COMPUTE_TYPE` from `int8` → `float16` (auto-enabled on NVIDIA CUDA) improves accuracy on accented speech, noisy audio, and multilingual clips.
  - Swapping `FLORENCE_MODEL_NAME` to `microsoft/Florence-2-large` (~770M params) or `SIGLIP_MODEL_NAME` to larger patch/So400M checkpoints yields finer scene details, sharper OCR on small receipt/document text, and tighter semantic search recall — at the cost of ~2–3x higher VRAM/RAM and slower inference.
- **Automatic Hardware Promotion:** When `scripts/deploy.sh` detects `nvidia-smi` and NVIDIA Container Toolkit, it automatically sets `WHISPER_DEVICE=cuda`, `WHISPER_COMPUTE_TYPE=float16`, `ML_DEVICE=cuda`, builds PyTorch with `cu124`, and attaches `docker-compose.gpu.yml`.

---

## Optional & Future LLM Extensions (Not Bundled by Default)

> **Current Stack Note:** Chege Photos Platform does **not** bundle `llama.cpp`, Ollama, or external frontier LLM SDKs in `docker-compose.yml` today. All active AI runs 100% locally via the 6 vision/audio models above.

If you extend `ml/` for conversational library Q&A, natural-language album curation, or richer reasoning:

### 1. Local GGUF Sidecar (`llama.cpp` / Ollama)
- Attach an internal-only `ollama` or `llama.cpp` container on `chege-photos-net` (never exposed publicly) and call it from `ml/`.
- **Recommended Default Quantization (`Q4_K_M`, 4-bit K-quant medium):** Best balance of quality vs. RAM (~4–5 GB for a 7B–8B model), making it viable on modest self-hosted hardware.
- **Benefits of Larger Parameter Counts (e.g., 14B / 32B) & Less Quantization (`Q6_K` / `Q8_0`):** Lower hallucination on complex multi-photo queries, stronger JSON/structured-output reliability, and better multilingual comprehension — requiring proportionally more RAM/VRAM (10–24+ GB) and a dedicated GPU for interactive latency.

### 2. Opt-In Frontier Model APIs (API Key Required)
- For users who want frontier-grade multimodal reasoning (e.g., Gemini, OpenAI, Anthropic) without local GPU hardware, the decoupled `ml/` service can be configured to route opt-in tasks via an external provider API key stored strictly in `.env` (never committed to Git).
- **Privacy Tradeoff:** Enabling a frontier API sends selected prompts or thumbnails outside your local network to a third-party provider. Keep frontier integrations **strictly opt-in** (disabled by default, excluded for Private Vault media) so the platform preserves its zero-cloud privacy baseline.
