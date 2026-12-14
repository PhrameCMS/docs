---
title: "Environment Variables Reference"
slug: env-vars
package: phramecms/skeleton
category: config
weight: 40
summary: "Complete reference of PhrameCMS runtime, operational logging (PHRAME_LOG_*), MCP, Theme, Admin UI, and Docker development environment variables, loading precedence, defaults, and security notes."
---

# Environment Variables Reference

PhrameCMS skeleton applications derive all runtime configuration from environment variables parsed by `App\EnvLoader` and validated into an immutable `App\AppConfig` value object.

## `.env` Loading & Parsing Semantics (`App\EnvLoader`)

Every entrypoint (`public/index.php`, `bin/phrame`, `bin/phrame-mcp`) calls `App\EnvLoader::load($projectRoot . '/.env')`:

- **Process environment wins**: Real process environment variables (from systemd, Docker, Kubernetes, PHP-FPM `env[...]`, or shell exports) are **never overwritten** by `.env`.
- **Missing `.env` is tolerated**: If `.env` does not exist, `EnvLoader::load()` cleanly returns the process environment.
- **Supported syntax**:
  - `KEY=value` and optional `export KEY=value`
  - Blank lines and `#` full-line comments, plus trailing `#` comments preceded by whitespace on unquoted values
  - Single-quoted (`'...'`) literal values and double-quoted (`"..."`) values supporting `\n`, `\r`, `\t`, `\"`, and `\\` escapes
- **Boolean parsing (`AppConfig::parseBool()`)**:
  - Truthy (case-insensitive): `1`, `true`, `yes`, `on`
  - Falsy (case-insensitive): `0`, `false`, `no`, `off`
  - Empty or unrecognized values fall back to the variable's default.

---

## Application & MCP Runtime Variables

Verified against `App\AppConfig`, `App\Mcp\StdioRunner`, and `.env.example`:

