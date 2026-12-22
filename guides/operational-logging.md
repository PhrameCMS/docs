---
title: "Operational Logging & Diagnostics"
slug: operational-logging
section: operations
weight: 50
summary: "Configure structured Monolog-backed operational logging with PHRAME_LOG_* and logging.settings, harden production containers, inspect redacted logs across CLI, MCP, and Admin UI, and correlate with audit records."
audience: both
since_version: "0.3"
related:
  - recipe/custom-monolog-handler-and-processor
  - guide/security-production
  - guide/users-rbac-tokens
  - guide/architecture
  - reference/env-vars
  - reference/service-tags
  - reference/operations-mcp
  - reference/cli-commands
---

# Operational Logging & Diagnostics

PhrameCMS provides structured, PSR-3 operational logging through the Wave-1 **`phramecms/logging`** module (`PhrameCms\Logging\LoggingModule`), backed internally by **Monolog v3** (`monolog/monolog`). Every official module instruments key runtime events onto named subsystem channels while remaining decoupled from Monolog through minimal Wave-0 contracts in `phramecms/core`.

## 1. Operational Logging vs. Immutable Audit Trail

PhrameCMS deliberately separates **operational/diagnostic logging** (`phramecms/logging`) from the **immutable compliance audit trail** (`PhrameCms\Core\Contract\AuditLoggerInterface` / `PhrameCms\User\Audit\DatabaseAuditLogger`):

| Aspect | Operational Logging (`phramecms/logging`) | Immutable Audit Trail (`AuditLoggerInterface`) |
| :--- | :--- | :--- |
| **Purpose** | Runtime diagnostics: unhandled 5xx exceptions, slow SQL warnings, PHP warnings/fatals, auth/CSRF rejections, transport failures. | Governance & compliance record of every `OperationBus` execution (who ran what, `on_behalf_of`, `dry_run`, `before_hash` / `after_hash`). |
| **Contract** | `Psr\Log\LoggerInterface`, `LoggerChannelFactoryInterface`, `LogContextStoreInterface` | `AuditLoggerInterface::record(AuditRecord $record)` |
| **Storage** | Streaming `stderr`, daily rotating `.jsonl` files (`var/log/`), `syslog`, or opt-in capped `phrame_log_entries` ring-buffer. | Append-only `phrame_audit_log` database table. |
| **Retention** | Ephemeral / rotated (`PHRAME_LOG_MAX_FILES`, `db_retention_days`, `db_max_rows`, `log.prune`). | Immutable compliance history. |
| **Permissions** | `log.read` (query), `log.admin` (prune & `logging.settings`) | `audit.read` (query) |
| **Surfaces** | `log.list`, `log.prune`, CLI `log:list`/`log:tail`/`log:prune`, MCP `log_list`/`log_prune` + `phrame://logs/recent`, Admin UI `/admin/logs` | `audit.list`, MCP `audit_list` + `phrame://audit/recent`, Admin UI `/admin/audit` |

### Correlating Operational Logs and Audit Records via `correlation_id`

Keeping storage separate does not sacrifice traceability. Every transport entrypoint binds an ambient `correlation_id` into `PhrameCms\Core\Contract\LogContextStoreInterface` (`AmbientLogContextStore`):

- **HTTP (`PhrameCms\Routing\HttpKernel`)**: Propagates an incoming `X-Correlation-Id` header or generates a new correlation ID, sets it on the response header, and wraps the entire request lifecycle in `$logContext->with(['correlation_id' => ..., 'transport' => 'http', 'http_method' => ..., 'http_path' => ...], ...)`, adding `'route'` immediately after route matching.
- **`OperationBus` (`phramecms/core`)**: Wraps operation execution in `$logContext->with(['correlation_id' => ..., 'operation' => ..., 'actor_id' => ..., 'actor_type' => ...], ...)` using the exact `ExecutionContext::$correlationId` recorded in `AuditRecord`.
- **MCP (`phramecms/mcp`) & CLI (`phramecms/cli`)**: Bind `transport: 'mcp'` or `transport: 'cli'` with a per-request/per-invocation `correlation_id` and restore/clear ambient scope on exit so long-running processes never leak context across requests.

