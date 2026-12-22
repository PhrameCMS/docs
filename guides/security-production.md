---
title: "Security & Production Deployment"
slug: security-production
section: security
weight: 50
summary: "Harden PhrameCMS for production: public/ web root isolation, environment flags, Nginx Authorization header forwarding, multi-worker databases, CSRF, and deny-by-default authentication."
audience: human
since_version: "0.1"
related:
  - guide/operational-logging
  - guide/users-rbac-tokens
  - guide/configuration-sync
  - guide/getting-started
---

# Security & Production Deployment

PhrameCMS ships with deny-by-default authentication, strict Admin UI security headers, CSRF protection, and RFC 9457 error handling. Follow this checklist before exposing a PhrameCMS deployment to production traffic.

## 1. Web Root Isolation (`public/`)

Point your web server document root strictly to `public/` — **never** to the project root. Keep `.env`, `var/`, `vendor/`, `config/`, `src/`, and `bin/` outside the web root, deny dotfiles (except `.well-known`), and only pass `/index.php` to PHP-FPM.

### Reference Nginx + PHP-FPM Configuration

Based directly on `skeleton/docker-dev/nginx/default.conf`, adapted for HTTPS production (behind TLS termination or with Nginx `listen 443 ssl`):

```nginx
server {
    listen 443 ssl;
    server_name cms.example.test;
    server_tokens off;

    root /var/www/phramecms/public;
    index index.php;

    # Block dotfiles (.env, .git, etc.) while allowing ACME /.well-known/
    location ~ /\.(?!well-known(?:/|$)) {
        deny all;
    }

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location ~ ^/index\.php(/|$) {
        include fastcgi_params;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        # Critical: forward Bearer tokens only when present
        fastcgi_param HTTP_AUTHORIZATION $http_authorization if_not_empty;
        internal;
    }

    location ~ \.php$ {
        return 404;
    }
}
```

### Why `if_not_empty` Matters for `HTTP_AUTHORIZATION`

Under Nginx + PHP-FPM, PHP often does not receive the `Authorization` header unless it is explicitly forwarded. However, forwarding an **empty** `HTTP_AUTHORIZATION` parameter can cause PSR-7 request creators to synthesize an empty `Authorization: ` header, which `BearerAuthMiddleware` rejects as malformed even on public routes like `GET /api/v1/openapi.json`.

Always include `if_not_empty`:

```nginx
fastcgi_param HTTP_AUTHORIZATION $http_authorization if_not_empty;
```

## 2. Production Environment Flags

Set these variables in your process environment (process environment variables always take precedence over `.env` in `App\EnvLoader` / `App\AppConfig`):

| Variable | Production Value | Why It Matters |
| :--- | :--- | :--- |
| `PHRAME_DEBUG` | `0` | Keeps `ProblemDetailsResponder` in safe mode: unhandled 500 errors return generic RFC 9457 `application/problem+json` without exception class names, file paths, or stack traces. |
| `PHRAME_ADMIN_SECURE_COOKIE` | `1` | Forces the `Secure` attribute on `/admin` `phrame_session` and pre-auth `phrame_csrf` cookies (passed as `secureCookie: true` to `AdminModule`, `SessionAuthMiddleware`, `AuthController`, and `AdminModule::LOGIN_CSRF_MIDDLEWARE_SERVICE`). Essential behind TLS-terminating reverse proxies where PHP sees an `http://` internal request URI. |
| `PHRAME_BASE_URL` | `https://cms.example.test` | Ensures CLI tools such as `./bin/phrame user:login` generate canonical HTTPS URLs. |
| `PHRAME_DSN` | `pgsql://...` or `mysql://...` | Connects to a concurrent multi-worker database server (see below). |
| `PHRAME_LOG_SINKS` | `stderr` *(in read-only containers)* | Streams canonical JSON Lines to container `stderr` for log shippers without writing to ephemeral disks (`stdout` is strictly prohibited). See [Operational Logging & Diagnostics](operational-logging.md). |
| `PHRAME_LOG_FORMAT` | `auto` or `json` | Emits structured canonical JSON Lines when `PHRAME_DEBUG=0`. |
| `PHRAME_DISCOVER_COMPOSER_MODULES` | `1` *(or `0`)* | Set to `0` if you want to strictly pin loaded modules to `config/modules.php` without Composer auto-discovery. |

Never deploy `docker-dev/` to production — it is strictly for local development and can be removed (`rm -rf docker-dev`) from production repositories.

## 3. SQLite vs. PostgreSQL / MariaDB

`PhrameCms\Database\Driver\DbalConnection::fromDsn()` supports `sqlite`/`sqlite3`, `pgsql`/`postgres`/`postgresql`, and `mysql`/`mariadb` DSN schemes:

