---
title: "HTTP JSON:API Reference"
slug: http-json-api
package: phramecms/api
category: contracts
weight: 28
summary: "Authoritative reference for the PhrameCMS Headless HTTP JSON:API (/api/v1/*): content, config, schema, and OpenAPI 3.1 endpoints, query parameters (filter, sort, pagination, sparse fieldsets, include), headers, Idempotency-Key, dry-run, ETag caching, CORS, RFC 9457 errors, and anonymous public reads."
---

# HTTP JSON:API Reference

`phramecms/api` (`PhrameCms\Api\ApiModule`) exposes a zero-boilerplate headless REST / JSON:API layer under `/api/v1/*` and a live OpenAPI 3.1 specification at `/api/v1/openapi.json`. Every content, configuration, and schema request is a thin adapter over Core's `OperationBus` — enforcing the same RBAC/scope policies, JSON Schema validation, dry-run diffs, idempotency replay, and immutable audit logging as CLI and MCP.

> **Using PHP to call this API?** See the [PHP SDK Guide](../guides/php-sdk.md) and [PHP SDK Reference](./php-sdk.md) for strongly typed clients over `/api/v1/*`.
>
> **Need OperationBus / MCP JSON payload syntax?** See [Content Modeling & Field Types Reference](./content-modeling-field-types.md) and [Operations & MCP Reference](./operations-mcp.md).

---

## Resource & Collection Endpoints

All routes are registered by `PhrameCms\Api\Routing\ApiRouteProvider`. Every path also registers an `OPTIONS` route that returns `405 Method Not Allowed` with an `Allow` header unless intercepted by `CorsMiddleware` as a valid CORS preflight request.

### Content Endpoints (`/api/v1/content/*`)

Every configured `(entity_type, bundle)` pair is automatically exposed with zero PHP boilerplate:

| Method & Path | Backing Operation | Auth Mode | Success Status | Query / Header Options |
| :--- | :--- | :--- | :---: | :--- |
| `GET /api/v1/content/{entity_type}/{bundle}` | `entity.list` | `optional_auth` | `200` / `304` | `filter[...]` (including `filter[any_of]`), `sort`, `page[limit]`, `page[offset]`, `fields[...]`, `include`, `If-None-Match` |
| `POST /api/v1/content/{entity_type}/{bundle}` | `entity.create` | Bearer required | `201` (`200` on dry-run) | `dry_run`, `fields[...]`, `Idempotency-Key` |
| `GET /api/v1/content/{entity_type}/{bundle}/{id}` | `entity.get` | `optional_auth` | `200` / `304` | `fields[...]`, `include`, `If-None-Match` |
| `PATCH /api/v1/content/{entity_type}/{bundle}/{id}` | `entity.update` | Bearer required | `200` | `dry_run`, `fields[...]`, `Idempotency-Key` |
| `DELETE /api/v1/content/{entity_type}/{bundle}/{id}` | `entity.delete` | Bearer required | `200` | `dry_run`, `Idempotency-Key` |
| `GET /api/v1/content/{entity_type}/{bundle}/{id}/revisions` | `entity.revisions` | Bearer required | `200` | *(requires `entity.<type>.<bundle>.read`)* |
| `POST /api/v1/content/{entity_type}/{bundle}/{id}/transitions` | `entity.transition` | Bearer required | `200` | `dry_run`, `fields[...]`, `Idempotency-Key` |

- **Resource type naming**: Entities are serialized with JSON:API `type` set to `<entity_type>--<bundle>` (for example, `content--article`), `id` set to the entity ID, `attributes` containing visible custom fields plus system attributes (`state`, `created_at`, `updated_at`, and on authenticated responses `created_by`, `updated_by`), and `meta` containing `revision_id` and `display_label`.
- **Create response headers**: Live `POST` requests return `201 Created` with a `Location: /api/v1/content/{entity_type}/{bundle}/{id}` header and `links.self`. Dry-run `POST` requests return `200 OK` without a `Location` header.
- **Delete protection**: Deleting an entity still referenced by another entity's `entity_reference` field returns `409 Conflict` (`EntityReferencedException`).
- **Revision resources**: `GET .../revisions` returns a list of resource objects with `type: "entity-revision"`, `id: "<revision_id>"`, `meta: { "entity_id": "...", "count": N }`, and `api_visible: false` fields stripped from each revision's `attributes.fields`.
- **Cross-bundle isolation**: `GET /api/v1/content/{entity_type}/{bundle}/{id}` and `GET .../revisions` return `404 Not Found` if `{id}` belongs to a different `(entity_type, bundle)` pair or triggers a cross-bundle read denial.