`AmbientContextProcessor` copies those ambient keys into every log record, and `CanonicalJsonLineFormatter` / `DatabaseLogHandler` promote `correlation_id`, `transport`, `actor_id`, `actor_type`, and `operation` to top-level indexable fields.

To trace a failed operation across both systems:

```bash
# 1. Inspect recent operational errors and note the correlation_id
./bin/phrame log:list --min-level=error --limit=10

# 2. Pull the full operational trail for that request
./bin/phrame log:list --correlation-id="<correlation-id>" --json

# 3. Join with the immutable AuditRecord for the same correlation_id
./bin/phrame op:run audit.list --scopes=audit.read \
  --input='{"correlation_id":"<correlation-id>"}' --json
```

In the Admin UI at `/admin/logs`, every log row carrying a `correlation_id` renders a direct link to `/admin/audit?correlation_id=<id>` whenever the signed-in user also holds `audit.read`.

---

## 2. Core PSR-3 Contracts & Standard Channels

`phramecms/core` depends only on `"psr/log": "^3.0"` and registers safe Wave-0 defaults in `Kernel::boot()` before any module's `register()` runs:

- `PhrameCms\Core\Contract\LogContextStoreInterface` → `PhrameCms\Core\Logging\AmbientLogContextStore`
- `PhrameCms\Core\Contract\LoggerChannelFactoryInterface` → `PhrameCms\Core\Logging\NullLoggerChannelFactory`
- `Psr\Log\LoggerInterface` → factory closure resolving `LoggerChannelFactoryInterface::channel('app')` (`LoggerChannelFactoryInterface::DEFAULT_CHANNEL`)

When `LoggingModule` is registered, it aliases `LoggerChannelFactoryInterface` to `PhrameCms\Logging\MonologChannelFactory`, so every service injecting `LoggerInterface` or `LoggerChannelFactoryInterface` transparently receives Monolog-backed loggers.

Channel names must match `LoggerChannelFactoryInterface::CHANNEL_NAME_PATTERN` (`/\A[a-z][a-z0-9_.-]{0,63}\z/`). Invalid channel names throw `InvalidArgumentException` immediately — even under `NullLoggerChannelFactory` in unit tests.

### Standard Subsystem Channels

| Channel | Package | Shipped Instrumentation Highlights |
| :--- | :--- | :--- |
| `app` | `phramecms/skeleton` / user code | Default channel resolved when injecting `Psr\Log\LoggerInterface`. |
| `php` | `phramecms/logging` | `PhpErrorHandler`: PHP warnings (`warning`), notices & deprecations (`notice`, or `warning` for deprecations when `PHRAME_DEBUG=1`), user/recoverable errors (`error`), and fatal shutdown errors (`E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR` at `critical`). Respects `@` suppression and chains cleanly to any prior error handler. |
| `core` | `phramecms/core` | `OperationBus`: unhandled step-6 runtime `Throwable`s (`error`), expected `AuthorizationException`/`ValidationException` rejections (`debug`), and idempotency replay hits (`debug`). |
| `routing` | `phramecms/routing` | `HttpKernel`: 5xx / unhandled request exceptions (`error` with `exception`, `status`, `http_method`, `http_path`, `route`), 400/405 exceptions (`debug`, or `info` when `logHttp4xx` is enabled), optional 4xx responses (`info` when `logHttp4xx` is enabled), and request completion timing (`debug` with `status`, `duration_ms`). |
| `database` | `phramecms/database` | `DbalConnection`: connection, query, and rollback failures (`error` — **parameterized SQL only, never bound parameter values**); slow queries at or above `slowQueryThresholdMs` (`warning`, default `200` ms, with parameterized `sql`, `duration_ms`, `threshold_ms`). |
| `config` | `phramecms/config` | `ConfigManager`: configuration import/rollback errors (`error`) and schema validation anomalies (`warning`). |
| `user` | `phramecms/user` | `SessionManager`, `AgentTokenManager`, `OneTimeLoginManager`: failed password logins (`notice`, user ID / identifier only — never passwords), failed bearer token auth (`warning`, `token_prefix` only — never raw tokens), one-time login link failures (`warning`) and redemptions (`info`). |
| `entity` | `phramecms/entity` | `DatabaseEntityRepository` & `SchemaApplyOperation`: unexpected persistence/reference-index errors (`error`) and schema conflict rejections (`notice`). |
| `api` | `phramecms/api` | `ApiResponder` & `OpenApiGenerator`: unhandled REST/JSON:API exceptions (`error`) and OpenAPI generation warnings (`warning`). |
| `mcp` | `phramecms/mcp` | `McpServer`, `StdioTransport`, `HttpMcpHandler`: invalid JSON-RPC frames (`warning`) and unhandled tool/resource execution exceptions (`error`). |
| `cli` | `phramecms/cli` | `CliApplication`: unhandled command exceptions (`error`). |
| `admin` | `phramecms/admin` | `AdminLoggingMiddleware` & `AdminResponder`: CSRF validation rejections (`warning`) and Admin controller or Twig rendering exceptions (`error`). |