- **SQLite (`sqlite:<path>`)**: Ideal for local development, CI, and single-process prototypes. Not recommended for concurrent multi-worker PHP-FPM or horizontally scaled production deployments due to single-writer file locking and local-disk state.
- **PostgreSQL (`pgsql://user:<DB_PASSWORD>@db.example.internal:5432/phrame`) or MySQL/MariaDB (`mysql://user:<DB_PASSWORD>@db.example.internal:3306/phrame`)**: Recommended for production multi-worker PHP-FPM and multi-replica deployments.

After provisioning a fresh production database, run `./bin/phrame site:install` (or `./bin/phrame schema:install` for subsequent module additions) and apply your Git-tracked configuration with `./bin/phrame op:run config.import --scopes=config.import`.

## 4. Deny-by-Default Authentication & CSRF Model

PhrameCMS enforces two distinct HTTP authentication boundaries:

### API & HTTP MCP (`BearerAuthMiddleware`)

`UserModule` registers `PhrameCms\User\Http\BearerAuthMiddleware` globally on `HttpKernel` (priority `100`):

- Strips any pre-existing `phrame.actor` and `phrame.anonymous` request attributes before processing.
- Delegates routes tagged `meta: ['auth' => 'session']` (all authenticated `/admin/*` routes and any custom session routes built with `SessionRoute`) to `SessionAuthMiddleware`.
- Allows unauthenticated requests on routes tagged `meta: ['public' => true]` (such as `GET /api/v1/openapi.json`, `/admin/login`, and `/admin/assets/{file}`) **only** when no `Authorization` header was supplied.
- On routes tagged `meta: ['optional_auth' => true]` (`GET /api/v1/content/{entity_type}/{bundle}` and `GET /api/v1/content/{entity_type}/{bundle}/{id}`), when no `Authorization` header was supplied, attaches `AuthenticatedActor::anonymous()` (`phrame.actor`) and `phrame.anonymous = true`; `RbacPolicyEnforcer` evaluates permissions strictly against `role_anonymous` (still deny-by-default `401` unless `entity.<type>.<bundle>.read_published` is explicitly granted, and strictly limited to published entities with `api_visible: false` fields and actor metadata redacted).
- Rejects all other unauthenticated, malformed, duplicate-header, expired, or revoked Bearer requests with `401 Unauthorized` (`application/problem+json` + `WWW-Authenticate: Bearer`), with **no** silent downgrade to anonymous on invalid tokens.
- Authenticated agent actors execute strictly with their token's `scopes` allowlist through `RbacPolicyEnforcer`.

### Session Authentication & Two-Tier CSRF Model

PhrameCMS separates CSRF protection into two tiers based on whether a route runs inside an authenticated browser session or serves an unauthenticated/public browser form:

#### Tier 1: Authenticated Session Routes (`SessionAuthMiddleware` & `SessionRoute`)

Session authentication and per-session CSRF protection live in `phramecms/user` (`PhrameCms\User\Http\SessionAuthMiddleware`) and apply to both `/admin/*` routes and any custom session-authenticated routes you expose:

