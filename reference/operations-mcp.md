---
title: "Operations & MCP Reference"
slug: operations-mcp
package: phramecms/mcp
category: operations
weight: 20
summary: "Authoritative reference of all built-in OperationBus operations, MCP JSON-RPC 2.0 methods, tool naming and error semantics, and built-in phrame:// resources."
---

# Operations & MCP Reference

Every state-changing and queryable domain capability in PhrameCMS is implemented as an `OperationInterface` executed through `PhrameCms\Core\Operation\OperationBus`. Because `phramecms/mcp` derives its tool catalog directly from `OperationRegistry`, every built-in and custom operation is automatically exposed over CLI, MCP, and (when `mutatesState: true` and `supportsDryRun: true`) Change Proposals.

> **Discovering Exact Input & Output Schemas**: Use `./bin/phrame op:describe <operation> --json` (for example, `./bin/phrame op:describe schema.apply --json` or `./bin/phrame op:describe entity.list --json`) as the authoritative way to inspect live `input_schema`, `output_schema`, `required_permissions`, `mutates_state`, `supports_dry_run`, and `supports_idempotency_replay` metadata for any built-in or custom operation. Over MCP, calling `tools/list` returns the same JSON Schema under each tool's MCP-spec `inputSchema` key for every tool permitted by your token's scopes.

---

## JSON Key-Casing Convention

All PhrameCMS-owned JSON wire payloads use canonical **`snake_case`** (`^[a-z][a-z0-9_]*$`) across every transport and storage surface:

- **Operation inputs, outputs & schemas**: Every built-in `OperationBus` operation and model payload emits `snake_case` keys (for example, `entity_type`, `revision_id`, `display_label`, `created_at`, `updated_at`, `created_by`, `updated_by`, `role_ids`, `token_prefix`, `on_behalf_of`, `before_hash`, `after_hash`, `applied_correlation_id`, `errors_by_path`).
- **HTTP JSON:API & RFC 9457 Problem Details**: Resource `attributes` (`state`, `created_at`, `updated_at`, `created_by`, `updated_by`), resource `meta` (`revision_id`, `display_label`), response `meta` (`dry_run`, `snapshot_id`), and Problem Details extensions (`errors_by_path`, `allowed_methods`) all use `snake_case`.
- **CLI `--json` envelopes**: `exit_code`, `dry_run`, `before_hash`, `after_hash`, `required_permissions`, `mutates_state`, `supports_dry_run`, `supports_idempotency_replay`, `input_schema`, `output_schema`, and `errors_by_path` (see [CLI Commands Reference](./cli-commands.md)).
- **MCP tool results & `phrame://` resources**: `operation`, `dry_run`, `before_hash`, `after_hash`, `actor_id`, `required_permissions`, `errors_by_path`, and all serialized domain objects use `snake_case`.
- **Canonical configuration files (`config/sync/*.json`)**: Entity schema and configuration keys (`entity_type`, `default_state`, `label_template`, `field_name`, `default_value`, `api_visible`) use `snake_case`.

**Preserved external specification keys & boundaries:**

- **External protocol & schema specs**: Keys defined by external standards are preserved verbatim — MCP JSON-RPC 2.0 protocol keys (`protocolVersion`, `serverInfo`, `inputSchema`, `isError`, `mimeType`, `readOnlyHint`, `destructiveHint`), MCP client configuration (`mcpServers`), JSON Schema Draft 2020-12 keywords (`minLength`, `maxLength`, `minItems`, `maxItems`, `additionalProperties`, `uniqueItems`), and OpenAPI 3.1 keywords (`operationId`, `requestBody`).
- **Freeform user data**: User-authored keys inside `json` field values or custom configuration blobs are never rewritten at runtime.
- **PHP APIs**: PHP class properties, method names, and constructor parameters (including `phramecms/php-sdk` DTOs) remain idiomatic PHP `camelCase`.

---

## Built-In `OperationBus` Operations

PhrameCMS ships **52 built-in operations** across 5 official modules (`phramecms/config`, `phramecms/entity`, `phramecms/user`, `phramecms/proposal`, `phramecms/logging`).