---

## 3. Two-Layer Configuration Model

Operational logging separates **infrastructure/bootstrap configuration** (owned by environment variables) from **portable runtime tuning** (optionally stored in `phramecms/config`).

### Layer 1: Bootstrap & Environment (`PHRAME_LOG_*` → `LoggingConfig`)

Layer 1 is parsed by `App\AppConfig::fromEnvironment()` and passed to `new LoggingModule($config->loggingConfig())` **first** in `App\AppBootstrap::boot()`, before `DatabaseModule`, `ConfigModule`, or `RoutingModule` initialize. This guarantees that boot errors, bad `PHRAME_DSN` values, and database outages are always logged — and prevents Git-tracked `config/sync/` files from hardcoding host paths or container sinks.

> **Standalone `LoggingModule` default vs. `skeleton` default**: Constructing `new LoggingModule()` with no arguments uses `LoggingConfig::defaults()`, which enables `stderr` only at `info` level. In `phramecms/skeleton`, `PHRAME_LOG_SINKS` defaults to `stderr,file` so local development and small single-host deployments get queryable daily JSONL files in `var/log/` immediately with zero SQLite write contention.

| Environment Variable | Default in `skeleton` | Valid Values / Range | Behavior |
| :--- | :--- | :--- | :--- |
| `PHRAME_LOG_SINKS` | `stderr,file` | Comma-separated subset of `stderr`, `file`, `syslog`, `db`, `null` | Active log sinks. **`stdout` is rejected** with `InvalidArgumentException` to protect `bin/phrame-mcp` and `bin/phrame --json`. Set `stderr` in read-only containers. |
| `PHRAME_LOG_LEVEL` | `info` (`debug` if unset & `PHRAME_DEBUG=1`) | `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` | Global minimum PSR-3 severity level. |
| `PHRAME_LOG_FORMAT` | `auto` | `auto`, `json`, `line` | Format for `stderr` (`auto` selects `SafeLineFormatter` when `PHRAME_DEBUG=1` and `CanonicalJsonLineFormatter` when `PHRAME_DEBUG=0`). The `file` sink **always** writes canonical JSON Lines (`.jsonl`). |
| `PHRAME_LOG_DIR` | `<project-root>/var/log` | Writable directory strictly outside `public/` | Directory for daily `phrame-YYYY-MM-DD.jsonl` files when `file` sink is enabled. Paths inside `public/` or `$publicDir` are rejected with `InvalidArgumentException`. |
| `PHRAME_LOG_MAX_FILES` | `7` | Integer `1`–`365` | Maximum number of daily `.jsonl` files retained by `RotatingJsonlFileHandler`. |
| `PHRAME_LOG_FINGERS_CROSSED` | `0` (`false`) | Boolean (`0`/`1`, `false`/`true`) | Wraps `stderr` and `file` handlers in Monolog `FingersCrossedHandler` (activates on `Level::Error`, buffer cap `250` records, `stopBuffering: false`). |
| `PHRAME_LOG_DB_LEVEL` | `warning` | PSR-3 level (`debug`–`emergency`) | Minimum severity accepted by the opt-in `db` sink (combined via `max($channelLevel, $dbLevel)`). |
| `PHRAME_LOG_DB_MAX_ROWS` | `5000` | Integer `100`–`100000` | Hard upper ceiling on rows kept in `phrame_log_entries` when `db` sink is enabled. |
| `PHRAME_LOG_REGISTER_ERROR_HANDLERS` | `1` (`true`) | Boolean (`0`/`1`, `false`/`true`) | Controls whether `LoggingModule::boot()` registers `PhpErrorHandler` on the `'php'` channel. Set `0` in PHPUnit suites. |

