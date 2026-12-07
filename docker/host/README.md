# Host-level TLS for MinePOS VPS

This directory contains the **host** TLS reverse-proxy configuration. It is not
the application `Caddyfile` at the repository root: that root file is the
Vercel/FrankenPHP application config (P6-07) and must not be used to terminate
TLS for the VPS.

Topology:

```
Internet :80/:443
        |
        v
Caddy (host, TLS termination, HSTS/security headers)
        |
        v  plain HTTP, loopback only
127.0.0.1:8080  ->  docker-compose.vps.yml app container :80 (NGINX + PHP-FPM)
```

The app container never handles TLS and publishes only
`127.0.0.1:${MINEPOS_APP_PORT:-8080}`. Caddy obtains and renews the certificate
for `MINEPOS_DOMAIN` automatically through ACME.

## Files

| File | Purpose |
|---|---|
| `Caddyfile` | HTTPS vhost, HTTP-to-HTTPS redirect, HSTS/security headers, reverse proxy to loopback |
| `README.md` | Manual install and verification steps |

## Prerequisites

1. `MINEPOS_DOMAIN` (for example `pos.example.com`) resolves to the VPS public
   IPv4/IPv6 address. DNS must be correct before Caddy requests a certificate.
2. Inbound TCP 80 and 443 are open; UDP 443 is optional (HTTP/3).
3. `APP_URL` in `.env` is `https://<MINEPOS_DOMAIN>` and
   `SESSION_SECURE_COOKIE=true` (the compose file already sets the latter).
4. The app stack is running and healthy:
   `docker compose -f docker-compose.vps.yml up -d`.
5. Caddy 2.7 or newer is installed on the host. The optional compose profile
   uses the `caddy:2-alpine` image.

## Option A: Caddy installed on the host (recommended)

```bash
# 1. Start the app and confirm the loopback publish.
docker compose -f docker-compose.vps.yml up -d
curl -fsS http://127.0.0.1:8080/up

# 2. Install the host Caddyfile.
sudo install -d -m 0755 /etc/caddy
sudo install -m 0644 docker/host/Caddyfile /etc/caddy/Caddyfile

# 3. Provide the two environment variables to the Caddy service. Example
#    systemd drop-in; use your distribution's Caddy unit name if different.
sudo systemctl edit caddy
# [Service]
# Environment=MINEPOS_DOMAIN=pos.example.com
# Environment=MINEPOS_APP_PORT=8080

# 4. Validate and reload.
sudo caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
sudo systemctl reload caddy
```

If `systemctl edit` is not available, export the variables in the service
environment or replace the `{$...}` placeholders with literal values.

## Option B: Caddy as a compose profile

The `caddy` service in `docker-compose.vps.yml` is optional and uses
`network_mode: host` so that `reverse_proxy 127.0.0.1:8080` reaches the app
publish. This profile is intended for a Linux VPS; it is not supported by
Docker Desktop's host networking.

```bash
MINEPOS_DOMAIN=pos.example.com \
docker compose -f docker-compose.vps.yml --profile host-proxy up -d caddy

# Validate the config inside the running container.
docker compose -f docker-compose.vps.yml --profile host-proxy \
  exec caddy caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
```

The compose profile persists certificates in the `caddy-data` and
`caddy-config` volumes. Do not also run a host Caddy on ports 80/443; pick one
of Option A or Option B.

## Trusted proxies

`docker-compose.vps.yml` sets:

```
TRUSTED_PROXIES=127.0.0.1,::1,172.28.0.1
```

`127.0.0.1`/`::1` cover a proxy that connects over loopback directly.
`172.28.0.1` is the fixed gateway of the `minepos` bridge network: connections
from the host to a Docker-published `127.0.0.1` port are seen inside the
container as coming from the bridge gateway, not from loopback. The compose
network pins `172.28.0.0/24` for that reason.

If you change the network subnet or put an additional CDN/load balancer in
front of Caddy, update `TRUSTED_PROXIES` in `.env`/the compose environment
accordingly. Do not use `*` in production.

Caddy itself only trusts `X-Forwarded-*` from loopback (`trusted_proxies static
127.0.0.1/32 ::1/128` in `Caddyfile`). Add CDN CIDRs there only if a CDN
terminates TLS in front of Caddy.

## Manual verification (run on the host after applying TLS)

These commands must be run against the real domain; this repository does not
claim an executed TLS deployment.

```bash
DOMAIN=pos.example.com

# HTTP must redirect to HTTPS.
curl -sS -o /dev/null -w '%{http_code} %{redirect_url}\n' "http://$DOMAIN/up"

# App health endpoint must be 200 over HTTPS.
curl -sS -o /dev/null -w '%{http_code}\n' "https://$DOMAIN/up"

# Transport/security headers.
curl -sSI "https://$DOMAIN/" | grep -iE \
  'strict-transport-security|x-content-type-options|x-frame-options|referrer-policy|permissions-policy'

# Certificate chain, hostname, and expiry.
openssl s_client -connect "$DOMAIN:443" -servername "$DOMAIN" </dev/null 2>/dev/null \
  | openssl x509 -noout -subject -issuer -dates

# Secure cookie: the login response must include Secure (and HttpOnly).
curl -sSI "https://$DOMAIN/kasir/login" | grep -i '^set-cookie:'
```

Expected: HTTP returns `308` with an `https://` `Location`; `/up` returns `200`;
HSTS is `max-age=31536000; includeSubDomains`; the certificate matches the
domain and is valid; session cookies include `Secure`.

Certificate renewal is automatic. Check `journalctl -u caddy` (host install) or
`docker compose -f docker-compose.vps.yml logs caddy` (profile install) if ACME
fails. Ports 80 and 443 must stay reachable for renewal.
