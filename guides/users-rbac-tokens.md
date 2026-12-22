---
title: "Users, RBAC, and AI Agent Tokens"
slug: users-rbac-tokens
section: security
weight: 40
summary: "Configure users, RBAC roles, granular permission strings, least-privilege AI Agent Tokens, revocation, and the immutable audit trail."
audience: both
since_version: "0.1"
related:
  - guide/proposals
  - guide/operational-logging
  - guide/security-production
  - guide/architecture
  - reference/env-vars
---

# Users, RBAC, and AI Agent Tokens

`phramecms/user` (`UserModule`) provides PhrameCMS's deny-by-default authentication, role-based access control (RBAC), scoped AI Agent Tokens, and append-only audit logging. All state is stored in dedicated tables (`phrame_users`, `phrame_roles`, `phrame_user_roles`, `phrame_agent_tokens`, `phrame_audit_log`, `phrame_sessions`, `phrame_user_one_time_tokens`) installed by `UserSchemaInstaller`.

## Actor Types and `RbacPolicyEnforcer`

`UserModule` binds `PhrameCms\User\Security\RbacPolicyEnforcer` as `PolicyEnforcerInterface` (and `OperationVisibilityEnforcerInterface`). Every `OperationBus::execute()` call evaluates authorization **before** input validation or handler execution according to the actor's `ActorType`:

| Actor Type | How Permissions Are Resolved | Notes |
| :--- | :--- | :--- |
| `ActorType::Human` | Union of permissions from all assigned `Role` entities plus any explicit `scopes()` on the actor | Inactive users (`active: false`) are always denied immediately. **Anonymous exception**: `AuthenticatedActor::anonymous()` (`id: 'anonymous'`) resolves permissions strictly from the `role_anonymous` role (`AuthenticatedActor::ANONYMOUS_ROLE_ID`) and never queries `UserRepositoryInterface`. |
| `ActorType::Agent` | **Strictly bound to the token's explicit `scopes()` allowlist** | **Never inherits human role permissions**, even when `on_behalf_of` points to an administrator with `*`. |
| `ActorType::System` | Permitted **only** when `$context['internal_system'] === true` (`RbacPolicyEnforcer::INTERNAL_SYSTEM_CONTEXT_KEY`) | Denied for all external callers. |