### Layer 2: Optional Runtime Tuning (`logging.settings` via `phramecms/config`)

When `phramecms/config` is installed, `LoggingModule` registers `PhrameCms\Logging\Config\LoggingSettingsSchemaProvider` (config name `logging.settings`) under `phrame.config_schema`. `MonologChannelFactory` reads `logging.settings` lazily after `Kernel::boot()` and **fails open** to `LoggingRuntimeSettings::fromBaseConfig($config)` (emitting a fallback warning to `stderr`) if `ConfigManager` is unavailable or fails.

| Property | Type & Range | Default | Effect |
| :--- | :--- | :--- | :--- |
| `channel_levels` | `object` (`channel => PSR-3 level`) | `{}` | Per-channel minimum severity overrides applied by `MonologChannelFactory::channel()` (for example, `{"entity": "debug", "routing": "warning"}`). Channel names must match `CHANNEL_NAME_PATTERN`. |
| `slow_query_threshold_ms` | `integer` (`0`–`60000`) | `200` | Validated slow-query threshold in milliseconds exposed on `LoggingRuntimeSettings` (`0` disables); matches `DatabaseModule`'s `$slowQueryThresholdMs` parameter (`DbalConnection::DEFAULT_SLOW_QUERY_THRESHOLD_MS = 200`). |
| `log_http_4xx` | `boolean` | `false` | Validated HTTP 4xx logging flag exposed on `LoggingRuntimeSettings`; matches `RoutingModule`'s `$logHttp4xx` parameter (`HttpKernel` logs 4xx responses at `info` when `true`). |
| `db_retention_days` | `integer` (`1`–`365`) | `14` | Maximum age in days for rows retained in `phrame_log_entries` by `DatabaseLogHandler`. |
| `db_max_rows` | `integer` (`100`–`100000`) | `PHRAME_LOG_DB_MAX_ROWS` | Runtime row cap for `phrame_log_entries`; always **clamped** to `min($db_max_rows, PHRAME_LOG_DB_MAX_ROWS)` so config cannot bypass the operator's Layer-1 ceiling. |

Update `logging.settings` using `config.set` (which enforces `config.write` or `config.logging.settings.write`; `log.admin` separately gates `log.prune` and administrative log governance):

```bash
./bin/phrame op:run config.set --dry-run --scopes=config.write \
  --input='{
    "name": "logging.settings",
    "data": {
      "channel_levels": { "entity": "debug", "database": "info" },
      "db_retention_days": 7,
      "db_max_rows": 2500
    },
    "reason": "Temporarily raise entity log verbosity"
  }' --json
```

---

## 4. Monolog Pipeline, Canonical JSONL & Secret Redaction

Every record emitted through `MonologChannelFactory` flows through a deterministic 5-stage processor pipeline before reaching any built-in or custom handler:

