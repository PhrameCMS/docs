---
title: "Service Tags Reference"
slug: service-tags
package: phramecms/cms
category: service-tags
weight: 10
summary: "Complete reference of all 23 official PhrameCMS DI container service tags, constants, interfaces, priority behavior, and registration snippets."
---

# Service Tags Reference

PhrameCMS modules extend the core runtime and official packages through **23 official DI container service tags**. Each tag is discovered automatically by its owning module when the container builds or boots.

## Priority & Resolution Semantics

All tags are managed by `PhrameCms\Core\Container\ContainerBuilder`:

- Register a tagged service with `$builder->autowire(MyService::class, [SomeInterface::SERVICE_TAG])`, `$builder->singleton(...)`, or `$builder->factory(...)` (default priority `0`).
- Assign an explicit priority with `$builder->tag(MyService::class, SomeInterface::SERVICE_TAG, priority: 100)`.
- `ContainerBuilder::build()` sorts every tag's service IDs in **descending priority order** (higher integer runs/resolves first), breaking ties strictly in **FIFO registration order**.
- Consumers resolve tagged services via `TaggedContainerInterface::tagged($tag)` or type-safe `TaggedContainerInterface::taggedAs($tag, $interface)`. Registering a service under a tag whose interface it does not implement throws a module or container exception during resolution.

---

## Summary Table (All 23 Official Service Tags)