- **Safe route construction (`SessionRoute` & `AdminRoute`)**: Always construct session-authenticated routes with `PhrameCms\Routing\SessionRoute::get()` / `post()` / `session()` (passing `SessionAuthMiddleware::class` or a custom `SessionAuthMiddleware` service ID) or, for `/admin/*` routes, `PhrameCms\Admin\Routing\AdminRoute::get()` / `post()` / `session()`. Both factories prepend the session auth middleware first in the stack, strip conflicting `public`/`optional_auth` metadata, and lock `meta['auth'] = 'session'` — preventing accidental unauthenticated routes where `meta['auth'] = 'session'` is set without attaching `SessionAuthMiddleware`.
- **Session cookies (`SessionCookie`)**: Issued as `phrame_session` (`SessionCookie::DEFAULT_NAME`) with `HttpOnly; SameSite=Lax` plus `Secure` whenever `PHRAME_ADMIN_SECURE_COOKIE=1` (or the request scheme is `https`). Note the `Path` scoping: `AdminModule` / `AuthController::DEFAULT_COOKIE_PATH` scopes Admin UI cookies to `Path=/admin`, whereas `SessionCookie::DEFAULT_PATH` (used by `UserModule`'s default `SessionAuthMiddleware::class`) is `Path=/` — custom non-admin routes outside `/admin` need their own login flow issuing cookies with a matching `Path` (for example, `/`).
- **Synchronizer CSRF protection**: `SessionAuthMiddleware` enforces per-session CSRF token validation on every mutating request (`POST`, `PUT`, `PATCH`, `DELETE`) for all session-authenticated routes. Clients must send the active session's token in the `_csrf` form field (`SessionAuthMiddleware::CSRF_FIELD`) or `X-CSRF-Token` header (`SessionAuthMiddleware::CSRF_HEADER`); missing or invalid tokens return `403 Forbidden` (`application/problem+json` + `Cache-Control: no-store`).

#### Tier 2: Unauthenticated & Public Browser Forms (`CsrfMiddleware`)

Because unauthenticated routes (`meta: ['public' => true]`) bypass `SessionAuthMiddleware`, `phramecms/routing` provides an opt-in, stateless PSR-15 middleware — `PhrameCms\Routing\Middleware\CsrfMiddleware` — for login endpoints and public browser forms (such as `/contact`, `/register`, or `/comments`). `RoutingModule` does **not** auto-register `CsrfMiddleware` globally so JSON APIs and webhook endpoints remain unaffected.

`CsrfMiddleware` enforces two-layer protection:

1. **Layer 1 — Fetch Metadata & `Origin` verification** (`enforceOriginCheck: true` by default):
   - When the `Sec-Fetch-Site` header is present, its value must be `same-origin` (`cross-site`, `same-site`, `none`, or unknown values are rejected with `403`).
   - When the `Origin` header is present, `'null'` is rejected and the normalized `(scheme, host, port)` must match the request URI (falling back to the `Host` header when the URI host is empty, with default port `80`/`443` normalization).
   - If neither header is sent, Layer 2 still enforces the token (never fails open).
2. **Layer 2 — 256-bit double-submit cookie**:
   - On safe methods (`GET`, `HEAD`, `OPTIONS`), `CsrfMiddleware` strips any incoming `phrame.csrf_token` attribute, reuses a valid existing 64-character lowercase hex `phrame_csrf` cookie (`CsrfMiddleware::DEFAULT_COOKIE_NAME`) without re-issuing `Set-Cookie`, or generates a fresh 256-bit hex token and appends `Set-Cookie` via `withAddedHeader('Set-Cookie', ...)` (preserving sibling cookies). The active token is passed to the handler on request attribute `CsrfMiddleware::TOKEN_ATTRIBUTE` (`'phrame.csrf_token'`).
   - On mutating methods (`POST`, `PUT`, `PATCH`, `DELETE`), the `phrame_csrf` cookie must match the candidate token submitted in the `_csrf` form field (`CsrfMiddleware::CSRF_FIELD`, read via `RequestHelper::extractFormData()`) or the `X-CSRF-Token` header (`CsrfMiddleware::CSRF_HEADER`) using `hash_equals()`. Failures return `403 Forbidden` (`application/problem+json` with `type: CsrfMiddleware::FORBIDDEN_TYPE` and `Cache-Control: no-store`).

- **Admin login & one-time login protection**: `AdminModule` registers a `CsrfMiddleware` singleton under `AdminModule::LOGIN_CSRF_MIDDLEWARE_SERVICE` (`'phrame.admin.login_csrf_middleware'`) configured with `cookiePath: AuthController::DEFAULT_COOKIE_PATH` (`'/admin'`) and `secureCookie: $secureCookie`. `AdminRouteProvider` attaches it to `GET /admin/login`, `POST /admin/login`, `GET /admin/login/one-time/{token}`, and `POST /admin/login/one-time` while keeping `meta: ['public' => true]`. On successful password login or one-time link redemption, `AuthController` clears the pre-auth CSRF cookie via `withAddedHeader('Set-Cookie', CsrfMiddleware::clearCookieHeader(path: $this->cookiePath, secure: ...))` alongside the newly issued `phrame_session` cookie.
- **TLS reverse proxies & cookie flags**: By default `CsrfMiddleware` emits `HttpOnly; SameSite=Lax` and infers `Secure` from `https` request URIs when `$secureCookie === null`. Behind a TLS-terminating reverse proxy where PHP receives internal `http://` URIs, set `PHRAME_ADMIN_SECURE_COOKIE=1` for `/admin` and pass `secureCookie: true` to any custom `CsrfMiddleware` instances; also forward the HTTPS scheme at the proxy/FastCGI layer (for example, `fastcgi_param HTTPS on;`) so PSR-7 request URIs report `https` during Layer 1 `Origin` verification. `SameSite=None` always requires `Secure` (`CsrfMiddleware` throws `InvalidArgumentException` if `sameSite: 'None'` is combined with `secureCookie: false`, and forces `Secure` when `secureCookie: null`). Use `$pathPrefix` when registering `CsrfMiddleware` globally, or attach it per-route (with `$pathPrefix: null`, the default) on paired `GET`/`POST` form routes. See the [Custom Modules Guide](custom-modules.md#opt-in-public-form-csrf-protection-csrfmiddleware) for a full public form example.

### Security Headers (`AdminSecurityHeadersMiddleware` & Opt-In `SecurityHeadersMiddleware`)

- **Admin UI (`/admin`)**: `AdminModule` automatically registers `PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware` globally at priority `200`. It delegates to `PhrameCms\Routing\Middleware\SecurityHeadersMiddleware` with `/admin` and `/admin/assets/` prefixes so every `/admin` response receives:
  - `Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'`
  - `X-Frame-Options: DENY`
  - `X-Content-Type-Options: nosniff`
  - `Referrer-Policy: same-origin` (preserving `no-referrer` on sensitive flows like one-time login links)
  - `Cache-Control: no-store` on HTML responses (and `public, max-age=3600` on `/admin/assets/` 2xx–3xx responses when `Cache-Control` is not already set)
- **Public themes & custom prefixes (opt-in)**: `RoutingModule` does **not** attach `SecurityHeadersMiddleware` globally so JSON APIs and custom frontends choose their own caching and CSP policy. To harden a public theme or custom path prefix without depending on `phramecms/admin`, register `PhrameCms\Routing\Middleware\SecurityHeadersMiddleware` tagged with `HttpKernel::MIDDLEWARE_TAG`. When mounting at `pathPrefix: '/'`, pass `excludePrefixes: ['/api', '/mcp', '/admin']` so JSON:API, MCP, and Admin responses stay untouched:

```php
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;

// Inside ModuleInterface::register():
$builder->singleton(
    'app.public_security_headers',
    static fn(): SecurityHeadersMiddleware => new SecurityHeadersMiddleware(
        pathPrefix: '/',
        assetsPrefix: '/assets/',
        contentSecurityPolicy: SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY,
        htmlCacheControl: null, // keep public HTML cacheable (default is 'no-store')
        assetCacheControl: 'public, max-age=86400',
        excludePrefixes: ['/api', '/mcp', '/admin'],
    ),
);
$builder->tag('app.public_security_headers', HttpKernel::MIDDLEWARE_TAG, priority: 190);
```

- **Prefix isolation & downstream CSP preservation**: Passing `excludePrefixes: ['/api', '/mcp', '/admin']` ensures `/api` and `/mcp` keep their own headers and `/admin` remains managed exclusively by `AdminSecurityHeadersMiddleware` (priority `200`, strict `/admin` CSP and `Cache-Control: no-store`). In addition, `SecurityHeadersMiddleware` preserves any `Content-Security-Policy` header already set by a downstream handler (for example, `StaticAssetResponder`'s sandboxed CSP on `image/svg+xml`) instead of overwriting it.
- **No inline styles or scripts under default CSP**: `SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY` enforces `style-src 'self'` and `script-src 'self'`, which blocks inline `style="..."` attributes, `<style>` blocks, and inline `<script>` tags in rendered templates. Serve stylesheets and scripts from allowlisted static asset routes (such as `/theme/assets/`), or pass an explicit `contentSecurityPolicy:` override when your frontend intentionally requires different directives.

## 5. Secret Hygiene

- **Never commit secrets or runtime state**: `skeleton/.gitignore` excludes `.env`, `.env.local`, `/var`, and `/vendor`. Verify that `.env`, SQLite files (`var/*.sqlite`), admin passwords, and `phm_agent_` bearer tokens are never committed to Git or placed inside `config/sync/`.
- **Inject secrets via environment or secret manager**: Prefer process-level environment variables (`PHRAME_DSN`, `PHRAME_MCP_TOKEN`) over world-readable files on disk.
- **Least-privilege & rotation**: Issue separate narrowly scoped AI Agent Tokens per integration with explicit `expires_at` dates, use `propose.*` scopes for untrusted or semi-autonomous agents, and revoke unused tokens immediately with `agent_token.revoke`.
- **Audit & operational log redaction**: `DatabaseAuditLogger` automatically redacts sensitive metadata keys (`password`, `secret`, `authorization`, and raw `token` fields) before writing to `phrame_audit_log`, while `SecretRedactionProcessor` in `phramecms/logging` scrubs sensitive keys, inline DSN credentials, and `Bearer`/`Basic` strings both pre-interpolation and strictly last before any operational log sink (while preserving safe identifiers `token_id` and `token_prefix`).

## Related Guides

- [Operational Logging & Diagnostics](operational-logging.md) — Production container logging checklist (`PHRAME_LOG_SINKS=stderr`), `fingers_crossed`, capped `db` ring-buffer safety, and secret redaction.
- [Users, RBAC, and AI Agent Tokens](users-rbac-tokens.md) — Token issuance, scope design, revocation, and audit querying.
- [Configuration Sync](configuration-sync.md) — Safe deployment of Git-tracked configuration via dry-run and atomic imports.
- [Getting Started](getting-started.md) — Initial installation and local verification.
