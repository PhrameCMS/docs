---
title: "Content Modeling & Field Types Reference"
slug: content-modeling-field-types
package: phramecms/entity
category: contracts
weight: 25
summary: "Authoritative reference for all 12 built-in field types, storage settings, instance options and constraints, bundle options, entity.list filter/sort operators, and atomic schema.apply batches."
---

# Content Modeling & Field Types Reference

PhrameCMS models content declaratively through `phramecms/entity` configuration definitions: **Entity Types**, **Bundles**, reusable **Field Storages**, and per-bundle **Field Instances**. Every bundle compiles dynamically to a JSON Schema 2020-12 contract (`PhrameCms\Entity\Schema\BundleSchemaCompiler`) used for entity validation, JSON:API OpenAPI 3.1 generation, MCP `phrame://schema/entities`, and `/admin/content` forms.

> **Custom PHP Field Types & Widgets**: This reference covers built-in declarative modeling. To author a custom PHP `FieldTypeInterface` (`phrame.field_type`) or shared `FieldFormWidgetInterface` (`phrame.field_widget`), see [Custom Field Type and Form Widget](../cookbook/custom-field-type-and-widget.md).
>
> **Key casing**: All PhrameCMS-owned schema definition and operation keys use `snake_case` (`entity_type`, `default_state`, `label_template`, `field_name`, `default_value`, `api_visible`, `target_entity_type`, `target_bundles`, `allowed_schemes`), while JSON Schema Draft 2020-12 validation keywords (`minLength`, `maxLength`, `minItems`, `maxItems`, `additionalProperties`) are preserved verbatim per spec. See [JSON Key-Casing Convention](./operations-mcp.md#json-key-casing-convention).

---

## Machine Names & Reserved Field Names

All entity type IDs, bundle IDs, and field names are validated by `PhrameCms\Entity\Schema\MachineNameValidator`:

- **Pattern**: `^[a-z][a-z0-9_]*$` (lowercase ASCII letter followed by lowercase letters, digits, or underscores).
- **Reserved field names** (`FieldStorageDefinition::RESERVED_FIELD_NAMES`): the following 9 base entity column names cannot be used as custom field storage names:
  `id`, `entity_type`, `bundle`, `revision_id`, `state`, `created_at`, `updated_at`, `created_by`, `updated_by`.

---

## Built-In Field Types (12 Types)

`PhrameCms\Entity\Field\FieldTypeRegistry::withBuiltInTypes()` registers **12 built-in field types** under `PhrameCms\Entity\Field\Type\*`.

> **Option Precedence (`settings` vs. `constraints`)**: Unless noted otherwise below, type-specific options resolved by `AbstractFieldType::resolveOption()` may be set on `field_storage.settings` (shared default across all bundles) and overridden per bundle in `field_instance.constraints` (`constraints` takes precedence over `settings`). Three options are strictly scoped to one layer:
> - `indexed` — **storage `settings` only** (`FieldStorageDefinition`)
> - `allowed_schemes` (`url`) — **storage `settings` only** (`UrlFieldType`)
> - `unique` — **instance `constraints` only** (`FieldInstanceDefinition`)

| Field Type | PHP Class (`PhrameCms\Entity\Field\Type\*`) | JSON Value Type | Compiled JSON Schema | Type-Specific `settings` / `constraints` | Indexable (`settings.indexed`) | `unique` Eligible |
| :--- | :--- | :--- | :--- | :--- | :-: | :-: |
| `string` | `StringFieldType` | `string` | `{"type": "string", "maxLength": 255}` (default) | `minLength`, `maxLength` (default `255`), `pattern`, `enum` | Yes (`value_string`, `maxLength <= 255`) | Yes |
| `text` | `TextFieldType` | `string` | `{"type": "string"}` | `format` (`plain`, `markdown`, `html`), `minLength`, `maxLength` | No | No |
| `integer` | `IntegerFieldType` | `integer` | `{"type": "integer"}` | `minimum` (`int`), `maximum` (`int`) | Yes (`value_int`) | Yes |
| `float` | `FloatFieldType` | `number` | `{"type": "number"}` | `minimum` (`int\|float`), `maximum` (`int\|float`) | Yes (`value_float`) | No |
| `boolean` | `BooleanFieldType` | `boolean` | `{"type": "boolean"}` | None | Yes (`value_bool`) | No |
| `datetime` | `DateTimeFieldType` | `string` | `{"type": "string", "format": "date-time", "pattern": "..."}` | None | Yes (`value_string`, fixed-width UTC) | No |
| `json` | `JsonFieldType` | `object \| array` | `{"type": ["object", "array"]}` | `schema` (nested JSON Schema object) | No | No |
| `slug` | `SlugFieldType` | `string` | `{"type": "string", "pattern": "^[a-z0-9]+(?:-[a-z0-9]+)*$", "maxLength": 255}` (default) | `minLength`, `maxLength` (default `255`) | Yes (`value_string`, `maxLength <= 255`) | Yes |
| `url` | `UrlFieldType` | `string` | `{"type": "string", "format": "uri"}` | `allowed_schemes` (storage `settings` only, default `["http", "https"]`), `minLength`, `maxLength` (unbounded unless explicit) | Yes (`value_string`, requires explicit `maxLength <= 255`) | Yes |
| `email` | `EmailFieldType` | `string` | `{"type": "string", "format": "email", "maxLength": 254}` (default) | `minLength`, `maxLength` (default `254`) | Yes (`value_string`, `maxLength <= 255`) | Yes |
| `color` | `ColorFieldType` | `string` | `{"type": "string", "pattern": "^#[0-9a-fA-F]{6}$"}` | None | Yes (`value_string`) | Yes |
| `entity_reference` | `EntityReferenceFieldType` | `string` (target entity ID) | `{"type": "string", "minLength": 1, "x-target-entity-type": "..."}` | `target_entity_type` (required), `target_bundles` (optional non-empty list) | Yes (`value_string`) | Yes |

### Per-Type Settings, Validation & Normalization Details

- **`string`**: Single-line short text. `maxLength` defaults to `255` (`StringFieldType::DEFAULT_MAX_LENGTH`) when omitted. Supports `minLength`, `maxLength`, `pattern` (must be a valid non-empty regex), and `enum` (non-empty list of strings).
- **`text`**: Multi-line / long-form text with no default `maxLength`. Optional `format` must be one of `TextFieldType::ALLOWED_FORMATS`: `"plain"`, `"markdown"`, or `"html"`. For example: `{"format": "markdown"}` enables the Admin Markdown widget (`AdminMarkdownFieldWidget`).
- **`integer`**: Strict integer (`is_int`). Optional `minimum` and `maximum` bounds must be integers with `minimum <= maximum`.
- **`float`**: Finite JSON numbers (`int` or `float`, normalized to `float`). Non-finite values (`INF`, `NAN`) are rejected. Optional `minimum` and `maximum` bounds must be finite numbers with `minimum <= maximum`.
- **`boolean`**: Strict JSON boolean (`true` / `false`).
- **`datetime`**: Strict ISO-8601 / RFC 3339 timestamp **with explicit timezone** (`Z` or `±HH:MM`), matching `^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:[Zz]|[+-]\d{2}:\d{2})$`. Normalized to canonical UTC (`Y-m-d\TH:i:s\Z`, or trimmed fractional seconds + `Z`).
- **`json`**: Structured JSON object or array (scalar root values are rejected). Optional `schema` accepts a non-empty JSON Schema object (with string keys) to validate nested properties; if `type` is omitted from `schema`, it defaults to `["object", "array"]`.
- **`slug`**: Lowercase URL-safe kebab-case identifier matching `^[a-z0-9]+(?:-[a-z0-9]+)*$`. `maxLength` defaults to `255` (`SlugFieldType::DEFAULT_MAX_LENGTH`) when omitted. Supports optional `minLength` and `maxLength`.
- **`url`**: Valid RFC 3986 URL without whitespace or control characters. Storage `settings.allowed_schemes` defaults to `["http", "https"]` (`UrlFieldType::DEFAULT_ALLOWED_SCHEMES`) and must be a non-empty list of lowercase schemes (`^[a-z][a-z0-9+.-]*$`). Dangerous schemes (`javascript`, `data`, `vbscript`, `file` — `UrlFieldType::DANGEROUS_SCHEMES`) are unconditionally rejected. Optional `minLength` and `maxLength` (unbounded unless explicitly set).
- **`email`**: Validated via `FILTER_VALIDATE_EMAIL`; rejects leading/trailing whitespace and ASCII control characters. `maxLength` defaults to `254` (`EmailFieldType::DEFAULT_MAX_LENGTH`) when omitted. Supports optional `minLength` and `maxLength`.
- **`color`**: 6-digit hex color matching `^#[0-9a-fA-F]{6}$`, normalized to lowercase (`#rrggbb`).
- **`entity_reference`**: Non-blank target entity ID string. Requires `target_entity_type` (valid machine name) in either `storage.settings` or `instance.constraints`, and optionally restricts allowed bundles via `target_bundles` (non-empty list of bundle machine names). Emits `x-target-entity-type` and optional `x-target-bundles` in the compiled bundle schema. On save, `EntityFieldValidator` verifies the target entity exists and matches the configured entity type and bundles, and `DatabaseEntityRepository` maintains the `phrame_entity_references` index for `entity.references` and delete protection.

---

## Field Storage Options (`field_storage.create` / `schema.apply`)

Reusable field storages belong to an entity type (`field.storage.<entity_type>.<name>`) and are shared across bundles of that entity type.

| Option | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `entity_type` | `string` | *(required)* | Parent entity type machine name. |
| `name` | `string` | *(required)* | Field machine name (must not collide with `RESERVED_FIELD_NAMES`). |
| `type` | `string` | *(required)* | Registered field type machine name. Cannot be changed while attached to any bundle. |
| `cardinality` | `integer` | `1` | Maximum values per entity: `1` for single value, `-1` (`FieldStorageDefinition::UNLIMITED_CARDINALITY`) for an unlimited list, or any integer `> 1` for a fixed-size list. `0` and values `< -1` are invalid. |
| `settings` | `object` | `{}` | Field-type settings plus optional `"indexed": true\|false`. |

### Cardinality Semantics

- **`cardinality: 1`** (default): Stored and validated as a single value matching the field type's JSON Schema.
- **`cardinality: -1`** (unlimited) or **`cardinality > 1`** (fixed limit): Compiled by `BundleSchemaCompiler` into an array schema:
  - `type: "array"` with `items` set to the field type schema.
  - `minItems: 1` added automatically when the field instance has `required: true`.
  - `maxItems: <cardinality>` added when `cardinality > 1`.
  - Multi-value fields (`cardinality !== 1`) **cannot** use `constraints.unique: true`.

### Secondary Field Indexing (`settings.indexed`)

Setting `"settings": {"indexed": true}` populates typed rows in `phrame_entity_field_index` (`value_string`, `value_int`, `value_float`, `value_bool`) so `entity.list` can compile SQL `WHERE` / `ORDER BY` queries via `SqlEntityQueryPlanner` instead of falling back to in-memory PHP evaluation.

- **Indexable types**: `string`, `slug`, `url`, `email`, `color`, `datetime`, `entity_reference`, `integer`, `float`, `boolean` (`text` and `json` are not indexed).
- **255-character bound**: For `string`, `slug`, `url`, and `email` (`ConfigEntitySchemaRegistry::BOUNDED_INDEXED_STRING_TYPES`), enabling `indexed: true` requires a compiled `maxLength <= 255` (`ConfigEntitySchemaRegistry::MAX_INDEXED_STRING_LENGTH`). Because `string` (default `255`), `slug` (default `255`), and `email` (default `254`) enforce default `maxLength <= 255`, they qualify automatically unless overridden above `255`; `url` remains unbounded by default and therefore still requires an explicit `maxLength <= 255` in storage `settings` (validated when saving the field storage). Any per-bundle `constraints.maxLength` override on an indexed field must also remain `<= 255`.

---

## Field Instance Options & `constraints` (`field_instance.attach` / `schema.apply`)

Field instances attach an existing field storage to a specific bundle (`field.instance.<entity_type>.<bundle>.<field_name>`).

> **Standalone `field_instance.attach` vs. `schema.apply`**: When calling `field_instance.attach` directly, pass top-level `entity_type` and `field_name` (both required) alongside the options below. Inside `schema.apply`, each entry in `fields[].instances[]` inherits `entity_type` and `field_name` from its parent `fields[]` object.

| Option | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `bundle` | `string` | *(required)* | Target bundle machine name. |
| `label` | `string` | *(required)* | Human-readable field label (`minLength: 1`), emitted as `title` in compiled schema and used in forms. |
| `description` | `string` | `""` | Optional help text emitted as `description` in compiled schema and forms. |
| `required` | `boolean` | `false` | Adds the field to compiled schema `required` (and `minItems: 1` for multi-value fields). Optional fields set to `null` during `entity.update` are cleared. |
| `default_value` | `any \| null` | `null` | Applied by `EntityFieldValidator::applyDefaultValues()` when the field is omitted on `entity.create`; emitted as `default` in compiled schema. |
| `api_visible` | `boolean` | `true` | Controls JSON:API and OpenAPI visibility (see below). |
| `weight` | `integer` | `0` | Display and schema ordering weight (lower weights appear first; ties break alphabetically by `field_name`). Emitted as `x-phrame-weight`. Preserved if omitted when updating an existing instance. |
| `constraints` | `object` | `{}` | Per-bundle validation constraints and field-type option overrides. |

### `api_visible` Behavior

When `"api_visible": false` is set on a field instance, `PhrameCms\Api\Support\FieldVisibility` enforces redaction across the entire HTTP JSON:API surface:

- Omitted from `GET /api/v1/openapi.json` component schemas.
- Stripped from JSON:API resource `attributes`, revision payloads, and dry-run/mutation `diff` snapshots.
- Excluded from `?include=` sideloading for `entity_reference` fields.
- Rejected with HTTP `422` if referenced in JSON:API `?filter[...]` (including `?filter[any_of]`) or `?sort=...` parameters.
- Remains readable and writable via authenticated `/admin/content`, CLI (`./bin/phrame`), and direct `OperationBus` / MCP operations (subject to entity RBAC permissions).

### Supported `constraints` Keys

| Constraint Key | Value Type | Supported Field Types | Effect |
| :--- | :--- | :--- | :--- |
| `unique` | `boolean` | `slug`, `string`, `integer`, `entity_reference`, `url`, `email`, `color` (`cardinality: 1` only) | Enforces uniqueness within the bundle across **all workflow states** (`draft`, `in_review`, `published`, `archived`). Emits `x-phrame-unique: true` and enables matching by this field in `entity.upsert` (`match_by`). Enabling `unique` on an existing bundle validates and backfills existing entities atomically. |
| `enum` | `string[]` (non-empty) | `string` | Restricts values to an exact allowlist of strings (`enum` in JSON Schema). |
| `minimum` | `integer` (`integer`) or `number` (`float`) | `integer`, `float` | Inclusive lower bound (`minimum <= maximum`). |
| `maximum` | `integer` (`integer`) or `number` (`float`) | `integer`, `float` | Inclusive upper bound (`minimum <= maximum`). |
| `minLength` | `integer >= 0` | `string`, `text`, `slug`, `url`, `email` | Minimum string length (`minLength <= maxLength`). |
| `maxLength` | `integer >= 0` | `string`, `text`, `slug`, `url`, `email` | Maximum string length (`minLength <= maxLength`). |
| `pattern` | `string` (non-empty regex) | `string` | Validates values against a regular expression (`pattern` in JSON Schema). |
| `format` | `"plain" \| "markdown" \| "html"` | `text` | Overrides storage `settings.format` for this bundle. |
| `schema` | `object` (non-empty JSON Schema) | `json` | Overrides storage `settings.schema` for this bundle. |
| `target_entity_type` | `string` (machine name) | `entity_reference` | Overrides (or supplies) target entity type for this bundle. |
| `target_bundles` | `string[]` (non-empty machine names) | `entity_reference` | Overrides storage `settings.target_bundles` for this bundle. |

---

## Entity Type & Bundle Options

### Entity Type (`entity_type.create` / `schema.apply`)

| Option | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `id` | `string` | *(required)* | Entity type machine name (for example, `content`, `taxonomy`). |
| `label` | `string` | *(required)* | Human-readable display label (`minLength: 1`). |
| `description` | `string` | `""` | Optional purpose description. |
| `revisionable` | `boolean` | `true` | Whether updates append immutable revisions (`phrame_entity_revisions`). |
| `translatable` | `boolean` | `false` | Whether the entity type declares translation support. |

### Bundle (`bundle.create` / `schema.apply`)

| Option | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `entity_type` | `string` | *(required)* | Parent entity type machine name. |
| `id` | `string` | *(required)* | Bundle machine name (for example, `article`, `page`). |
| `label` | `string` | *(required)* | Human-readable display label (`minLength: 1`). |
| `description` | `string` | `""` | Optional bundle description. |
| `default_state` | `string` | `"draft"` | Initial workflow state when `state` is omitted on `entity.create`. Allowed values (`WorkflowState`): `"draft"`, `"in_review"`, `"published"`, `"archived"`. |
| `label_template` | `string \| null` | `null` | Optional display-label template (max `255` UTF-8 characters, no ASCII control characters). Pass `null` (or blank string) to clear. Emitted as `x-phrame-label-template` in compiled schema. |

> **Editorial Workflow Transitions (`PhrameCms\Entity\Workflow\WorkflowState`)**:
> - `draft` → `in_review`, `published`, `archived`
> - `in_review` → `draft`, `published`, `archived`
> - `published` → `draft`, `archived`
> - `archived` → `draft`
>
> Setting `default_state: "published"` still requires `entity.<type>.<bundle>.publish` permission whenever creating a published entity.

### `label_template` Placeholder Syntax (`EntityLabelResolver`)

`PhrameCms\Entity\Schema\EntityLabelResolver::resolve()` interpolates `{placeholder}` tokens matching `/\{([a-z][a-z0-9_]*)\}/`:

- **Field placeholders**: `{field_name}` reads `$fields['field_name']`. Strings, integers, floats, booleans (`true`/`false`), and multi-value scalar lists (joined with `", "`) are formatted and whitespace-normalized.
- **Built-in metadata placeholders**: `{id}`, `{entity_type}`, `{bundle}`, `{state}`.
- **Examples**: `"{title}"`, `"{last_name}, {first_name} ({state})"`, `"Order #{order_number}"`.
- **Fallback chain**: If `label_template` is `null`/blank — or if every placeholder resolves to empty and no alphanumeric literal characters remain — `EntityLabelResolver` checks fields in order `title` → `name` → `label` → `slug`, and finally falls back to the entity `id`.

---

## `entity.list` Filter Operators & Sort Clauses

`PhrameCms\Entity\Operation\EntityListOperation` (`entity.list` / MCP tool `entity_list`) queries a single `(entity_type, bundle)` pair with optional workflow state, field/base-column filters, multi-clause sorting, and offset pagination.

### Input Shape

| Parameter | Type | Default | Description |
| :--- | :--- | :--- | :--- |
| `entity_type` | `string` | *(required)* | Entity type machine name. |
| `bundle` | `string` | *(required)* | Bundle machine name. |
| `state` | `string` | *(all permitted)* | Optional workflow state filter (`draft`, `in_review`, `published`, `archived`). Actors holding only `.read_published` are restricted to `published`. |
| `filters` | `object` | `{}` | Map of field names or canonical `snake_case` base columns (`id`, `entity_type`, `bundle`, `revision_id`, `state`, `created_at`, `updated_at`, `created_by`, `updated_by`; legacy camelCase aliases are also accepted) to filter conditions. |
| `sort` | `array` | `[]` | Ordered list of sort clauses (`{ "field": string, "direction"?: "asc" \| "desc" }`). |
| `limit` | `integer` | `50` | Page size (`1`–`500`). |
| `offset` | `integer` | `0` | Zero-based pagination offset (`>= 0`). |

### Filter Value Forms & Operators (`EntityFilterNormalizer`)

Each entry in `filters` accepts one of three forms:

1. **Scalar shorthand** (`{"featured": true}`): Equivalent to `{"eq": true}`.
2. **Array shorthand** (`{"category": ["cat_1", "cat_2"]}`): Equivalent to `{"in": ["cat_1", "cat_2"]}`.
3. **Operator map** (`{"reading_time": {"gte": 3, "lte": 15}}`): One or more operators combined with logical `AND`.

| Operator | Alias | Operand Type | Semantics |
| :--- | :---: | :--- | :--- |
| `eq` | `=` | Scalar | Exact equality (numeric `int`/`float` compare numerically; on multi-value fields, matches if any item equals the operand). |
| `neq` | `!=` | Scalar | Not equal (on multi-value fields, matches if no item equals the operand). |
| `lt` | `<` | Comparable scalar | Strictly less than (RFC 3339 datetimes are canonicalized to UTC before comparison). |
| `lte` | `<=` | Comparable scalar | Less than or equal. |
| `gt` | `>` | Comparable scalar | Strictly greater than. |
| `gte` | `>=` | Comparable scalar | Greater than or equal. |
| `in` | — | Array | Matches when the field value (or any element of a multi-value field) is in the list; an empty list `[]` matches nothing. |
| `contains` | — | `string` | Case-insensitive UTF-8 substring match (`mb_stripos`); on multi-value fields, matches if any string item contains the substring. |

### `sort` Clause Shape & Ordering Rules

Each item in `sort` is a strict object (`additionalProperties: false`):

```json
{
  "field": "published_at",
  "direction": "desc"
}
```

- **`field`** *(required)*: Non-empty field name or base column name (for example, `created_at`, `updated_at`, `id`, or any attached field).
- **`direction`** *(optional, default `"asc"`)*: Either `"asc"` or `"desc"`.
- **Null ordering & tie-breaker**: `NULL` / missing values sort first on `"asc"` and last on `"desc"`. Results always apply a deterministic tie-breaker on `id ASC`.
- **SQL pushdown**: Queries whose filters and single-value sort fields target base columns or `settings.indexed: true` fields execute directly in SQL via `SqlEntityQueryPlanner`; unindexed or multi-value sort fields fall back seamlessly to PHP evaluation.

### Example `entity.list` Input

```json
{
  "entity_type": "content",
  "bundle": "article",
  "state": "published",
  "filters": {
    "title": { "contains": "phrame" },
    "reading_time": { "gte": 3, "lte": 15 },
    "tags": { "in": ["tag_php", "tag_mcp"] },
    "published_at": { "gte": "2026-01-01T00:00:00Z" }
  },
  "sort": [
    { "field": "published_at", "direction": "desc" },
    { "field": "title", "direction": "asc" }
  ],
  "limit": 20,
  "offset": 0
}
```

---

## Atomic `schema.apply` Dry-Run & Apply Example

`PhrameCms\Entity\Operation\SchemaApplyOperation` (`schema.apply` / MCP tool `schema_apply`) creates or updates entity types, bundles, field storages, and field instances in **one atomic, additive batch** with a single configuration rollback snapshot:

- **Additive & idempotent**: Omitted definitions are never deleted. Omitting optional properties on an existing entity type, bundle, field storage, or field instance preserves their current values. Re-applying an identical payload returns `"changed": false`.
- **Dry-run safe**: Always preview with `--dry-run` (CLI) or `"dry_run": true` (MCP) first; dry-run validates every field setting, constraint, index length bound, and unique-duplicate check without writing state or creating a snapshot.
- **Required permission**: `schema.modify`.

### Step 1: Save the Schema Payload (`article-schema.json`)

```json
{
  "entity_types": [
    {
      "id": "taxonomy",
      "label": "Taxonomy",
      "description": "Reusable classification terms.",
      "revisionable": true,
      "translatable": false
    },
    {
      "id": "content",
      "label": "Content",
      "description": "Primary editorial content types."
    }
  ],
  "bundles": [
    {
      "entity_type": "taxonomy",
      "id": "tag",
      "label": "Tag",
      "default_state": "published",
      "label_template": "{name}"
    },
    {
      "entity_type": "content",
      "id": "article",
      "label": "Article",
      "description": "Long-form editorial articles.",
      "default_state": "draft",
      "label_template": "{title}"
    }
  ],
  "fields": [
    {
      "entity_type": "taxonomy",
      "name": "name",
      "type": "string",
      "settings": { "indexed": true, "maxLength": 120 },
      "instances": [
        {
          "bundle": "tag",
          "label": "Name",
          "required": true,
          "constraints": { "minLength": 1, "unique": true },
          "weight": 0
        }
      ]
    },
    {
      "entity_type": "content",
      "name": "title",
      "type": "string",
      "settings": { "indexed": true },
      "instances": [
        {
          "bundle": "article",
          "label": "Title",
          "required": true,
          "constraints": { "minLength": 3, "maxLength": 180 },
          "weight": 0
        }
      ]
    },
    {
      "entity_type": "content",
      "name": "slug",
      "type": "slug",
      "settings": { "indexed": true, "maxLength": 120 },
      "instances": [
        {
          "bundle": "article",
          "label": "URL Slug",
          "required": true,
          "constraints": { "unique": true },
          "weight": 10
        }
      ]
    },
    {
      "entity_type": "content",
      "name": "body",
      "type": "text",
      "settings": { "format": "markdown" },
      "instances": [
        {
          "bundle": "article",
          "label": "Body",
          "description": "Article body written in Markdown.",
          "required": true,
          "weight": 20
        }
      ]
    },
    {
      "entity_type": "content",
      "name": "reading_time",
      "type": "integer",
      "settings": { "indexed": true },
      "instances": [
        {
          "bundle": "article",
          "label": "Reading Time (minutes)",
          "default_value": 5,
          "constraints": { "minimum": 1, "maximum": 120 },
          "weight": 30
        }
      ]
    },
    {
      "entity_type": "content",
      "name": "tags",
      "type": "entity_reference",
      "cardinality": -1,
      "settings": {
        "indexed": true,
        "target_entity_type": "taxonomy",
        "target_bundles": ["tag"]
      },
      "instances": [
        {
          "bundle": "article",
          "label": "Tags",
          "required": false,
          "weight": 40
        }
      ]
    },
    {
      "entity_type": "content",
      "name": "editorial_notes",
      "type": "text",
      "settings": { "format": "plain" },
      "instances": [
        {
          "bundle": "article",
          "label": "Editorial Notes",
          "description": "Internal reviewer notes hidden from public JSON:API responses.",
          "required": false,
          "api_visible": false,
          "weight": 50
        }
      ]
    }
  ]
}
```

### Step 2: Dry-Run Preview, Then Apply

```bash
# 1. Dry-run preview (validates everything and returns diff with snapshot_id: null)
./bin/phrame op:run schema.apply \
  --scopes=schema.modify \
  --dry-run \
  --input-file=article-schema.json \
  --json

# 2. Apply atomically (persists config and records a single rollback snapshot_id)
./bin/phrame op:run schema.apply \
  --scopes=schema.modify \
  --input-file=article-schema.json \
  --json
```

A successful live execution returns this `OperationResult::$data` payload (nested under `"data"` in both `./bin/phrame op:run --json` output and the JSON envelope inside MCP `tools/call` `content[0].text`; note that `McpServer` strips the duplicate `"diff"` key from `"data"` on live mutating calls and hoists `"diff"` to the top-level envelope on `dry_run: true`):

```json
{
  "changed": true,
  "snapshot_id": "snap_01j...",
  "summary": {
    "entity_types": 2,
    "bundles": 2,
    "field_storages": 7,
    "field_instances": 7,
    "created": [
      "entity.type.taxonomy",
      "entity.type.content",
      "entity.bundle.taxonomy.tag",
      "entity.bundle.content.article",
      "field.storage.taxonomy.name",
      "field.instance.taxonomy.tag.name",
      "..."
    ],
    "updated": [],
    "unchanged": []
  },
  "diff": {
    "added": [ "...ConfigChange objects..." ],
    "modified": [],
    "removed": []
  }
}
```

To inspect the resulting compiled JSON Schema for any bundle at any time, run:

```bash
./bin/phrame op:run entity.schema \
  --scopes=schema.read \
  --input='{"entity_type":"content","bundle":"article"}' \
  --json
```

See also [HTTP JSON:API Reference](./http-json-api.md), [Operations & MCP Reference](./operations-mcp.md), and [CLI Commands Reference](./cli-commands.md).