| # | Tag String | Constant FQCN | Interface FQCN | Owning Package | Priority Behavior |
| :-: | :--- | :--- | :--- | :--- | :--- |
| 1 | `phrame.operation` | `PhrameCms\Core\Operation\OperationRegistry::OPERATION_TAG` | `PhrameCms\Core\Contract\OperationInterface` | `phramecms/core` | Registration order in `OperationRegistry`; duplicate operation names fail. |
| 2 | `phrame.event_subscriber` | `PhrameCms\Core\Contract\EventSubscriberInterface::SERVICE_TAG` | `PhrameCms\Core\Contract\EventSubscriberInterface` | `phramecms/core` | Per-listener priority is controlled by `EventSubscription::$priority` (descending, FIFO ties); tag priority only orders subscriber registration. |
| 3 | `phrame.schema_installer` | `PhrameCms\Database\Contract\SchemaInstallerInterface::SERVICE_TAG` | `PhrameCms\Database\Contract\SchemaInstallerInterface` | `phramecms/database` | Higher priority installs first (`UserSchemaInstaller` uses priority `100`). |
| 4 | `phrame.field_type` | `PhrameCms\Entity\Contract\FieldTypeInterface::SERVICE_TAG` | `PhrameCms\Entity\Contract\FieldTypeInterface` | `phramecms/entity` | Registered in descending tag priority order into `FieldTypeRegistry`. |
| 5 | `phrame.entity_url_provider` | `PhrameCms\Entity\Contract\EntityUrlProviderInterface::SERVICE_TAG` | `PhrameCms\Entity\Contract\EntityUrlProviderInterface` | `phramecms/entity` | **First-match wins**: `EntityUrlResolver` iterates providers in descending tag priority order (FIFO ties) and returns the first non-null, non-empty trimmed URL. |
| 6 | `phrame.route_provider` | `PhrameCms\Routing\Contract\RouteProviderInterface::SERVICE_TAG` | `PhrameCms\Routing\Contract\RouteProviderInterface` | `phramecms/routing` | Higher priority providers add routes to `RouteCollection` first. |
| 7 | `phrame.http_middleware` | `PhrameCms\Routing\HttpKernel::MIDDLEWARE_TAG` | `Psr\Http\Server\MiddlewareInterface` | `phramecms/routing` | Higher priority executes outermost/earliest in the PSR-15 pipeline (`AdminSecurityHeadersMiddleware` = `200`, `CorsMiddleware` = `200`, `BearerAuthMiddleware` = `100`). |
| 8 | `phrame.not_found_handler` | `PhrameCms\Routing\Contract\NotFoundHandlerInterface::SERVICE_TAG` | `PhrameCms\Routing\Contract\NotFoundHandlerInterface` | `phramecms/routing` | **First-match wins**: `HttpKernel` invokes handlers in descending tag priority order (FIFO ties) on unmatched routes (`RouteNotFoundException`); the first non-`null` response wins and runs through global middlewares, while `null` falls through to `ProblemDetailsResponder`. |
| 9 | `phrame.config_schema` | `PhrameCms\Config\Contract\ConfigSchemaProviderInterface::SERVICE_TAG` | `PhrameCms\Config\Contract\ConfigSchemaProviderInterface` | `phramecms/config` | Registered in descending tag priority order; matched by `prefix()`. |
| 10 | `phrame.cli_command` | `PhrameCms\Cli\CliApplication::COMMAND_TAG` | `PhrameCms\Cli\Contract\CommandInterface` | `phramecms/cli` | Registered into `CliApplication` in descending tag priority order. |
| 11 | `phrame.mcp_resource_provider` | `PhrameCms\Mcp\Contract\McpResourceProviderInterface::SERVICE_TAG` | `PhrameCms\Mcp\Contract\McpResourceProviderInterface` | `phramecms/mcp` | Higher priority providers list resources first and win first-match in `resources/read` (`supports($uri)`). |
| 12 | `phrame.site_theme` | `PhrameCms\Theme\Contract\SiteThemeInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteThemeInterface` | `phramecms/theme` | Registered by unique `ThemeInterface::id()` into `ThemeModule::SITE_THEME_REGISTRY_SERVICE` (`ThemeRegistry`). |
| 13 | `phrame.site_template_namespace` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface` | `phramecms/theme` | Higher priority providers register public site Twig namespaces first in `ThemeModule::SITE_RENDERER_SERVICE`. |
| 14 | `phrame.site_asset_provider` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\SiteAssetProviderInterface` | `phramecms/theme` | Registered by unique `AssetProviderInterface::namespace()` into `ThemeModule::SITE_ASSET_REGISTRY_SERVICE`; stylesheets/scripts enqueue in priority order. |
| 15 | `phrame.template_filter_provider` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface::SERVICE_TAG` | `PhrameCms\Theme\Contract\TemplateFilterProviderInterface` | `phramecms/theme` | Registered in descending tag priority order on matching renderer scopes (`'site'` and/or `'admin'`); duplicate filter names within a scope fail. |
| 16 | `phrame.field_widget` | `PhrameCms\Form\Contract\FieldFormWidgetInterface::SERVICE_TAG` | `PhrameCms\Form\Contract\FieldFormWidgetInterface` | `phramecms/form` | **First-match wins**: higher priority widgets take precedence when `supportsContext($context)` (for `ContextAwareFieldFormWidgetInterface`) or `supports($fieldType)` returns `true`. |
| 17 | `phrame.admin_menu` | `PhrameCms\Admin\Contract\AdminMenuProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminMenuProviderInterface` | `phramecms/admin` | Items are collected across all providers and sorted by `AdminMenuItem::$weight` within each group. |
| 18 | `phrame.admin_theme` | `PhrameCms\Admin\Contract\AdminThemeInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminThemeInterface` | `phramecms/admin` | Registered by unique `ThemeInterface::id()` into `AdminModule::THEME_REGISTRY_SERVICE` (`ThemeRegistry`). |
| 19 | `phrame.admin_template_namespace` | `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface` | `phramecms/admin` | Higher priority providers register Admin Twig namespaces first in `AdminModule::RENDERER_SERVICE`. |
| 20 | `phrame.admin_asset_provider` | `PhrameCms\Admin\Contract\AdminAssetProviderInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminAssetProviderInterface` | `phramecms/admin` | Registered by unique `AssetProviderInterface::namespace()` into `AdminModule::ASSET_REGISTRY_SERVICE` (`/admin/assets/ext/{namespace}/{file}`). |
| 21 | `phrame.admin_dashboard_widget` | `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface::SERVICE_TAG` | `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface` | `phramecms/admin` | Collected across all providers and sorted by `AdminDashboardWidgetInterface::weight()` (ascending), filtered by `requiredPermission()`. |
| 22 | `phrame.log_handler` | `PhrameCms\Logging\Contract\LogHandlerProviderInterface::SERVICE_TAG` | `PhrameCms\Logging\Contract\LogHandlerProviderInterface` | `phramecms/logging` | Appended in descending tag priority order after built-in sinks; each custom handler is automatically wrapped in `FaultTolerantHandler`. |
| 23 | `phrame.log_processor` | `PhrameCms\Logging\Contract\LogProcessorProviderInterface::SERVICE_TAG` | `PhrameCms\Logging\Contract\LogProcessorProviderInterface` | `phramecms/logging` | Executed in descending tag priority order after `PsrLogMessageProcessor` and strictly **before** the mandatory final-stage `SecretRedactionProcessor`; each processor is wrapped in `FaultTolerantProcessor`. |

---

## Tag-by-Tag Registration Reference

### 1. `phrame.operation`

- **Constant**: `PhrameCms\Core\Operation\OperationRegistry::OPERATION_TAG`
- **Interface**: `PhrameCms\Core\Contract\OperationInterface`
- **Package**: `phramecms/core`
- **Purpose**: Exposes a self-describing operation through `OperationBus` (RBAC, JSON Schema validation, audit logging, idempotency, dry-run diff previews), automatically surfaced in CLI (`op:list`, `op:describe`, `op:run`), MCP (`tools/list`, `tools/call`), and Change Proposals (`proposal.create` → `proposal.approve` when `mutatesState: true` and `supportsDryRun: true`).

```php
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationResult;

