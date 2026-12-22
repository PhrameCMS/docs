---
title: "Standalone Composer-Packaged Public Site Theme"
slug: standalone-public-site-theme
category: frontend
difficulty: intermediate
weight: 70
summary: "Build a reusable Composer-packaged public site theme using phramecms/theme (SiteThemeInterface, HtmlResponderInterface, /theme/assets/*, site.settings) with zero phramecms/admin dependency and an in-process HTTP test."
prerequisites: "PHP 8.5, Composer, and a PhrameCMS project or standalone package with phramecms/theme installed."
packages_used:
  - phramecms/core
  - phramecms/routing
  - phramecms/config
  - phramecms/theme
related:
  - guide/architecture
  - guide/custom-modules
  - reference/service-tags
  - reference/env-vars
  - recipe/data-driven-public-site
  - recipe/csrf-protected-public-web-form
---

# Standalone Composer-Packaged Public Site Theme

This recipe builds a reusable, Composer-packaged public site theme (`acme/phramecms-theme-editorial`) on top of `phramecms/theme` with **zero dependency on `phramecms/admin`** and **zero direct `Twig\*` imports**.

It automatically integrates with:
- `HtmlResponderInterface` for active-theme template rendering (auto-injecting `theme.*` and `current_path`) and safe redirects
- `/theme/assets/{file}` allowlisted static asset serving (`Cache-Control: public, max-age=3600`, or `Cache-Control: no-cache` when `debug: true` / `PHRAME_DEBUG=1`, `X-Content-Type-Options: nosniff`, `realpath()` directory confinement, and a sandboxed CSP on `image/svg+xml`)
- Built-in XSS-hardened `|markdown` Twig filter (`MarkdownFilterProvider`) for rendering Markdown fields without `|raw`
- Project-level template and asset overrides via `templates/site/` (`PHRAME_SITE_TEMPLATES_DIR`) and `assets/site/` (`PHRAME_SITE_ASSETS_DIR`)
- `site.settings` configuration (`config.set`) and the conditional **Public Site Theme** switcher at `/admin/appearance` whenever `phramecms/admin` is also installed

## What You Will Build

1. `EditorialSiteTheme` implementing `SiteThemeInterface` (`phrame.site_theme`)
2. Base layout and page templates (`templates/layout.html.twig`, `templates/home.html.twig`, `templates/404.html.twig`) + static stylesheet (`assets/editorial.css`)
3. `SiteController` rendering public HTML responses strictly through `HtmlResponderInterface`
4. `EditorialRouteProvider` registering public routes, `EditorialNotFoundHandler` implementing `NotFoundHandlerInterface` (`phrame.not_found_handler`), and opt-in `SecurityHeadersMiddleware` (with `excludePrefixes: ['/api', '/mcp', '/admin']`)
5. `EditorialThemeModule` and `composer.json` with `extra.phramecms.modules` auto-discovery
6. An in-process PHPUnit test booting **without `AdminModule`** to verify HTML rendering, `/theme/assets/editorial.css` serving, custom HTML 404 handling (with `/api/*` JSON fallback), and project override precedence