```text
Caller ($logger->error($msg, $ctx))
  └─▶ Monolog Logger (handles if any attached sink/handler accepts the record level)
        ├─ 1. AmbientContextProcessor            (correlation_id, transport, actor_id, actor_type, operation, route)
        ├─ 2. SecretRedactionProcessor (Pre)     (scrub sensitive context before {placeholder} interpolation)
        ├─ 3. PsrLogMessageProcessor             (PSR-3 {key} interpolation on already-redacted context)
        ├─ 4. Custom phrame.log_processor(s)     (each wrapped in FaultTolerantProcessor)
        └─ 5. SecretRedactionProcessor (Final)   (ALWAYS LAST — scrubs custom extra/context & message patterns)
              ├─▶ Built-in Sinks gated by channel_levels / PHRAME_LOG_LEVEL (stderr | file | syslog | db)
              └─▶ Custom phrame.log_handler(s) gated by each handler's Monolog Level (FaultTolerantHandler)
```

### Mandatory Secret Redaction (`SecretRedactionProcessor`)

`PhrameCms\Logging\Processor\SecretRedactionProcessor` runs **twice** — before `PsrLogMessageProcessor` (preventing `{password}` or `{token}` placeholders from ever interpolating plaintext secrets into `$record->message`) and **strictly last** after all custom `phrame.log_processor` services:

- **Sensitive key masking**: Recursively replaces values with `[REDACTED]` for any key (case-insensitive, `-` normalized to `_`) containing `password`, `passwd`, `secret`, `token`, `api_key`, `apikey`, `authorization`, `cookie`, `private_key`, `privatekey`, `dsn`, `passphrase`, `csrf`, `session_id`, `sessionid`, `credit_card`, `creditcard`, or `bearer`.
- **Safe metadata allowlist**: Preserves non-secret identifiers `token_id`, `tokenid`, `token_prefix`, and `tokenprefix` (mirroring `DatabaseAuditLogger`).
- **Inline string & stack-trace scrubbing**: Scrubs inline DSN credentials (`scheme://user:pass@host` → `scheme://user:[REDACTED]@host`), `Bearer <token>` / JWT strings, and `Basic <credentials>` across messages, string values, and normalized `Throwable` stack traces.
- **Bounds protection**: Caps nested arrays at depth `8` (`[MAX_DEPTH]`) and exception stack traces at `25` frames, setting `extra._truncated = true` when truncated.

### Canonical JSON Lines Schema (`CanonicalJsonLineFormatter`)

Used unconditionally by the `file` sink and by `stderr` in `json` mode (including `auto` when `PHRAME_DEBUG=0`). Emits one UTC JSON object per line, bounded to `8,192` bytes per `message` and `32,768` bytes per serialized line (`extra._truncated = true` if trimmed):

```json
{
  "timestamp": "2026-12-13T11:25:14.382910+00:00",
  "level": "error",
  "channel": "routing",
  "message": "Unhandled exception in HTTP request.",
  "correlation_id": "req_01JFK7Z2P9X8R2V4M6N1Q3W5E7",
  "transport": "http",
  "actor_id": "usr_admin_1",
  "actor_type": "human",
  "operation": "entity.create",
  "context": {
    "status": 500,
    "http_method": "POST",
    "http_path": "/api/v1/content/article",
    "route": "api.entity.create"
  },
  "extra": {}
}
```

When `stderr` runs in human-readable `line` mode (or `syslog`), `PhrameCms\Logging\Formatter\SafeLineFormatter` strips ANSI escape sequences and escapes `\r`/`\n` to prevent CRLF log forging and terminal injection.

### Built-In Sinks & Failure Isolation