final readonly class NoteCreateOperation implements OperationInterface
{
    public function metadata(): OperationMetadata
    {
        return new OperationMetadata(
            name: 'acme.note.create',
            description: 'Create a note with dry-run preview support.',
            inputSchema: [
                'type' => 'object',
                'required' => ['slug', 'body'],
                'properties' => [
                    'slug' => ['type' => 'string', 'pattern' => '^[a-z0-9-]+$'],
                    'body' => ['type' => 'string', 'minLength' => 1],
                ],
                'additionalProperties' => false,
            ],
            outputSchema: [
                'type' => 'object',
                'required' => ['created'],
                'properties' => ['created' => ['type' => 'boolean']],
            ],
            requiredPermissions: ['acme.notes.write'],
            mutatesState: true,
            supportsDryRun: true,
        );
    }

    public function execute(array $input, ExecutionContext $context): OperationResult
    {
        if (!$context->dryRun) {
            // Persist state here.
        }

        return new OperationResult(
            data: ['created' => !$context->dryRun],
            dryRun: $context->dryRun,
            diff: ['before' => null, 'after' => $input],
            target: (string) $input['slug'],
            beforeHash: null,
            afterHash: hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)),
        );
    }
}

// ModuleInterface::register():
$builder->autowire(NoteCreateOperation::class, [OperationRegistry::OPERATION_TAG]);
```

### 2. `phrame.event_subscriber`

- **Constant**: `PhrameCms\Core\Contract\EventSubscriberInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Core\Contract\EventSubscriberInterface`
- **Package**: `phramecms/core`
- **Purpose**: Registers prioritized PSR-14 listeners automatically with `PhrameCms\Core\Event\ListenerProvider`.

```php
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

// ModuleInterface::register():
$builder->autowire(CatalogSubscriber::class, [EventSubscriberInterface::SERVICE_TAG]);
```

### 3. `phrame.schema_installer`

- **Constant**: `PhrameCms\Database\Contract\SchemaInstallerInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Database\Contract\SchemaInstallerInterface`
- **Package**: `phramecms/database`
- **Purpose**: Discovered by `SchemaInstallRunner::installAll()` during `./bin/phrame site:install` and `./bin/phrame schema:install`. Use explicit tag priority if your table has foreign-key or ordering dependencies on another installer (`UserSchemaInstaller` uses priority `100`).

```php
use PhrameCms\Database\Contract\ConnectionInterface;
use PhrameCms\Database\Contract\SchemaInstallerInterface;
use PhrameCms\Database\Schema\ColumnType;
use PhrameCms\Database\Schema\TableBlueprint;

final readonly class NoteSchemaInstaller implements SchemaInstallerInterface
{
    public function __construct(private ConnectionInterface $connection) {}

    public function name(): string { return 'acme.notes'; }

    /** @return list<string> */
    public function tables(): array { return ['acme_notes']; }

    public function isInstalled(): bool
    {
        return $this->connection->schema()->hasTable('acme_notes');
    }

    public function install(): void
    {
        if ($this->isInstalled()) {
            return;
        }

        $this->connection->schema()->createTable('acme_notes', static function (TableBlueprint $t): void {
            $t->column('slug', ColumnType::String, length: 128);
            $t->column('body', ColumnType::Text);
            $t->primaryKey('slug');
        });
    }
}

