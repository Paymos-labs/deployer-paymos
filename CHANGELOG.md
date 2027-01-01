# Changelog

All notable changes to `deployer-paymos` will be documented in this file.

## [Unreleased]

## [1.0.1] - 2027-01-01

- fix(plugins): normalize LF contract SHA-256 across 38 plugins and dynamic POM JAR versions in 8 Java CIs

## [1.0.0] - 2026-12-20

### Added

- Deployer v8 contrib recipe `contrib/paymos.php` with three deployment verification tasks:
  - `paymos:check-api` — verifies Payment API credentials (`pk_live_*`/`pk_test_*` + matching `sk_live_*`/`sk_test_*`) and connectivity against `https://api.paymos.io` via canonical HMAC-SHA256 signed `GET /v1/invoices?limit=1`.
  - `paymos:check-project` — verifies invoice list access for a configured `paymos_project_id` (`prj_*`) via RFC 3986 canonically signed `GET /v1/invoices?limit=1&project_id=<prj>`.
  - `paymos:verify-webhook` — verifies deployed merchant webhook endpoints reject invalid `X-Webhook-Signature` probes (`400`/`401`/`403`), with optional validly signed synthetic test probe (`2xx`).
- Generated Deployer documentation page `docs/contrib/paymos.md` via upstream `php bin/docgen`.
- Full conformance test suite pinning all 20/20 canonical Paymos signing and webhook vectors, SSRF/host-lock guards, key validation, hostile `O(N)` secret/ANSI redaction, and live loopback HTTP task integration tests.