1. **`stderr`**: Writes to `php://stderr` using `CanonicalJsonLineFormatter` (`json`) or `SafeLineFormatter` (`line`).
2. **`file` (`RotatingJsonlFileHandler`)**: Appends atomically (`FILE_APPEND | LOCK_EX`) to `<PHRAME_LOG_DIR>/phrame-YYYY-MM-DD.jsonl` (UTC date), creating directories with mode `0750` and files with mode `0640`, refusing symlinks, and pruning excess daily files beyond `PHRAME_LOG_MAX_FILES`. If disk writes fail (for example, on a read-only container filesystem), it trips a per-process circuit breaker and writes a single warning to `stderr` instead of throwing a 500.
3. **`syslog`**: Delegates to Monolog `SyslogHandler('phramecms', LOG_USER)` formatted with `SafeLineFormatter`, wrapped in `FaultTolerantHandler`.
4. **`db` (`DatabaseLogHandler`, opt-in)**: Inserts into `phrame_log_entries` (installed by `LoggingSchemaInstaller` via `./bin/phrame schema:install`). Enforces a `$writing` re-entrancy guard, a per-process circuit breaker falling back to `stderr` on failure, minimum severity `max($channelLevel, PHRAME_LOG_DB_LEVEL)`, and probabilistic pruning (1-in-100 writes) bounded by `db_retention_days` and `db_max_rows`.
5. **`null`**: Uses Monolog `NoopHandler` (useful in isolated tests).

---

## 5. Production Container & Operational Checklist

Before deploying PhrameCMS to production containers (Docker, Kubernetes, ECS, Fly.io, systemd), verify every item below:

1. **Stream JSON Lines to `stderr` in read-only containers**:
   ```dotenv
   PHRAME_DEBUG=0
   PHRAME_LOG_SINKS=stderr
   PHRAME_LOG_LEVEL=info
   PHRAME_LOG_FORMAT=json
   ```
   Using `PHRAME_LOG_SINKS=stderr` avoids ephemeral container disk writes and feeds structured JSONL straight into your container runtime and log shipper (Fluent Bit, Vector, Promtail/Loki, Datadog Agent, or CloudWatch).
2. **Never route operational logs to `stdout`**:
   `LoggingConfig::parseSinks()` strictly rejects `stdout` with an `InvalidArgumentException`. `./bin/phrame-mcp` reserves `stdout` exclusively for newline-delimited JSON-RPC 2.0 frames, and `./bin/phrame --json` emits machine-readable JSON envelopes to `stdout`. Keep `php.ini` `display_errors = Off` and `log_errors = On` in production as well.
3. **Consider `fingers_crossed` for low-noise deep diagnostics**:
   Setting `PHRAME_LOG_FINGERS_CROSSED=1` with `PHRAME_LOG_LEVEL=debug` buffers up to `250` records per request inside Monolog's `FingersCrossedHandler` (`ErrorLevelActivationStrategy(Level::Error)`, `stopBuffering: false`). Healthy requests emit zero debug noise, while any `error`+ event immediately flushes the preceding debug trail to `stderr`/`file`.
4. **Opt into the capped `db` ring-buffer only when needed — and keep it bounded**:
   - **When to use `db`**: Ephemeral multi-replica containers running PostgreSQL or MariaDB where operators or AI agents want live `/admin/logs` and `log.list` / `phrame://logs/recent` queries without mounting shared log volumes.
   - **How to enable safely**:
     1. Set `PHRAME_LOG_SINKS=stderr,db` (keep `stderr` active for your external log shipper).
     2. Keep `PHRAME_LOG_DB_LEVEL=warning` (never `debug` or `info` on busy sites or SQLite) and keep `PHRAME_LOG_DB_MAX_ROWS=5000` (or lower on small databases).
     3. Run `./bin/phrame schema:install` during deployment so `LoggingSchemaInstaller` creates the `phrame_log_entries` table and indexes.
     4. Schedule periodic cleanup (for example, daily cron) via `./bin/phrame log:prune --older-than-days=14 --json`.
   - **Avoid `db` on concurrent SQLite sites**: Prefer `stderr,file` (or `stderr` only) with SQLite to eliminate write-lock contention.
5. **Keep `PHRAME_LOG_DIR` outside `public/` and out of Git**:
   If you retain the `file` sink on a VM or persistent volume, keep `PHRAME_LOG_DIR` outside `public/` (enforced automatically by `LoggingConfig`) and ensure `var/log/` stays in `.gitignore`.
