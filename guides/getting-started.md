---
title: "Getting Started"
slug: getting-started
section: getting-started
weight: 10
summary: "Install PhrameCMS from phramecms/skeleton, run the idempotent site installer, and make your first JSON:API and MCP calls."
audience: both
since_version: "0.1"
related:
  - guide/architecture
  - guide/users-rbac-tokens
  - guide/configuration-sync
  - reference/content-modeling-field-types
  - recipe/standalone-public-site-theme
  - recipe/data-driven-public-site
---

# Getting Started

This guide walks you from a clean checkout of `phramecms/skeleton` to a live local PhrameCMS instance with an initialized database, Admin UI access, a scoped AI Agent Token, and working JSON:API and Model Context Protocol (MCP) calls.

## Requirements

Choose either the optional Docker development workflow or a native PHP environment:

- **Bare PHP path**: PHP `^8.5` (with `pdo_sqlite`, `pdo_pgsql`, or `pdo_mysql`) and Composer `^2.8`
- **Optional Docker path**: Docker Engine and Docker Compose v2

## 1. Create a PhrameCMS Project

Scaffold a new project from `phramecms/skeleton`:

```bash
composer create-project phramecms/skeleton my-phrame-site
cd my-phrame-site
```

The starter project gives you thin, production-safe entrypoints backed by `phramecms/cms` (`phramecms/core` + all 13 official modules):

- `public/index.php` — PSR-7/PSR-15 HTTP entrypoint (Admin UI at `/admin`, Headless JSON:API at `/api/v1/*`, Streamable HTTP MCP at `/mcp`)
- `bin/phrame` — Structured CLI binary supporting `--json`
- `bin/phrame-mcp` — Deny-by-default authenticated Stdio MCP server
- `bin/dev` and `docker-dev/` — Optional local-development Docker Compose stack (`nginx` + `php:8.5-fpm-alpine`), safe to remove if unused
- `config/modules.php.example` — Template copied to `config/modules.php` (declarative project-local module registry) by `./bin/phrame site:install` when absent
- `config/sync/` — Git-tracked canonical JSON configuration sync directory

## 2. Boot Your Local Runtime

PhrameCMS does not dictate your hosting stack. Use either bare PHP 8.5 or the optional `docker-dev/` stack.

### Option A: Bare PHP 8.5 (`composer serve`)

Copy the example environment file:

```bash
cp .env.example .env
```

Leaving `PHRAME_DSN=` empty defaults to SQLite at `<project-root>/var/phrame.sqlite`.

Start PHP's built-in development server (serves `public/index.php` on `http://127.0.0.1:8080`):

```bash
composer serve
```

### Option B: Optional Local Docker Stack (`docker-dev/`)

A `.env` file is **optional** for the default SQLite Docker stack: `./bin/dev up -d` works out of the box using the defaults in `docker-dev/compose.yaml` (`PHRAME_DSN=sqlite:/app/var/phrame.sqlite`, bound to `127.0.0.1:8080`).

Start the default 2-container stack (`nginx` + `php`, backed by SQLite at `var/phrame.sqlite`):

```bash
./bin/dev up -d
```

If port `8080` is already in use on your host, create a `.env` file (or copy `.env.example`) and set `PHRAME_HTTP_PORT`:

```dotenv
PHRAME_HTTP_PORT=8081
```

Whenever `.env` exists in the project root, `./bin/dev` automatically passes `--env-file .env` to `docker compose`. Re-run `./bin/dev up -d` after changing `PHRAME_HTTP_PORT`, and replace `8080` with your chosen port in the URLs below (see [Environment Variables Reference](../reference/env-vars.md) for all supported variables).

To test against PostgreSQL or MariaDB locally instead, pass a database overlay flag:

```bash
# PostgreSQL overlay (docker-dev/compose.postgres.yaml)
./bin/dev up --db-backend=postgres -d

# MariaDB overlay (docker-dev/compose.mariadb.yaml)
./bin/dev up --db-backend=mariadb -d
```