> **Dynamic / Scoped Permissions**: Operations whose static `required_permissions` (`OperationMetadata::$requiredPermissions`) is empty (`[]`) enforce fine-grained target permissions inside `execute()` (for example, `config.<name>.read` or `entity.<type>.<bundle>.update`) and declare `OperationMetadata::$discoveryPermissionPatterns` so `McpServer` (`tools/list`) still hides them from actors without matching scopes.

### Configuration Operations (`phramecms/config` — 9 operations)

| Operation Name | MCP Tool Name | Required Permission(s) | Mutates State | Supports Dry Run | Description |
| :--- | :--- | :--- | :-: | :-: | :--- |
| `config.list` | `config_list` | `config.read` | No | No | List configuration object names matching an optional prefix. |
| `config.get` | `config_get` | `config.read` or `config.<name>.read` (dynamic) | No | No | Read a single configuration object by name. |
| `config.set` | `config_set` | `config.write` or `config.<name>.write` (dynamic) | Yes | Yes | Validate and write a configuration object with automatic snapshot creation. |
| `config.delete` | `config_delete` | `config.write` or `config.<name>.write` (dynamic) | Yes | Yes | Delete a configuration object with automatic snapshot creation. |
| `config.diff` | `config_diff` | `config.read` | No | No | Compute configuration diff between active storage and a sync directory, inline config map, or snapshot. |
| `config.export` | `config_export` | `config.export` | Yes | Yes | Export active configuration deterministically to sync storage or return canonical config map. |
| `config.import` | `config_import` | `config.import` | Yes | Yes | Validate and atomically import configuration from an inline map or sync directory. |
| `config.snapshots` | `config_snapshots` | `config.read` | No | No | List immutable configuration snapshots ordered newest-first. |
| `config.rollback` | `config_rollback` | `config.import` | Yes | Yes | Roll back active configuration to an immutable snapshot after recording a pre-rollback snapshot. |

### Entity & Schema Operations (`phramecms/entity` — 20 operations)

| Operation Name | MCP Tool Name | Required Permission(s) | Mutates State | Supports Dry Run | Description |
| :--- | :--- | :--- | :-: | :-: | :--- |
| `entity.schema` | `entity_schema` | `schema.read` | No | No | Compile and return JSON Schema(s) for all entity bundles, an entity type, or a single bundle. |
| `entity_type.create` | `entity_type_create` | `schema.modify` | Yes | Yes | Create or update an entity type definition. |
| `entity_type.delete` | `entity_type_delete` | `schema.modify` | Yes | Yes | Delete an empty entity type definition after verifying zero bundles, zero field storages, and zero incoming `entity_reference` targets remain. |
| `bundle.create` | `bundle_create` | `schema.modify` | Yes | Yes | Create or update an entity bundle definition. |
| `bundle.delete` | `bundle_delete` | `schema.modify` | Yes | Yes | Delete an empty entity bundle after verifying zero entities, zero attached field instances, and zero incoming `entity_reference` constraints target it. |
| `field_storage.create` | `field_storage_create` | `schema.modify` | Yes | Yes | Create or update a reusable field storage definition on an entity type. |
| `field_storage.delete` | `field_storage_delete` | `schema.modify` | Yes | Yes | Delete an unused field storage definition after verifying zero field instances remain attached. |
| `field_instance.attach` | `field_instance_attach` | `schema.modify` | Yes | Yes | Attach or update an existing field storage on an entity bundle. |
| `field_instance.detach` | `field_instance_detach` | `schema.modify` | Yes | Yes | Detach a field instance from a bundle and recompile the active bundle schema while preserving immutable historical entity revisions. |
| `schema.apply` | `schema_apply` | `schema.modify` | Yes | Yes | Atomically create or update multiple entity types, bundles, field storages, and field instances in one additive batch with a single rollback snapshot. |
| `entity.create` | `entity_create` | `entity.<type>.<bundle>.create` (+ `.publish` if initial state is `published`) (dynamic) | Yes | Yes | Create a new revisioned entity with bundle-scoped RBAC and JSON Schema validation. |
| `entity.batch_create` | `entity_batch_create` | `entity.<type>.<bundle>.create` (+ `.publish` if any item targets `published`) (dynamic) | Yes | Yes | Atomically create between 1 and 100 entities of a single bundle in one transaction with intra-batch uniqueness checks and deferred post-commit events. |
| `entity.upsert` | `entity_upsert` | `entity.<type>.<bundle>.create` or `.update` (+ `.publish` if targeting `published`) (dynamic) | Yes | Yes | Create or idempotently update an entity matched by explicit `id` or a unique bundle field (`match_by`). |
| `entity.get` | `entity_get` | `entity.<type>.<bundle>.read` or `entity.<type>.<bundle>.read_published` (published-only) (dynamic) | No | No | Fetch a single entity by ID. |
| `entity.list` | `entity_list` | `entity.<type>.<bundle>.read` or `entity.<type>.<bundle>.read_published` (published-only) (dynamic) | No | No | List entities for an entity type and bundle with optional workflow state, field filters, sorting, and pagination. |
| `entity.update` | `entity_update` | `entity.<type>.<bundle>.update` (dynamic) | Yes | Yes | Update an entity by appending an immutable revision. |
| `entity.delete` | `entity_delete` | `entity.<type>.<bundle>.delete` (dynamic) | Yes | Yes | Delete an entity and its revision history with referential integrity checks. |
| `entity.transition` | `entity_transition` | `entity.<type>.<bundle>.publish` (when targeting `published`) or `.update` (dynamic) | Yes | Yes | Transition an entity workflow state by appending an immutable revision. |
| `entity.revisions` | `entity_revisions` | `entity.<type>.<bundle>.read` (dynamic) | No | No | Return immutable revision history for an entity ordered newest-first. |
| `entity.references` | `entity_references` | `entity.<type>.<bundle>.read` (dynamic) | No | No | List entities that reference a target entity via `entity_reference` fields. |