// ModuleInterface::register():
$builder->autowire(NoteSchemaInstaller::class, [SchemaInstallerInterface::SERVICE_TAG]);
```

### 4. `phrame.field_type`

- **Constant**: `PhrameCms\Entity\Contract\FieldTypeInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Entity\Contract\FieldTypeInterface`
- **Package**: `phramecms/entity`
- **Purpose**: Registers a custom field type usable in `field_storage.create` and compiled into Bundle JSON Schemas.

```php
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class MoneyFieldType implements FieldTypeInterface
{
    public function type(): string { return 'money'; }

    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        return [
            'type' => 'object',
            'required' => ['amount_cents', 'currency'],
            'properties' => [
                'amount_cents' => ['type' => 'integer', 'minimum' => 0],
                'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validate(mixed $value, FieldStorageDefinition $storage, FieldInstanceDefinition $instance): ValidationResult
    {
        if (!is_array($value) || !is_int($value['amount_cents'] ?? null) || !is_string($value['currency'] ?? null)) {
            return ValidationResult::invalid([new ValidationError('', 'Invalid money object.', 'type')]);
        }

        return ValidationResult::valid();
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): mixed { return $value; }
    public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed { return $value; }
}

// ModuleInterface::register():
$builder->autowire(MoneyFieldType::class, [FieldTypeInterface::SERVICE_TAG]);
```

### 5. `phrame.entity_url_provider`

- **Constant**: `PhrameCms\Entity\Contract\EntityUrlProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Entity\Contract\EntityUrlProviderInterface`
- **Package**: `phramecms/entity`
- **Purpose**: Resolves canonical public URLs for entities without depending on `phramecms/admin`. `EntityModule` collects all tagged providers in descending priority order into `PhrameCms\Entity\Url\EntityUrlResolver` (`resolve()` / `resolveForRecord()`), returning the first non-null, non-empty trimmed URL. Used by public frontends, sitemaps, and Admin UI "View on site" links (which sanitize resolved URLs via `PhrameCms\Routing\Http\SafeUrlValidator::sanitizeUrl()`).

```php
use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class ArticleUrlProvider implements EntityUrlProviderInterface
{
    public function resolveUrl(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        string $state,
    ): ?string {
        if ($entityType !== 'content' || $bundle !== 'article' || $state !== WorkflowState::Published->value) {
            return null;
        }

        $slug = is_string($fields['slug'] ?? null) ? trim($fields['slug']) : '';

        return $slug !== '' ? '/articles/' . rawurlencode($slug) : null;
    }
}

// ModuleInterface::register():
$builder->autowire(ArticleUrlProvider::class, [EntityUrlProviderInterface::SERVICE_TAG]);
```

### 6. `phrame.route_provider`

- **Constant**: `PhrameCms\Routing\Contract\RouteProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Routing\Contract\RouteProviderInterface`
- **Package**: `phramecms/routing`
- **Purpose**: Adds HTTP routes to `HttpKernel`'s `RouteCollection`. Use `PhrameCms\Admin\Routing\AdminRoute` for Admin session routes or `PhrameCms\Routing\SessionRoute` for custom non-admin session-authenticated routes.

```php
use PhrameCms\Admin\Routing\AdminRoute;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\SessionRoute;
use PhrameCms\User\Http\SessionAuthMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class AcmeRouteProvider implements RouteProviderInterface
{
    public function __construct(private AcmeController $controller) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'acme.health',
            methods: ['GET'],
            path: '/acme/health',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->health($r),
            meta: ['public' => true],
        ));

        $routes->add(SessionRoute::get(
            name: 'acme.account',
            path: '/account',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->account($r),
            sessionAuthMiddlewareId: SessionAuthMiddleware::class,
        ));

        $routes->add(AdminRoute::get(
            name: 'acme.admin',
            path: '/admin/acme',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->adminPage($r),
        ));
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeRouteProvider::class, [RouteProviderInterface::SERVICE_TAG]);
```

### 7. `phrame.http_middleware`

- **Constant**: `PhrameCms\Routing\HttpKernel::MIDDLEWARE_TAG`
- **Interface**: `Psr\Http\Server\MiddlewareInterface`
- **Package**: `phramecms/routing`
- **Purpose**: Adds global PSR-15 middleware to `HttpKernel`. Use `$builder->tag(..., priority: ...)` to position middleware relative to built-in middleware (`AdminSecurityHeadersMiddleware` at `200`, `CorsMiddleware` at `200`, `BearerAuthMiddleware` at `100`) or register opt-in `PhrameCms\Routing\Middleware\SecurityHeadersMiddleware` instances for public site prefixes (passing `excludePrefixes: ['/api', '/mcp', '/admin']` when mounted at `'/'`).

```php
use PhrameCms\Routing\HttpKernel;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class CorrelationHeaderMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        $id = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);

        return is_string($id) ? $response->withHeader('X-Correlation-Id', $id) : $response;
    }
}

// ModuleInterface::register():
$builder->autowire(CorrelationHeaderMiddleware::class);
$builder->tag(CorrelationHeaderMiddleware::class, HttpKernel::MIDDLEWARE_TAG, priority: 150);
```

### 8. `phrame.not_found_handler`

- **Constant**: `PhrameCms\Routing\Contract\NotFoundHandlerInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Routing\Contract\NotFoundHandlerInterface`
- **Package**: `phramecms/routing`
- **Purpose**: Opt-in handler invoked by `HttpKernel` when `Router::match()` throws `RouteNotFoundException` (unmatched routes only; `405` and `500` responses bypass it). `RoutingModule` collects tagged handlers in descending priority order (FIFO ties); the first handler returning a non-`null` `ResponseInterface` wins and is executed through global middlewares on a synthetic public route (`phrame.not_found`, `meta: ['public' => true]`) so security headers and `X-Correlation-Id` apply. Returning `null` falls through to the next handler and ultimately to RFC 9457 `ProblemDetailsResponder` (recommended for `/api`, `/mcp`, `/admin`, and non-`GET`/`HEAD` requests).

```php
use PhrameCms\Routing\Contract\NotFoundHandlerInterface;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class SiteNotFoundHandler implements NotFoundHandlerInterface
{
    /** @var list<string> */
    private const array EXCLUDED_PREFIXES = ['/api', '/mcp', '/admin'];

    public function __construct(private HtmlResponderInterface $responder) {}

    public function handleNotFound(
        ServerRequestInterface $request,
        RouteNotFoundException $exception,
    ): ?ResponseInterface {
        $method = $exception->method() ?? strtoupper(trim($request->getMethod()));
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return null;
        }

        $trimmed = trim($exception->path() ?? $request->getUri()->getPath(), '/');
        $path = $trimmed === '' ? '/' : '/' . $trimmed;

        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return null;
            }
        }

        return $this->responder->notFound(
            template: '404.html.twig',
            context: ['page_title' => 'Not Found', 'requested_path' => $path],
            currentPath: $path,
        );
    }
}