#### Content Mutation Request Bodies (`ContentPayloadParser`)

Mutating content endpoints accept **either** standard JSON:API envelopes or flat convenience objects (with `Content-Type: application/vnd.api+json` or `application/json`):

- **`POST` (Create)** — JSON:API envelope:
  ```json
  {
    "data": {
      "type": "content--article",
      "attributes": {
        "title": "Hello PhrameCMS",
        "slug": "hello-phramecms",
        "state": "draft"
      },
      "relationships": {
        "author": { "data": { "type": "content--author", "id": "ent_author_1" } },
        "tags": { "data": [{ "type": "taxonomy--tag", "id": "ent_tag_1" }] }
      }
    },
    "meta": {
      "log_message": "Initial draft"
    }
  }
  ```
  Flat equivalent: `{"fields": {"title": "Hello PhrameCMS", "slug": "hello-phramecms", "author": "ent_author_1"}, "state": "draft", "log_message": "Initial draft"}`. Optional custom `id` may be passed in `data.id` or top-level `id`.
- **`PATCH` (Update)** — JSON:API envelope (`data.attributes`, optional `data.relationships`; if `data.type` or `data.id` are supplied they must match the route) or flat `{"fields": {...}, "log_message": "..."}`. Setting a single-value relationship `data` to `null` (or an optional field to `null`) clears it.
- **`POST .../transitions` (Workflow Transition)** — JSON:API envelope `{"data": {"type": "content--article", "id": "ent_1", "attributes": {"state": "published", "log_message": "Ready"}}}` or flat `{"state": "published", "log_message": "Ready"}`.

---

### Configuration Endpoints (`/api/v1/config/*`)

All configuration endpoints require Bearer authentication (`config.read` for reads; `config.write` for writes/deletes; single-object endpoints `GET`/`PUT`/`DELETE /api/v1/config/{name}` also accept per-key permissions `config.<name>.read` and `config.<name>.write`):

| Method & Path | Backing Operation | Query / Header Options | Response Shape |
| :--- | :--- | :--- | :--- |
| `GET /api/v1/config` | `config.list` | Optional `?prefix=...` | `data`: list of `{ "type": "config", "id": "<name>" }`, `meta.count`, `links.self` |
| `GET /api/v1/config/diff` | `config.diff` | Optional `?prefix=...`, `?snapshot_id=...` | `data: null`, `meta: { "empty": bool, "diff": ... }`, `links.self` |
| `GET /api/v1/config/{name}` | `config.get` | — | `200` with `data: { "type": "config", "id", "attributes", "meta": { "hash" } }` or `404` |
| `PUT /api/v1/config/{name}` | `config.set` | `?dry_run=1`, `Idempotency-Key` | `200` with `data` resource and `meta: { "changed", "dry_run", "snapshot_id", "diff" }` |
| `DELETE /api/v1/config/{name}` | `config.delete` | `?dry_run=1`, `?reason=...`, `Idempotency-Key` | `200` with `data: null`, `meta: { "name", "deleted", "dry_run", "snapshot_id", "diff" }` or `404` |

- **Strict query params**: `GET /api/v1/config` rejects any query parameter other than `prefix` with `422`; `GET /api/v1/config/diff` rejects any query parameter other than `prefix` and `snapshot_id` with `422`.
- **`PUT /api/v1/config/{name}` request bodies**: Accepts a JSON:API resource (`{"data": {"type": "config", "id": "<name>", "attributes": {...}}, "meta": {"reason": "..."}}`), a wrapped object (`{"data": {...}, "reason": "..."}`), or a raw JSON object (`{...}`).
- **`DELETE /api/v1/config/{name}` reason**: May be passed via `?reason=...` query parameter or in an optional JSON request body (`{"reason": "..."}` or `{"meta": {"reason": "..."}}`).

---

### Schema & OpenAPI Endpoints (`/api/v1/schema/*`, `/api/v1/openapi.json`)

