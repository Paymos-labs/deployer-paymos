# Deployer v8 Paymos Recipe (`deployer-paymos`)

Zero-dependency PHP 8.3+ [Deployer v8](https://deployer.org) contrib recipe for
verifying [Paymos](https://paymos.io/) API credentials, project access, and
deployed merchant webhook signature handling during PHP deployments (Laravel,
Symfony, WooCommerce, WHMCS, Magento, Shopware).

Paymos is a custodial crypto payment processor supporting 4 stablecoins
(`USDT`, `USDC`, `USD1`, `DAI`) and gold-backed `XAUT` across 13 mainnet
deposit networks and 11 mainnet withdrawal networks (`NEAR` and `SUI` are
deposit-only). Both Production (`pk_live_*`) and Sandbox (`pk_test_*`) keys use
the single API origin `https://api.paymos.io`.

## Tasks

| Task | Purpose |
| --- | --- |
| `paymos:check-api` | Verifies Payment API credentials (`pk_live_*`/`pk_test_*` + matching `sk_live_*`/`sk_test_*`) and connectivity via canonical HMAC-SHA256 signed `GET /v1/invoices?limit=1`. |
| `paymos:check-project` | Verifies invoice list access for `paymos_project_id` (`prj_*`) via RFC 3986 canonically signed `GET /v1/invoices?limit=1&project_id=<prj>`. |
| `paymos:verify-webhook` | Sends an intentionally invalid `X-Webhook-Signature` probe to `paymos_webhook_url` and requires a `400`/`401`/`403` rejection (catches misconfigured deployments with disabled verification), plus an optional validly signed synthetic test probe (`2xx`). |

## Usage in `deploy.php`

```php
<?php

namespace Deployer;

require 'contrib/paymos.php';

set('paymos_api_key', fn () => getenv('PAYMOS_API_KEY') ?: '');
set('paymos_api_secret', fn () => getenv('PAYMOS_API_SECRET') ?: '');
set('paymos_project_id', fn () => getenv('PAYMOS_PROJECT_ID') ?: '');
set('paymos_webhook_url', 'https://shop.example.com/webhooks/paymos');

before('deploy:symlink', 'paymos:check-api');
before('deploy:symlink', 'paymos:check-project');
after('deploy:symlink', 'paymos:verify-webhook');
```

To also send a validly signed synthetic test probe during `paymos:verify-webhook`:

```php
set('paymos_webhook_secret', fn () => getenv('PAYMOS_WEBHOOK_SECRET') ?: '');
set('paymos_webhook_send_signed_probe', true);
```

## Security Controls

- **Canonical HMAC-SHA256 request signing:** Signs `{timestamp}\n{METHOD}\n{path}\n{query}\n{body_hash}` with empty body hash `""` (never `sha256("")`), Base64 digest, `Authorization: HMAC-SHA256 <api_key>:<signature>`, and `X-Request-Timestamp`.
- **Payment-key enforcement:** Accepts only `pk_live_*`/`pk_test_*` paired with matching `sk_live_*`/`sk_test_*`; rejects Payout (`rk_*`), widget (`wgt_*`), and mismatched live/test credentials.
- **API origin lock & SSRF guards:** Locks API requests to `https://api.paymos.io` unless strict boolean `paymos_allow_loopback_http` is `true` for canonical loopback testing (`127.0.0.1`, `localhost`, `[::1]`). Webhook probes require HTTPS, refuse `paymos.io` / `*.paymos.io`, block private/loopback/link-local/cloud-metadata IP ranges (including IPv4-mapped IPv6, NAT64, 6to4, and obfuscated numeric IPv4), pin resolved public IPs, disable HTTP redirects, enforce TLS verification, and cap response bodies at `1 MiB`.
- **Linear-time secret & terminal redaction:** Scrubs Paymos credentials, auth headers, webhook signatures, explicit secrets, and ANSI/C1/control sequences before logging or throwing RFC 9457 `ProblemDetails` errors.

## Documentation & Links

- Generated Deployer contrib documentation: [`docs/contrib/paymos.md`](docs/contrib/paymos.md)
- [Paymos](https://paymos.io)
- [Paymos API Overview](https://paymos.io/docs/overview)
- [Webhook Verification Guide](https://paymos.io/docs/webhooks/verify)
- [Paymos Error Codes](https://paymos.io/docs/errors/codes)

## Running Tests

```bash
composer install
composer test
```

## License

MIT — Copyright (c) 2026 Paymos Labs.
