# Security Policy

## Supported Versions

Only the latest release on the `main` branch receives security updates.

| Version | Supported |
| :--- | :---: |
| `main` (latest) | Yes |
| Older releases | No |

## Reporting a Vulnerability

**Please do not report security vulnerabilities via public GitHub issues.**

Instead, report them privately using GitHub's **Security Advisories** feature:
1. Go to the **Security** tab of this repository.
2. Click **Report a vulnerability** to open a private advisory draft.
3. Include:
   - Affected component (`web/`, `ml/`, `Caddyfile`, `docker-compose.yml`, or `scripts/`)
   - Steps to reproduce or minimal proof of concept
   - Potential impact and any suggested remediation

We aim to acknowledge reports within **48 hours** and publish a fix or mitigation plan as quickly as possible.

## Deployment Security Baseline

- Always provision unique secrets with `bash scripts/init-env.sh` before running `docker compose up` (never use `.env.example` sample values in production).
- Keep backing services (`mysql`, `redis`, `qdrant`, `minio`, `ml`, `dozzle`) bound to `127.0.0.1` and never expose `/ml/*` publicly.
- Serve `/logs*` exclusively over HTTPS behind Caddy `basic_auth`.
