---
title: "CSRF-Protected Public Web Form"
slug: csrf-protected-public-web-form
category: frontend
difficulty: intermediate
weight: 80
summary: "Build a stateless CSRF-protected public /contact web form using phramecms/form (FormDefinition, FormProcessor, @form/form.html.twig), phramecms/theme (HtmlResponderInterface), and CsrfMiddleware with an in-process HTTP test."
prerequisites: "PHP 8.5, Composer, and a PhrameCMS project with phramecms/theme and phramecms/form installed."
packages_used:
  - phramecms/core
  - phramecms/database
  - phramecms/config
  - phramecms/routing
  - phramecms/entity
  - phramecms/theme
  - phramecms/form
related:
  - guide/custom-modules
  - guide/security-production
  - reference/service-tags
  - recipe/standalone-public-site-theme
  - recipe/custom-field-type-and-widget
---

# CSRF-Protected Public Web Form

This recipe builds a complete, stateless CSRF-protected `/contact` web form for unauthenticated public visitors using `phramecms/form`, `phramecms/theme`, and `PhrameCms\Routing\Middleware\CsrfMiddleware` — with **zero dependency on `phramecms/admin`** and **zero required user session**.

## Security & Architecture Highlights

1. **Double-submit cookie + Fetch Metadata CSRF protection (`CsrfMiddleware`)**: Paired `GET /contact` and `POST /contact` routes share a `CsrfMiddleware` instance (`cookiePath: '/contact'`). `GET` issues (or reuses) a 64-char hex `phrame_csrf` cookie and places the token in request attribute `CsrfMiddleware::TOKEN_ATTRIBUTE`; `POST` validates `Sec-Fetch-Site` / `Origin` plus constant-time cookie-to-`_csrf` parity, rejecting invalid submissions with `403 Forbidden`.
2. **Schema-driven coercion & validation (`FormProcessor`)**: `FormDefinition` + `FormProcessor::process()` coerce raw `POST` strings into typed PHP values, validate against JSON Schema (and optional custom validators), and on failure return a ready-to-render `FormView` preserving submitted inputs and per-field errors with HTTP `422 Unprocessable Entity`.
3. **Zero-route headless default (`FormModule::$exposeSiteAssets`)**: `FormModule` automatically registers the `@form` Twig namespace (`@form/form.html.twig`, `@form/fields.html.twig`), but leaves `exposeSiteAssets: false` by default so headless sites expose zero `/theme/assets/*` endpoints. Pass `new FormModule(exposeSiteAssets: true, siteAssetPathPrefixes: ['/contact'])` only when your public form needs progressive-enhancement `form.js` (repeaters or auto-slug).

---

## Step 1: Define the Form (`FormDefinition`)

Create `src/Form/ContactFormFactory.php` declaring typed `FormFieldDescriptor` items and a JSON Schema contract. Notice `scope: FormModule::SITE_SCOPE` (`'site'`) ensures public forms never pick up Admin-only widgets:

```php
<?php

declare(strict_types=1);

namespace Acme\Contact\Form;

use PhrameCms\Form\FormDefinition;
use PhrameCms\Form\FormFieldDescriptor;
use PhrameCms\Form\FormModule;

final readonly class ContactFormFactory
{
    public function create(): FormDefinition
    {
        return new FormDefinition(
            id: 'contact',
            descriptors: [
                new FormFieldDescriptor(
                    name: 'name',
                    label: 'Your Name',
                    fieldType: 'string',
                    inputType: 'text',
                    required: true,
                    minLength: 2,
                    maxLength: 100,
                    placeholder: 'Ada Lovelace',
                    autocomplete: 'name',
                ),
                new FormFieldDescriptor(
                    name: 'email',
                    label: 'Email Address',
                    fieldType: 'email',
                    inputType: 'email',
                    required: true,
                    placeholder: 'ada@example.test',
                    autocomplete: 'email',
                ),
                new FormFieldDescriptor(
                    name: 'message',
                    label: 'Message',
                    fieldType: 'text',
                    inputType: 'textarea',
                    required: true,
                    minLength: 10,
                    maxLength: 2000,
                    description: 'Tell us how we can help (10–2000 characters).',
                ),
                new FormFieldDescriptor(
                    name: 'consent',
                    label: 'I agree to be contacted regarding this inquiry',
                    fieldType: 'boolean',
                    inputType: 'checkbox',
                    required: true,
                ),
            ],
            action: '/contact',
            method: 'POST',
            fieldNamePrefix: '',
            submitLabel: 'Send Message',
            jsonSchema: [
                'type' => 'object',
                'required' => ['name', 'email', 'message', 'consent'],
                'properties' => [
                    'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100],
                    'email' => ['type' => 'string', 'format' => 'email'],
                    'message' => ['type' => 'string', 'minLength' => 10, 'maxLength' => 2000],
                    'consent' => ['type' => 'boolean', 'const' => true],
                ],
                'additionalProperties' => false,
            ],
            csrfFieldName: FormDefinition::DEFAULT_CSRF_FIELD,
            scope: FormModule::SITE_SCOPE,
        );
    }
}
```

