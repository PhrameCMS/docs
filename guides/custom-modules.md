---
title: "Custom Modules Guide"
slug: custom-modules
section: custom-modules
weight: 10
summary: "Author, secure, package, and test custom PHP modules in PhrameCMS across the DI container, event bus, HTTP router, Admin UI, database schemas, and MCP."
audience: both
since_version: "0.1"
related:
  - guide/operational-logging
  - reference/service-tags
  - reference/content-modeling-field-types
  - reference/operations-mcp
  - reference/cli-commands
  - recipe/custom-monolog-handler-and-processor
  - recipe/standalone-public-site-theme
  - recipe/csrf-protected-public-web-form
---

# Custom Modules Guide

This guide is the authoritative specification for authoring, securing, packaging, and testing custom modules in **PhrameCMS**. Every interface, constant, method signature, and invariant below reflects the merged contracts across `phramecms/core`, all 13 official modules (`logging`, `database`, `config`, `routing`, `theme`, `user`, `entity`, `proposal`, `form`, `api`, `mcp`, `cli`, `admin`), and `phramecms/skeleton`.

For quick lookup tables of all container tags, built-in field types, operations, CLI commands, and runtime environment variables, see:
- [Service Tags Reference](../reference/service-tags.md)
- [Content Modeling & Field Types Reference](../reference/content-modeling-field-types.md)
- [Operations & MCP Reference](../reference/operations-mcp.md)
- [CLI Commands Reference](../reference/cli-commands.md)
- [Environment Variables Reference](../reference/env-vars.md)

---

## 1. When to Use Config-Driven Entities vs. Custom PHP Modules

PhrameCMS separates **declarative content modeling** from **custom PHP behavior**. Prefer config-driven modeling whenever possible, and author a custom PHP module only when you need custom runtime logic or extension points.

### Use Config-Driven Entities (Zero PHP Code) When:
- Defining or evolving content structures via `OperationBus` operations (`./bin/phrame op:run`, MCP `tools/call`, or `/admin/schema`):
  - `entity_type.create` — create or update an entity type (for example, `content` or `catalog`)
  - `bundle.create` — create or update a bundle with default workflow state and `label_template`
  - `field_storage.create` — define reusable field storage using the 12 built-in types (`string`, `text`, `integer`, `float`, `boolean`, `datetime`, `json`, `slug`, `url`, `email`, `color`, `entity_reference`) — see [Content Modeling & Field Types Reference](../reference/content-modeling-field-types.md) for all settings and constraints
  - `field_instance.attach` — attach fields with labels, descriptions, `required`, `default_value`, `constraints`, and `api_visible`
- Managing editorial workflows (`draft` → `in_review` → `published` → `archived`), RBAC roles/users, scoped AI agent tokens, Admin appearance (`admin.settings`), or Git-tracked configuration sync (`config/sync/`).
- Every config-driven entity automatically gains JSON:API endpoints (`/api/v1/content/{entity_type}/{bundle}`), OpenAPI 3.1 schema definitions, MCP tools and resources, CLI access, and `/admin/content` CRUD forms with zero PHP code.

### Author a Custom PHP Module (`ModuleInterface`) When:
- Exposing custom domain **Operations** through `OperationBus` (automatically surfaced across CLI, MCP, and Change Proposals).
- Subscribing to **domain events** (`EntityPreSaveEvent`, `EntityPostSaveEvent`, `ConfigChangedEvent`, and others) or mutating schemas/specs via **Alter events** (`BundleSchemaAlterEvent`, `OpenApiAlterEvent`).
- Managing custom relational **database tables** (`SchemaInstallerInterface`).
- Introducing new structured **Field Types** (`FieldTypeInterface`) and/or custom **Form Widgets** (`FieldFormWidgetInterface`, shared across public forms and `/admin/content`).
- Adding custom **HTTP endpoints**, **PSR-15 middleware**, **public site themes / template namespaces / static assets / Twig filters**, **Admin pages / navigation / themes / dashboard widgets / Twig namespaces**, **CLI commands**, **config schemas**, or **read-only MCP resources**.

---

## 2. Module Lifecycle & DI Container

### `ModuleInterface` Contract

Every official and custom module implements `PhrameCms\Core\Contract\ModuleInterface`:

```php
<?php

declare(strict_types=1);

namespace PhrameCms\Core\Contract;

use Psr\Container\ContainerInterface;

interface ModuleInterface
{
    public function name(): string;

    /** @return list<string> */
    public function dependencies(): array;

    public function register(ContainerBuilderInterface $builder): void;

    public function boot(ContainerInterface $container): void;
}
```

### Topological Resolution & Two-Phase Boot

When `new PhrameCms\Core\Kernel($modules)` is constructed, `PhrameCms\Core\Module\ModuleResolver::resolve()` orders all modules using **Kahn's algorithm with a `SplMinHeap`** keyed by registration index:

- Dependencies always execute before dependents.
- Among modules whose dependencies are satisfied simultaneously, original declaration order is preserved deterministically.
- Empty or duplicate module names throw `PhrameCms\Core\Exception\CoreException`.
- Unregistered dependencies throw `PhrameCms\Core\Exception\MissingDependencyException`.
- Cycles throw `PhrameCms\Core\Exception\CircularDependencyException` containing the exact cycle path.

`Kernel::boot()` then executes an idempotent two-phase lifecycle (re-entrant `boot()` calls throw `CoreException`; calling `boot()` again after completion is a safe no-op):

1. **Register phase**: Core registers built-in services (`Kernel`, `ClockInterface`, `ListenerProviderInterface`, `EventDispatcherInterface`, `SchemaValidatorInterface`, `IdempotencyStoreInterface`, `AuditLoggerInterface`, `OperationRegistry`, `OperationBus`). `PolicyEnforcerInterface` is intentionally left unbound so authorization fails closed unless a module registers an implementation (`UserModule` binds `RbacPolicyEnforcer`; `AllowAllPolicyEnforcer` is strictly an explicit test/dev-only opt-in). Then `$module->register($builder)` runs for each module in topological order.
2. **Build & Boot phase**: `$builder->build()` produces an immutable `PhrameCms\Core\Container\Container` (implementing `PhrameCms\Core\Contract\TaggedContainerInterface`), and `$module->boot($container)` runs for each module in topological order.

Official module names for `dependencies()`:

