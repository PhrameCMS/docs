---
title: "Architecture Overview"
slug: architecture
section: architecture
weight: 20
summary: "Understand PhrameCMS's AI-first micro-kernel design, topological module DAG, 13 official modules, OperationBus pipeline, and hexagonal PSR boundaries."
audience: both
since_version: "0.1"
related:
  - guide/getting-started
  - guide/configuration-sync
  - guide/operational-logging
  - guide/users-rbac-tokens
  - guide/proposals
---

# Architecture Overview

PhrameCMS is an AI-first, API-native, modular PHP 8.5 CMS built around a minimal micro-kernel (`phramecms/core`) and 13 standalone official Composer modules bundled by the `phramecms/cms` metapackage.

## AI-First Micro-Kernel Design

`phramecms/core` contains **zero CMS business logic** — no database driver, no HTTP router, no content entity model, and no template engine. Instead, it provides the primitives every module plugs into:

- **Kernel (`PhrameCms\Core\Kernel`)**: Boots modules in a deterministic two-phase lifecycle (`register(ContainerBuilderInterface $builder)` followed by `boot(ContainerInterface $container)`), exposing an immutable PSR-11 tagged container (`TaggedContainerInterface`).
- **Module Contract (`PhrameCms\Core\Contract\ModuleInterface`)**: Every module declares a unique `name()`, a list of `dependencies()`, a `register()` method for container bindings and service tags, and a `boot()` method for post-build initialization.
- **Deterministic Topological DAG Resolution (`PhrameCms\Core\Module\ModuleResolver`)**: Resolves module boot order via Kahn's algorithm backed by an `SplMinHeap` keyed on registration index. Dependencies always register and boot before dependents, ties preserve original registration order deterministically, missing dependencies throw `MissingDependencyException`, and dependency cycles throw `CircularDependencyException` with the extracted cycle path.
- **PSR-14 Event Bus (`EventDispatcher`, `ListenerProvider`)**: Auto-discovers services tagged `phrame.event_subscriber` (`EventSubscriberInterface::SERVICE_TAG`).
- **Centralized Operation Pipeline (`OperationRegistry`, `OperationBus`)**: Auto-discovers services tagged `phrame.operation` (`OperationRegistry::OPERATION_TAG`) so every transport (HTTP API, MCP, CLI, Admin UI) invokes the exact same validated, authorized, auditable domain logic.

## The 13 Official Modules & Dependency Waves

The `phramecms/cms` metapackage requires `phramecms/core` plus all 13 official modules. Inspecting each module's `dependencies()` yields the exact runtime dependency graph:

```text
Wave 0 — Micro-Kernel
  phramecms/core             (Kernel, DI + tags, PSR-14 events, PSR-3 logging contracts, OperationBus, SchemaValidator)

Wave 1 — Foundation Modules
  phramecms/logging          phrame.logging    deps: []  (optional database, config, cli, mcp, admin bridges)
  phramecms/database         phrame.database   deps: []
  phramecms/config           phrame.config     deps: []  (optional database storage)
  phramecms/routing          phrame.routing    deps: []
  phramecms/theme            phrame.theme      deps: [phrame.routing]  (optional phrame.config for site.settings)

Wave 2 — Domain, Governance & Form Modules
  phramecms/user             phrame.user       deps: [phrame.database]  (optional routing middleware)
  phramecms/entity           phrame.entity     deps: [phrame.database, phrame.config]
  phramecms/proposal         phrame.proposal   deps: [phrame.database]
  phramecms/form             phrame.form       deps: [phrame.entity]  (optional phrame.theme bridges)

Wave 3 — Interface & Delivery Adapters
  phramecms/api              phrame.api        deps: [phrame.routing, phrame.entity, phrame.config]
  phramecms/mcp              phrame.mcp        deps: []  (auto-discovers operations, optional routing/user)
  phramecms/cli              phrame.cli        deps: []  (auto-discovers commands & OperationBus)
  phramecms/admin            phrame.admin      deps: [phrame.routing, phrame.user, phrame.entity, phrame.config, phrame.theme, phrame.form]
```