// ModuleInterface::register():
$builder->autowire(SiteNotFoundHandler::class, [NotFoundHandlerInterface::SERVICE_TAG]);
```

### 9. `phrame.config_schema`

- **Constant**: `PhrameCms\Config\Contract\ConfigSchemaProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Config\Contract\ConfigSchemaProviderInterface`
- **Package**: `phramecms/config`
- **Purpose**: Enforces JSON Schema (draft 2020-12) validation for all config objects whose names start with `prefix()`. Also automatically surfaced in the `phrame://schema/config` MCP resource.

```php
use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;

final readonly class AcmeConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public function prefix(): string { return 'acme.'; }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['enabled'],
            'properties' => ['enabled' => ['type' => 'boolean']],
            'additionalProperties' => false,
        ];
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeConfigSchemaProvider::class, [ConfigSchemaProviderInterface::SERVICE_TAG]);
```

### 10. `phrame.cli_command`

- **Constant**: `PhrameCms\Cli\CliApplication::COMMAND_TAG`
- **Interface**: `PhrameCms\Cli\Contract\CommandInterface`
- **Package**: `phramecms/cli`
- **Purpose**: Registers a first-class CLI command runnable via `./bin/phrame <name>`, automatically supporting `--json` via `SymfonyCommandAdapter`.

```php
use PhrameCms\Cli\CliApplication;
use PhrameCms\Cli\Contract\CommandInterface;
use PhrameCms\Cli\ExitCode;
use PhrameCms\Cli\Input\CliInput;
use PhrameCms\Cli\Output\CliOutputInterface;

final readonly class AcmeStatusCommand implements CommandInterface
{
    public function name(): string { return 'acme:status'; }
    public function description(): string { return 'Print Acme module status'; }
    public function arguments(): array { return []; }
    public function options(): array { return []; }

    public function execute(CliInput $input, CliOutputInterface $output): ExitCode
    {
        $output->isJsonMode() ? $output->json(['ok' => true]) : $output->writeln('Acme OK');

        return ExitCode::Ok;
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeStatusCommand::class, [CliApplication::COMMAND_TAG]);
```

### 11. `phrame.mcp_resource_provider`

- **Constant**: `PhrameCms\Mcp\Contract\McpResourceProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Mcp\Contract\McpResourceProviderInterface`
- **Package**: `phramecms/mcp`
- **Purpose**: Exposes read-only `phrame://...` resources to AI agents via MCP `resources/list` and `resources/read`. In `resources/read`, `McpServer` dispatches to the first provider (in descending tag priority order) where `supports($uri)` returns `true`.

```php
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Mcp\Contract\McpResourceProviderInterface;
use PhrameCms\Mcp\Exception\ResourceNotFoundException;
use PhrameCms\Mcp\Protocol\ResourceContent;
use PhrameCms\Mcp\Protocol\ResourceDefinition;

final readonly class AcmeResourceProvider implements McpResourceProviderInterface
{
    public const string URI = 'phrame://acme/status';

    public function __construct(private PolicyEnforcerInterface $policy) {}

    public function listResources(ActorInterface $actor): array
    {
        try {
            $this->policy->assertAllowed($actor, 'mcp.resource.read', ['acme.read']);
        } catch (AuthorizationException) {
            return [];
        }

        return [new ResourceDefinition(self::URI, 'Acme Status', 'Current module status', 'application/json')];
    }

    public function supports(string $uri): bool { return $uri === self::URI; }

    public function read(string $uri, ActorInterface $actor): ResourceContent
    {
        if (!$this->supports($uri)) {
            throw ResourceNotFoundException::forUri($uri);
        }

        $this->policy->assertAllowed($actor, 'mcp.resource.read', ['acme.read']);

        return new ResourceContent(self::URI, 'application/json', '{"status":"ok"}');
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeResourceProvider::class, [McpResourceProviderInterface::SERVICE_TAG]);
```

### 12. `phrame.site_theme`

- **Constant**: `PhrameCms\Theme\Contract\SiteThemeInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Theme\Contract\SiteThemeInterface` (extends `PhrameCms\Theme\Contract\ThemeInterface`)
- **Package**: `phramecms/theme`
- **Purpose**: Registers a standalone public site theme selectable via `site.settings` (`theme`, `site_name`) or `/admin/appearance` (when `AdminModule` is installed). Registering at least one site theme also activates public `/theme/assets/{file}` asset serving.

