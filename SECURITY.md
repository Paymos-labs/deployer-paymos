# Security Policy

## Reporting a Vulnerability

If you discover a security vulnerability in `deployer-paymos` or its Deployer v8
contrib recipe (`contrib/paymos.php`), please report it privately to:

- Email: `security@paymos.io`

Please include reproduction steps, affected PHP / Deployer versions, and any
relevant details so we can investigate and address the issue promptly. Do not
open public GitHub issues for undisclosed security vulnerabilities.

## Security Guarantees

- **Zero secret leakage:** API keys, API secrets, webhook secrets, authorization
  tokens, webhook signatures, and ANSI/control sequences are redacted in linear
  `O(N)` time before writing output or throwing deployment exceptions.
- **Payment-key-only scope:** `paymos:check-api` and `paymos:check-project`
  strictly require Payment keys (`pk_live_*` / `pk_test_*`) paired with matching
  `sk_live_*` / `sk_test_*` secrets and explicitly reject Payout (`rk_*`) and
  widget (`wgt_*`) keys.
- **API origin lock:** Requests are locked to `https://api.paymos.io` unless
  `paymos_allow_loopback_http` is explicitly set to strict boolean `true` for
  canonical loopback testing (`127.0.0.1`, `localhost`, `[::1]`).
- **SSRF & redirect defense:** `paymos:verify-webhook` enforces HTTPS, refuses
  `paymos.io` / `*.paymos.io`, blocks private/loopback/link-local/cloud-metadata
  IP ranges (including IPv4-mapped IPv6, NAT64, 6to4, and obfuscated numeric
  IPv4 forms), pins resolved public IPs, disables redirects (`CURLOPT_FOLLOWLOCATION = false`),
  verifies TLS certificates, and caps HTTP responses at `1 MiB`.