| Variable | Default | Valid Values | Security & Operational Notes |
| :--- | :--- | :--- | :--- |
| `PHRAME_DSN` | `sqlite:<project-root>/var/phrame.sqlite` | SQLite (`sqlite:var/phrame.sqlite`, `sqlite::memory:`), PostgreSQL (`pgsql://<user>:<pass>@<host>:5432/<db>`), MariaDB/MySQL (`mysql://<user>:<pass>@<host>:3306/<db>`), or in-memory test driver (`memory://`) | `AppBootstrap::boot()` automatically creates missing parent directories for file-based SQLite DSNs. Keep credentials out of Git; inject via secret manager or host environment in production. |
| `PHRAME_CONFIG_SYNC_DIR` | `<project-root>/config/sync` | Any non-empty filesystem path | Directory used by `config.export`, `config.import`, and `config.diff` (`FileConfigStorage`). Track this directory in Git for declarative config-as-code workflows. |
| `PHRAME_DEBUG` | `0` (`false`) | Boolean (`1`/`true`/`yes`/`on` or `0`/`false`/`no`/`off`) | Enables detailed error diagnostics, Twig debug mode, and `Cache-Control: no-cache` on static theme/admin assets in `RoutingModule`, `ThemeModule`, and `AdminModule`. **Must be `0` in production** to avoid leaking stack traces or internal paths. |
| `PHRAME_AUDIT_READS` | `0` (`false`) | Boolean (`1`/`true`/`yes`/`on` or `0`/`false`/`no`/`off`) | Controls `Kernel::$auditReadOperations` / `OperationBus::$auditReadOperations`. When `0` (default), successful and replayed read-only (`mutatesState: false`) operations skip writing rows to `phrame_audit_log`, preventing write amplification and SQLite lock contention on public reads. All state-mutating operations (`mutatesState: true` — live, dry-run, replayed, denied, and failed), all authorization denials (`AuthorizationException`, including denied reads), and all execution failures remain unconditionally audited. Set to `1` in high-compliance deployments that require auditing successful reads as well. |
| `PHRAME_DISCOVER_COMPOSER_MODULES` | `1` (`true`) | Boolean (`1`/`true`/`yes`/`on` or `0`/`false`/`no`/`off`) | Controls whether `App\ModuleDiscovery` scans `vendor/composer/installed.json` for packages declaring `extra.phramecms.modules`. Set to `0` to lock module loading strictly to built-in modules and `config/modules.php`. |
| `PHRAME_ADMIN_SECURE_COOKIE` | `0` (`false`) | Boolean (`1`/`true`/`yes`/`on` or `0`/`false`/`no`/`off`) | When enabled, forces the `Secure` flag on Admin UI `phrame_session` cookies (`AdminModule::$secureCookie = true`). **Set to `1` in all HTTPS production deployments**; keep `0` only for plain-HTTP local development. |
| `PHRAME_ADMIN_TEMPLATES_DIR` | `<project-root>/templates/admin` *(only if directory exists; otherwise `null`)* | Non-empty directory path | Project-level Admin Twig template override root (checked ahead of the active Admin theme and `@admin_base`, and checked at `<dir>/modules/<namespace>/` for Admin module namespaces). |
| `PHRAME_ADMIN_ASSETS_DIR` | `<project-root>/assets/admin` *(only if directory exists; otherwise `null`)* | Non-empty directory path | Project-level Admin static asset override directory served under `/admin/assets/`. |
| `PHRAME_SITE_TEMPLATES_DIR` | `<project-root>/templates/site` *(only if directory exists; otherwise `null`)* | Non-empty directory path | Project-level public site Twig template override root wired into `ThemeModule` (checked ahead of the active `SiteThemeInterface` paths, and checked at `<dir>/modules/<namespace>/` for `phrame.site_template_namespace` providers). Strictly isolated from `/admin`. |
| `PHRAME_SITE_ASSETS_DIR` | `<project-root>/assets/site` *(only if directory exists; otherwise `null`)* | Non-empty directory path | Project-level public site static asset override directory wired into `ThemeModule` and served under `/theme/assets/` (only mounted when at least one `SiteThemeInterface` or `SiteAssetProviderInterface` is registered). |
| `PHRAME_MCP_AUDIT_DEFAULT_LIMIT` | `100` | Positive integer (`1`–`200`) | Default number of audit records returned by the `phrame://audit/recent` MCP resource. `AppConfig` requires `>= 1`, and `AuditResourceProvider::MAX_LIMIT` caps the limit at `200`. |
| `PHRAME_MCP_TOKEN` | *(unset)* | Scoped AI Agent bearer token (for example, issued by `./bin/phrame site:install --issue-agent-token` or `agent_token.create`) | Read by `App\Mcp\StdioRunner` (`./bin/phrame-mcp`) when `--token` is not passed on the CLI. **Treat as a secret**: grant least-privilege scopes, never commit to `.env.example` or Git, and prefer env injection over `--token` CLI arguments. |
| `PHRAME_HTTP_PORT` | `8080` | Integer (`1`–`65535`) | Local HTTP port used by `docker-dev/compose.yaml` and by `AppConfig::resolvedBaseUrl()` fallback (`http://127.0.0.1:<PHRAME_HTTP_PORT>`). Throws `InvalidArgumentException` if out of range. |
| `PHRAME_BASE_URL` | `http://127.0.0.1:<PHRAME_HTTP_PORT>` | Valid `http://` or `https://` URL with host (trailing slash trimmed automatically) | Canonical public base URL used by CLI commands such as `./bin/phrame user:login` (`AppModule::$defaultBaseUrl`). Set to your public HTTPS origin (for example, `https://cms.example.test`) in staging and production. |

---

## Operational Logging Variables (`PHRAME_LOG_*`)

Layer-1 bootstrap logging configuration validated into `PhrameCms\Logging\Config\LoggingConfig` before `Kernel::boot()` (see [Operational Logging & Diagnostics](../guides/operational-logging.md)):