6. **Disable PHP error handler registration in PHPUnit**:
   Set `PHRAME_LOG_REGISTER_ERROR_HANDLERS=0` (or `registerErrorHandlers: false` in `LoggingConfig`) in test harnesses so PHPUnit's own deprecation/warning assertions remain intact.

---

## 6. Multi-Surface Diagnostics

`LoggingModule` automatically selects the best available `PhrameCms\Logging\Contract\LogReaderInterface` backing store in strict precedence order:

1. **`DatabaseLogReader` (`source: 'db'`)** — selected when the `db` sink is configured and `phrame_log_entries` exists. Uses SQL indexes on `occurred_at`, `level_rank`, `channel`, `correlation_id`, `transport`, `actor_id`, and `operation`.
2. **`JsonlFileLogReader` (`source: 'file'`)** — selected when `file` sink is configured (default in `skeleton`). Scans daily `phrame-YYYY-MM-DD.jsonl` files newest-first in `64 KiB` backward chunks, validates filenames strictly against `/\Aphrame-\d{4}-\d{2}-\d{2}\.jsonl\z/`, rejects symlinks, skips partial/malformed lines, and enforces a `20,000`-line scan cap (`truncated: true` if hit).
3. **`NullLogReader` (`source: 'none'`, `available: false`)** — selected when only `stderr`, `syslog`, or `null` sinks are configured. CLI, MCP, and Admin UI render a clear status notice instead of failing.

### RBAC Permissions (`log.read` & `log.admin`)

Both permissions are registered in `PhrameCms\Admin\Http\AccessControlCatalog` under **Logging & Diagnostics** and follow PhrameCMS's deny-by-default RBAC model:

- **`log.read`**: Grants read-only inspection via `log.list`, CLI `log:list`, MCP `log_list` & `phrame://logs/recent`, and Admin UI `/admin/logs` + Dashboard widget. Kept intentionally separate from `audit.read` for least-privilege diagnostic/support roles and AI agents.
- **`log.admin`**: Grants `log.prune` (deleting expired `.jsonl` files and/or `phrame_log_entries` rows) and administrative log governance.

### Operations (`log.list` & `log.prune`)

- **`log.list`** (`LogListOperation`, permission `log.read`, read-only):
  Supports `limit` (`1`–`200`, default `50`), `offset`, `level`, `min_level`, `channel`, `correlation_id`, `transport` (`http` | `mcp` | `cli` | `internal`), `actor_id`, `operation`, `search` (case-insensitive substring match on `message`, max 200 chars), `since`, and `until` (ISO-8601 timestamps). Returns `{ records, count, total, limit, offset, source, available, truncated, channels }`.
- **`log.prune`** (`LogPruneOperation`, permission `log.admin`, `mutatesState: true`, `supportsDryRun: true`):
  Accepts `older_than_days` (`1`–`365`, default `14`) and `max_rows` (`100`–`100000`, clamped to `PHRAME_LOG_DB_MAX_ROWS`). Preview safely with `dry_run: true` before deleting; live executions emit an `AuditRecord`.

### CLI Commands (`phramecms/cli`)

When `phramecms/cli` is installed, `LoggingModule` registers three commands (all supporting the global `--json` flag):

```bash
# Query redacted logs with filters
./bin/phrame log:list --min-level=warning --channel=database --limit=25
./bin/phrame log:list --correlation-id="req_01JFK7Z2P9X8R2V4M6N1Q3W5E7" --json

# Tail recent entries oldest-to-newest, or stream live updates with -f / --follow
./bin/phrame log:tail --lines=50 --min-level=info
./bin/phrame log:tail --channel=routing --min-level=warning -f

# Preview and execute log pruning
./bin/phrame log:prune --older-than-days=14 --dry-run --json
./bin/phrame log:prune --older-than-days=14 --max-rows=5000
```