> **Project-Local Setup in `phramecms/skeleton`:** Building a site directly inside a `phramecms/skeleton` project rather than a standalone Composer package? `skeleton/composer.json` already depends on `phramecms/cms` and maps `"Modules\\": "modules/"` via PSR-4. Place your files under `modules/Site/` (namespace `Modules\Site\`, templates in `modules/Site/templates/`, assets in `modules/Site/assets/`), use `__DIR__ . '/templates'` and `__DIR__ . '/assets/...'` when `SiteTheme` lives directly in `modules/Site/`, and register `Modules\Site\SiteModule::class` in `config/modules.php` (copied from `config/modules.php.example` by `./bin/phrame site:install`). Skip the standalone `composer.json` / `extra.phramecms.modules` step — `App\ModuleDiscovery` loads `config/modules.php` across HTTP, CLI, and MCP automatically, and registering `GET /` at default priority (`0`) cleanly overrides `App\Routing\WelcomeRouteProvider` (priority `-1000`).

---

## Step 1: Implement `SiteThemeInterface`

Create `src/EditorialSiteTheme.php`. `SiteThemeInterface` extends `ThemeInterface` and declares `SiteThemeInterface::SERVICE_TAG` (`'phrame.site_theme'`). Registering at least one `SiteThemeInterface` activates `/theme/assets/{file}` automatically (headless deployments with zero registered site themes or asset providers expose zero `/theme/assets/*` routes):

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialTheme;

use PhrameCms\Theme\Contract\SiteThemeInterface;

final readonly class EditorialSiteTheme implements SiteThemeInterface
{
    public const string ID = 'editorial';

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Editorial';
    }

    /** @return list<string> */
    public function templatePaths(): array
    {
        return [dirname(__DIR__) . '/templates'];
    }

    /** @return array<string, array{path: string, contentType: string}> */
    public function assets(): array
    {
        return [
            'editorial.css' => [
                'path' => dirname(__DIR__) . '/assets/editorial.css',
                'contentType' => 'text/css; charset=utf-8',
            ],
        ];
    }

    /** @return list<string> */
    public function stylesheets(): array
    {
        return ['/theme/assets/editorial.css'];
    }

    /** @return list<string> */
    public function scripts(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function variables(): array
    {
        return [
            'accent' => '#0f766e',
        ];
    }
}
```

---

## Step 2: Add Theme Templates and Static Assets

Create `assets/editorial.css`:

```css
:root {
  --accent: #0f766e;
  --text: #111827;
  --bg: #ffffff;
}

body {
  margin: 0 auto;
  max-width: 48rem;
  padding: 2rem 1.25rem;
  font-family: system-ui, -apple-system, sans-serif;
  color: var(--text);
  background: var(--bg);
}

a {
  color: var(--accent);
}
```

Create `templates/layout.html.twig`. `HtmlResponderInterface::html()` (and `notFound()`) automatically populates `theme.*` and `current_path` on every render:

```twig
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ page_title|default(theme.site_name) }} — {{ theme.site_name }}</title>
    {% for stylesheet in theme.stylesheets %}
        <link rel="stylesheet" href="{{ stylesheet }}">
    {% endfor %}
    {% for script in theme.scripts %}
        <script src="{{ script }}" defer></script>
    {% endfor %}
</head>
<body data-theme="{{ theme.id ?? 'none' }}">
    <header>
        <nav aria-label="Main navigation">
            <a href="/"{{ current_path == '/' ? ' aria-current="page"' : '' }}>{{ theme.site_name }}</a>
        </nav>
    </header>
    <main>
        {% block content %}{% endblock %}
    </main>