---

## Step 2: Add the Page Template Rendering `@form/form.html.twig`

Create `src/Theme/ContactTemplateNamespaceProvider.php` to register the `@acme_contact` namespace on the public site renderer (`phrame.site_template_namespace`):

```php
<?php

declare(strict_types=1);

namespace Acme\Contact\Theme;

use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;

final readonly class ContactTemplateNamespaceProvider implements SiteTemplateNamespaceProviderInterface
{
    /** @return array<string, string> */
    public function namespaces(): array
    {
        return [
            'acme_contact' => dirname(__DIR__, 2) . '/templates',
        ];
    }
}
```

Create `templates/contact.html.twig`. Including `@form/form.html.twig` automatically renders form-level errors, the hidden `_csrf` input (whenever `form.method == 'POST'` and `form.csrfToken is not null`), every field widget + inline validation error, and the submit button:

```twig
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Contact — {{ theme.site_name }}</title>
    {% for stylesheet in theme.stylesheets %}
        <link rel="stylesheet" href="{{ stylesheet }}">
    {% endfor %}
    {% for script in theme.scripts %}
        <script src="{{ script }}" defer></script>
    {% endfor %}
</head>
<body>
    <main>
        <h1>Contact Us</h1>

        {% if sent %}
            <p role="status">Thank you! Your message has been received.</p>
        {% endif %}

        {% include '@form/form.html.twig' with { form: form } only %}
    </main>
</body>
</html>
```

> **Integrating with a site theme:** If your site has a `SiteThemeInterface` with `layout.html.twig` (see [Standalone Public Site Theme](standalone-public-site-theme.md)), replace the outer HTML shell with `{% extends 'layout.html.twig' %}` and `{% block content %}...{% endblock %}`.

---

## Step 3: Implement the Controller (`FormProcessor` + `HtmlResponderInterface`)

Create `src/Http/ContactController.php`. Read the CSRF token from `CsrfMiddleware::TOKEN_ATTRIBUTE`, extract parsed form data with `RequestHelper::extractFormData()`, and return `422` on validation failure or `302` via `HtmlResponderInterface::redirect()` (Post/Redirect/Get) on success:

```php
<?php

declare(strict_types=1);

namespace Acme\Contact\Http;

use Acme\Contact\Form\ContactFormFactory;
use PhrameCms\Form\FormProcessor;
use PhrameCms\Routing\Http\RequestHelper;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ContactController
{
    /** @var list<array<string, mixed>> */
    private array $inbox = [];

    public function __construct(
        private readonly ContactFormFactory $formFactory,
        private readonly FormProcessor $processor,
        private readonly HtmlResponderInterface $responder,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $csrfToken = self::csrfTokenFromRequest($request);
        $query = $request->getQueryParams();
        $sent = ($query['sent'] ?? null) === '1';

        $form = $this->processor->createView(
            definition: $this->formFactory->create(),
            csrfToken: $csrfToken,
        );

        return $this->responder->html(
            template: '@acme_contact/contact.html.twig',
            context: [
                'form' => $form,
                'sent' => $sent,
            ],
            status: 200,
            currentPath: $request->getUri()->getPath(),
        );
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        // CsrfMiddleware has already verified Fetch Metadata / Origin and the double-submit cookie.
        $csrfToken = self::csrfTokenFromRequest($request);
        $rawBody = RequestHelper::extractFormData($request);

        $submission = $this->processor->process(
            definition: $this->formFactory->create(),
            rawBody: $rawBody,
            csrfToken: $csrfToken,
        );

        if (!$submission->valid) {
            return $this->responder->html(
                template: '@acme_contact/contact.html.twig',
                context: [
                    'form' => $submission->view,
                    'sent' => false,
                ],
                status: 422,
                currentPath: $request->getUri()->getPath(),
            );
        }

        // Persist, enqueue mail, or invoke an OperationBus operation with validated $submission->data.
        $this->inbox[] = $submission->data;

        return $this->responder->redirect('/contact?sent=1');
    }

    /** @return list<array<string, mixed>> */
    public function inbox(): array
    {
        return $this->inbox;
    }

    private static function csrfTokenFromRequest(ServerRequestInterface $request): string
    {
        $raw = $request->getAttribute(CsrfMiddleware::TOKEN_ATTRIBUTE);

        return is_string($raw) ? $raw : '';
    }
}
```