```php
use PhrameCms\Theme\Contract\SiteThemeInterface;

final readonly class EditorialSiteTheme implements SiteThemeInterface
{
    public function id(): string { return 'editorial'; }
    public function label(): string { return 'Editorial'; }
    public function templatePaths(): array { return [__DIR__ . '/templates']; }
    public function assets(): array
    {
        return [
            'editorial.css' => ['path' => __DIR__ . '/assets/editorial.css', 'contentType' => 'text/css; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return ['/theme/assets/editorial.css']; }
    public function scripts(): array { return []; }
    public function variables(): array { return ['accent' => '#0f766e']; }
}

// ModuleInterface::register():
$builder->autowire(EditorialSiteTheme::class, [SiteThemeInterface::SERVICE_TAG]);
```

### 13. `phrame.site_template_namespace`

- **Constant**: `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface` (extends `PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface`)
- **Package**: `phramecms/theme`
- **Purpose**: Registers a module-scoped Twig namespace (matching `/\A[a-z][a-z0-9_]*\z/`) on the public site renderer (`ThemeModule::SITE_RENDERER_SERVICE`, scope `'site'`). Project overrides under `templates/site/modules/<namespace>/` (or `PHRAME_SITE_TEMPLATES_DIR`) take precedence over module templates.

```php
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;

final readonly class BlogTemplateNamespaceProvider implements SiteTemplateNamespaceProviderInterface
{
    /** @return array<string, string> */
    public function namespaces(): array
    {
        return ['acme_blog' => __DIR__ . '/templates'];
    }
}

// ModuleInterface::register():
$builder->autowire(BlogTemplateNamespaceProvider::class, [SiteTemplateNamespaceProviderInterface::SERVICE_TAG]);
```

### 14. `phrame.site_asset_provider`

- **Constant**: `PhrameCms\Theme\Contract\SiteAssetProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Theme\Contract\SiteAssetProviderInterface` (extends `PhrameCms\Theme\Contract\AssetProviderInterface`)
- **Package**: `phramecms/theme`
- **Purpose**: Exposes allowlisted module CSS/JS assets under `/theme/assets/ext/{namespace}/{file}` and optionally enqueues them in `HtmlResponderInterface` (`theme.stylesheets` / `theme.scripts`) for matching `pathPrefixes()`.

```php
use PhrameCms\Theme\Contract\SiteAssetProviderInterface;

final readonly class BlogSiteAssetProvider implements SiteAssetProviderInterface
{
    public function namespace(): string { return 'acme_blog'; }
    public function assets(): array
    {
        return [
            'blog.css' => ['path' => __DIR__ . '/assets/blog.css', 'contentType' => 'text/css; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return ['/theme/assets/ext/acme_blog/blog.css']; }
    public function scripts(): array { return []; }
    public function pathPrefixes(): array { return ['/blog']; }
}

// ModuleInterface::register():
$builder->autowire(BlogSiteAssetProvider::class, [SiteAssetProviderInterface::SERVICE_TAG]);
```

### 15. `phrame.template_filter_provider`

- **Constant**: `PhrameCms\Theme\Contract\TemplateFilterProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Theme\Contract\TemplateFilterProviderInterface`
- **Package**: `phramecms/theme`
- **Purpose**: Registers pure PHP Twig filters on `TwigTemplateRenderer` without importing `Twig\*` in custom modules. Pass `scopes: []` on `TemplateFilterDefinition` to register on all renderer scopes, or scope explicitly to `['site']` or `['admin']`.

```php
use PhrameCms\Theme\Contract\TemplateFilterDefinition;
use PhrameCms\Theme\Contract\TemplateFilterProviderInterface;

final readonly class AcmeFilterProvider implements TemplateFilterProviderInterface
{
    /** @return list<TemplateFilterDefinition> */
    public function filters(): array
    {
        return [
            new TemplateFilterDefinition(
                name: 'reading_minutes',
                callable: static fn(string $text): int => max(1, (int) ceil(str_word_count($text) / 200)),
                isSafeHtml: false,
                scopes: ['site'],
            ),
        ];
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeFilterProvider::class, [TemplateFilterProviderInterface::SERVICE_TAG]);
```

### 16. `phrame.field_widget`

- **Constant**: `PhrameCms\Form\Contract\FieldFormWidgetInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Form\Contract\FieldFormWidgetInterface` (optional companion `PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface`)
- **Package**: `phramecms/form`
- **Purpose**: Customizes HTML form rendering, value formatting, and `POST` submission coercion for any built-in or custom field type across both public site forms and `/admin/content`. Widgets are evaluated in descending tag priority order; the first matching widget wins. Implement `ContextAwareFieldFormWidgetInterface` to filter by `$context->scope` (`'site'` vs `'admin'`) or field metadata, and return `FieldCoercionResult::delegate()` for presentation-only widgets that defer coercion to `SchemaFormMapper`.