</body>
</html>
```

### Auto-Injected Twig Context & `strict_variables: true`

Every call to `HtmlResponderInterface::html()` or `HtmlResponderInterface::notFound()` merges two base keys **before** your caller `$context` (so explicit keys in `$context` always win):

| Variable | Type | Description |
| :--- | :--- | :--- |
| `theme.id` | `?string` | Active `SiteThemeInterface::id()`, or `null` when no site theme is active. |
| `theme.label` | `?string` | Active `SiteThemeInterface::label()`, or `null`. |
| `theme.site_name` | `string` | Resolved site name from `site.settings.site_name` (falling back to `ThemeModule::$defaultSiteName`). |
| `theme.stylesheets` | `list<string>` | Active theme stylesheets plus deduplicated stylesheets from matching `SiteAssetProviderInterface` providers. |
| `theme.scripts` | `list<string>` | Active theme scripts plus deduplicated scripts from matching `SiteAssetProviderInterface` providers. |
| `theme.variables` | `array<string, mixed>` | Custom presentation variables returned by `SiteThemeInterface::variables()`. |
| `current_path` | `string` | Effective request path (`$currentPath ?? '/'`), also used to match path-scoped `SiteAssetProviderInterface::pathPrefixes()`. |

`TwigTemplateRenderer` always initializes Twig with `'autoescape' => 'html'` and `'strict_variables' => true`:

- Referencing any undefined variable or missing array key (for example, omitting `page_title` in a controller or reading an optional field without a guard) throws `PhrameCms\Theme\Exception\TemplateException` instead of silently outputting an empty string.
- Use defensive Twig expressions for optional values: `{{ page_title|default(theme.site_name) }}`, `{% if intro is defined and intro %}`, or `{{ theme.variables.accent|default('#0f766e') }}`.
- Because `current_path` is always auto-injected (defaulting to `'/'`), navigation templates can safely reference `current_path` on every page — including error pages — without each controller adding `'current_path'` manually to `$context`.

### Tip: Avoid `404 /favicon.ico` Console Errors with `favicon.svg`

Browsers automatically request `/favicon.ico` on first page load, which logs noisy `404` responses when no icon is declared. Register a `favicon.svg` in your theme's `assets()` map and link it from `layout.html.twig`:

```php
// In EditorialSiteTheme::assets():
'favicon.svg' => [
    'path' => dirname(__DIR__) . '/assets/favicon.svg',
    'contentType' => 'image/svg+xml',
],
```

```twig
{# Inside <head> in templates/layout.html.twig: #}
<link rel="icon" type="image/svg+xml" href="/theme/assets/favicon.svg">
```

`StaticAssetResponder` automatically serves `image/svg+xml` assets with `X-Content-Type-Options: nosniff` and a sandboxed `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`. During local development (`PHRAME_DEBUG=1` / `ThemeModule(debug: true)`), static assets are served with `Cache-Control: no-cache` instead of `public, max-age=3600` so stylesheet and icon edits take effect immediately.

Create `templates/home.html.twig` and `templates/404.html.twig`:

```twig
{% extends 'layout.html.twig' %}

{% block content %}
    <h1>{{ heading }}</h1>
    <p>{{ intro }}</p>
{% endblock %}
```

```twig
{% extends 'layout.html.twig' %}

{% block content %}
    <h1>Page not found</h1>
    <p>No page matched <code>{{ requested_path }}</code>.</p>
{% endblock %}
```

> **Site-owner overrides without editing `vendor/`:** Any project using `phramecms/skeleton` can override `templates/home.html.twig` by creating `templates/site/home.html.twig` (or `PHRAME_SITE_TEMPLATES_DIR`) and override `editorial.css` by creating `assets/site/editorial.css` (or `PHRAME_SITE_ASSETS_DIR`). Public site overrides never affect `/admin`.

---

## Step 3: Render Public Pages Through `HtmlResponderInterface`

Create `src/Http/SiteController.php`. Depend strictly on `HtmlResponderInterface` (never on `Twig\Environment`) so your controller stays decoupled from the template engine:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialTheme\Http;

use PhrameCms\Theme\Contract\HtmlResponderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class SiteController
{
    public function __construct(
        private HtmlResponderInterface $responder,
    ) {}

    public function home(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responder->html(
            template: 'home.html.twig',
            context: [
                'page_title' => 'Home',
                'heading' => 'Welcome to Editorial',
                'intro' => 'Rendered with phramecms/theme and zero phramecms/admin dependency.',
            ],
            currentPath: $request->getUri()->getPath(),
        );
    }

    public function notFound(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        return $this->responder->notFound(
            template: '404.html.twig',
            context: [
                'page_title' => 'Not Found',
                'requested_path' => $path,
            ],
            currentPath: $path,
        );
    }
}
```

---

## Step 4: Register Public Routes, Custom 404 Handler, Security Headers, and the Module

Create `src/Routing/EditorialRouteProvider.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialTheme\Routing;

use Acme\EditorialTheme\Http\SiteController;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class EditorialRouteProvider implements RouteProviderInterface
{
    public function __construct(
        private SiteController $controller,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'editorial.home',
            methods: ['GET'],
            path: '/',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->home($r),
            meta: ['public' => true],
        ));
    }
}
```

Create `src/Routing/EditorialNotFoundHandler.php` implementing `PhrameCms\Routing\Contract\NotFoundHandlerInterface` (`phrame.not_found_handler`) to wire `SiteController::notFound()` for unmatched public `GET`/`HEAD` paths while letting `/api`, `/mcp`, `/admin`, and non-read requests fall through to RFC 9457 `ProblemDetailsResponder`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialTheme\Routing;

use Acme\EditorialTheme\Http\SiteController;
use PhrameCms\Routing\Contract\NotFoundHandlerInterface;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class EditorialNotFoundHandler implements NotFoundHandlerInterface
{
    /** @var list<string> */
    private const array EXCLUDED_PREFIXES = ['/api', '/mcp', '/admin'];

    public function __construct(
        private SiteController $controller,
    ) {}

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

        return $this->controller->notFound($request);
    }
}
```

Create `src/EditorialThemeModule.php`. Notice `dependencies()` requires only `RoutingModule::NAME` and `ThemeModule::NAME` — **not** `AdminModule::NAME`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialTheme;

use Acme\EditorialTheme\Http\SiteController;
use Acme\EditorialTheme\Routing\EditorialNotFoundHandler;
use Acme\EditorialTheme\Routing\EditorialRouteProvider;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Routing\Contract\NotFoundHandlerInterface;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\SecurityHeadersMiddleware;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\ThemeModule;
use Psr\Container\ContainerInterface;

final readonly class EditorialThemeModule implements ModuleInterface
{
    public const string NAME = 'acme.editorial_theme';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [RoutingModule::NAME, ThemeModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->autowire(EditorialSiteTheme::class, [SiteThemeInterface::SERVICE_TAG]);
        $builder->autowire(SiteController::class);
        $builder->autowire(EditorialRouteProvider::class, [RouteProviderInterface::SERVICE_TAG]);
        $builder->autowire(EditorialNotFoundHandler::class, [NotFoundHandlerInterface::SERVICE_TAG]);

        // Optional: attach strict CSP & security headers for public HTML and /theme/assets/
        $builder->singleton(
            'acme.editorial.security_headers',
            static fn(): SecurityHeadersMiddleware => new SecurityHeadersMiddleware(
                pathPrefix: '/',
                assetsPrefix: '/theme/assets/',
                htmlCacheControl: null,
                excludePrefixes: ['/api', '/mcp', '/admin'],
            ),
        );
        $builder->tag('acme.editorial.security_headers', HttpKernel::MIDDLEWARE_TAG, priority: 190);
    }

    public function boot(ContainerInterface $container): void {}
}
```