This separation is a core AI safety invariant: attributing an AI Agent Token to a human administrator via `on_behalf_of` gives full accountability in the audit log without ever leaking the human's broad role permissions to the agent. Always scope tokens to the smallest subset of permissions the agent's task requires (and never broader than the supervising human's authority).

### Anonymous Public Reads (`role_anonymous` & `optional_auth`)

`GET /api/v1/content/{entity_type}/{bundle}` and `GET /api/v1/content/{entity_type}/{bundle}/{id}` are registered with `meta: ['optional_auth' => true]`. When a request arrives without an `Authorization` header, `BearerAuthMiddleware` attaches `AuthenticatedActor::anonymous()` and `phrame.anonymous = true`.

`./bin/phrame site:install` idempotently pre-seeds `role_anonymous` (`id: 'role_anonymous'`, `name: 'anonymous'`, `label: 'Anonymous Visitor'`, `permissions: []`) alongside `role_admin`. Because `role_anonymous` starts with zero permissions — and also resolves to zero permissions when absent — anonymous reads remain **deny-by-default (`401 Unauthorized`)** until an administrator explicitly grants `entity.<type>.<bundle>.read_published`. Even when granted, anonymous reads are restricted strictly to `published` entities with `api_visible: false` fields and actor metadata (`created_by`/`updated_by`) redacted.

#### Option A: Admin UI Workflow (`/admin/roles`)

1. Open **`/admin/roles`** as a user with `role.read` and `role.admin` (plus the permissions you plan to grant and any existing permissions on `role_anonymous` — or `*`, such as the default administrator).
2. **Pre-seeded installs**: `role_anonymous` (`Anonymous Visitor`) appears as a protected system role alongside `role_admin`. Click **Edit** (`/admin/roles?edit_role=role_anonymous`).
3. **Upgraded databases or non-skeleton installs where `role_anonymous` does not yet exist**: Click **Initialize Anonymous Role (`role_anonymous`)** (`POST /admin/roles/initialize-anonymous`) to idempotently create `role_anonymous` with zero permissions, then edit it.
4. On the edit form, PhrameCMS displays a **Public Anonymous Access Warning** and scopes the standard permission checkboxes strictly to safe `*.read_published` permissions (excluding wildcards and write/unpublished-read permissions). Any pre-existing custom permissions granted outside that matrix (for example via CLI or MCP) are highlighted in a warning banner inside the custom permissions box so they are preserved unless intentionally removed. Click **Preview Changes (Dry Run)** to inspect the diff before saving live.

#### Option B: CLI & MCP Workflow (`role.update` / `role.create`)

After `site:install` (or Admin UI initialization), update `role_anonymous` permissions with `role.update` using `"role_id": "role_anonymous"` (`role.update` replaces the full `permissions` array; pass `--dry-run` to preview the diff first, or `"permissions": []` to revoke all public access):

```bash
# Grant published-only read access to content/article (and content/author if resolving references)
./bin/phrame op:run role.update \
  --scopes='role.admin,entity.content.article.read_published,entity.content.author.read_published' \
  --input='{
    "role_id": "role_anonymous",
    "permissions": [
      "entity.content.article.read_published",
      "entity.content.author.read_published"
    ]
  }' --json
```

If `role_anonymous` does not yet exist (for example, on an upgraded database or a custom kernel that did not run `site:install`), create it with `role.create` and **always pass `"id": "role_anonymous"` explicitly**:

```bash
# IMPORTANT: Always include "id": "role_anonymous".
# Omitting "id" generates a random "role_<hex>" ID that AuthenticatedActor::anonymous() never resolves.
./bin/phrame op:run role.create \
  --scopes='role.admin,entity.content.article.read_published' \
  --input='{
    "id": "role_anonymous",
    "name": "anonymous",
    "label": "Anonymous Visitor",
    "permissions": ["entity.content.article.read_published"]
  }' --json
```

> **MCP & privilege-boundary note:** Over MCP (`tools/call`), invoke `role_update` or `role_create` with the exact same JSON `arguments` object (you can also initialize an empty `role_anonymous` with `"permissions": []` using only `role.admin`). Both operations enforce privilege-boundary checks, so the CLI `--scopes` or MCP Agent Token scopes must cover `role.admin` **plus** every permission being granted (and, for `role.update`, every existing permission already on `role_anonymous`) — or `*`.

## Granular Permission Syntax

`RbacPolicyEnforcer::matchesPermission()` evaluates dot-separated permission strings with strict boundary rules:

- **Exact permission**: e.g., `entity.content.article.read`, `config.admin.settings.write`, `proposal.create`, `audit.read`.
- **Suffix segment wildcard (`<prefix>.*`)**: Matches any permission starting with `<prefix>.` across dot boundaries. For example, `entity.content.*` matches `entity.content.article.read` and `entity.content.article.delete`, but does **not** match `entity.content_type.read`.
- **Super-admin wildcard (`*`)**: Matches any valid permission (used by the default `role_admin` role).
- **Disallowed patterns**: Partial-segment wildcards (e.g., `entity.content.art*`) and middle wildcards (e.g., `entity.*.read`) are rejected and never match when granted.

### Common Official Permission Strings

| Area | Permissions |
| :--- | :--- |
| Content entities | `entity.<type>.<bundle>.read`, `entity.<type>.<bundle>.read_published` (published-only on `entity.get`/`entity.list`), `entity.<type>.<bundle>.create`, `entity.<type>.<bundle>.update`, `entity.<type>.<bundle>.delete`, `entity.<type>.<bundle>.publish` |
| Content schemas | `schema.read`, `schema.modify` |
| Configuration | `config.read`, `config.write`, `config.<name>.read`, `config.<name>.write`, `config.export`, `config.import` |
| Users, roles & tokens | `user.read`, `user.write`, `user.admin`, `role.read`, `role.admin`, `agent_token.read`, `agent_token.write` |
| Audit trail | `audit.read` |
| Operational logging | `log.read` (`log.list`, `phrame://logs/recent`, `/admin/logs`), `log.admin` (`log.prune` and logging governance) |
| Change proposals | `proposal.read`, `proposal.create`, `proposal.review`, plus `propose.<permission>` (see [AI Change Proposals & Human Approval Queue](proposals.md)) |

`RbacPolicyEnforcer::canDiscover()` also uses each operation's `discoveryPermissionPatterns` (such as `entity.*.*.read` or `config.*.write`) to filter MCP `tools/list` output so agents only see tools their scopes can actually invoke.

## Managing Users and Roles

Users and roles can be managed in `/admin/users` and `/admin/roles`, or via `OperationBus` operations (`user.list`, `user.create`, `user.update`, `user.assign_role`, `user.revoke_role`, `user.set_password`, `role.list`, `role.create`, `role.update`, `role.delete`):

```bash
# Create an editor role with content-only permissions
./bin/phrame op:run role.create --scopes=role.admin \
  --input='{"name":"editor","label":"Content Editor","permissions":["schema.read","entity.content.article.read","entity.content.article.create","entity.content.article.update"]}' \
  --json

# Create a human user account (passwords are hashed with PASSWORD_ARGON2ID)
./bin/phrame op:run user.create --scopes=user.write \
  --input='{"username":"alice","email":"alice@example.test","active":true,"role_ids":["role_<id>"]}' \
  --json

# Assign an additional role to an existing user
./bin/phrame op:run user.assign_role --scopes=user.admin \
  --input='{"user_id":"usr_<id>","role_id":"role_<id>"}'
```

For password resets and single-use Admin UI login links from the CLI, `phramecms/skeleton` also provides `./bin/phrame user:password <username-or-id> --generate` (or `--password-stdin`) and `./bin/phrame user:login [username|email|id]`.

## Issuing and Revoking AI Agent Tokens

`PhrameCms\User\Security\AgentTokenManager` generates random 256-bit bearer tokens prefixed with `phm_agent_`. Only the SHA-256 hash (`token_hash`) and a 12-character `token_prefix` are stored in `phrame_agent_tokens`; the `plaintext_token` is returned **once** at creation time and verified with `hash_equals()`.

### Option A: Via `agent_token.create` (Recommended for Ongoing Operations)

Requires `agent_token.write`. Supports `--dry-run`, optional `on_behalf_of` human attribution, and optional ISO-8601 `expires_at`:

```bash
./bin/phrame op:run agent_token.create --scopes=agent_token.write \
  --input='{
    "name": "article-writer",
    "scopes": [
      "schema.read",
      "entity.content.article.read",
      "entity.content.article.create"
    ],
    "on_behalf_of": "usr_<admin-id>",
    "expires_at": "2027-01-01T00:00:00Z"
  }' --json
```

You can also mint and inspect tokens in the Admin UI at `/admin/agent-tokens`, or list them via `agent_token.list` (requires `agent_token.read`).

### Option B: During Initial Bootstrap (`site:install`)

```bash
./bin/phrame site:install \
  --issue-agent-token \
  --agent-name=readonly-inspector \
  --agent-scopes='schema.read,config.read,entity.content.article.read' \
  --json
```

### Verify an Active Token (`auth.whoami`)

Any authenticated actor can call `auth.whoami` (MCP tool `auth_whoami`, zero extra permissions required) to inspect its resolved identity, `actor_type`, `on_behalf_of`, and granted scopes.

### Revoking a Token (`agent_token.revoke`)

Revocation stamps `revoked_at` immediately. Subsequent requests presenting that token fail in `AgentTokenManager::authenticate()` with `TokenRevokedException` (HTTP `401 Unauthorized` or Stdio MCP exit code `3`):

```bash
./bin/phrame op:run agent_token.revoke --scopes=agent_token.write \
  --input='{"token_id":"tok_<id>"}' --json
```

## Immutable Audit Trail

`OperationBus::execute()` emits immutable `AuditRecord` entries to `AuditLoggerInterface`, implemented by `PhrameCms\User\Audit\DatabaseAuditLogger`.

By default (`PHRAME_AUDIT_READS=0` / `Kernel::$auditReadOperations = false`), PhrameCMS unconditionally audits:

- **All state-mutating operations** (`mutatesState: true`) — live, dry-run, idempotently replayed, authorization-denied, and failed
- **All authorization denials** (`AuthorizationException`) — including denied read-only operations
- **All execution failures** — both read-only and state-mutating operations

Successful (and replayed) read-only operations (`mutatesState: false`, such as `entity.list`, `entity.get`, `config.get`, and `audit.list`) are skipped by default to avoid unnecessary database writes, SQLite lock contention, and audit-log noise on high-traffic public reads. In high-compliance deployments that must record every successful read operation as well, set `PHRAME_AUDIT_READS=1` (or pass `auditReadOperations: true` to `Kernel` / `OperationBus`). See [Environment Variables Reference](../reference/env-vars.md).

Each record in `phrame_audit_log` stores:

- `id`, `occurred_at` (UTC), and `correlation_id`
- `actor_id`, `actor_type` (`human`, `agent`, `system`), `on_behalf_of`, and `session_id`
- `operation`, `target`, `dry_run`, and `success`
- `before_hash` and `after_hash`
- `metadata` (automatically redacted by `DatabaseAuditLogger` for any key containing `password`, `secret`, `authorization`, or `token` except safe identifiers `token_id` and `token_prefix`)

Query recent audit records via `/admin/audit`, MCP resource `phrame://audit/recent`, or the `audit.list` operation (requires `audit.read`):

```bash
./bin/phrame op:run audit.list --scopes=audit.read \
  --input='{"limit":20,"operation":"config.import"}' --json
```

For runtime diagnostics (unhandled exceptions, slow SQL queries, PHP warnings, and auth/CSRF rejections), PhrameCMS keeps operational logs separate in `phramecms/logging` (gated by `log.read` / `log.admin`) and correlates them with `phrame_audit_log` via shared `correlation_id` values. See [Operational Logging & Diagnostics](operational-logging.md).

## Related Guides

- [Operational Logging & Diagnostics](operational-logging.md) — Configure Monolog sinks, `log.read`/`log.admin` permissions, and `correlation_id` joins with the audit trail.
- [AI Change Proposals & Human Approval Queue](proposals.md) — Use `propose.*` scopes when agents should stage changes rather than mutate state directly.
- [Security & Production Deployment](security-production.md) — Harden `BearerAuthMiddleware`, Admin UI sessions, and secret handling in production.
- [Architecture Overview](architecture.md) — See where policy enforcement and auditing sit in the 8-step `OperationBus` pipeline.