| Method & Path | Backing Operation / Service | Auth Mode | Content-Type | Response Shape |
| :--- | :--- | :--- | :--- | :--- |
| `GET /api/v1/schema` | `entity.schema` | Bearer (`schema.read`) | `application/vnd.api+json` | `data`: list of `entity-schema` resources (`id: "<entity_type>.<bundle>"`); `meta.schemas` map |
| `GET /api/v1/schema/entities/{entity_type}` | `entity.schema` | Bearer (`schema.read`) | `application/vnd.api+json` | Same structure filtered to `{entity_type}` |
| `GET /api/v1/schema/entities/{entity_type}/{bundle}` | `entity.schema` | Bearer (`schema.read`) | `application/vnd.api+json` | `data`: single `entity-schema` resource (`attributes: { entity_type, bundle, schema }`) |
| `GET /api/v1/openapi.json` | `OpenApiGeneratorInterface` | Public by default (`publicOpenApi: true`) | `application/json` | Live OpenAPI `3.1.0` document |

- **Live OpenAPI 3.1 generation**: `OpenApiGenerator` compiles every registered entity bundle via `BundleSchemaCompilerInterface` into `<type>--<bundle>.Fields`, `.Resource`, `.Document`, and `.CollectionDocument` component schemas (omitting `api_visible: false` fields), adds static `/api/v1/*` paths, and dispatches `PhrameCms\Api\Event\OpenApiAlterEvent` via PSR-14 so custom modules can extend the document.
- **Private OpenAPI mode**: Instantiate `new ApiModule(..., publicOpenApi: false)` to require Bearer authentication on `GET /api/v1/openapi.json` (fails closed with `401 Unauthorized` and emits `Cache-Control: private, no-store`).

---

## Query Parameters (`QueryParser`)

`PhrameCms\Api\Query\QueryParser` enforces a strict top-level parameter allowlist on JSON:API endpoints: `filter`, `sort`, `page`, `fields`, `include`, and `dry_run`. Any unrecognized parameter returns **`422 Unprocessable Content`** with actionable hints for common mistakes (`limit` → `page[limit]`, `offset` → `page[offset]`, `filters` → `filter[...]`, `any_of` / `anyOf` → `filter[any_of][0][...]`).

### Filtering (`?filter[...]`)

Filters are passed through to `entity.list` (`EntityFilterNormalizer`). Three forms are supported and can be combined with logical `AND`:

| Form | HTTP Query Example | Semantics |
| :--- | :--- | :--- |
| **Exact match** | `?filter[state]=published&filter[slug]=hello-phrame` | Exact equality (`eq`). |
| **List membership (`IN`)** | `?filter[category][]=guides&filter[category][]=releases` | Matches any value in the list (`in`). |
| **Operator map** | `?filter[title][contains]=twig&filter[published_at][gte]=2026-01-01T00:00:00Z&filter[published_at][lte]=2026-12-31T23:59:59Z` | One or more operators combined with `AND`. |