| Module Class | Dependency Constant / Value |
| :--- | :--- |
| `PhrameCms\Database\DatabaseModule` | `DatabaseModule::NAME` (`'phrame.database'`) |
| `PhrameCms\Config\ConfigModule` | `ConfigModule::NAME` (`'phrame.config'`) |
| `PhrameCms\Routing\RoutingModule` | `RoutingModule::NAME` (`'phrame.routing'`) |
| `PhrameCms\Theme\ThemeModule` | `ThemeModule::NAME` (`'phrame.theme'`) |
| `PhrameCms\User\UserModule` | `UserModule::NAME` (`'phrame.user'`) |
| `PhrameCms\Entity\EntityModule` | `EntityModule::NAME` (`'phrame.entity'`) |
| `PhrameCms\Proposal\ProposalModule` | `ProposalModule::NAME` (`'phrame.proposal'`) |
| `PhrameCms\Form\FormModule` | `FormModule::NAME` (`'phrame.form'`) |
| `PhrameCms\Api\ApiModule` | `ApiModule::NAME` (`'phrame.api'`) |
| `PhrameCms\Mcp\McpModule` | `McpModule::NAME` (`'phrame.mcp'`) |
| `PhrameCms\Cli\CliModule` | `'phrame.cli'` |
| `PhrameCms\Admin\AdminModule` | `AdminModule::NAME` (`'phrame.admin'`) |
| `App\AppModule` (skeleton) | `AppModule::NAME` (`'phrame.app'`) |

### DI Container Ergonomics: `autowire()`, `getTyped()`, `taggedAs()`

`PhrameCms\Core\Contract\ContainerBuilderInterface` provides five registration primitives:

- `singleton(string $id, callable|string $factory, array $tags = []): void` — shared service (closure receives `Container`, or zero-arg class-string).
- `factory(string $id, callable|string $factory, array $tags = []): void` — new instance per `get()`.
- `alias(string $alias, string $target): void` — maps an interface or alias ID to a target service ID.
- `tag(string $id, string $tag, int $priority = 0): void` — attaches a tag with explicit priority (higher priority resolves first; ties preserve registration order).
- `autowire(string $class, array $tags = [], bool $shared = true): void` — registers a concrete `class-string` under its own FQCN and resolves constructor parameters via reflection:
  1. Named non-builtin class/interface type present in the container (`$container->has($paramType)`) → resolved from the container.
  2. Otherwise, if the parameter has a default value → uses the default value.
  3. Otherwise, if the parameter is typed and nullable → passes `null`.
  4. Otherwise → throws `PhrameCms\Core\Exception\ContainerException`.

`PhrameCms\Core\Contract\TaggedContainerInterface` (extends `Psr\Container\ContainerInterface`) provides type-safe resolution helpers:

- `tagged(string $tag): iterable` — returns tagged services in descending priority order.
- `getTyped(string $id, string $type): object` — resolves `$id`, asserts `$service instanceof $type` (throwing `ContainerException` on mismatch), and narrows the static return type to `T`.
- `taggedAs(string $tag, string $type): array` — returns `list<T>` in descending priority order, asserting every service implements `$type`.

```php
<?php

declare(strict_types=1);

namespace Acme\Catalog;

use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\DatabaseModule;
use Psr\Container\ContainerInterface;

final readonly class CatalogModule implements ModuleInterface
{
    public const string NAME = 'acme.catalog';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [DatabaseModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->autowire(CatalogRepository::class);
        $builder->autowire(CatalogSchemaInstaller::class, [SchemaInstallerInterface::SERVICE_TAG]);
        $builder->autowire(CatalogSyncOperation::class, [OperationRegistry::OPERATION_TAG]);
    }

    public function boot(ContainerInterface $container): void
    {
        if ($container instanceof TaggedContainerInterface) {
            $repo = $container->getTyped(CatalogRepository::class, CatalogRepository::class);
            $installers = $container->taggedAs(
                SchemaInstallerInterface::SERVICE_TAG,
                SchemaInstallerInterface::class,
            );
        }
    }
}
```

### Extension Points Overview

Custom modules plug into PhrameCMS exclusively via the **23 official DI container service tags** (for example, `phrame.operation`, `phrame.event_subscriber`, `phrame.schema_installer`, `phrame.field_type`, `phrame.entity_url_provider`, `phrame.route_provider`, `phrame.http_middleware`, `phrame.not_found_handler`, `phrame.config_schema`, `phrame.cli_command`, `phrame.mcp_resource_provider`, the four `phramecms/theme` tags, `phrame.field_widget`, the five `phrame.admin_*` tags, and the two `phramecms/logging` tags `phrame.log_handler` and `phrame.log_processor`). See the [Service Tags Reference](../reference/service-tags.md) for every tag string, constant FQCN, interface, priority rule, and copy-paste registration snippet.

### Operational Logging in Custom Modules

To emit structured diagnostics without coupling your module to Monolog, inject `PhrameCms\Core\Contract\LoggerChannelFactoryInterface` (requesting a named channel such as `$loggerFactory->channel('acme')`) or inject `Psr\Log\LoggerInterface` for the default `'app'` channel. Both are always bound by `Kernel::boot()` (falling back to `NullLoggerChannelFactory` in isolated unit tests and resolving to `MonologChannelFactory` when `LoggingModule` is active), and ambient `correlation_id`, `transport`, `actor_id`, and `operation` fields are attached automatically. To attach third-party Monolog handlers (Sentry, Datadog, Slack) or custom processors, see [Operational Logging & Diagnostics](operational-logging.md) and the [Custom Monolog Handler and Processor Cookbook](../cookbook/custom-monolog-handler-and-processor.md).

---

## 3. Event & Alter Bus

### Subscription & Dispatch Mechanics

- Subscribers implement `PhrameCms\Core\Contract\EventSubscriberInterface` and are tagged with `EventSubscriberInterface::SERVICE_TAG` (`'phrame.event_subscriber'`).
- `subscriptions()` returns `list<EventSubscription>`, where `new EventSubscription(string $eventClass, string $method, int $priority = 0)` binds a public callable method on the subscriber.
- `PhrameCms\Core\Event\EventDispatcher` (aliased as `Psr\EventDispatcher\EventDispatcherInterface`) invokes matching listeners in descending priority order (FIFO on ties), including listeners registered for parent classes or implemented interfaces.
- Mutable alter hooks extend `PhrameCms\Core\Event\AlterEvent` (which implements `Psr\EventDispatcher\StoppableEventInterface`). Any listener can call `$event->stopPropagation()` to finalize the mutated structure and prevent lower-priority listeners from running.