| Variable | Default in `skeleton` | Valid Values / Range | Security & Operational Notes |
| :--- | :--- | :--- | :--- |
| `PHRAME_LOG_SINKS` | `stderr,file` | Comma-separated subset of `stderr`, `file`, `syslog`, `db`, `null` | Active operational log sinks. **`stdout` is strictly rejected** (`InvalidArgumentException`) to protect `./bin/phrame-mcp` JSON-RPC framing and `./bin/phrame --json`. Set `stderr` in read-only containers. |
| `PHRAME_LOG_LEVEL` | `info` (`debug` when unset and `PHRAME_DEBUG=1`) | PSR-3 level (`debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency`) | Global baseline minimum severity; per-channel overrides can be layered via `logging.settings` (`channel_levels`). |
| `PHRAME_LOG_FORMAT` | `auto` | `auto`, `json`, `line` | Format for `stderr` (`auto` = `SafeLineFormatter` when `PHRAME_DEBUG=1`, `CanonicalJsonLineFormatter` when `PHRAME_DEBUG=0`). The `file` sink always writes canonical JSON Lines (`.jsonl`). |
| `PHRAME_LOG_DIR` | `<project-root>/var/log` | Writable directory strictly outside `public/` | Directory for daily `phrame-YYYY-MM-DD.jsonl` files when `file` sink is enabled. Paths inside `public/` are rejected with `InvalidArgumentException`. Keep `var/log/` in `.gitignore`. |
| `PHRAME_LOG_MAX_FILES` | `7` | Integer (`1`–`365`) | Maximum daily `.jsonl` files retained by `RotatingJsonlFileHandler`. |
| `PHRAME_LOG_FINGERS_CROSSED` | `0` (`false`) | Boolean (`1`/`true`/`yes`/`on` or `0`/`false`/`no`/`off`) | Wraps `stderr` and `file` handlers in Monolog `FingersCrossedHandler` (activates on `error`, buffer cap `250` records) so `debug`/`info` context flushes only when an error occurs. |
| `PHRAME_LOG_DB_LEVEL` | `warning` | PSR-3 level (`debug`–`emergency`) | Minimum severity written to the opt-in `db` sink (`phrame_log_entries`); defaults to `warning` to prevent write amplification and SQLite lock contention. |
| `PHRAME_LOG_DB_MAX_ROWS` | `5000` | Integer (`100`–`100000`) | Hard upper cap on rows retained in `phrame_log_entries` (runtime `logging.settings.db_max_rows` is clamped to never exceed this ceiling). |
| `PHRAME_LOG_REGISTER_ERROR_HANDLERS` | `1` (`true`) | Boolean (`1`/`true`/`yes`/`on` or `0`/`false`/`no`/`off`) | Registers `PhpErrorHandler` on the `'php'` channel for PHP warnings, notices/deprecations, and fatal shutdown errors. Set to `0` in PHPUnit test suites. |

---

## Local Docker Development Variables

Used exclusively by `./bin/dev` and `docker-dev/compose*.yaml` in `phramecms/skeleton` (not read by `AppConfig`):

| Variable | Default | Used By | Purpose |
| :--- | :--- | :--- | :--- |
| `PHRAME_UID` | Host `id -u` (via `./bin/dev`), or `1000` | `docker-dev/compose.yaml` | Container user ID for the `php` service so `var/` and `config/sync/` match host file ownership. |
| `PHRAME_GID` | Host `id -g` (via `./bin/dev`), or `1000` | `docker-dev/compose.yaml` | Container group ID for the `php` service. |
| `PHRAME_DB_NAME` | `phrame` | `compose.postgres.yaml`, `compose.mariadb.yaml` | Database name created in the local PostgreSQL or MariaDB container. |
| `PHRAME_DB_USER` | `phrame` | `compose.postgres.yaml`, `compose.mariadb.yaml` | Database username created in the local PostgreSQL or MariaDB container. |
| `PHRAME_DB_PASSWORD` | `phrame_dev` | `compose.postgres.yaml`, `compose.mariadb.yaml` | Database password for local Docker dev overlays only (**never reuse in production**). |

---

## Example Production Environment

```dotenv
# Inject via your deployment platform or secret store; never commit real secrets to Git.
PHRAME_DSN="pgsql://<db-user>:<db-password>@db.internal:5432/phramecms"
PHRAME_CONFIG_SYNC_DIR=/srv/phrame/config/sync
PHRAME_DEBUG=0
PHRAME_DISCOVER_COMPOSER_MODULES=1
PHRAME_ADMIN_SECURE_COOKIE=1
PHRAME_BASE_URL=https://cms.example.test
PHRAME_MCP_AUDIT_DEFAULT_LIMIT=100
PHRAME_LOG_SINKS=stderr
PHRAME_LOG_LEVEL=info
PHRAME_LOG_FORMAT=json
```

## Security Checklist

1. **Never commit `.env`** — keep `.env` in `.gitignore` and use `.env.example` strictly for documentation with empty secret placeholders.
2. **Disable debug mode in production** — always set `PHRAME_DEBUG=0` outside local development.
3. **Require secure Admin cookies over HTTPS** — always set `PHRAME_ADMIN_SECURE_COOKIE=1` behind TLS.
4. **Scope and protect `PHRAME_MCP_TOKEN`** — issue dedicated least-privilege agent tokens per integration (avoid `*` in production) and pass them via environment variables rather than `--token` CLI flags.