If `vendor/` is not yet installed, run Composer inside the PHP container:

```bash
./bin/dev exec php composer install
```

When using Docker, prefix CLI commands in the sections below with `./bin/dev exec php`. Stop the stack when finished with `./bin/dev down`.

## 3. Run the Idempotent Site Installer

Run `./bin/phrame site:install` (`App\Command\SiteInstallCommand`) to install all registered module database schemas (`SchemaInstallRunner`), create the default system roles (`role_admin` with `*` and an empty `role_anonymous` with zero permissions) and administrator account, and optionally mint an initial AI Agent Token:

```bash
./bin/phrame site:install \
  --issue-agent-token \
  --agent-name=dev-agent \
  --agent-scopes='schema.read,entity.content.article.read,entity.content.article.create'
```

### Verified `site:install` Flags

| Flag | Default | Description |
| :--- | :--- | :--- |
| `--admin-user=<name>` | `admin` | Username for the initial administrator account |
| `--admin-email=<email>` | `admin@example.com` | Email address for the initial administrator account |
| `--admin-password=<pass>` | *(random strong password)* | Explicit administrator password (when omitted, a random password is generated and displayed once) |
| `--issue-agent-token` | `false` | Issue a scoped AI Agent Token attributed `on_behalf_of` the admin user |
| `--agent-name=<name>` | `local-dev-agent` | Display name for the issued AI Agent Token |
| `--agent-scopes=<csv>` | `*` | Comma-separated permission scopes for the issued AI Agent Token |
| `--json` | `false` | Emit structured JSON output including `schemas_installed`, `modules_config_created`, `anonymous_role_created`, `anonymous_role`, `admin_user`, `generated_password`, and `agent_token` |

`site:install` is idempotent: re-running it never overwrites an existing administrator password, while still installing any newly registered module schemas and issuing a fresh token when `--issue-agent-token` is passed. Record the generated admin password and `plaintext_token` shown once in the output.

> **Least privilege:** Prefer explicit comma-separated scopes over `--agent-scopes='*'` for real agents. See [Users, RBAC, and AI Agent Tokens](users-rbac-tokens.md) for permission syntax and scope design.

Open `http://127.0.0.1:8080/admin` and sign in with your administrator credentials.

## 4. Make Your First JSON:API Calls

### Define a Content Model (`schema.apply`)

Before querying `/api/v1/content/content/article`, create the `content` entity type, `article` bundle, and `title` field. You can define them visually in `/admin/schema` or in one additive, idempotent CLI call via `schema.apply` (`PhrameCms\Entity\Operation\SchemaApplyOperation`):

```bash
./bin/phrame op:run schema.apply --scopes=schema.modify --input='{
  "entity_types": [
    {"id": "content", "label": "Content"}
  ],
  "bundles": [
    {"entity_type": "content", "id": "article", "label": "Article", "label_template": "{title}"}
  ],
  "fields": [
    {
      "entity_type": "content",
      "name": "title",
      "type": "string",
      "instances": [
        {"bundle": "article", "label": "Title", "required": true}
      ]
    }
  ]
}'
```

> **Note:** `op:run` defaults to empty scopes (deny-by-default), so `--scopes=schema.modify` is required. Add `--dry-run` to preview the diff before applying; re-running the command is idempotent and reports `"changed": false` once the schema is already in place. For all 12 built-in field types, settings, validation constraints, `label_template` syntax, and `entity.list` filter/sort operators, see [Content Modeling & Field Types Reference](../reference/content-modeling-field-types.md).

### Public OpenAPI 3.1 Specification

`GET /api/v1/openapi.json` is public by default (`ApiRouteProvider` marks it with `meta: ['public' => true]`) and dynamically reflects every registered entity type, bundle, and field:

```bash
curl -fsS http://127.0.0.1:8080/api/v1/openapi.json | head -c 400
```

### Authenticated Content Collection Request