```php
<?php

declare(strict_types=1);

namespace Acme\Catalog\Event;

use PhrameCms\Core\Contract\EventSubscriberInterface;
use PhrameCms\Core\Event\EventSubscription;
use PhrameCms\Entity\Event\EntityPreSaveEvent;

final readonly class CatalogSubscriber implements EventSubscriberInterface
{
    /** @return list<EventSubscription> */
    public function subscriptions(): array
    {
        return [
            new EventSubscription(EntityPreSaveEvent::class, 'onPreSave', priority: 10),
        ];
    }

    public function onPreSave(EntityPreSaveEvent $event): void
    {
        if ($event->entityType === 'catalog' && !isset($event->fields['summary'])) {
            $event->setField('summary', 'Auto-generated summary');
        }
    }
}
```

### Built-In Events

| Event FQCN | Kind | Key Public Properties / Methods |
| :--- | :--- | :--- |
| `PhrameCms\Config\Event\ConfigChangedEvent` | Domain event (`readonly`) | `$operation`, `$diff` (`ConfigDiff`), `$actorId`, `$snapshotId`, `$occurredAt` |
| `PhrameCms\Entity\Event\BundleSchemaAlterEvent` | `AlterEvent` (mutable) | `readonly $bundle` (`BundleDefinition`), mutable `$schema` (`array<string, mixed>`) |
| `PhrameCms\Api\Event\OpenApiAlterEvent` | `AlterEvent` (mutable) | mutable `$spec` (`array<string, mixed>`) |
| `PhrameCms\Entity\Event\EntityPreSaveEvent` | `AlterEvent` (mutable) | mutable `$fields` + `fields()`, `setField()`, `removeField()`, `setFields()`; `readonly $isNew`, `$entityId`, `$entityType`, `$bundle`, `$state`, `$actorId`, `$actorType`, `$previousRecord` |
| `PhrameCms\Entity\Event\EntityPostSaveEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`), `$isNew`, `$previousRecord`, `$actorId`, `$actorType` |
| `PhrameCms\Entity\Event\EntityPreDeleteEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`) |
| `PhrameCms\Entity\Event\EntityPostDeleteEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`) |
| `PhrameCms\Entity\Event\EntityTransitionedEvent` | Domain event (`readonly`) | `$record` (`EntityRecord`), `$fromState` (`WorkflowState`), `$toState` (`WorkflowState`), `$actorId`, `$actorType` |

### Transaction & Dry-Run Invariants

1. **Pre-save runs before validation and before the DB transaction**: `DatabaseEntityRepository::create()` and `update()` dispatch `EntityPreSaveEvent` after defaults/merges and **before** `validateAndNormalizeFields()` and `runInTransaction()`. Fields added or altered by listeners are validated against the compiled bundle JSON Schema and persisted atomically. Throwing an exception aborts before any database write.
2. **Post-save, post-delete, and transition run strictly post-commit**: `EntityPostSaveEvent`, `EntityPostDeleteEvent`, and `EntityTransitionedEvent` fire **only after** the database transaction commits. Downstream side effects (webhooks, search indexing, custom audit rows) never observe uncommitted or rolled-back writes.
3. **Pre-delete runs before the delete transaction**: `EntityPreDeleteEvent` fires before `runInTransaction()`, allowing listeners to veto deletion by throwing an exception.
4. **Zero mutation events on `dry_run: true`**:
   - `EntityCreateOperation` and `EntityUpdateOperation` run dry-run previews through `EntityFieldPreviewer` without calling `DatabaseEntityRepository` — **none** of the 5 `Entity*Event` lifecycle events fire during `dry_run: true`.
   - `ConfigManager::set()`, `delete()`, `import()`, and `rollback()` return early on `dryRun: true` (or empty diffs) without dispatching `ConfigChangedEvent`.
   - Read-time alter events (`BundleSchemaAlterEvent` and `OpenApiAlterEvent`) run whenever schemas or OpenAPI specs are compiled, including during dry-run validation.

---

## 4. HTTP Routing & Security Conventions

Register custom HTTP routes by implementing `PhrameCms\Routing\Contract\RouteProviderInterface` (tagged with `RouteProviderInterface::SERVICE_TAG`) and adding `PhrameCms\Routing\Route` definitions to `RouteCollection`.

`PhrameCms\User\Http\BearerAuthMiddleware` is registered globally on `HttpKernel` (priority `100`) and enforces **deny-by-default** authentication for every route:

1. **Default — Bearer Token API Route** (no `meta` entry needed):
   - Requires `Authorization: Bearer <token>` validated by `PhrameCms\User\Contract\TokenAuthenticatorInterface`.
   - Injects the authenticated `ActorInterface` into request attribute `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (`'phrame.actor'`).
   - Returns `401 Unauthorized` (`application/problem+json`, `WWW-Authenticate: Bearer`) when the header is missing, duplicated, malformed, expired, or revoked.
   - Delegate domain reads and writes to `OperationBus` so RBAC, JSON Schema validation, idempotency, and audit logging apply uniformly.
2. **Optional-Auth Public-Read Route** (`meta: ['optional_auth' => true]`):
   - Used by `ApiRouteProvider` on `GET /api/v1/content/{entity_type}/{bundle}` and `GET /api/v1/content/{entity_type}/{bundle}/{id}`.
   - When no `Authorization` header is present, `BearerAuthMiddleware` injects `AuthenticatedActor::anonymous()` into `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (`'phrame.actor'`) and sets `BearerAuthMiddleware::ANONYMOUS_ATTRIBUTE` (`'phrame.anonymous'`) to `true`. `RbacPolicyEnforcer` evaluates the anonymous actor strictly against the `role_anonymous` role — remaining deny-by-default (`401`) unless `entity.<type>.<bundle>.read_published` is explicitly granted to `role_anonymous`.
   - If an `Authorization` header *is* supplied, `BearerAuthMiddleware` strictly validates it and returns `401` on invalid, expired, or revoked tokens (never silently downgrading to anonymous).
