# Local Verification & Quality Checks

Quality checks, automated tests, and documentation verification for **Chege Photos Platform**.

> **Standard Git Repo Policy:** This repository intentionally omits `.github/` CI workflows and Dependabot configs to remain a clean, portable, provider-agnostic Git repository. Run the verification suite locally before pushing to `dev` or opening a Merge Request into `main`.

---

## 1. Documentation Quality Linter

```bash
python3 scripts/lint-docs.py .
```
Validates `README.md` line limits, dual-audience separation, and internal Markdown links across `docs/`.

---

## 2. PHP Syntax & Unit Tests (`web/`)

```bash
# Validate PHP syntax across web/app
docker compose exec -T web find app/ -name "*.php" -exec php -l {} \;

# Run PHPUnit test suite inside the web container
docker compose exec -T web ./vendor/bin/phpunit
```

---

## 3. Python ML Syntax & Tests (`ml/`)

```bash
# Compile-check Python modules
python3 -m py_compile ml/app/*.py

# Run pytest inside the ml container (when tests are present)
docker compose exec -T ml pytest
```

---

## 4. Compose Configuration Validation

```bash
docker compose config --quiet
```