See [Content Modeling & Field Types Reference](./content-modeling-field-types.md) for all 12 built-in field types, storage settings, instance constraints (`unique`, `enum`, bounds, `api_visible`, `weight`), bundle `label_template` syntax, `entity.list` filter/sort operators, and a complete `schema.apply` example.

### User, RBAC, Agent Token & Audit Operations (`phramecms/user` — 15 operations)

| Operation Name | MCP Tool Name | Required Permission(s) | Mutates State | Supports Dry Run | Description |
| :--- | :--- | :--- | :-: | :-: | :--- |
| `auth.whoami` | `auth_whoami` | *(any authenticated actor)* | No | No | Return the currently authenticated actor identity, type, scopes, roles, and effective permissions. |
| `user.list` | `user_list` | `user.read` | No | No | List user accounts with pagination. |
| `user.create` | `user_create` | `user.write` | Yes | Yes | Create a new user account. |
| `user.update` | `user_update` | `user.write` | Yes | Yes | Update an existing user account's email and/or active status with lockout protection. |
| `user.assign_role` | `user_assign_role` | `user.admin` | Yes | Yes | Assign an RBAC role to an existing user. |
| `user.revoke_role` | `user_revoke_role` | `user.admin` | Yes | Yes | Revoke an assigned RBAC role from an existing user with last-admin lockout protection. |
| `user.set_password` | `user_set_password` | `user.write` | Yes | Yes | Set or reset a user account password (Argon2id, min 8 chars) and optionally revoke active sessions. |
| `role.list` | `role_list` | `role.read` | No | No | List RBAC roles with pagination. |
| `role.create` | `role_create` | `role.admin` | Yes | Yes | Create a new RBAC role. |
| `role.update` | `role_update` | `role.admin` | Yes | Yes | Update an existing RBAC role's label and/or permissions with lockout protection. |
| `role.delete` | `role_delete` | `role.admin` | Yes | Yes | Delete an unassigned RBAC role with assignment and admin lockout safety checks. |
| `agent_token.list` | `agent_token_list` | `agent_token.read` | No | No | List issued AI agent tokens (metadata only; never hashes or secrets). |
| `agent_token.create` | `agent_token_create` | `agent_token.write` | Yes | Yes | Issue a scoped AI agent bearer token (`plaintext_token` returned once on live execution). |
| `agent_token.revoke` | `agent_token_revoke` | `agent_token.write` | Yes | Yes | Revoke an existing AI agent bearer token. |
| `audit.list` | `audit_list` | `audit.read` | No | No | Query recent immutable audit log records. |