3. **Public Route** (`meta: ['public' => true]`):
   - Permits unauthenticated requests **only when no `Authorization` header is present**. If an `Authorization` header *is* supplied, `BearerAuthMiddleware` still authenticates it and rejects invalid tokens with `401`.
   - Reserve strictly for intentionally public endpoints (such as `/api/v1/openapi.json`, `/admin/login`, public site routes, or webhooks performing their own cryptographic verification). For public browser forms accepting `POST` submissions, attach opt-in `PhrameCms\Routing\Middleware\CsrfMiddleware` (see below).
4. **Session-Authenticated Route (`SessionRoute` & `AdminRoute`)**:
   - Prefer the safe-by-construction route factories introduced in `v0.2.0` instead of hand-assembling `meta: ['auth' => 'session']` and `middlewares:`:
     - **`PhrameCms\Routing\SessionRoute`** (`SessionRoute::get()`, `SessionRoute::post()`, `SessionRoute::session()`): Always prepends your `$sessionAuthMiddlewareId` first in the route middleware stack (deduplicating if repeated), strips conflicting `public` / `optional_auth` flags, locks `meta['auth'] = 'session'`, and throws `InvalidArgumentException` if the middleware ID is blank. For non-admin session routes, pass `PhrameCms\User\Http\SessionAuthMiddleware::class` (registered as a singleton by `UserModule` when `phramecms/routing` is installed) or a custom `SessionAuthMiddleware` service ID with your own `$loginPath`, `$cookieName`, `$cookiePath`, or `$secureCookie`.
     - **`PhrameCms\Admin\Routing\AdminRoute`** (`AdminRoute::get()`, `AdminRoute::post()`, `AdminRoute::session()`): Thin Admin-default wrapper over `SessionRoute` that automatically binds `AdminModule::SESSION_AUTH_MIDDLEWARE_SERVICE` (`'phrame.admin.session_auth_middleware'`) and converts `InvalidArgumentException` into `AdminException`.
   - **Never** set `meta: ['auth' => 'session']` manually without attaching a `SessionAuthMiddleware` service ID — doing so tells `BearerAuthMiddleware` to skip bearer authentication while leaving the route unauthenticated.
   - `SessionAuthMiddleware` validates the `phrame_session` cookie (`SessionCookie::DEFAULT_NAME`), redirects unauthenticated visitors `302` to its configured `$loginPath` (`/admin/login` by default), sets `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (`'phrame.actor'`) and `SessionAuthMiddleware::SESSION_ATTRIBUTE` (`'phrame.session'`), and enforces CSRF token verification (`_csrf` parsed body field or `X-CSRF-Token` header; `403` on failure) on every `POST`, `PUT`, `PATCH`, and `DELETE` request.
   - Inside custom controllers, enforce feature permissions via `OperationBus` or `PolicyEnforcerInterface::assertAllowed()` to match any `requiredPermission` declared on `AdminMenuItem`.
   - All `/admin` responses automatically receive strict security headers (`Content-Security-Policy`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Cache-Control`) from `PhrameCms\Admin\Http\AdminSecurityHeadersMiddleware` (registered at priority `200`). For public themes or custom path prefixes, opt in to `PhrameCms\Routing\Middleware\SecurityHeadersMiddleware` (see below).

```php
<?php

declare(strict_types=1);

namespace Acme\Catalog\Routing;

use Acme\Catalog\Http\CatalogController;
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\SessionRoute;
use PhrameCms\User\Http\SessionAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class CatalogRouteProvider implements RouteProviderInterface
{
    public function __construct(private CatalogController $controller) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        // Public health route
        $routes->add(new Route(
            name: 'acme.health',
            methods: ['GET'],
            path: '/acme/health',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->health($r),
            meta: ['public' => true],
        ));

        // Bearer-authenticated API route (deny-by-default)
        $routes->add(new Route(
            name: 'acme.api.items',
            methods: ['GET'],
            path: '/api/v1/acme/items',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->listItems($r),
        ));

        // Non-admin session-authenticated route (CSRF-protected for mutations)
        $routes->add(SessionRoute::get(
            name: 'acme.account.favorites',
            path: '/account/favorites',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->favorites($r),
            sessionAuthMiddlewareId: SessionAuthMiddleware::class,
        ));

        // Session-authenticated Admin UI route (CSRF-protected for mutations)
        $routes->add(AdminRoute::get(
            name: 'acme.admin.index',
            path: '/admin/acme',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->adminPage($r),
        ));
    }
}
```

### Opt-In Security Headers (`SecurityHeadersMiddleware`)