| Package | Module Class | Module Name | Declared Dependencies | Responsibility |
| :--- | :--- | :--- | :--- | :--- |
| `phramecms/logging` | `LoggingModule` | `phrame.logging` | `[]` | Monolog v3 `MonologChannelFactory`, mandatory `SecretRedactionProcessor`, `stderr`/`file`/`syslog`/`db` sinks, `PhpErrorHandler`, `LogReaderInterface`, `log.list` & `log.prune`, CLI/MCP/Admin UI diagnostics |
| `phramecms/database` | `DatabaseModule` | `phrame.database` | `[]` | DBAL-backed `ConnectionInterface`, `QueryBuilderInterface`, `SchemaBuilderInterface`, `SchemaInstallRunner`, `DatabaseIdempotencyStore` (`phrame_idempotency_records`), `InMemoryConnection` |
| `phramecms/config` | `ConfigModule` | `phrame.config` | `[]` | Active config store, canonical JSON `FileConfigStorage`, JSON Schema validation, `ConfigManager`, snapshots, diff & rollback |
| `phramecms/routing` | `RoutingModule` | `phrame.routing` | `[]` | PSR-7/PSR-15 `Router`, `HttpKernel`, `MiddlewarePipeline`, RFC 9457 `ProblemDetailsResponder`, opt-in `SecurityHeadersMiddleware` & `CsrfMiddleware` |
| `phramecms/theme` | `ThemeModule` | `phrame.theme` | `['phrame.routing']` | Shared Twig Anti-Corruption Layer (`TwigTemplateRenderer`), `ThemeRegistry`, `AssetRegistry`, `StaticAssetResponder`, `HtmlResponder`, `SiteSettingsResolver` (`site.settings`), conditional `/theme/assets/*` routes |
| `phramecms/user` | `UserModule` | `phrame.user` | `['phrame.database']` | Users, RBAC roles, `RbacPolicyEnforcer`, `AgentTokenManager`, `SessionManager`, `BearerAuthMiddleware`, `SessionAuthMiddleware`, `DatabaseAuditLogger` |
| `phramecms/entity` | `EntityModule` | `phrame.entity` | `['phrame.database', 'phrame.config']` | Dynamic entity types, bundles, Drupal-inspired field storages/instances, revisions, workflow states, `EntityUrlResolver` |
| `phramecms/proposal` | `ProposalModule` | `phrame.proposal` | `['phrame.database']` | AI-first change proposal queue, `ProposalPreviewActor` dry-run staging, optimistic concurrency (`before_hash`) |
| `phramecms/form` | `FormModule` | `phrame.form` | `['phrame.entity']` | Shared interactive form engine (`SchemaFormMapper`, `FormViewBuilder`, `FormDefinition`, `FormProcessor`, `FieldFormWidgetInterface`, `@form` partials & progressive-enhancement `form.js`) |
| `phramecms/api` | `ApiModule` | `phrame.api` | `['phrame.routing', 'phrame.entity', 'phrame.config']` | Headless JSON:API content/config/schema endpoints and dynamic OpenAPI 3.1 (`OpenApiGenerator`) |
| `phramecms/mcp` | `McpModule` | `phrame.mcp` | `[]` | Native MCP server (`McpServer`) exposing Operations as tools and `phrame://` state as resources over Stdio and `POST /mcp` |
| `phramecms/cli` | `CliModule` | `phrame.cli` | `[]` | Structured CLI (`CliApplication`) with `--json`, `op:list`, `op:describe`, `op:run`, and module command discovery |
| `phramecms/admin` | `AdminModule` | `phrame.admin` | `['phrame.routing', 'phrame.user', 'phrame.entity', 'phrame.config', 'phrame.theme', 'phrame.form']` | Twig-free Admin UI (`/admin`) for content, schema, config, access, appearance (including conditional Public Site Theme switcher), proposals, and audit — delegating rendering to `phramecms/theme` and form processing to `phramecms/form` |