---

## Step 4: Wire `CsrfMiddleware`, Public Routes, and `ContactModule`

Create `src/Routing/ContactRouteProvider.php` attaching `ContactModule::CSRF_MIDDLEWARE_SERVICE` (`'acme.contact.csrf_middleware'`) to both `GET /contact` and `POST /contact`:

```php
<?php

declare(strict_types=1);

namespace Acme\Contact\Routing;

use Acme\Contact\ContactModule;
use Acme\Contact\Http\ContactController;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ContactRouteProvider implements RouteProviderInterface
{
    public function __construct(
        private ContactController $controller,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'acme.contact.show',
            methods: ['GET'],
            path: '/contact',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->show($r),
            middlewares: [ContactModule::CSRF_MIDDLEWARE_SERVICE],
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'acme.contact.submit',
            methods: ['POST'],
            path: '/contact',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->controller->submit($r),
            middlewares: [ContactModule::CSRF_MIDDLEWARE_SERVICE],
            meta: ['public' => true],
        ));
    }
}
```

Create `src/ContactModule.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\Contact;

use Acme\Contact\Form\ContactFormFactory;
use Acme\Contact\Http\ContactController;
use Acme\Contact\Routing\ContactRouteProvider;
use Acme\Contact\Theme\ContactTemplateNamespaceProvider;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Contract\TaggedContainerInterface;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;
use PhrameCms\Theme\ThemeModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class ContactModule implements ModuleInterface
{
    public const string NAME = 'acme.contact';
    public const string CSRF_MIDDLEWARE_SERVICE = 'acme.contact.csrf_middleware';

    public function __construct(
        private ?bool $secureCookie = null,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [RoutingModule::NAME, ThemeModule::NAME, FormModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $secureCookie = $this->secureCookie;

        $builder->singleton(
            self::CSRF_MIDDLEWARE_SERVICE,
            static function (ContainerInterface $container) use ($secureCookie): CsrfMiddleware {
                assert($container instanceof TaggedContainerInterface);

                return new CsrfMiddleware(
                    responseFactory: $container->getTyped(ResponseFactoryInterface::class, ResponseFactoryInterface::class),
                    streamFactory: $container->getTyped(StreamFactoryInterface::class, StreamFactoryInterface::class),
                    cookiePath: '/contact',
                    secureCookie: $secureCookie,
                );
            },
        );

        $builder->autowire(ContactFormFactory::class);
        $builder->autowire(ContactController::class);
        $builder->autowire(
            ContactTemplateNamespaceProvider::class,
            [SiteTemplateNamespaceProviderInterface::SERVICE_TAG],
        );
        $builder->autowire(ContactRouteProvider::class, [RouteProviderInterface::SERVICE_TAG]);
    }

    public function boot(ContainerInterface $container): void {}
}
```

> **Enabling progressive-enhancement `form.js` on public forms:** If your public form includes multi-value repeaters (`cardinality !== 1`) or auto-slug fields, register `FormModule` with `exposeSiteAssets: true` and restrict `siteAssetPathPrefixes` to your form route(s):
> ```php
> new FormModule(
>     exposeSiteAssets: true,
>     siteAssetPathPrefixes: ['/contact'],
> )
> ```
> `HtmlResponderInterface::html()` will automatically append `/theme/assets/ext/form/form.js` to `theme.scripts` on `/contact` while leaving all other pages clean.