`PhrameCms\Routing\Middleware\SecurityHeadersMiddleware` is an opt-in PSR-15 middleware that attaches configurable `Content-Security-Policy`, `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy` (preserving an existing `no-referrer` header on sensitive responses), and `Cache-Control` headers to requests matching a configured `$pathPrefix` while skipping any `$excludePrefixes` (for example, `['/api', '/mcp', '/admin']` when mounted at `'/'`). If a downstream response already emits a `Content-Security-Policy` header (such as `StaticAssetResponder`'s sandboxed SVG CSP), `SecurityHeadersMiddleware` preserves it rather than overwriting it. Its default CSP enforces `style-src 'self'` and `script-src 'self'`, so inline `style="..."` attributes and inline scripts are blocked unless you pass a custom `$contentSecurityPolicy`. `RoutingModule` does not register it globally by default so API and custom frontends stay in control; `AdminSecurityHeadersMiddleware` is a thin wrapper delegating to `SecurityHeadersMiddleware` for `/admin` and `/admin/assets/`.

Public themes and custom modules can register their own instance tagged with `HttpKernel::MIDDLEWARE_TAG` (pass `htmlCacheControl: null` when public HTML pages should remain cacheable):

```php
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;

// Inside ModuleInterface::register():
$builder->singleton(
    'acme.public_security_headers',
    static fn(): SecurityHeadersMiddleware => new SecurityHeadersMiddleware(
        pathPrefix: '/catalog',
        assetsPrefix: '/catalog/assets/',
        htmlCacheControl: null,
        assetCacheControl: 'public, max-age=86400',
    ),
);
$builder->tag('acme.public_security_headers', HttpKernel::MIDDLEWARE_TAG, priority: 190);
```

### Opt-In Public Form CSRF Protection (`CsrfMiddleware`)

`PhrameCms\Routing\Middleware\CsrfMiddleware` provides stateless, opt-in CSRF protection for unauthenticated and public browser `POST` endpoints (such as `/contact`, `/register`, `/comments`, or custom login flows) without requiring an active user session or depending on `phramecms/admin`. `RoutingModule` does **not** auto-register it globally.

Register a `CsrfMiddleware` service in your module and attach it to paired `GET` and `POST` public routes:

```php
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

// 1. Inside ModuleInterface::register():
$builder->singleton(
    'acme.public_csrf',
    static fn(TaggedContainerInterface $c): CsrfMiddleware => new CsrfMiddleware(
        responseFactory: $c->getTyped(ResponseFactoryInterface::class, ResponseFactoryInterface::class),
        streamFactory: $c->getTyped(StreamFactoryInterface::class, StreamFactoryInterface::class),
        cookiePath: '/contact',
        secureCookie: null, // auto-detect from HTTPS, or set true behind a TLS-terminating proxy
    ),
);

// 2. Inside RouteProviderInterface::registerRoutes():
$routes->add(new Route(
    name: 'acme.contact.form',
    methods: ['GET'],
    path: '/contact',
    handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->form($r),
    middlewares: ['acme.public_csrf'],
    meta: ['public' => true],
));

$routes->add(new Route(
    name: 'acme.contact.submit',
    methods: ['POST'],
    path: '/contact',
    handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->submit($r),
    middlewares: ['acme.public_csrf'],
    meta: ['public' => true],
));
```

In your `GET` (and validation-error `POST`) controller handler, read the issued/active token from `CsrfMiddleware::TOKEN_ATTRIBUTE` (`'phrame.csrf_token'`) and pass it to your template:

```php
$rawToken = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);
$csrfToken = is_string($rawToken) ? $rawToken : '';

// Pass ['csrf_token' => $csrfToken] into your template:
```

```html
<form method="post" action="/contact">
    <input type="hidden" name="_csrf" value="{{ csrf_token }}">
    <!-- form fields -->
    <button type="submit">Send</button>
</form>
```

- `GET` requests issue (or reuse) the 64-character hex `phrame_csrf` cookie (`CsrfMiddleware::DEFAULT_COOKIE_NAME`) via `withAddedHeader('Set-Cookie', ...)`, preserving any other cookies emitted by the handler.
- `POST` / `PUT` / `PATCH` / `DELETE` requests validate `Sec-Fetch-Site` / `Origin` (Layer 1) and match the `phrame_csrf` cookie against the `_csrf` form field (`CsrfMiddleware::CSRF_FIELD`) or `X-CSRF-Token` header (`CsrfMiddleware::CSRF_HEADER`) in constant time (Layer 2), returning `403 Forbidden` (`application/problem+json`, `Cache-Control: no-store`) on mismatch.
- On custom login endpoints that upgrade an unauthenticated visitor into a session, clear the pre-auth CSRF cookie alongside the new session cookie using `withAddedHeader('Set-Cookie', CsrfMiddleware::clearCookieHeader(path: '/login', secure: $secure))` (the same pattern `AdminModule::LOGIN_CSRF_MIDDLEWARE_SERVICE` and `AuthController` use for `/admin/login` and `/admin/login/one-time`).

### Shared Web, User & Entity Utilities (`v0.2.0`)

As of `v0.2.0`, common HTTP, user, and entity presentation utilities live in `phramecms/routing`, `phramecms/user`, and `phramecms/entity` so public themes and custom modules can use them **without depending on `phramecms/admin`**:

#### HTTP Helpers (`RequestHelper`, `SafeUrlValidator`, `HttpRequestContext`)

- **`PhrameCms\Routing\Http\RequestHelper`** — Stateless PSR-7 request utilities:
  - `extractFormData(ServerRequestInterface $request): array` — returns `$request->getParsedBody()` or falls back to `parse_str()` for `application/x-www-form-urlencoded` bodies.
  - `stringParam(array $params, string $key): string` — extracts and trims a string value (or returns `''`).
  - `isTruthyFlag(mixed $value): bool` — normalizes checkbox/flag values (`true`, `1`, `'1'`, `'true'`, `'on'`, `'yes'`).
  - `extractValidationMessages(ValidationException $exception): array` — flattens validation errors into `list<string>` (`"path: message"` or `"message"`).
  - `routeParam(ServerRequestInterface $request, string $name): string` — reads a matched parameter from `HttpKernel::ROUTE_PARAMS_ATTRIBUTE`.
- **`PhrameCms\Routing\Http\SafeUrlValidator`** — Open-redirect and unsafe-scheme defense:
  - `isSafeRelativePath(string $url): bool` — accepts same-origin `/` paths only (rejects `//`, `/\`, and ASCII control characters); use this when validating user-supplied redirect targets such as `return_to`.
  - `isSafeUrl(string $url): bool` — accepts safe relative `/` paths or `http://` / `https://` URLs with a non-empty host and no whitespace/control characters (rejects `javascript:`, `data:`, `vbscript:`).
  - `sanitizeUrl(?string $url): ?string` — rejects any ASCII control characters before trimming surrounding spaces, returning the sanitized URL or `null`; appropriate for sanitizing rendered link `href`s (such as `EntityUrlResolver` output) rather than same-origin redirects.
- **`PhrameCms\User\Http\HttpRequestContext`** — Immutable request-scoped auth context:
  - `HttpRequestContext::fromRequest(ServerRequestInterface $request, string $defaultCorrelationId = 'http-request'): self` — extracts `BearerAuthMiddleware::ACTOR_ATTRIBUTE` (throws `UserException` if missing), optional `SessionAuthMiddleware::SESSION_ATTRIBUTE`, and `HttpRequestContext::CORRELATION_ID_ATTRIBUTE` (`'phrame.correlation_id'`).
  - `toExecutionContext(bool $dryRun = false, ?string $idempotencyKey = null): ExecutionContext` — constructs an `OperationBus` `ExecutionContext` directly from the request.
  - `csrfToken(): string` — returns the active session's CSRF token (or `''` when no session is attached).

```php
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Routing\Http\SafeUrlValidator;
use PhrameCms\User\Http\HttpRequestContext;
use Psr\Http\Message\ServerRequestInterface;

$ctx = HttpRequestContext::fromRequest($request, 'acme-catalog-save');
$form = RequestHelper::extractFormData($request);
$slug = RequestHelper::routeParam($request, 'slug');
$returnToCandidate = RequestHelper::stringParam($form, 'return_to');
$returnTo = SafeUrlValidator::isSafeRelativePath($returnToCandidate) ? $returnToCandidate : '/catalog';

$result = $operationBus->execute(new OperationRequest(
    operation: 'acme.item.update',
    input: ['slug' => $slug, 'featured' => RequestHelper::isTruthyFlag($form['featured'] ?? false)],
    context: $ctx->toExecutionContext(),
));
```

#### Actor Display Labels (`ActorLabelResolver`)

`UserModule` registers `PhrameCms\User\Security\ActorLabelResolver` as a singleton wired to `UserRepositoryInterface` and `AgentTokenRepositoryInterface`. Inject it anywhere you display author, editor, or audit actor names without hardcoding user/token queries:

- `resolve(string $actorId, ?string $actorType = null): string` and `resolveNullable(?string $actorId, ?string $actorType = null): ?string` — resolves `usr_*` and `tok_*` IDs (or `system`) into human-readable labels with a per-request in-memory cache, falling back to the raw ID when not found.
- `resolveActor(ActorInterface $actor): string` — uses `DisplayableInterface::displayLabel()` when available, otherwise falls back to `resolve()`.
- `preload(array $labels): void`, `preloadUsers(iterable $users): void`, `preloadAgentTokens(iterable $tokens): void`, and `clear(): void` — batch-warm or reset the cache to avoid N+1 lookups on listing pages.

#### Entity Public URLs & Workflow Display Helpers (`EntityUrlResolver`, `WorkflowState`)

- **`EntityUrlProviderInterface` & `EntityUrlResolver`**: Implement `PhrameCms\Entity\Contract\EntityUrlProviderInterface` and tag it with `EntityUrlProviderInterface::SERVICE_TAG` (`'phrame.entity_url_provider'`). `EntityModule` registers `PhrameCms\Entity\Url\EntityUrlResolver` as a singleton that evaluates tagged providers in descending priority order (FIFO ties) via `resolve($entityType, $bundle, $id, $fields, $state)` or `resolveForRecord(EntityRecord $record)` and returns the first non-null, non-empty trimmed URL. Always pass resolved URLs through `SafeUrlValidator::sanitizeUrl()` before rendering them in HTML links.
- **`WorkflowState::label()` & `WorkflowState::transitionVerb()`**: Built-in display labels and action verbs live directly on `PhrameCms\Entity\Workflow\WorkflowState` so public themes and custom modules do not duplicate workflow copy:
  - `WorkflowState::Draft` → `label()` = `'Draft'`, `transitionVerb()` = `'Move to Draft'`
  - `WorkflowState::InReview` → `label()` = `'In Review'`, `transitionVerb()` = `'Submit for Review'`
  - `WorkflowState::Published` → `label()` = `'Published'`, `transitionVerb()` = `'Publish'`
  - `WorkflowState::Archived` → `label()` = `'Archived'`, `transitionVerb()` = `'Archive'`

---

## 5. Public Site Theming, Interactive Forms & Admin UI Extensibility

### Public Site Theming (`phramecms/theme`)

`ThemeModule` (`phrame.theme`) provides a standalone, Twig-backed rendering and theming layer for public websites with **zero dependency on `phramecms/admin`**:

- **Public Site Themes (`SiteThemeInterface`, tag `phrame.site_theme`)**: Implement `PhrameCms\Theme\Contract\SiteThemeInterface` to package a selectable public site theme. Active theme selection and site title are persisted in `site.settings` (`theme`, `site_name`), validated by `SiteSettingsSchemaProvider`, and resolved by `SiteSettingsResolver`. When `AdminModule` is installed alongside one or more registered `SiteThemeInterface` services, `/admin/appearance` automatically surfaces a **Public Site Theme** switcher (`POST /admin/appearance/site`).
- **Site Template Namespaces (`SiteTemplateNamespaceProviderInterface`, tag `phrame.site_template_namespace`)**: Register `@namespace/...` Twig template namespaces for public routes and partials. Project overrides under `<siteOverridePath>/modules/<namespace>/` (for example, `templates/site/modules/acme/`) take precedence over module templates.
- **Site Static Assets (`SiteAssetProviderInterface`, tag `phrame.site_asset_provider`)**: Expose explicit allowlisted CSS/JS assets under `/theme/assets/ext/{namespace}/{file}` served by `StaticAssetResponder` (`Cache-Control: public, max-age=3600`, `X-Content-Type-Options: nosniff`, `realpath()` directory confinement) with optional `pathPrefixes()` enqueueing into `theme.stylesheets` / `theme.scripts`.
- **Headless Zero-Route Guarantee**: `ThemeRouteProvider` mounts `/theme/assets/{file}` and `/theme/assets/ext/{namespace}/{file}` **only** when at least one `SiteThemeInterface` or `SiteAssetProviderInterface` is registered. Headless JSON:API / MCP deployments expose zero `/theme/assets/*` endpoints.
- **HTML Rendering (`HtmlResponderInterface`)**: Inject `PhrameCms\Theme\Contract\HtmlResponderInterface` (`html()`, `notFound()`, `redirect()`) in public site controllers to render templates with active theme context (`theme.id`, `theme.label`, `theme.site_name`, `theme.stylesheets`, `theme.scripts`, `theme.variables`) and safe same-origin redirect validation.
- **Scoped Template Filters (`TemplateFilterProviderInterface`, tag `phrame.template_filter_provider`)**: Register pure PHP Twig filters via `TemplateFilterDefinition(name: '...', callable: ..., isSafeHtml: false, scopes: ['site'])`. Pass `scopes: []` to apply to both `'site'` and `'admin'`, or restrict explicitly to `['site']` or `['admin']`.

See the [Standalone Public Site Theme Cookbook](../cookbook/standalone-public-site-theme.md) for a complete end-to-end example.

### Shared Interactive Form Engine (`phramecms/form`)

`FormModule` (`phrame.form`) provides a schema-driven form engine shared by both public site forms and `/admin/content`:

- **Standalone & Entity-Backed Forms (`FormDefinition` & `FormProcessor`)**: Construct a `FormDefinition` from explicit `FormFieldDescriptor` instances (or `FormDefinition::fromSchema()`), render `GET` views with `FormProcessor::createView()`, process `POST` submissions with `FormProcessor::process()` (running type coercion, JSON Schema validation, and optional custom validation), and render HTML using `{% include '@form/form.html.twig' with { form: form } only %}` or `{% include '@form/fields.html.twig' with { fields: form.fields } only %}`.
- **Opt-In Public Form Progressive Enhancement**: `FormModule` registers `@form` (`FormSiteTemplateNamespaceProvider`) and safe form Twig filters automatically, but defaults to `exposeSiteAssets: false` so headless deployments remain zero-route. Pass `new FormModule(exposeSiteAssets: true, siteAssetPathPrefixes: ['/contact'])` to serve `/theme/assets/ext/form/form.js` (repeater controls and auto-slug) on public form routes.
- **Shared Custom Form Widgets (`FieldFormWidgetInterface`, tag `phrame.field_widget`)**:
  - Implement `PhrameCms\Form\Contract\FieldFormWidgetInterface` (tag `phrame.field_widget`) to customize HTML form rendering, value formatting, and `POST` submission coercion for any built-in or custom field type across both public forms and `/admin/content`.
  - `SchemaFormMapper` and `FormViewBuilder` resolve `phrame.field_widget` services in descending tag priority order; the first matching widget handles that field type.
  - Implement the optional `PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface` (`supportsContext(FieldWidgetContext $context): bool`) to restrict a widget by `$context->scope` (`'admin'` vs `'site'`), `$context->textFormat`, cardinality, or field metadata. For example, `AdminModule` registers `AdminMarkdownFieldWidget` and `AdminJsonFieldWidget` at priority `-100` scoped strictly to `$context->scope === FormModule::ADMIN_SCOPE` (`'admin'`), so public site forms never inherit Admin-only editors and custom widgets at priority `>= 0` override them cleanly.
  - `inputType(?FieldStorageDefinition $storage = null, ?FieldInstanceDefinition $instance = null): string` accepts nullable entity schema definitions (both are `null` in standalone non-entity forms) and must return one of `FormFieldDescriptor::INPUT_TYPES` (`text`, `textarea`, `number`, `checkbox`, `datetime-local`, `json`, `color`, `date`, `time`, `email`, `url`, `tel`, `range`, `search`, `password`, `hidden`).
  - Returning a template name from `template()` (for example, `@acme/widgets/money.html.twig`) causes `@form/fields.html.twig` and Admin `partials/form_fields.html.twig` to render `{% include field.widget_template with { field: field } only %}`. Always use `{{ field.input_id }}` and `{{ field.input_name }}` inside custom widget templates so the same partial works in both `fields[...]` Admin forms and unprefixed public forms.
  - `coerce()` returns `FieldCoercionResult::value($v)`, `FieldCoercionResult::empty()`, `FieldCoercionResult::delegate()` (for presentation-only widgets that want `SchemaFormMapper`'s built-in coercion), or `FieldCoercionResult::errors([new ValidationError(...)])` (surfacing inline per-field errors with HTTP `422`).
  - `formatForForm()` returns `?string` — return `null` to fall back to `FormViewBuilder`'s built-in formatting.

See the [CSRF-Protected Public Web Form Cookbook](../cookbook/csrf-protected-public-web-form.md) and [Custom Field Type and Widget Cookbook](../cookbook/custom-field-type-and-widget.md).

### Admin UI Extensibility (`phramecms/admin`)

#### Sidebar Navigation (`AdminMenuProviderInterface`)

- Implement `PhrameCms\Admin\Contract\AdminMenuProviderInterface` (tag `phrame.admin_menu`) and return `list<AdminMenuItem>`.
- `AdminMenuBuilder` collects all tagged menu providers, groups items by `$item->group`, sorts by `$item->weight`, and automatically hides any item whose `$item->requiredPermission` is denied for the active actor via `PolicyEnforcerInterface`.

#### Admin Template Namespaces & Override Precedence (`AdminTemplateNamespaceProviderInterface`)

- Implement `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface` (tag `phrame.admin_template_namespace`) returning `array<string, string>` mapping namespace names (matching `/\A[a-z][a-z0-9_]*\z/`, excluding reserved `admin_base`) to template directories.
- `AdminModule` instantiates its own isolated `PhrameCms\Theme\Bridge\TwigTemplateRenderer` under `AdminModule::RENDERER_SERVICE` (`'phrame.admin.template_renderer'`, scope `'admin'`), registering built-in Admin templates under `@admin_base` and resolving default templates in precedence order:
  1. Project overrides (`templates/admin/`, or `PHRAME_ADMIN_TEMPLATES_DIR`)
  2. Active Admin theme paths (`AdminThemeInterface::templatePaths()`)
  3. Built-in `phramecms/admin` templates (`@admin_base`)
- For every custom Admin module namespace (for example, `@acme`), `TwigTemplateRenderer` automatically checks `<projectOverridePath>/modules/<namespace>/` (for example, `templates/admin/modules/acme/`) **ahead of** the module's own template directory. Site owners can override any individual module template without touching `vendor/`.
- Custom Admin pages should extend `layout.html.twig` (to inherit the active Admin theme) and render via `AdminResponder::renderPage($request, '@acme/page.html.twig', 'Page Title', $context)`, which automatically populates `page_title`, `current_path`, `csrf_token`, `actor`, `nav_groups`, and `theme`.

#### Custom Admin Themes, Assets & Dashboard Widgets

- **Admin Themes (`AdminThemeInterface`, tag `phrame.admin_theme`)**: Expose a selectable Admin UI theme at `/admin/appearance` or via `config/sync/admin.settings.json`.
- **Admin Static Assets (`AdminAssetProviderInterface`, tag `phrame.admin_asset_provider`)**: Serve allowlisted module CSS/JS under `/admin/assets/ext/{namespace}/{file}` and enqueue them under the Admin UI's strict `default-src 'self'` CSP.
- **Dashboard Widgets (`AdminDashboardWidgetInterface`, tag `phrame.admin_dashboard_widget`)**: Contribute permission-filtered KPI cards and/or Twig partial cards to `/admin`.

### Hexagonal Twig Boundaries & Surface Isolation

- Twig (`Twig\Environment`, `Twig\Loader\FilesystemLoader`) is strictly encapsulated inside `PhrameCms\Theme\Bridge\TwigTemplateRenderer` (Anti-Corruption Layer) and is **never** exposed in any public PhrameCMS contract or method signature. Neither `phramecms/admin` nor `phramecms/form` depends on `twig/twig`.
- `TwigTemplateRenderer` enforces `autoescape => 'html'` and `strict_variables => true`. Custom modules MUST depend only on `PhrameCms\Theme\Contract\TemplateRendererInterface` / `PhrameCms\Theme\Contract\HtmlResponderInterface` (for public site rendering) or `PhrameCms\Admin\Http\AdminResponder` (for Admin pages) and pass plain associative arrays into `.html.twig` templates.
- **Strict DI Surface Isolation**: Public site rendering (`TemplateRendererInterface::class` → `ThemeModule::SITE_RENDERER_SERVICE`, scope `'site'`) and Admin UI rendering (`AdminModule::RENDERER_SERVICE`, scope `'admin'`) are distinct container services backed by separate theme registries, asset registries, template namespaces, and override directories (`templates/site` vs `templates/admin`). Public site themes and overrides can never alter `/admin`.

---

## 6. Database Schemas & Packaging

### Portable, Idempotent Schemas (`SchemaInstallerInterface`)

- Implement `PhrameCms\Database\Contract\SchemaInstallerInterface` (tag `phrame.schema_installer`).
- Define tables through `ConnectionInterface::schema()->createTable($table, fn(TableBlueprint $t) => ...)` using `PhrameCms\Database\Schema\ColumnType` (`String`, `Text`, `Integer`, `BigInt`, `Float`, `Boolean`, `DateTime`, `Json`).
- Always guard `install()` with `if ($this->isInstalled()) { return; }` so `./bin/phrame site:install` and `./bin/phrame schema:install` remain strictly idempotent across SQLite, PostgreSQL, and MariaDB/MySQL.

### Module Discovery & Reusable Composer Packaging

`phramecms/skeleton` ships `App\ModuleDiscovery` wired into `App\AppBootstrap::boot()`, so custom modules work uniformly across `public/index.php`, `bin/phrame`, and `bin/phrame-mcp` with zero entrypoint edits:

1. **Project-local modules (`modules/<Feature>/` + `config/modules.php`)**:

`phramecms/skeleton`'s `composer.json` maps `"Modules\\": "modules/"` in PSR-4 autoloading (`"App\\": "src/"` is reserved for skeleton application wiring). Place site-specific modules under `modules/<Feature>/` (namespace `Modules\<Feature>\`, matching `config/modules.php.example`) — for example `modules/Catalog/CatalogModule.php` (`Modules\Catalog\CatalogModule`) — and register them in `config/modules.php`:

```php
<?php

declare(strict_types=1);

return [
    Modules\Catalog\CatalogModule::class,
    new Modules\Custom\CustomModule(apiKey: $_ENV['CUSTOM_KEY'] ?? ''),
];
```

2. **Reusable Composer packages (`composer.json`)**:

```json
{
  "name": "acme/phramecms-catalog",
  "type": "library",
  "require": {
    "php": "^8.5",
    "phramecms/core": "^0.2"
  },
  "autoload": {
    "psr-4": { "Acme\\Catalog\\": "src/" }
  },
  "extra": {
    "phramecms": {
      "modules": [
        "Acme\\Catalog\\CatalogModule"
      ]
    }
  }
}
```

- `App\ModuleDiscovery` scans `vendor/composer/installed.json` (sorted deterministically by package name) unless `PHRAME_DISCOVER_COMPOSER_MODULES=0`.
- Auto-instantiated module classes declared as class-strings (in `config/modules.php` or `extra.phramecms.modules`) must have zero required constructor arguments; modules requiring constructor arguments should be instantiated directly in `config/modules.php`.
- Deduplication precedence when the same module class appears in multiple sources: **built-in modules > `$extraModules` > `config/modules.php` > Composer `extra.phramecms.modules`**.
- Two different classes declaring the same `ModuleInterface::name()` fail fast with an actionable `RuntimeException`.

---

## 7. Testing Custom Modules

Custom modules MUST be tested **completely in-process** with zero external database servers, using `PhrameCms\Database\Driver\InMemoryConnection` (`memory://`) or a temporary SQLite file inside `sys_get_temp_dir()`.

```php
<?php

declare(strict_types=1);

namespace Acme\Catalog\Tests;

use Acme\Catalog\CatalogModule;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Mcp\Contract\McpServerInterface;
use PhrameCms\Mcp\McpModule;
use PhrameCms\Mcp\Protocol\JsonRpcRequest;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;

final class CatalogModuleTest extends TestCase
{
    public function testCustomModuleEndToEndInMemory(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new RoutingModule(),
            new UserModule(),
            new McpModule(),
            new CatalogModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        self::assertInstanceOf(TaggedContainerInterface::class, $container);

        // 1. Install all registered schemas (official + custom)
        $container->getTyped(SchemaInstallRunner::class, SchemaInstallRunner::class)->installAll();

        // 2. Exercise OperationBus (dry-run + live) with a scoped Agent actor
        $bus = $container->getTyped(OperationBus::class, OperationBus::class);
        $actor = new AuthenticatedActor(
            id: 'agt_test_runner',
            type: ActorType::Agent,
            scopes: ['acme.notes.write', 'acme.read'],
        );
        $result = $bus->execute(new OperationRequest(
            operation: 'acme.note.create',
            input: ['slug' => 'hello', 'body' => 'world'],
            context: new ExecutionContext(actor: $actor, correlationId: 'test-1', dryRun: true),
        ));
        self::assertTrue($result->dryRun);

        // 3. Exercise HttpKernel (public or authenticated routes)
        $http = $container->getTyped(HttpKernel::class, HttpKernel::class);
        $response = $http->handle(new ServerRequest('GET', '/acme/health'));
        self::assertSame(200, $response->getStatusCode());

        // 4. Exercise McpServer (tools/call & resources/read)
        $mcp = $container->getTyped(McpServerInterface::class, McpServerInterface::class);
        $rpc = $mcp->handle(
            new JsonRpcRequest(jsonrpc: '2.0', id: 1, method: 'resources/list', params: []),
            $actor,
        );
        self::assertNotNull($rpc);
    }
}
```

Inside a `phramecms/skeleton` project, you can boot the complete 13-module stack (including `LoggingModule`, `config/modules.php` discovery, `ThemeModule`, `FormModule`, `AdminModule`, `EntityModule`, `ProposalModule`, and `CliApplication`) directly via:

```php
$kernel = App\AppBootstrap::boot(new App\AppConfig(
    projectRoot: $tempDir,
    dsn: 'memory://',
    configSyncDir: $tempDir . '/config/sync',
    debug: false,
    discoverComposerModules: false,
));
```