In `phramecms/skeleton`, `App\AppBootstrap::boot()` registers all 13 official modules (starting with `LoggingModule` so early boot failures are captured), `AppModule`, any installed Composer packages declaring `extra.phramecms.modules` (unless `PHRAME_DISCOVER_COMPOSER_MODULES=0`), and project-local modules from `config/modules.php`.

## Centralized `OperationBus` Pipeline

Every transport — JSON:API (`api`), MCP (`mcp`), CLI (`cli`), and Admin UI (`admin`) — is a thin adapter that constructs an `OperationRequest` (`operation`, `input`, `ExecutionContext`) and delegates execution to `PhrameCms\Core\Operation\OperationBus::execute()`.

`OperationBus::execute()` enforces a strict, deterministic **8-step pipeline**:

1. **Resolve Operation**: Look up `OperationInterface` and its `OperationMetadata` from `OperationRegistry` (throws `OperationNotFoundException` if unknown).
2. **Enforce Policy (`PolicyEnforcerInterface::assertAllowed()`)**: Always runs **before** input validation or handler execution so unauthorized callers cannot probe schemas or trigger side effects. Authorization failures immediately emit a failed `AuditRecord` (`stage: authorization`) and throw `AuthorizationException`.
3. **Dry-Run Capability Check**: Rejects requests where `ExecutionContext::$dryRun === true` if `!$metadata->supportsDryRun` with a `ValidationException`.
4. **Input Validation (`SchemaValidatorInterface::validate()`)**: Validates `$request->input` against `$metadata->inputSchema` (JSON Schema). Throws `ValidationException` on mismatch.
5. **Idempotency Lookup (`IdempotencyStoreInterface::get()`)**: For live executions (`!$context->dryRun`) carrying an `idempotencyKey` where `OperationMetadata::$supportsIdempotencyReplay` is `true`, checks for a cached `OperationResult` keyed by `(actorId, operation, idempotencyKey)` and verified against the canonical input hash. `DatabaseModule` binds `PhrameCms\Database\Idempotency\DatabaseIdempotencyStore` (`phrame_idempotency_records`, default TTL `86400`s) for cross-request persistence across HTTP, MCP, and CLI (falling back to `InMemoryIdempotencyStore` when unbound). Reusing an `idempotencyKey` with different input throws `PhrameCms\Core\Exception\IdempotencyConflictException` (a `ValidationException` subclass). On a matching cache hit, returns the cached result without re-running the handler (recording an `AuditRecord` with `replayed: true` when audited). Credential- and secret-handling operations (`user.create`, `user.set_password`, `agent_token.create`) set `OperationMetadata::$supportsIdempotencyReplay = false` so plaintext passwords and one-time bearer tokens are never persisted in `phrame_idempotency_records`.
6. **Execute Handler (`$operation->execute($request->input, $context)`)**: Runs the operation in dry-run preview mode (computing canonical diffs and hashes with zero side effects) or live mode. Handler exceptions emit a failed `AuditRecord` (`stage: execution`) and rethrow.
7. **Store Idempotent Result (`IdempotencyStoreInterface::put()`)**: Persists the `OperationResult` and canonical input hash in `IdempotencyStoreInterface` (`DatabaseIdempotencyStore` / `phrame_idempotency_records`) for live executions with an `idempotencyKey` when `OperationMetadata::$supportsIdempotencyReplay` is `true` (skipped when `supportsIdempotencyReplay` is `false` or `dryRun` is `true`).
8. **Emit Audit Record (`AuditLoggerInterface::record()`)**: Writes an immutable `AuditRecord` capturing `actorId`, `actorType`, `onBehalfOf`, `sessionId`, `operation`, `target`, `dryRun`, `success`, `beforeHash`, `afterHash`, `correlationId`, and metadata.

> **Fail-closed security default in `Kernel`:** `Kernel::boot()` intentionally leaves `PolicyEnforcerInterface` unbound so authorization fails closed unless a module registers an implementation (`OperationBus` cannot execute without one). `UserModule` binds the deny-by-default `RbacPolicyEnforcer` as `PolicyEnforcerInterface` and `DatabaseAuditLogger` as `AuditLoggerInterface`. `AllowAllPolicyEnforcer` is strictly a dev/test-only opt-in helper and is never auto-bound by `Kernel::boot()`.

