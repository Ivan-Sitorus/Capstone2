# Security hardening: headers, environment, container packages

## Content Security Policy and security headers

`App\Http\Middleware\SecurityHeaders` is appended to the `web` middleware group in
`bootstrap/app.php`. It sets the following on web and error responses:

| Header | Value |
|---|---|
| `Content-Security-Policy` | see policy below |
| `X-Frame-Options` | `SAMEORIGIN` |
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `camera=(self), microphone=(), geolocation=(), payment=(), usb=()` |

The CSP allows `'self'`, inline scripts/styles, and eval:

```text
default-src 'self'; base-uri 'self'; object-src 'none';
frame-ancestors 'self'; form-action 'self';
script-src 'self' 'unsafe-inline' 'unsafe-eval';
style-src 'self' 'unsafe-inline' https://fonts.googleapis.com;
img-src 'self' data: blob:;
font-src 'self' data: https://fonts.gstatic.com;
connect-src 'self'; media-src 'self';
worker-src 'self' blob:; manifest-src 'self'
```

### Why unsafe-inline and unsafe-eval remain

Filament v5, Livewire 4, and Alpine insert inline `<script>`/`<style>` blocks and
evaluate Alpine expressions with `new Function()`. Removing either directive breaks the
admin panel and Inertia pages. A nonce- or hash-based policy is not practical until those
frameworks expose stable nonces for every generated snippet.

The policy still blocks scripts, styles, fonts, and frames from unlisted origins, disables
`object`/`embed`, restricts form targets and `<base>`, and prevents cross-site framing.
`https://fonts.googleapis.com` and `https://fonts.gstatic.com` are required by the customer
pages that load the Inter font.

In `APP_ENV=local`, the policy additionally allows the Vite dev server on localhost/loopback
ports and its WebSocket HMR connection. Production responses do not include those origins.

Error responses bypass the middleware pipeline, so `bootstrap/app.php` calls
`SecurityHeaders::apply()` from the exception responder as well.

## `.env.example`

`APP_DEBUG=false` in the example. Production deployments must also use HTTPS and set:

- `APP_ENV=production`
- `APP_URL=https://...`
- `SESSION_SECURE_COOKIE=true`
- `SESSION_ENCRYPT=true`
- `SESSION_HTTP_ONLY=true`
- `SESSION_SAME_SITE=lax`
- `TRUSTED_PROXIES` only for the actual reverse proxies
- `LOG_LEVEL=warning` or `error`

`APP_KEY` stays empty in the example. Generate it with
`php artisan key:generate --show`; never commit the real value.

## `.env.testing` APP_KEY audit

`.env.testing` is tracked and contains a committed `APP_KEY`. It sets
`APP_ENV=testing`, and Laravel only loads that file when the application runs in the
testing environment, so the committed value is test-scoped by configuration. There is no
evidence that it is a production key; do not rotate a production `APP_KEY` solely because
this test value is public. If the same value was ever copied to a production environment,
rotate that environment's key. If `.env.testing` is deployed with `APP_ENV=testing`, treat
it as a misconfiguration and rotate the deployment key.

## curl/libcurl container patch

Trivy reported `CVE-2026-92392` for curl/libcurl 8.22.0-r0 in the Alpine base image.
The `Dockerfile` now runs:

```dockerfile
RUN apk upgrade --no-cache curl libcurl
```

Alpine 3.24 provides 8.23.0-r0, which contains the fix. Only curl and libcurl are upgraded;
the pinned `php:8.5.12-fpm-alpine3.24` base and installed PHP extensions are unchanged.
The image must be rebuilt and re-scanned (`trivy image`) to confirm the fixed packages.

## Verification

```bash
php -l app/Http/Middleware/SecurityHeaders.php
vendor/bin/pint --test app/Http/Middleware/SecurityHeaders.php bootstrap/app.php tests/Feature/Security
php artisan test tests/Feature/Security
```

Expected: the Inertia login page, Filament login page, and 404 response all carry the
headers above; `.env.example` has `APP_DEBUG=false`; the Dockerfile upgrades curl/libcurl.