```php
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FormFieldDescriptor;

final readonly class MoneyFieldWidget implements FieldFormWidgetInterface
{
    public function supports(string $fieldType): bool { return $fieldType === 'money'; }

    public function inputType(
        ?FieldStorageDefinition $storage = null,
        ?FieldInstanceDefinition $instance = null,
    ): string {
        return 'text';
    }

    public function template(): ?string { return '@acme/widgets/money.html.twig'; }

    public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
    {
        if (!is_string($rawValue) || trim($rawValue) === '') {
            return FieldCoercionResult::empty();
        }
        if (preg_match('/\A(\d+)(?:\.(\d{2}))?\s+([A-Z]{3})\z/', trim($rawValue), $m) !== 1) {
            return FieldCoercionResult::errors([new ValidationError($path, 'Expected "19.99 USD".', 'format')]);
        }

        return FieldCoercionResult::value([
            'amount_cents' => ((int) $m[1] * 100) + ($m[2] !== '' ? (int) $m[2] : 0),
            'currency' => $m[3],
        ]);
    }

    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
    {
        return is_array($value) && is_int($value['amount_cents'] ?? null) && is_string($value['currency'] ?? null)
            ? sprintf('%d.%02d %s', intdiv($value['amount_cents'], 100), $value['amount_cents'] % 100, $value['currency'])
            : '';
    }
}

// ModuleInterface::register():
$builder->autowire(MoneyFieldWidget::class);
$builder->tag(MoneyFieldWidget::class, FieldFormWidgetInterface::SERVICE_TAG, priority: 10);
```

### 17. `phrame.admin_menu`

- **Constant**: `PhrameCms\Admin\Contract\AdminMenuProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Admin\Contract\AdminMenuProviderInterface`
- **Package**: `phramecms/admin`
- **Purpose**: Adds permission-filtered sidebar navigation entries to `/admin`. Ordering is governed by `AdminMenuItem::$weight` within each `$group`.

```php
use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Admin\Navigation\AdminMenuItem;

final readonly class AcmeMenuProvider implements AdminMenuProviderInterface
{
    /** @return list<AdminMenuItem> */
    public function items(): array
    {
        return [
            new AdminMenuItem(
                id: 'acme.dashboard',
                label: 'Acme',
                path: '/admin/acme',
                group: 'Extensions',
                weight: 50,
                requiredPermission: 'acme.read',
            ),
        ];
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeMenuProvider::class, [AdminMenuProviderInterface::SERVICE_TAG]);
```

### 18. `phrame.admin_theme`

- **Constant**: `PhrameCms\Admin\Contract\AdminThemeInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Admin\Contract\AdminThemeInterface` (extends `PhrameCms\Theme\Contract\ThemeInterface`)
- **Package**: `phramecms/admin`
- **Purpose**: Registers a pluggable Admin UI theme selectable at `/admin/appearance` or in `config/sync/admin.settings.json`. Strictly isolated from `phrame.site_theme`.

```php
use PhrameCms\Admin\Contract\AdminThemeInterface;

final readonly class AcmeDarkTheme implements AdminThemeInterface
{
    public function id(): string { return 'acme_dark'; }
    public function label(): string { return 'Acme Dark'; }
    public function templatePaths(): array { return [__DIR__ . '/templates']; }
    public function assets(): array
    {
        return [
            'acme-dark.css' => ['path' => __DIR__ . '/assets/acme-dark.css', 'contentType' => 'text/css; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return ['/admin/assets/admin.css', '/admin/assets/acme-dark.css']; }
    public function scripts(): array { return ['/admin/assets/admin.js']; }
    public function variables(): array { return ['accent' => '#0ea5e9']; }
}

// ModuleInterface::register():
$builder->autowire(AcmeDarkTheme::class, [AdminThemeInterface::SERVICE_TAG]);
```

### 19. `phrame.admin_template_namespace`

- **Constant**: `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface` (extends `PhrameCms\Theme\Contract\TemplateNamespaceProviderInterface`)
- **Package**: `phramecms/admin`
- **Purpose**: Registers a module-scoped Twig namespace (matching `/\A[a-z][a-z0-9_]*\z/`, excluding `admin_base`) on the isolated Admin renderer (`AdminModule::RENDERER_SERVICE`, scope `'admin'`) so custom pages and widgets can render `@my_module/...` templates while supporting project overrides under `templates/admin/modules/<namespace>/`.

```php
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;

final readonly class AcmeTemplateNamespaceProvider implements AdminTemplateNamespaceProviderInterface
{
    /** @return array<string, string> */
    public function namespaces(): array
    {
        return ['acme' => __DIR__ . '/templates'];
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeTemplateNamespaceProvider::class, [AdminTemplateNamespaceProviderInterface::SERVICE_TAG]);
```

### 20. `phrame.admin_asset_provider`

- **Constant**: `PhrameCms\Admin\Contract\AdminAssetProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Admin\Contract\AdminAssetProviderInterface` (extends `PhrameCms\Theme\Contract\AssetProviderInterface`)
- **Package**: `phramecms/admin`
- **Purpose**: Registers module- or widget-owned static CSS/JS assets served under `/admin/assets/ext/{namespace}/{file}` and optionally enqueued into `<head>` under the Admin UI's strict `default-src 'self'` CSP.