- **Supported operators**: `eq` (`=`), `neq` (`!=`), `lt` (`<`), `lte` (`<=`), `gt` (`>`), `gte` (`>=`), `in`, and `contains` (case-insensitive UTF-8 substring match). See [Content Modeling & Field Types Reference](./content-modeling-field-types.md#filter-value-forms--operators-entityfilternormalizer) for full operator semantics.
- **HTTP query-string typing**: PSR-7 query parameters arrive as `string` values and are forwarded to `entity.list` without scalar coercion (`QueryParser::parseFilters()`). String-backed fields (`string`, `slug`, `url`, `email`, `color`, `datetime`, `entity_reference`, and string base columns) filter directly over HTTP; strict-typed `integer`, `float`, and `boolean` filters require JSON-typed payloads via `OperationBus`, MCP, or CLI.
- **Filterable targets**: Any visible attached field or base entity column (`id`, `entity_type`, `bundle`, `revision_id`, `state`, `created_at`, `updated_at`, `created_by`, `updated_by`). Fields configured with `settings.indexed: true` execute via SQL pushdown (`SqlEntityQueryPlanner`).
- **Clause limit**: Maximum **`20`** filter clauses per request by default (`QueryParser::DEFAULT_MAX_FILTER_CLAUSES`; each operator entry in an operator map counts as one clause, including clauses inside `filter[any_of]` branches).

#### Bounded OR Filter Groups (`?filter[any_of][0..9][...]`)

Content collection queries (`GET /api/v1/content/{entity_type}/{bundle}`) support a single bounded top-level `OR` group via `filter[any_of]`, forwarded to `entity.list` as `any_of`:

```text
GET /api/v1/content/content/article?filter[category]=guides&filter[any_of][0][title][contains]=twig&filter[any_of][1][summary][contains]=twig
```

- **Boolean semantics**:
  - Multiple fields within a single `filter[any_of][<i>]` branch combine with logical **`AND`**.
  - Branches `0..N` in `filter[any_of]` combine with logical **`OR`**.
  - The `filter[any_of]` group combines with top-level `filter[...]` predicates (and anonymous `state = published`) using logical **`AND`**.
  - Each branch accepts the exact same value forms and operators (exact match, list `IN`, operator maps) as top-level `filter[...]`, and executes via SQL pushdown (`SqlEntityQueryPlanner`) when all referenced fields are base columns or `settings.indexed: true` fields.
- **Bounds & validation (`422 Unprocessable Content`)**:
  - **1 to 10 branches**: `filter[any_of]` must be a 0-indexed list of `1` to `10` (`QueryParser::DEFAULT_MAX_ANY_OF_BRANCHES` / `EntityQuery::MAX_ANY_OF_BRANCHES`) non-empty associative filter maps. Empty `filter[any_of]`, non-0-indexed arrays, empty branch maps, or `> 10` branches return `422`.
  - **1 level deep**: Nested `any_of` or `anyOf` keys inside any branch return `422` (`filter.any_of.<index>.<key>`).
  - **Shared clause budget**: Clauses inside `filter[any_of]` branches count toward the request's `20`-clause filter limit (`QueryParser::DEFAULT_MAX_FILTER_CLAUSES`).
  - **Key casing**: Passing top-level `?any_of[0][...]=...`, `?anyOf[0][...]=...`, or `?filter[anyOf][0][...]=...` returns `422` with a hint to use `filter[any_of][0][...]`.
- **Security & anonymous isolation**:
  - Every field inside every `filter[any_of]` branch is validated via `FieldVisibility`; referencing an `api_visible: false` field (or `created_by`/`updated_by` on anonymous requests) returns **`422 Unprocessable Content`** at `filter.any_of.<index>.<field>`.
  - On anonymous `read_published` requests, filtering on a non-`published` `state` inside any `filter[any_of]` branch is rejected with **`401 Unauthorized`**.
- **Pagination links & OpenAPI 3.1**: Collection pagination `links` (`self`, `first`, `last`, `prev`, `next`) preserve active `filter[any_of]` parameters alongside top-level `filter[...]`, and `GET /api/v1/openapi.json` documents `filter.properties.any_of` (`minItems: 1`, `maxItems: 10`) on every bundle's collection endpoint.

### Sorting (`?sort=...`)

Comma-separated list of fields or base entity columns:

- Prefix with `-` for descending (`desc`); omit prefix (or use `+`) for ascending (`asc`).
- Example: `?sort=-published_at,title` (newest `published_at` first, then `title` ascending).
- **Clause limit**: Maximum **`10`** sort clauses per request by default (`QueryParser::DEFAULT_MAX_SORT_CLAUSES`).
- **Tie-breaking**: Equal sort keys always tie-break deterministically by `id ASC`. Empty segments (for example, `?sort=title,`) return `422`.

### Pagination (`?page[limit]=` & `?page[offset]=`)

Offset-based pagination under `page[...]`:

| Parameter | Type | Default | Constraints |
| :--- | :---: | :---: | :--- |
| `page[limit]` | integer | `50` (`QueryParser::DEFAULT_LIMIT`) | `1` to `100` (`QueryParser::DEFAULT_MAX_LIMIT`) |
| `page[offset]` | integer | `0` | `>= 0` |

- Unrecognized `page[...]` keys (such as `page[size]` or `page[number]`) return `422`.
- Collection responses return `meta: { "total": int, "limit": int, "offset": int }` and `links` (`self`, `first`, `last`, plus `prev` when `offset > 0` and `next` when `offset + limit < total`), preserving active `filter`, `sort`, `fields`, and `include` parameters.

### Sparse Fieldsets (`?fields[...]=...`)

Restrict returned `attributes` per resource type using comma-separated attribute names:

```text
GET /api/v1/content/content/article?fields[content--article]=title,slug,state
```

- **Key resolution (`FieldVisibility::sparseFieldsFor()`)**: Accepts either the full JSON:API resource type (`fields[content--article]=...`) or the bundle shorthand (`fields[article]=...`). When both are supplied, the full `<entity_type>--<bundle>` key takes precedence.
- **Applies to `included` resources and mutations**: You can request distinct fieldsets for sideloaded types (for example, `?include=author&fields[content--article]=title,slug&fields[content--author]=name`) as well as mutation responses (`POST`, `PATCH`, `POST .../transitions`).
- **Security ordering**: `api_visible: false` fields and anonymous-redacted actor fields (`created_by`, `updated_by`) are stripped *before* sparse fieldset intersection, so requesting them in `fields[...]` never exposes them.

### Relationship Inclusion (`?include=...`)

Sideload referenced entities into top-level `included[]` and attach JSON:API `relationships` linkage on primary resources:

```text
GET /api/v1/content/content/article?include=author,tags
```

- **Eligible fields**: Restricted strictly to single-hop `entity_reference` fields whose field instance has `api_visible: true` (`FieldVisibility::includeableReferenceFields()`). Non-reference or hidden fields are silently ignored.
- **Bounds**: Maximum **`10`** distinct relationship names in `include` (`QueryParser::DEFAULT_MAX_INCLUDES`) and maximum **`100`** total resolved target entities per request (`ContentController::DEFAULT_MAX_RESOLVED_INCLUDES`). Duplicate target entities across primary items are deduplicated in `included[]`.
- **Authorization behavior (`IncludeResolver`)**:
  - **Authenticated requests**: If a referenced entity exists in a bundle the caller cannot read, the request fails with **`403 Forbidden`**. Missing target IDs are silently omitted.
  - **Anonymous requests**: Unauthorized, unpublished, or missing referenced entities are silently omitted from both `relationships` and `included[]`; included targets themselves undergo full `api_visible: false` and actor-metadata redaction.

---

## Headers, Safety & Caching

### Authentication & Content Negotiation Headers

| Header | Direction | Behavior |
| :--- | :---: | :--- |
| `Authorization: Bearer <token>` | Request | Required on all endpoints except `GET /api/v1/openapi.json` (when `publicOpenApi: true`) and opt-in anonymous `GET` content routes. Sending an empty, malformed, or duplicate `Authorization` header returns `401 Unauthorized` even on public or `optional_auth` routes. |
| `X-Session-Id` | Request | Optional session correlation header validated by `BearerAuthMiddleware` (max `191` bytes, valid UTF-8, no ASCII control characters; invalid values return `400 Bad Request`). |
| `Accept: application/vnd.api+json` | Request | Recommended media type for JSON:API endpoints (`application/json` for `/api/v1/openapi.json`). Included in `Vary: Authorization, Accept` on cacheable content `GET` responses. |
| `Content-Type` | Request / Response | Mutating endpoints accept both `application/vnd.api+json` and `application/json` (must decode to a non-empty JSON object `{...}`). Responses emit `application/vnd.api+json` (JSON:API), `application/json` (OpenAPI), or `application/problem+json` (RFC 9457 errors). |
| `X-Correlation-Id` | Request / Response | Propagated from the incoming request or generated as a UUIDv4 by `HttpKernel`, and echoed on every response (including `304` and error responses) for log and audit-trail correlation. |

### `Idempotency-Key` (Safe Retries on Mutations)

All mutating HTTP endpoints (`POST`, `PATCH`, `PUT`, `DELETE`) accept an optional `Idempotency-Key` header:

```bash
curl -X POST https://cms.example.test/api/v1/content/content/article \
  -H "Authorization: Bearer <agent-token>" \
  -H "Content-Type: application/vnd.api+json" \
  -H "Accept: application/vnd.api+json" \
  -H "Idempotency-Key: create-article-2026-06-01-01" \
  -d '{"data":{"type":"content--article","attributes":{"title":"Hello","slug":"hello"}}}'
```

- **Replay semantics**: On live (`dry_run: false`) mutations, `OperationBus` caches the result keyed by `(actor_id, operation, idempotency_key)` with a canonical input hash (isolated per authenticated actor). Retrying with the **same actor, key, and identical input** replays the original result without re-executing the mutation.
- **Conflict rejection**: Reusing an `Idempotency-Key` with a **different** input payload throws `IdempotencyConflictException` (a subclass of `ValidationException`), returning HTTP **`422 Unprocessable Content`** (`application/problem+json`).
- **Dry-run interaction**: Requests with `?dry_run=1` bypass the idempotency store (never read or write cached entries).
- **Non-empty values**: Blank or whitespace-only `Idempotency-Key` header values are ignored by `ApiResponder::createExecutionContext()`.

### Dry-Run Previews (`?dry_run=1` / `?dry_run=true`)

Every mutating endpoint (`POST`, `PATCH`, `PUT`, `DELETE` under `/api/v1/content/*` and `/api/v1/config/*`) accepts `?dry_run=1` or `?dry_run=true` (and `0`/`false`, case-insensitive; invalid values return `422`):

- Executes full RBAC/scope policy enforcement and JSON Schema validation.
- Computes and returns `meta.dry_run: true` and `meta.diff` (with `api_visible: false` fields redacted from entity `before`/`after` snapshots) without writing database rows, revisions, config snapshots, or idempotency entries.
- `POST /api/v1/content/{entity_type}/{bundle}?dry_run=1` returns **`200 OK`** (rather than `201 Created`) and omits the `Location` header.
- Passing `?dry_run=1` on an **anonymous** `GET` content request is rejected with **`401 Unauthorized`** (`WWW-Authenticate: Bearer`).

### `ETag`, `If-None-Match`, `Cache-Control` & `Vary`

`ApiResponder::cacheableJsonApi()` applies distinct caching rules for anonymous vs. authenticated content reads (`GET /api/v1/content/{entity_type}/{bundle}` and `GET /api/v1/content/{entity_type}/{bundle}/{id}`):

| Request Type | `Cache-Control` | `ETag` | `Vary` | Conditional `If-None-Match` |
| :--- | :--- | :--- | :--- | :--- |
| **Anonymous `200 OK` content read** | `public, max-age=60` (`ApiResponder::DEFAULT_PUBLIC_CACHE_MAX_AGE`) | Strong SHA-256 hex digest over the encoded JSON:API body (`"<64-hex>"`) | `Authorization, Accept` *(+ `Origin` when CORS enabled)* | Returns **`304 Not Modified`** (empty body) with `ETag`, `Cache-Control`, `Vary`, and `X-Correlation-Id`. Supports strong tags, weak `W/` tags, comma-separated tag lists, and `*`. |
| **Authenticated content read** | `private, no-store` | *(omitted)* | `Authorization, Accept` *(+ `Origin` when CORS enabled)* | Not evaluated; always serves fresh private response. |
| **All other JSON:API responses** (mutations, revisions, config, schema) | `private, no-store` | *(omitted)* | *(+ `Origin` when CORS enabled)* | Not applicable. |

### CORS (`api.cors` & `CorsMiddleware`)

`PhrameCms\Api\Http\CorsMiddleware` handles CORS dynamically for `/api/v1/*` paths using the `api.cors` configuration object (`PhrameCms\Api\Config\CorsConfig`):

- **Disabled by default**: `allowed_origins: []` (no CORS headers emitted).
- **Schema keys**: `allowed_origins` (exact RFC 6454 `http(s)://host[:port]` origins or `"*"`), `allowed_methods` (default `["GET", "HEAD", "OPTIONS"]`), `allowed_headers` (default `["Authorization", "Content-Type", "Accept", "If-None-Match", "X-Correlation-Id"]`), `exposed_headers` (default `["ETag", "X-Correlation-Id"]`), `allow_credentials` (default `false`), and `max_age` (default `600`, max `86400`).
- **Fail-closed security invariants**: Combining `"*"` in `allowed_origins` with `"allow_credentials": true` is rejected by `CorsConfig::validateArray()` (and causes `CorsMiddleware` to fail closed if stored).
- **Preflight & `Vary`**: Valid `OPTIONS` requests carrying `Origin` and `Access-Control-Request-Method` return `204 No Content`. Whenever CORS is enabled on `/api/v1/*`, `Vary: Origin` is merged onto responses.

### RFC 9457 Problem Details (`application/problem+json`)

All API errors return `Content-Type: application/problem+json` via `ApiResponder::fromThrowable()`, `ProblemDetailsResponder`, or `BearerAuthMiddleware`. Canonical `type` URIs are centralized on `PhrameCms\Routing\Http\ProblemType` (`ProblemType::BASE_URI = 'https://phramecms.org/problems/'`) and shared across `routing`, `api`, `user`, and `mcp`:

```json
{
  "type": "https://phramecms.org/problems/validation-error",
  "title": "Unprocessable Content",
  "status": 422,
  "detail": "Validation failed.",
  "instance": "/api/v1/content/content/article",
  "errors": [
    {
      "path": "limit",
      "message": "Unrecognized query parameter \"limit\". Use \"page[limit]\" instead of \"limit\".",
      "keyword": "additionalProperties"
    }
  ],
  "errors_by_path": {
    "limit": [
      "Unrecognized query parameter \"limit\". Use \"page[limit]\" instead of \"limit\"."
    ]
  }
}
```

| HTTP Status | Canonical `type` URI | `ProblemType` Constant | Common Causes & Extra Headers / Extensions |
| :---: | :--- | :--- | :--- |
| **`400`** | `https://phramecms.org/problems/bad-request` | `ProblemType::BAD_REQUEST` | Invalid `X-Session-Id` header (`BearerAuthMiddleware`, `Cache-Control: no-store`). |
| **`401`** | `https://phramecms.org/problems/unauthorized` | `ProblemType::UNAUTHORIZED` | Missing, malformed, expired, or revoked Bearer token; anonymous read on a bundle without `role_anonymous` `.read_published`; anonymous non-`published` `state` filter (including inside `filter[any_of]`) or `?dry_run=1`; or `UserModule` not registered. Always includes `WWW-Authenticate: Bearer`. |
| **`403`** | `https://phramecms.org/problems/forbidden` | `ProblemType::FORBIDDEN` | Authenticated actor lacks required RBAC permission or token scope (`AuthorizationException`), or CSRF failure on session-authenticated / CSRF-protected routes. |
| **`404`** | `https://phramecms.org/problems/not-found` | `ProblemType::NOT_FOUND` | Unknown route, missing entity/config/snapshot, cross-bundle ID mismatch, or anonymous `GET` for an unpublished entity on a public bundle. |
| **`405`** | `https://phramecms.org/problems/method-not-allowed` | `ProblemType::METHOD_NOT_ALLOWED` | Unsupported HTTP method on a matched route; includes `Allow` header and `allowed_methods` extension array. |
| **`409`** | `about:blank` | `ProblemType::ABOUT_BLANK` | Deleting a referenced entity (`EntityReferencedException`), schema conflict (`SchemaConflictException`), duplicate explicit entity ID on create, or other generic `HttpException` statuses. |
| **`413`** | `https://phramecms.org/problems/content-too-large` | `ProblemType::CONTENT_TOO_LARGE` | Request body exceeds configured payload size limit (emitted by `HttpMcpHandler` on `/mcp`). |
| **`415`** | `https://phramecms.org/problems/unsupported-media-type` | `ProblemType::UNSUPPORTED_MEDIA_TYPE` | Missing or unsupported `Content-Type` header (emitted by `HttpMcpHandler` on `/mcp`). |
| **`422`** | `https://phramecms.org/problems/validation-error` | `ProblemType::VALIDATION_ERROR` | Unknown or malformed query parameters (including invalid `filter[any_of]` structure/bounds), restricted filter/sort field (`api_visible: false` or anonymous actor column), invalid JSON body, field/config schema failure, invalid workflow transition, or `Idempotency-Key` payload mismatch (`IdempotencyConflictException`). Includes `errors` and `errors_by_path`. |
| **`500`** | `https://phramecms.org/problems/internal-server-error` | `ProblemType::INTERNAL_SERVER_ERROR` | Unhandled server or storage error (stack trace extension members are included only when debug mode is enabled on `ProblemDetailsResponder`). |

---

## Anonymous Public Reads & Field Redaction

`GET /api/v1/content/{entity_type}/{bundle}` and `GET /api/v1/content/{entity_type}/{bundle}/{id}` are registered with `meta: ['optional_auth' => true]`.

### Opt-In `role_anonymous` Access Model

1. **Deny by default**: When a request arrives without an `Authorization` header, `BearerAuthMiddleware` attaches `AuthenticatedActor::anonymous()` (`role_anonymous`) and `phrame.anonymous = true`. Because `./bin/phrame site:install` pre-seeds `role_anonymous` with zero permissions (`permissions: []`) — and an absent `role_anonymous` likewise resolves to zero permissions — unauthenticated requests fail closed with **`401 Unauthorized`** (`WWW-Authenticate: Bearer`).
2. **Explicit per-bundle grant**: Grant `entity.<entity_type>.<bundle>.read_published` to `role_anonymous` via `/admin/roles` (using the safe `*.read_published` checkboxes, or **Initialize Anonymous Role (`role_anonymous`)** if absent) or via `role.update` (`"role_id": "role_anonymous"`) / `role.create` (passing `"id": "role_anonymous"` explicitly when absent) to expose published items of that bundle publicly. See [Users, RBAC, and AI Agent Tokens](../guides/users-rbac-tokens.md#anonymous-public-reads-role_anonymous--optional_auth) for copy-paste examples.
3. **Strict published-only boundary**:
   - Anonymous collection queries automatically filter to `state = published`. Requesting `?filter[state]=draft`, `in_review`, or `archived` (or specifying a non-`published` `state` inside any `filter[any_of]` branch) is rejected with **`401 Unauthorized`** (while `state=published` succeeds).
   - Requesting an unpublished entity by ID on a public bundle returns **`404 Not Found`** so draft IDs cannot be distinguished from nonexistent IDs.
   - Probing a private bundle (whether by ID or with restricted filter/sort parameters) returns **`401 Unauthorized`** before touching field validation or entity storage.

### `api_visible: false` & Actor-Metadata Redaction

| Protection | Applies To | Response Behavior | Filter / Sort Behavior |
| :--- | :--- | :--- | :--- |
| **`api_visible: false` field instances** | **Both** anonymous and authenticated HTTP API requests | Omitted from resource `attributes`, mutation `meta.diff` (`before.fields` / `after.fields`), revision `attributes.fields`, `GET /api/v1/openapi.json`, and `?include=` sideloading. | Rejected with **`422 Unprocessable Content`** (`filter.<field>`, `filter.any_of.<index>.<field>`, or `sort.<index>.field`) once bundle read access is verified. |
| **`created_by` / `updated_by` (and `createdBy` / `updatedBy`)** | **Anonymous** requests only | Stripped from `attributes` on primary and `included` resources (`ResourceSerializer`). | Rejected with **`422 Unprocessable Content`** (case-insensitive check across `created_by`, `createdby`, `updated_by`, `updatedby` in `filter[...]`, `filter[any_of]`, and `sort`) on public bundles to prevent author/editor enumeration side-channels. |

> **Full example**:
> ```bash
> # Anonymous public read with filtering, sorting, pagination, sparse fields, include, and ETag check
> curl -ig "https://cms.example.test/api/v1/content/content/article?filter[category]=guides&sort=-published_at,title&page[limit]=10&page[offset]=0&fields[content--article]=title,slug,published_at&include=author&fields[content--author]=name" \
>   -H "Accept: application/vnd.api+json"
> ```

---

## See Also

- [Content Modeling & Field Types Reference](./content-modeling-field-types.md) — Field types, `api_visible`, `settings.indexed`, and `entity.list` operators.
- [Operations & MCP Reference](./operations-mcp.md) — Underlying `OperationBus` operations and `Idempotency-Key` replay rules.
- [Users, RBAC, and AI Agent Tokens](../guides/users-rbac-tokens.md) — Configuring `role_anonymous`, Bearer tokens, and permission scoping.
- [Security & Production Hardening](../guides/security-production.md) — Reverse-proxy `Authorization` header hygiene and CORS/security headers.
- [PHP SDK Reference](./php-sdk.md) — Official typed PHP 8.5 client for `/api/v1/*`.