## Hexagonal Boundaries & PSR Standards

PhrameCMS keeps domain contracts strictly decoupled from third-party libraries and delivery frameworks:

- **Standard PSR interfaces across module boundaries**:
  - **PSR-11** (`psr/container`) — Dependency injection (`TaggedContainerInterface` extends `Psr\Container\ContainerInterface`)
  - **PSR-14** (`psr/event-dispatcher`) — Domain event dispatching (`EventDispatcherInterface`, `ListenerProviderInterface`)
  - **PSR-20** (`psr/clock`) — Deterministic time via `Psr\Clock\ClockInterface` (`SystemClock` default)
  - **PSR-3** (`psr/log`) — Logging contracts in `phramecms/core` (`LoggerChannelFactoryInterface`, `LogContextStoreInterface`, `NullLoggerChannelFactory`, `AmbientLogContextStore`) implemented by `phramecms/logging`
  - **PSR-7 / PSR-15 / PSR-17** (`psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/http-factory`) — HTTP requests, responses, middleware, and handlers in `routing`, `theme`, `user`, `api`, `mcp`, and `admin`
- **Isolated vendor adapters**:
  - **Monolog v3 (`monolog/monolog`) is isolated strictly inside `phramecms/logging`**, hidden behind `LoggerChannelFactoryInterface` and `Psr\Log\LoggerInterface`. Official modules emit structured diagnostics on named channels without depending on Monolog, while custom modules extend the pipeline via `phrame.log_handler` and `phrame.log_processor`.
  - **Twig (`twig/twig`) is isolated strictly inside `phramecms/theme`**, hidden behind `PhrameCms\Theme\Contract\TemplateRendererInterface` (`PhrameCms\Theme\Bridge\TwigTemplateRenderer`). No other module — including `phramecms/admin` and `phramecms/form` — depends on `twig/twig` or imports `Twig\*`. Public site rendering (`TemplateRendererInterface::class` / `ThemeModule::SITE_RENDERER_SERVICE`, scope `'site'`) and Admin UI rendering (`AdminModule::RENDERER_SERVICE`, scope `'admin'`) use completely separate DI renderer, theme registry, and asset registry instances so public site themes, overrides, and assets can never leak into `/admin`.
  - **Doctrine DBAL** is wrapped strictly inside `phramecms/database` (`DbalConnection`, `DbalQueryBuilder`, `DbalSchemaBuilder`) behind `ConnectionInterface`, `QueryBuilderInterface`, and `SchemaBuilderInterface` — allowing tests and lightweight tooling to swap in `InMemoryConnection` without touching domain code.
- **Transport parity & canonical `snake_case` wire contracts**: Because all business logic lives in `OperationInterface` implementations, adding a new entity type, field, or custom module operation automatically makes it available across JSON:API, OpenAPI 3.1, MCP tools, CLI (`op:list` / `op:describe` / `op:run`), and the Admin UI. All PhrameCMS-owned JSON wire payloads across these surfaces use canonical `snake_case` keys while preserving external protocol and schema keywords verbatim (see [JSON Key-Casing Convention](../reference/operations-mcp.md#json-key-casing-convention)).

## Related Guides

- [Getting Started](getting-started.md) — Install and run the skeleton locally.
- [Configuration Sync](configuration-sync.md) — Export, diff, import, and roll back Git-tracked configuration.
- [Operational Logging & Diagnostics](operational-logging.md) — Structured Monolog logging, `PHRAME_LOG_*` configuration, secret redaction, and multi-surface log diagnostics.
- [Users, RBAC, and AI Agent Tokens](users-rbac-tokens.md) — How `RbacPolicyEnforcer`, tokens, and audit records work.
- [AI Change Proposals & Human Approval Queue](proposals.md) — How `ProposalModule` layers human approval onto `OperationBus`.