### Security Headers (`style-src 'self'`, `excludePrefixes`) and Custom 404 Behavior

- **No inline `style="..."` attributes under default CSP**: `SecurityHeadersMiddleware::DEFAULT_CONTENT_SECURITY_POLICY` enforces `style-src 'self'` and `script-src 'self'`. Inline `style="..."` attributes, `<style>` blocks, and inline `<script>` tags in Twig templates will trigger browser CSP violations. Keep styling in allowlisted theme stylesheets (such as `/theme/assets/editorial.css`), or pass an explicit `contentSecurityPolicy:` argument if your theme intentionally needs different directives.
- **Exclude API, MCP, and Admin prefixes**: When mounting `SecurityHeadersMiddleware` at `pathPrefix: '/'`, always pass `excludePrefixes: ['/api', '/mcp', '/admin']` so JSON:API, MCP, and Admin responses stay untouched (`AdminSecurityHeadersMiddleware` already manages `/admin` at priority `200`). Downstream handlers that already set `Content-Security-Policy` (such as `StaticAssetResponder`'s sandboxed CSP on `image/svg+xml`) are preserved automatically instead of overwritten.
- **How `NotFoundHandlerInterface` works**: `HttpKernel` invokes services tagged with `NotFoundHandlerInterface::SERVICE_TAG` (`phrame.not_found_handler`) in descending priority order only when routing throws `RouteNotFoundException` (never on `405` or `500` responses). The first non-`null` response wins and is passed through global middlewares on a synthetic public route (`phrame.not_found`), so `SecurityHeadersMiddleware` and `X-Correlation-Id` still apply. Returning `null` for `/api`, `/mcp`, and `/admin` preserves RFC 9457 `application/problem+json` 404 responses on those endpoints.

Package it as a reusable Composer library with auto-discovery in `composer.json`:

```json
{
  "name": "acme/phramecms-theme-editorial",
  "type": "library",
  "require": {
    "php": "^8.5",
    "phramecms/core": "^0.2",
    "phramecms/routing": "^0.3.3",
    "phramecms/theme": "^0.3"
  },
  "autoload": {
    "psr-4": {
      "Acme\\EditorialTheme\\": "src/"
    }
  },
  "extra": {
    "phramecms": {
      "modules": [
        "Acme\\EditorialTheme\\EditorialThemeModule"
      ]
    }
  }
}
```

### Selecting the Active Public Theme

- **Single theme installed**: `SiteSettingsResolver` automatically activates the sole registered `SiteThemeInterface` when `site.settings.theme` is `null`.
- **Multiple themes installed**: Set `site.settings` via CLI/MCP (`config.set`) or select it in the Admin UI at `/admin/appearance` (`POST /admin/appearance/site`), which automatically displays the **Public Site Theme** card whenever one or more `SiteThemeInterface` services are registered:

```bash
./bin/phrame op:run config.set \
  --input='{"name":"site.settings","data":{"theme":"editorial","site_name":"Acme News"}}' \
  --scopes=config.write --json
```

---

## Step 5: Test Completely In-Process Without `AdminModule`

Verify HTML rendering, `/theme/assets/editorial.css` serving, custom HTML 404 handling (with `/api/*` RFC 9457 JSON fallback), and `templates/site/` override precedence booting **only** `ConfigModule`, `RoutingModule`, `ThemeModule`, and `EditorialThemeModule`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialTheme\Tests;

use Acme\EditorialTheme\EditorialSiteTheme;
use Acme\EditorialTheme\EditorialThemeModule;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Kernel;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PHPUnit\Framework\TestCase;

final class EditorialSiteThemeTest extends TestCase
{
    public function testStandalonePublicThemeRendersAndServesAssetsWithoutAdmin(): void
    {
        $overrideDir = sys_get_temp_dir() . '/phrame-editorial-override-' . bin2hex(random_bytes(4));
        mkdir($overrideDir, 0775, true);

        try {
            $kernel = new Kernel([
                new ConfigModule(),
                new RoutingModule(),
                new ThemeModule(
                    siteTemplateOverridePaths: [$overrideDir],
                    defaultSiteTheme: EditorialSiteTheme::ID,
                    defaultSiteName: 'Acme News',
                ),
                new EditorialThemeModule(),
            ]);
            $kernel->boot();

            $http = $kernel->container()->getTyped(HttpKernel::class, HttpKernel::class);

            // 1. Public home page renders active theme layout, site name, and stylesheet link
            $home = $http->handle(new ServerRequest('GET', '/'));
            self::assertSame(200, $home->getStatusCode());
            $html = (string) $home->getBody();
            self::assertStringContainsString('Home — Acme News', $html);
            self::assertStringContainsString('/theme/assets/editorial.css', $html);
            self::assertStringContainsString('data-theme="editorial"', $html);

            // 2. Allowlisted theme asset is served publicly; unlisted filenames return 404
            $css = $http->handle(new ServerRequest('GET', '/theme/assets/editorial.css'));
            self::assertSame(200, $css->getStatusCode());
            self::assertSame('text/css; charset=utf-8', $css->getHeaderLine('Content-Type'));
            self::assertSame('nosniff', $css->getHeaderLine('X-Content-Type-Options'));
            self::assertSame('public, max-age=3600', $css->getHeaderLine('Cache-Control'));
            self::assertStringContainsString('--accent: #0f766e;', (string) $css->getBody());

            $missing = $http->handle(new ServerRequest('GET', '/theme/assets/unknown.css'));
            self::assertSame(404, $missing->getStatusCode());

            // 3. Unmatched public page renders 404.html.twig with security headers; /api/* falls through to JSON
            $publicNotFound = $http->handle(new ServerRequest('GET', '/does-not-exist'));
            self::assertSame(404, $publicNotFound->getStatusCode());
            self::assertSame('text/html; charset=utf-8', $publicNotFound->getHeaderLine('Content-Type'));
            self::assertStringContainsString('Page not found', (string) $publicNotFound->getBody());
            self::assertStringContainsString("style-src 'self'", $publicNotFound->getHeaderLine('Content-Security-Policy'));

            $apiNotFound = $http->handle(new ServerRequest('GET', '/api/v1/does-not-exist'));
            self::assertSame(404, $apiNotFound->getStatusCode());
            self::assertSame('application/problem+json', $apiNotFound->getHeaderLine('Content-Type'));
            self::assertSame('', $apiNotFound->getHeaderLine('Content-Security-Policy'));

            // 4. Project template override takes precedence over theme template (fresh Kernel / renderer)
            file_put_contents($overrideDir . '/home.html.twig', '<h1>Custom Override: {{ theme.site_name }}</h1>');

            $overrideKernel = new Kernel([
                new ConfigModule(),
                new RoutingModule(),
                new ThemeModule(
                    siteTemplateOverridePaths: [$overrideDir],
                    defaultSiteTheme: EditorialSiteTheme::ID,
                    defaultSiteName: 'Acme News',
                ),
                new EditorialThemeModule(),
            ]);
            $overrideKernel->boot();

            $overrideHttp = $overrideKernel->container()->getTyped(HttpKernel::class, HttpKernel::class);
            $overridden = $overrideHttp->handle(new ServerRequest('GET', '/'));
            self::assertSame(200, $overridden->getStatusCode());
            self::assertSame('<h1>Custom Override: Acme News</h1>', trim((string) $overridden->getBody()));
        } finally {
            @unlink($overrideDir . '/home.html.twig');
            @rmdir($overrideDir);
        }
    }
}
```

## Related Documentation

- [Building a Data-Driven Public Site](data-driven-public-site.md) — Query published entities via `EntityRepositoryInterface` + `EntityQuery`, resolve `entity_reference` relations, render `|markdown`, and wire `EntityUrlProviderInterface`.
- [Architecture Overview](../guides/architecture.md) — Dependency waves and hexagonal Twig boundaries in `phramecms/theme`.
- [Custom Modules Guide](../guides/custom-modules.md) — Public site theming, template override precedence, and Composer auto-discovery.
- [Service Tags Reference](../reference/service-tags.md) — Details for `phrame.site_theme`, `phrame.site_template_namespace`, `phrame.site_asset_provider`, `phrame.template_filter_provider`, and `phrame.not_found_handler`.
- [Environment Variables Reference](../reference/env-vars.md) — `PHRAME_SITE_TEMPLATES_DIR` and `PHRAME_SITE_ASSETS_DIR`.
- [CSRF-Protected Public Web Form](csrf-protected-public-web-form.md) — Add interactive `phramecms/form` forms inside your public theme.