```php
use PhrameCms\Admin\Contract\AdminAssetProviderInterface;

final readonly class AcmeAdminAssetProvider implements AdminAssetProviderInterface
{
    public function namespace(): string { return 'acme'; }
    public function assets(): array
    {
        return [
            'acme-widget.js' => ['path' => __DIR__ . '/assets/acme-widget.js', 'contentType' => 'application/javascript; charset=utf-8'],
        ];
    }
    public function stylesheets(): array { return []; }
    public function scripts(): array { return ['/admin/assets/ext/acme/acme-widget.js']; }
    public function pathPrefixes(): array { return ['/admin/content']; }
}

// ModuleInterface::register():
$builder->autowire(AcmeAdminAssetProvider::class, [AdminAssetProviderInterface::SERVICE_TAG]);
```

### 21. `phrame.admin_dashboard_widget`

- **Constant**: `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Admin\Contract\AdminDashboardWidgetInterface`
- **Package**: `phramecms/admin`
- **Purpose**: Contributes permission-filtered KPI metric items and/or server-rendered Twig partial cards to the `/admin` Dashboard, ordered by ascending `weight()`.

```php
use PhrameCms\Admin\Contract\AdminDashboardWidgetInterface;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;

final readonly class AcmeDashboardWidget implements AdminDashboardWidgetInterface
{
    public function id(): string { return 'acme.overview'; }
    public function title(): string { return 'Acme Overview'; }
    public function weight(): int { return 50; }
    public function requiredPermission(): ?string { return 'acme.read'; }

    public function kpiItems(ActorInterface $actor, ExecutionContext $context): array
    {
        return [
            ['label' => 'Active Items', 'value' => 42, 'href' => '/admin/acme', 'link_label' => 'Manage'],
        ];
    }

    public function template(): ?string { return null; }
    public function templateContext(ActorInterface $actor, ExecutionContext $context): array { return []; }
}

// ModuleInterface::register():
$builder->autowire(AcmeDashboardWidget::class, [AdminDashboardWidgetInterface::SERVICE_TAG]);
```

### 22. `phrame.log_handler`

- **Constant**: `PhrameCms\Logging\Contract\LogHandlerProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Logging\Contract\LogHandlerProviderInterface`
- **Package**: `phramecms/logging`
- **Purpose**: Attaches one or more custom Monolog v3 `HandlerInterface` instances (for example, Sentry, Datadog, Loki, or Slack) to matching subsystem channels in `MonologChannelFactory`. Every returned handler is automatically wrapped in `FaultTolerantHandler` so transport failures never crash requests.

```php
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Level;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;

final readonly class AcmeSlackHandlerProvider implements LogHandlerProviderInterface
{
    public function __construct(private ?string $webhookUrl) {}

    /** @return list<HandlerInterface> */
    public function handlersForChannel(string $channel): array
    {
        if ($this->webhookUrl === null || $this->webhookUrl === '') {
            return [];
        }

        return [new SlackWebhookHandler($this->webhookUrl, '#cms-alerts', level: Level::Error)];
    }
}

// ModuleInterface::register():
$builder->singleton(
    AcmeSlackHandlerProvider::class,
    static fn(): AcmeSlackHandlerProvider => new AcmeSlackHandlerProvider(getenv('SLACK_WEBHOOK_URL') ?: null),
    [LogHandlerProviderInterface::SERVICE_TAG],
);
```

### 23. `phrame.log_processor`

- **Constant**: `PhrameCms\Logging\Contract\LogProcessorProviderInterface::SERVICE_TAG`
- **Interface**: `PhrameCms\Logging\Contract\LogProcessorProviderInterface`
- **Package**: `phramecms/logging`
- **Purpose**: Attaches custom Monolog v3 `ProcessorInterface` instances to enrich records on matching channels. Each processor is wrapped in `FaultTolerantProcessor` and executes strictly **before** the final-stage `SecretRedactionProcessor`. See [Custom Monolog Handler and Processor](../cookbook/custom-monolog-handler-and-processor.md) for a full walkthrough.

```php
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;

final readonly class AcmeReleaseProcessorProvider implements LogProcessorProviderInterface
{
    /** @return list<ProcessorInterface> */
    public function processorsForChannel(string $channel): array
    {
        return [
            new class implements ProcessorInterface {
                public function __invoke(LogRecord $record): LogRecord
                {
                    $extra = $record->extra;
                    $extra['release'] = '2026.12.1';

                    return $record->with(extra: $extra);
                }
            },
        ];
    }
}

// ModuleInterface::register():
$builder->autowire(AcmeReleaseProcessorProvider::class, [LogProcessorProviderInterface::SERVICE_TAG]);
```