See the [CLI Commands Reference](../reference/cli-commands.md#operational-logging-cli-commands-phramecmslogging) for complete option tables.

### MCP Tools & Resource (`phramecms/mcp`)

Because `log.list` and `log.prune` are standard `OperationBus` operations, `McpServer` automatically exposes them to actors holding the required scopes:

- **Tool `log_list`** (requires `log.read`): Query filtered, redacted operational log entries (for example, by `correlation_id`, `channel`, `min_level`, or `search`).
- **Tool `log_prune`** (requires `log.admin`, supports `dry_run` & `idempotency_key`): Preview or prune expired log files and DB rows.
- **Resource `phrame://logs/recent`** (`PhrameCms\Logging\Bridge\Mcp\LogResourceProvider`, requires `log.read`): Returns the latest `50` redacted `warning`-and-above operational log entries as `application/json` (mirroring `phrame://audit/recent`).

This lets a diagnostic AI agent with `["log.read", "audit.read"]` inspect `phrame://logs/recent`, pull full context for a failing request via `log_list` (`correlation_id`), and correlate it against `audit_list` without ever gaining write permissions or seeing redacted credentials.

### Admin UI (`/admin/logs`)

When `phramecms/admin` is installed, `LoggingModule` automatically registers:

- **Route `GET /admin/logs`** (`admin.logging.index`, session-authenticated via `AdminRoute`, gated by `log.read`) with filter controls (`min_level`, `channel`, `transport`, `correlation_id`, `search`), pagination, severity badges, expandable auto-escaped JSON `context`/`extra` details (zero `|raw` Twig filters), clickable `correlation_id` cross-links to `/admin/audit?correlation_id=...` (when the user holds `audit.read`), and a clear notice when running in streaming-only (`source: 'none'`) mode.
- **Navigation item**: **System Logs** under the `system` menu group (`weight: 75`, requires `log.read`).
- **Dashboard KPI widget**: **System Errors (24h)** (`LoggingDashboardWidget`, `id: 'logging.errors_24h'`, `weight: 75`, requires `log.read`), linking straight to `/admin/logs?min_level=error` (or displaying `Streaming` when no local reader is enabled).

---

## 7. Custom Monolog Handlers & Processors

`phramecms/logging` intentionally does **not** bundle third-party observability SDKs (Sentry, Datadog, Loki, Slack). Instead, register any Monolog v3 handler or processor through two official DI service tags:

- **`phrame.log_handler`** (`PhrameCms\Logging\Contract\LogHandlerProviderInterface::SERVICE_TAG`): Attach one or more `Monolog\Handler\HandlerInterface` instances per channel (or across all channels). Each handler is wrapped in `FaultTolerantHandler` so unreachable external webhooks log a single throttled fallback warning to `stderr` and never crash requests.
- **`phrame.log_processor`** (`PhrameCms\Logging\Contract\LogProcessorProviderInterface::SERVICE_TAG`): Attach custom `Monolog\Processor\ProcessorInterface` instances per channel (each wrapped in `FaultTolerantProcessor`). Every custom processor runs **before** the mandatory final-stage `SecretRedactionProcessor`, so custom enrichment can never leak credentials into any sink.

Follow the step-by-step [Custom Monolog Handler and Processor Cookbook](../cookbook/custom-monolog-handler-and-processor.md) for complete Sentry, Datadog, and Slack registration examples and an in-process PHPUnit verification test.

## Related Guides

- [Custom Monolog Handler and Processor](../cookbook/custom-monolog-handler-and-processor.md) — Copy-pasteable recipe for `phrame.log_handler` (Sentry, Datadog, Slack) and `phrame.log_processor` with final-stage redaction tests.
- [Security & Production Deployment](security-production.md) — Production environment flags, Nginx configuration, CSRF, and secret hygiene.
- [Users, RBAC, and AI Agent Tokens](users-rbac-tokens.md) — Managing `log.read`, `log.admin`, `audit.read`, and scoped AI Agent Tokens.
- [Environment Variables Reference](../reference/env-vars.md) — Full reference of `PHRAME_LOG_*` and runtime environment variables.
- [Service Tags Reference](../reference/service-tags.md) — All 23 official DI service tags including `phrame.log_handler` and `phrame.log_processor`.