> **Idempotency Replay Exclusions**: `user.create`, `user.set_password`, and `agent_token.create` intentionally declare `OperationMetadata::$supportsIdempotencyReplay = false` (`supports_idempotency_replay: false` in `op:describe`) so plaintext passwords and one-time bearer tokens are never persisted in `phrame_idempotency_records`. They omit `idempotency_key` in MCP `tools/list`.

### Change Proposal Operations (`phramecms/proposal` — 6 operations)

| Operation Name | MCP Tool Name | Required Permission(s) | Mutates State | Supports Dry Run | Description |
| :--- | :--- | :--- | :-: | :-: | :--- |
| `proposal.create` | `proposal_create` | `proposal.create` | Yes | Yes | Validate and stage a mutating, dry-run-capable operation as a pending change proposal. |
| `proposal.list` | `proposal_list` | `proposal.read` | No | No | List change proposals with optional status, operation, and proposer filters. |
| `proposal.get` | `proposal_get` | `proposal.read` | No | No | Retrieve a single change proposal by ID. |
| `proposal.approve` | `proposal_approve` | `proposal.review` | Yes | Yes | Verify live permissions and optimistic concurrency before approving and executing a pending proposal. |
| `proposal.reject` | `proposal_reject` | `proposal.review` | Yes | No | Reject a pending change proposal and persist optional reviewer feedback. |
| `proposal.cancel` | `proposal_cancel` | `proposal.create` | Yes | No | Cancel a pending change proposal by its original proposer or an authorized reviewer. |

### Operational Logging Operations (`phramecms/logging` — 2 operations)

| Operation Name | MCP Tool Name | Required Permission(s) | Mutates State | Supports Dry Run | Description |
| :--- | :--- | :--- | :-: | :-: | :--- |
| `log.list` | `log_list` | `log.read` | No | No | Query redacted operational system logs with optional level, channel, `correlation_id`, transport, actor, operation, search, and time-range filters plus offset pagination. |
| `log.prune` | `log_prune` | `log.admin` | Yes | Yes | Prune expired rotated JSONL log files and/or `phrame_log_entries` ring-buffer rows beyond `older_than_days` / `max_rows` limits. |

See [Operational Logging & Diagnostics](../guides/operational-logging.md) for sink selection, redaction guarantees, and `correlation_id` joins with `audit.list`.

---

## MCP Protocol & Transports

`PhrameCms\Mcp\Server\McpServer` implements the Model Context Protocol over JSON-RPC 2.0:

- **Protocol version**: `2025-03-26` (configurable on `McpModule`)
- **Default server info**: `name: "phramecms-mcp"`, `version: "0.1.0"`
- **Advertised capabilities**: `tools`, `resources`
- **HTTP transport (`McpRouteProvider` + `HttpMcpHandler`)**:
  - Route: `POST /mcp` (`McpRouteProvider::DEFAULT_PATH`), deny-by-default Bearer authentication (`Authorization: Bearer <agent-token>`).
  - Returns HTTP `200` (`application/json`) for JSON-RPC requests, HTTP `202` (empty body) for JSON-RPC notifications (no `id`), HTTP `400` for malformed JSON-RPC envelopes, and HTTP `401` (`application/problem+json`) when unauthenticated.