---

## Step 5: Test CSRF Enforcement, `422` Re-Render, and Valid `POST` In-Process

```php
<?php

declare(strict_types=1);

namespace Acme\Contact\Tests;

use Acme\Contact\ContactModule;
use Acme\Contact\Http\ContactController;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Kernel;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Middleware\CsrfMiddleware;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PHPUnit\Framework\TestCase;

final class ContactFormTest extends TestCase
{
    public function testPublicContactFormLifecycleWithCsrf(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new RoutingModule(),
            new ThemeModule(),
            new EntityModule(),
            new FormModule(exposeSiteAssets: true, siteAssetPathPrefixes: ['/contact']),
            new ContactModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $http = $container->getTyped(HttpKernel::class, HttpKernel::class);

        // 1. GET /contact issues phrame_csrf cookie and renders @form/form.html.twig
        $get = $http->handle(new ServerRequest('GET', '/contact'));
        self::assertSame(200, $get->getStatusCode());

        $setCookie = $get->getHeaderLine('Set-Cookie');
        self::assertMatchesRegularExpression('/phrame_csrf=([a-f0-9]{64})/', $setCookie);
        preg_match('/phrame_csrf=([a-f0-9]{64})/', $setCookie, $matches);
        $csrfToken = $matches[1];

        $html = (string) $get->getBody();
        self::assertStringContainsString('name="_csrf" value="' . $csrfToken . '"', $html);
        self::assertStringContainsString('/theme/assets/ext/form/form.js', $html);

        // 2. POST without CSRF cookie/field is rejected with 403 Forbidden
        $missingCsrf = $http->handle(
            (new ServerRequest('POST', '/contact'))
                ->withParsedBody([
                    'name' => 'Ada',
                    'email' => 'ada@example.test',
                    'message' => 'Hello from test.',
                    'consent' => '1',
                ]),
        );
        self::assertSame(403, $missingCsrf->getStatusCode());

        // 3. Invalid POST with valid CSRF returns 422 with inline errors & preserved input
        $invalid = $http->handle(
            (new ServerRequest('POST', '/contact'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'name' => 'Ada',
                    'email' => 'not-an-email',
                    'message' => 'Short',
                    'consent' => '1',
                ]),
        );
        self::assertSame(422, $invalid->getStatusCode());
        $invalidHtml = (string) $invalid->getBody();
        self::assertStringContainsString('value="Ada"', $invalidHtml);
        self::assertStringContainsString('value="not-an-email"', $invalidHtml);

        // 4. Valid POST with CSRF succeeds with 302 redirect and records typed submission
        $valid = $http->handle(
            (new ServerRequest('POST', '/contact'))
                ->withCookieParams([CsrfMiddleware::DEFAULT_COOKIE_NAME => $csrfToken])
                ->withParsedBody([
                    '_csrf' => $csrfToken,
                    'name' => 'Ada Lovelace',
                    'email' => 'ada@example.test',
                    'message' => 'Interested in building a PhrameCMS public site.',
                    'consent' => '1',
                ]),
        );
        self::assertSame(302, $valid->getStatusCode());
        self::assertSame('/contact?sent=1', $valid->getHeaderLine('Location'));

        $controller = $container->getTyped(ContactController::class, ContactController::class);
        self::assertCount(1, $controller->inbox());
        self::assertSame('Ada Lovelace', $controller->inbox()[0]['name']);
        self::assertTrue($controller->inbox()[0]['consent']);
    }
}
```

## Related Documentation

- [Custom Modules Guide](../guides/custom-modules.md) — `CsrfMiddleware`, `FormProcessor`, and `FieldFormWidgetInterface` contracts.
- [Security & Production Hardening](../guides/security-production.md) — Public CSRF cookies, `SecurityHeadersMiddleware`, and TLS proxy setup.
- [Service Tags Reference](../reference/service-tags.md) — Details for `phrame.field_widget`, `phrame.site_template_namespace`, and `phrame.site_asset_provider`.
- [Standalone Public Site Theme](standalone-public-site-theme.md) — Package a complete public site layout and theme around your forms.
- [Custom Field Type and Form Widget](custom-field-type-and-widget.md) — Add a custom widget usable on both public forms and `/admin/content`.