All `/api/v1/config/*`, `/api/v1/schema/*`, and content write/revision routes require a Bearer AI Agent Token via `BearerAuthMiddleware` (deny-by-default). Content read endpoints (`GET /api/v1/content/{entity_type}/{bundle}` and `GET /api/v1/content/{entity_type}/{bundle}/{id}`) are registered with `meta: ['optional_auth' => true]`, which attaches `AuthenticatedActor::anonymous()` when no `Authorization` header is present — remaining deny-by-default (`401`) unless `entity.<type>.<bundle>.read_published` is explicitly granted on `role_anonymous` (see [Users, RBAC, and AI Agent Tokens](users-rbac-tokens.md#anonymous-public-reads-role_anonymous--optional_auth)).

Query the `content` / `article` collection over JSON:API (`application/vnd.api+json`):

```bash
curl -fsS http://127.0.0.1:8080/api/v1/content/content/article \
  -H "Authorization: Bearer <AGENT_TOKEN>" \
  -H "Accept: application/vnd.api+json"
```

Create a content entity (optionally add `?dry_run=1` to preview without persisting, or send an `Idempotency-Key` header for safe retries):

```bash
curl -fsS -X POST "http://127.0.0.1:8080/api/v1/content/content/article" \
  -H "Authorization: Bearer <AGENT_TOKEN>" \
  -H "Content-Type: application/json" \
  -H "Idempotency-Key: create-hello-world-1" \
  -d '{
    "data": {
      "type": "content--article",
      "attributes": {
        "title": "Hello PhrameCMS"
      }
    }
  }'
```

A `201 Created` JSON:API response uses canonical `snake_case` keys across all PhrameCMS-owned attributes and metadata (`created_at`, `updated_at`, `created_by`, `updated_by`, `revision_id`, `display_label`, `dry_run`; see [JSON Key-Casing Convention](../reference/operations-mcp.md#json-key-casing-convention)):

```json
{
  "data": {
    "type": "content--article",
    "id": "ent_01j...",
    "attributes": {
      "title": "Hello PhrameCMS",
      "state": "draft",
      "created_at": "2026-05-01T10:00:00+00:00",
      "updated_at": "2026-05-01T10:00:00+00:00",
      "created_by": "tok_...",
      "updated_by": "tok_..."
    },
    "meta": {
      "revision_id": "rev_01j...",
      "display_label": "Hello PhrameCMS"
    }
  },
  "meta": {
    "dry_run": false,
    "diff": {
      "before": null,
      "after": {
        "id": "ent_01j...",
        "entity_type": "content",
        "bundle": "article",
        "revision_id": "rev_01j...",
        "state": "draft",
        "display_label": "Hello PhrameCMS",
        "fields": { "title": "Hello PhrameCMS" },
        "created_at": "2026-05-01T10:00:00+00:00",
        "updated_at": "2026-05-01T10:00:00+00:00",
        "created_by": "tok_...",
        "updated_by": "tok_..."
      }
    }
  },
  "links": {
    "self": "/api/v1/content/content/article/ent_01j..."
  }
}
```

## 5. Make Your First MCP Calls

PhrameCMS exposes registered `OperationBus` operations as MCP tools (with dots sanitized to underscores, e.g. `auth.whoami` → `auth_whoami`, `entity.schema` → `entity_schema`) and read-only state as `phrame://` MCP resources. Both transports enforce deny-by-default authentication via `TokenAuthenticatorInterface` and filter visible tools with `RbacPolicyEnforcer::canDiscover()`.

### Option A: Streamable HTTP MCP (`POST /mcp`)

> **Recommended for Docker users without host PHP 8.5:** Streamable HTTP MCP connects directly to `POST http://127.0.0.1:8080/mcp` through the running Docker stack (`nginx` → `php`), requiring no PHP installation on your host machine.

Send JSON-RPC 2.0 requests to `POST /mcp` with your Bearer Agent Token:

```bash
# List tools permitted for this token's scopes
curl -fsS -X POST http://127.0.0.1:8080/mcp \
  -H "Authorization: Bearer <AGENT_TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'

# Verify identity and granted scopes with auth_whoami
curl -fsS -X POST http://127.0.0.1:8080/mcp \
  -H "Authorization: Bearer <AGENT_TOKEN>" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"auth_whoami","arguments":{}}}'
```

### Option B: Stdio MCP (`./bin/phrame-mcp`)

#### Bare PHP 8.5 on Host

Configure your MCP client (IDE or desktop agent) to launch `./bin/phrame-mcp` with `PHRAME_MCP_TOKEN` (or `--token=<AGENT_TOKEN>`):

```json
{
  "mcpServers": {
    "phramecms": {
      "command": "/path/to/my-phrame-site/bin/phrame-mcp",
      "env": {
        "PHRAME_MCP_TOKEN": "<AGENT_TOKEN>"
      }
    }
  }
}
```

#### Docker Stack Without Host PHP 8.5 (`./bin/dev exec -T`)

If your MCP client requires Stdio transport and you do not have PHP 8.5 on the host (make sure the Docker stack is running with `./bin/dev up -d`), wrap `./bin/phrame-mcp` through `./bin/dev exec -T` (`-T` disables pseudo-TTY allocation so `stdout` stays clean for newline-delimited JSON-RPC 2.0 framing):

```bash
./bin/dev exec -T -e PHRAME_MCP_TOKEN=<AGENT_TOKEN> php ./bin/phrame-mcp
```

In your MCP client configuration (`./bin/dev` resolves the project root from its own path, so invoking it by absolute path works from any working directory):

```json
{
  "mcpServers": {
    "phramecms": {
      "command": "/path/to/my-phrame-site/bin/dev",
      "args": [
        "exec",
        "-T",
        "-e",
        "PHRAME_MCP_TOKEN=<AGENT_TOKEN>",
        "php",
        "./bin/phrame-mcp"
      ]
    }
  }
}
```

> **Tip:** To avoid passing the token in process arguments (`-e PHRAME_MCP_TOKEN=...`), you can alternatively store `PHRAME_MCP_TOKEN=<AGENT_TOKEN>` in your gitignored `.env` file (which `bin/phrame-mcp` loads inside the container) and omit `-e PHRAME_MCP_TOKEN=<AGENT_TOKEN>` from `args`, or use **Option A: Streamable HTTP MCP** above.

If the token is missing, invalid, expired, or revoked, `App\Mcp\StdioRunner` writes a diagnostic message to `stderr` (keeping `stdout` clean for JSON-RPC framing) and exits with code `3` (`ExitCode::AuthorizationDenied`).

## Next Steps

- **Build Your Public Website**: `phramecms/skeleton` ships headless by default — serving a starter welcome page on `GET /` via `App\Routing\WelcomeRouteProvider` (tagged at priority `-1000`) until a custom module registers a `SiteThemeInterface` and `RouteProviderInterface`. Any custom `GET /` route registered at default priority (`0`) cleanly overrides `WelcomeRouteProvider` with zero collision. Follow [Standalone Composer-Packaged Public Site Theme](../cookbook/standalone-public-site-theme.md) and [Building a Data-Driven Public Site](../cookbook/data-driven-public-site.md) to build either a project-local (`modules/<Site>/`) or reusable Composer-packaged public website.
- Learn how the micro-kernel, 13 official modules, and `OperationBus` fit together in [Architecture Overview](architecture.md).
- Track site configuration and schemas in Git with [Configuration Sync](configuration-sync.md).
- Configure structured logging and inspect diagnostics in [Operational Logging & Diagnostics](operational-logging.md).
- Configure roles, scoped tokens, and auditing in [Users, RBAC, and AI Agent Tokens](users-rbac-tokens.md).
- Stage AI-authored changes for human review in [AI Change Proposals & Human Approval Queue](proposals.md).