- **Stdio transport (`StdioTransport` + `./bin/phrame-mcp`)**:
  - Newline-delimited JSON-RPC 2.0 on `stdin` / `stdout`; diagnostics written exclusively to `stderr`.
  - Authenticated via `--token=<token>` or `PHRAME_MCP_TOKEN` (see [CLI Commands Reference](./cli-commands.md#stdio-mcp-entrypoint-binphrame-mcp)).

### Supported MCP JSON-RPC 2.0 Methods

| Method | Kind | Description |
| :--- | :--- | :--- |
| `initialize` | Request | Returns `protocolVersion`, `capabilities` (`tools`, `resources`), `serverInfo`, and server `instructions`. |
| `notifications/initialized` | Notification | Client lifecycle acknowledgement (must omit `id`; sending an `id` returns `-32600 Invalid Request`). |
| `ping` | Request | Liveness check returning `{}`. |
| `tools/list` | Request | Lists operations visible to the authenticated actor (filtered by `OperationVisibilityEnforcerInterface` / `PolicyEnforcerInterface`). |
| `tools/call` | Request | Executes an operation through `OperationBus` and returns a JSON-encoded `content[0].text` payload with `isError`. |
| `resources/list` | Request | Lists static read-only `phrame://...` resources permitted for the authenticated actor. |
| `resources/read` | Request | Reads a specific `phrame://...` resource URI and returns `contents: [{ uri, mimeType, text }]`. |

### Tool Naming, `dry_run`, and `idempotency_key`

- **Sanitized tool names**: `McpServer` maps canonical dotted operation names to MCP-safe tool names by replacing any character outside `[a-zA-Z0-9_-]` with `_` (maximum 64 characters, e.g., `entity.create` → `entity_create`). `tools/call` accepts both the sanitized tool name (`entity_create`) and the canonical operation name (`entity.create`).
- **Tool annotations**: Each tool includes `annotations.readOnlyHint` (`!$mutatesState`) and `annotations.destructiveHint` (`$mutatesState`).
- **Injected safety parameters**: `tools/list` injects optional safety properties into each tool's MCP `inputSchema` based on `OperationMetadata`:
  - `dry_run` (`boolean`, default `false`): injected when `OperationMetadata::$supportsDryRun` (`supports_dry_run: true`) is `true` — validates input and computes diffs without persisting.
  - `idempotency_key` (`string`, `minLength: 1`): injected only when `($metadata->mutatesState || $metadata->supportsDryRun) && $metadata->supportsIdempotencyReplay` is `true` — deduplicates live execution retries across HTTP, MCP, and CLI requests via `PhrameCms\Database\Idempotency\DatabaseIdempotencyStore` (`phrame_idempotency_records`, default TTL `86400`s) with canonical input-hash conflict detection (`PhrameCms\Core\Exception\IdempotencyConflictException` if a key is reused with different input).
  - **Intentional exclusions (`supportsIdempotencyReplay: false`)**: Read-only operations (`!mutatesState && !supportsDryRun`) and credential/secret-handling operations declaring `OperationMetadata::$supportsIdempotencyReplay = false` (`user.create`, `user.set_password`, `agent_token.create`) intentionally omit `idempotency_key` in `tools/list` so plaintext passwords and one-time bearer tokens are never stored in `phrame_idempotency_records`.
  - **`tools/call` forwarding**: `McpServer` strips `dry_run` and `idempotency_key` from tool arguments and forwards them to `OperationBus::execute()` inside `ExecutionContext` without pre-bus metadata rejection (preserving policy-before-metadata enforcement and CLI `op:run` parity); when `supportsIdempotencyReplay` is `false`, `OperationBus` safely skips idempotency lookup and persistence.

### Tool Result Envelopes & Error Codes

Successful `tools/call` executions return `result.isError: false` with a `snake_case` JSON object inside `result.content[0].text` containing `operation`, `dry_run`, and `data` (plus optional `diff`, `target`, `before_hash`, `after_hash`, and `meta`):

```json
{
  "operation": "entity.get",
  "dry_run": false,
  "data": {
    "entity": {
      "id": "ent_01j...",
      "entity_type": "content",
      "bundle": "article",
      "revision_id": "rev_01j...",
      "state": "published",
      "display_label": "Hello PhrameCMS",
      "fields": {
        "title": "Hello PhrameCMS"
      },
      "created_at": "2026-05-01T10:00:00+00:00",
      "updated_at": "2026-05-01T10:00:00+00:00",
      "created_by": "usr_admin",
      "updated_by": "usr_admin"
    }
  },
  "target": "ent_01j...",
  "after_hash": "<sha256>"
}
```

Domain errors during `tools/call` return a JSON-RPC success frame with `result.isError: true` and a structured JSON error object in `result.content[0].text`:
- `authorization_denied` (`AuthorizationException`) — includes `operation`, `message`, `actor_id`, `required_permissions`.
- `validation_failed` (`ValidationException`) — includes `operation`, `message`, `errors`, `errors_by_path`.
- `operation_failed` (`CoreException`) — includes `operation`, `exception`, `message`.

Example `validation_failed` payload inside `result.content[0].text`:

```json
{
  "error": "validation_failed",
  "message": "Input validation failed for operation entity.create.",
  "operation": "entity.create",
  "errors": [
    {
      "path": "/fields/title",
      "message": "The required property 'title' is missing.",
      "keyword": "required"
    }
  ],
  "errors_by_path": {
    "/fields/title": ["The required property 'title' is missing."]
  }
}
```

*(Resource validation failures during `resources/read` likewise include `message`, `errors`, and `errors_by_path` in the JSON-RPC `-32602` error `data` object.)*

Protocol and resource errors return standard JSON-RPC error objects:

| Code | Constant / Meaning | When Returned |
| :-: | :--- | :--- |
| `-32700` | `JsonRpcError::PARSE_ERROR` | Malformed JSON body/line. |
| `-32600` | `JsonRpcError::INVALID_REQUEST` | Invalid JSON-RPC envelope or `notifications/initialized` with an `id`. |
| `-32601` | `JsonRpcError::METHOD_NOT_FOUND` | Unknown JSON-RPC method. |
| `-32602` | `JsonRpcError::INVALID_PARAMS` | Missing/invalid `name`, `arguments`, `dry_run`, `idempotency_key`, `uri`, unknown operation, unsupported resource URI, or resource validation failure. |
| `-32603` | `JsonRpcError::INTERNAL_ERROR` | Unhandled server exception. |
| `-32002` | `RESOURCE_NOT_FOUND_CODE` | Target config object or entity does not exist during `resources/read`. |
| `-32003` | `AUTHORIZATION_ERROR_CODE` | Actor lacks permission to read the requested resource URI. |

---

## Built-In `phrame://` MCP Resources

`phramecms/mcp` and `phramecms/logging` register five built-in `McpResourceProviderInterface` services exposing **8 read-only URI / URI-template endpoints** (all returning `mimeType: "application/json"`):

| Resource URI / Template | Provider Class | Backing Operation | Listed in `resources/list`? | Description |
| :--- | :--- | :--- | :-: | :--- |
| `phrame://schema/config` | `PhrameCms\Mcp\Resource\ConfigResourceProvider` | `config.list` + tagged `phrame.config_schema` | Yes (requires `config.read`) | Active configuration object names, count, and registered JSON Schemas by prefix. |
| `phrame://config/{name}` | `PhrameCms\Mcp\Resource\ConfigResourceProvider` | `config.get` | Template (`resources/read` only) | Single configuration object matching `/^[a-z0-9_]+(\.[a-z0-9_]+)+$/` (e.g., `phrame://config/admin.settings`). |
| `phrame://schema/entities` | `PhrameCms\Mcp\Resource\EntityResourceProvider` | `entity.schema` | Yes (requires `schema.read`) | Compiled JSON Schemas for all registered entity types and bundles. |
| `phrame://content/{entity_type}/{bundle}/{id}` | `PhrameCms\Mcp\Resource\EntityResourceProvider` | `entity.get` | Template (`resources/read` only) | Single entity record verified to match `{entity_type}` and `{bundle}`. |
| `phrame://audit/recent` | `PhrameCms\Mcp\Resource\AuditResourceProvider` | `audit.list` | Yes (requires `audit.read`) | Recent immutable audit log records (default limit `50` in `McpModule`, `100` in `phramecms/skeleton` via `PHRAME_MCP_AUDIT_DEFAULT_LIMIT`, max `200`). |
| `phrame://proposals/pending` | `PhrameCms\Mcp\Resource\ProposalResourceProvider` | `proposal.list` (`status: "pending"`) | Yes (requires `proposal.read`) | Pending change proposals awaiting human review (default limit `25`, max `200`). |
| `phrame://proposals/recent` | `PhrameCms\Mcp\Resource\ProposalResourceProvider` | `proposal.list` | Yes (requires `proposal.read`) | Recent change proposals across all statuses, including rejected proposals with human `review_note` feedback. |
| `phrame://logs/recent` | `PhrameCms\Logging\Bridge\Mcp\LogResourceProvider` | `log.list` (`min_level: "warning"`) | Yes (requires `log.read`) | Latest redacted `warning`-and-above operational system log entries (default limit `50`, max `200`). |

Custom modules can expose additional `phrame://...` resources by implementing `McpResourceProviderInterface` and tagging the service with `McpResourceProviderInterface::SERVICE_TAG` (`phrame.mcp_resource_provider`).
