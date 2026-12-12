# Contributing to Chege Photos Platform

Thank you for your interest in **Chege Photos Platform**! This started as a personal hobby project designed to scale to large self-hosted photo libraries, and it is still an active **Work in Progress**. Fellow developers, testers, and tinkerers are very welcome to help build and improve it.

## Architecture & Boundaries
- **Two-Repo Isolation:** Backend services (`caddy`, `web` PHP 8.4.28 FPM, `ml` FastAPI, `mysql`, `redis`, `qdrant`, `minio`, `dozzle`) live in `Chege-Photos-Platform`. The native Kotlin Android client lives in [Chege-Photos-App](https://github.com/Niccher/Chege-Photos-App) and communicates **exclusively** with the WebApp REST API (`/api/v1/` via Caddy).
- **Stateless Compute:** Never write persistent user media or model weights to host container volumes. Media belongs in `minio://chege-photos/`, AI weights belong in `minio://chege-models/`, and cold backups belong in `minio://chege-backups/`.
- **Privacy & Sanitization:** Never commit `.env`, `.env.local`, real credentials, personal emails, or machine-specific filesystem paths. Use `admin@example.com` and `path/to/project` in examples.

## Branching & Development Workflow
This repository uses a two-branch model:
- `main` — stable release branch.
- `dev` — active integration/staging branch where all work is staged before opening a Merge/Pull Request into `main`.

1. Fork the repository and branch from `dev` (`git checkout -b feat/your-feature dev`).
2. Copy `.env.example` to `.env` and run `bash scripts/deploy-local.sh` (or `bash scripts/deploy.sh`).
3. Make your changes and run local verification checks:
   - PHP: `docker compose exec web find app/ -name "*.php" -exec php -l {} \;`
   - Python: `python3 -m py_compile ml/app/*.py`
   - Docs: `python3 scripts/lint-docs.py .`
4. Update relevant pages under `docs/` and keep `README.md` focused on setup and running.
5. Open a Pull Request targeting **`dev`** describing what changed and how you verified it.

For deeper engineering conventions and Definition of Done, see [docs/engineering/contributing.md](docs/engineering/contributing.md).
