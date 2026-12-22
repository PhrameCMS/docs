---
title: "Building a Data-Driven Public Site"
slug: data-driven-public-site
category: frontend
difficulty: intermediate
weight: 75
summary: "Query published content in PHP via EntityRepositoryInterface and EntityQuery (filtering, sorting, pagination, batch entity_reference loading), render Markdown with the built-in |markdown filter, register draft-aware EntityUrlProviderInterface links, and optionally enforce RBAC via OperationBus + role_anonymous."
prerequisites: "PHP 8.5, Composer, a PhrameCMS project with phramecms/entity and phramecms/theme installed, and familiarity with Standalone Composer-Packaged Public Site Theme."
packages_used:
  - phramecms/core
  - phramecms/database
  - phramecms/config
  - phramecms/routing
  - phramecms/entity
  - phramecms/theme
related:
  - recipe/standalone-public-site-theme
  - reference/content-modeling-field-types
  - reference/service-tags
  - guide/custom-modules
  - guide/users-rbac-tokens
  - recipe/csrf-protected-public-web-form
---

# Building a Data-Driven Public Site

[Standalone Composer-Packaged Public Site Theme](standalone-public-site-theme.md) shows how to register a `SiteThemeInterface`, serve `/theme/assets/*`, and render static pages via `HtmlResponderInterface`. This recipe builds directly on that foundation to render **live, database-backed content** from `phramecms/entity` — still with **zero dependency on `phramecms/admin`** and **zero direct `Twig\*` or `League\CommonMark\*` imports**.

## What You Will Build

1. A two-bundle content model (`content/author` and `content/article`) with indexed query fields, an `entity_reference` relation, and a Markdown `text` field
2. `ArticleController` querying published content through `EntityRepositoryInterface` + `EntityQuery` (category filtering, sorting, pagination, slug detail lookups, and N+1-free batch `entity_reference` resolution)
3. An optional RBAC-enforced read pattern using `OperationBus` + `AuthenticatedActor::anonymous()` (`role_anonymous`)
4. Twig templates rendering Markdown prose cleanly with the built-in XSS-hardened `{{ ...|markdown }}` filter and auto-injected `theme.*` / `current_path` variables
5. `EditorialUrlProvider` implementing `EntityUrlProviderInterface` (`phrame.entity_url_provider`) so `/admin/content` automatically shows draft-aware **"View on site"** links
6. Route registration, `ModuleInterface` wiring, and an in-process PHPUnit test on `memory://` without `AdminModule`

> **Project-Local Setup in `phramecms/skeleton`:** Building this site inside a `phramecms/skeleton` project instead of a standalone Composer package? `skeleton/composer.json` already depends on `phramecms/cms` (providing `phramecms/entity`, `phramecms/routing`, and `phramecms/theme`) and maps `"Modules\\": "modules/"` in PSR-4. Place these classes under `modules/Site/` (for example, `Modules\Site\Http\ArticleController`, `Modules\Site\Url\SiteUrlProvider`, `Modules\Site\Routing\SiteRouteProvider`, `Modules\Site\SiteModule`) with templates in `modules/Site/templates/`, and register `Modules\Site\SiteModule::class` in `config/modules.php` (copied from `config/modules.php.example` by `./bin/phrame site:install`).

---

## Step 1: Define the Content Schema (`content/author` and `content/article`)

The examples below assume two bundles under the `content` entity type:

- **`content/author`**: `name` (`string`, required), `slug` (`slug`, required, `unique: true`, `indexed: true`, `maxLength: 120`), `bio` (`text`, `format: "markdown"`)
- **`content/article`**: `title` (`string`, required), `slug` (`slug`, required, `unique: true`, `indexed: true`, `maxLength: 120`), `summary` (`string`), `body` (`text`, `format: "markdown"`, required), `category` (`string`, `indexed: true`), `published_at` (`datetime`, `indexed: true`), `author` (`entity_reference` targeting `content/author`, `indexed: true`)

You can apply the entire schema atomically via `schema.apply` (see [Content Modeling & Field Types Reference](../reference/content-modeling-field-types.md) for all 12 built-in field types and options):

```json
{
  "entity_types": [
    { "id": "content", "label": "Content" }
  ],
  "bundles": [
    { "entity_type": "content", "id": "author", "label": "Author", "label_template": "{name}" },
    { "entity_type": "content", "id": "article", "label": "Article", "label_template": "{title}" }
  ],
  "fields": [
    {
      "entity_type": "content",
      "name": "name",
      "type": "string",
      "instances": [
        { "bundle": "author", "label": "Name", "required": true, "weight": 0 }
      ]
    },
    {
      "entity_type": "content",
      "name": "title",
      "type": "string",
      "instances": [
        { "bundle": "article", "label": "Title", "required": true, "weight": 0 }
      ]
    },
    {
      "entity_type": "content",
      "name": "slug",
      "type": "slug",
      "settings": { "indexed": true, "maxLength": 120 },
      "instances": [
        { "bundle": "author", "label": "Slug", "required": true, "constraints": { "unique": true }, "weight": 10 },
        { "bundle": "article", "label": "Slug", "required": true, "constraints": { "unique": true }, "weight": 10 }
      ]
    },
    {
      "entity_type": "content",
      "name": "summary",
      "type": "string",
      "instances": [
        { "bundle": "article", "label": "Summary", "required": false, "weight": 20 }
      ]
    },
    {
      "entity_type": "content",
      "name": "bio",
      "type": "text",
      "settings": { "format": "markdown" },
      "instances": [
        { "bundle": "author", "label": "Bio", "required": false, "weight": 20 }
      ]
    },
    {
      "entity_type": "content",
      "name": "body",
      "type": "text",
      "settings": { "format": "markdown" },
      "instances": [
        { "bundle": "article", "label": "Body", "required": true, "weight": 30 }
      ]
    },
    {
      "entity_type": "content",
      "name": "category",
      "type": "string",
      "settings": { "indexed": true },
      "instances": [
        { "bundle": "article", "label": "Category", "required": false, "weight": 40 }
      ]
    },
    {
      "entity_type": "content",
      "name": "published_at",
      "type": "datetime",
      "settings": { "indexed": true },
      "instances": [
        { "bundle": "article", "label": "Published At", "required": false, "weight": 50 }
      ]
    },
    {
      "entity_type": "content",
      "name": "author",
      "type": "entity_reference",
      "settings": { "target_entity_type": "content", "target_bundles": ["author"], "indexed": true },
      "instances": [
        { "bundle": "article", "label": "Author", "required": false, "weight": 60 }
      ]
    }
  ]
}
```

> **Performance tip (`settings.indexed: true`):** Any field you filter or sort on in public controllers (`slug`, `category`, `published_at`, `author`) should declare `"settings": {"indexed": true}` (`string`, `slug`, and `email` default to `maxLength <= 255` and qualify automatically, while indexed `url` fields require an explicit `"maxLength"` `<= 255` to fit the `VARCHAR(255)` index column). `SqlEntityQueryPlanner` compiles queries over base entity columns and indexed fields directly into parameterized SQL (`phrame_entity_field_index`) instead of falling back to in-memory PHP evaluation.

---

## Step 2: Query Published Content with `EntityRepositoryInterface` and `EntityQuery`

In server-side PHP controllers, the canonical read contract is `PhrameCms\Entity\Contract\EntityRepositoryInterface`:

- `list(EntityQuery $query): EntityPage` — returns an immutable `EntityPage` (`$page->items`, `$page->total`, `$page->limit`, `$page->offset`), where each item is an `EntityRecord` (`$record->id`, `$record->state`, `$record->fields`, `$record->createdAt`, `$record->updatedAt`, `$record->displayLabel()`).
- `findById(string $id): ?EntityRecord` — loads a single `EntityRecord` by ID (or `null` when absent).

### `EntityQuery` Filter & Sort Quick Reference

`PhrameCms\Entity\Model\EntityQuery` accepts:

```php
new EntityQuery(
    entityType: 'content',
    bundle: 'article',
    filters: [...],   // array<string, mixed>
    sort: [...],      // list<array{field: string, direction: 'asc'|'desc'}>
    limit: 12,        // int >= 1 (default: 50)
    offset: 0,        // int >= 0 (default: 0)
    state: WorkflowState::Published, // ?WorkflowState (ALWAYS set on public routes!)
);
```

- **Always set `state: WorkflowState::Published` on public routes**: omitting `state` returns entities in all workflow states (`draft`, `in_review`, `published`, `archived`).
- **Supported `filters` forms** (`EntityFilterNormalizer`):
  - Exact match: `'slug' => 'hello-phrame'` or `'category' => 'guides'`
  - List membership (`IN`): `'id' => ['ent_1', 'ent_2']` or `'category' => ['guides', 'releases']`
  - Operator map: `'published_at' => ['gte' => '2026-01-01T00:00:00Z']`, `'title' => ['contains' => 'twig']`, `'category' => ['neq' => 'internal']` (operators: `=`/`eq`, `!=`/`neq`, `<`/`lt`, `<=`/`lte`, `>`/`gt`, `>=`/`gte`, `in`, `contains`)
- **Base entity columns** accepted in `filters` and `sort`: `id`, `entity_type`, `bundle`, `revision_id`, `state`, `created_at`, `updated_at`, `created_by`, `updated_by` (camelCase aliases such as `createdAt`/`updatedAt` are also supported).
- **Deterministic tie-breaking**: When sort clauses tie (or `sort` is empty), results are ordered deterministically by `id ASC`.

### Resolving `entity_reference` Relations Without N+1 Queries

An `entity_reference` field stores raw target entity ID string(s): a `?string` when `cardinality === 1`, or `list<string>` when multi-value.

- **On list pages**, collect all referenced IDs from `$page->items` and load them in **one** `EntityRepositoryInterface::list()` call using `filters: ['id' => $uniqueIds]` and `state: WorkflowState::Published`, then index the result by `$record->id`.
- **On detail pages**, call `$this->entities->findById($authorId)` and verify `$author->state === WorkflowState::Published` so unpublished referenced records never leak onto public pages.
- **For reverse lookups** (for example, all published articles written by a given author), query the referencing bundle with `filters: ['author' => $author->id]` and `state: WorkflowState::Published`.

Create `src/Http/ArticleController.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialSite\Http;

use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Theme\Contract\HtmlResponderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ArticleController
{
    private const int PER_PAGE = 12;

    public function __construct(
        private EntityRepositoryInterface $entities,
        private HtmlResponderInterface $responder,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();
        $rawCategory = $queryParams['category'] ?? null;
        $category = is_string($rawCategory) && trim($rawCategory) !== ''
            ? trim($rawCategory)
            : null;

        $rawPage = $queryParams['page'] ?? '1';
        $pageNumber = is_scalar($rawPage) ? max(1, (int) $rawPage) : 1;
        $offset = ($pageNumber - 1) * self::PER_PAGE;

        $filters = [];
        if ($category !== null) {
            $filters['category'] = $category;
        }

        $page = $this->entities->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: $filters,
            sort: [
                ['field' => 'published_at', 'direction' => 'desc'],
                ['field' => 'created_at', 'direction' => 'desc'],
            ],
            limit: self::PER_PAGE,
            offset: $offset,
            state: WorkflowState::Published,
        ));

        $authorsById = $this->loadPublishedAuthors($page->items);
        $totalPages = max(1, (int) ceil($page->total / $page->limit));

        return $this->responder->html(
            template: 'articles/index.html.twig',
            context: [
                'page_title' => $category !== null ? sprintf('Articles: %s', $category) : 'Articles',
                'articles' => $page->items,
                'authors_by_id' => $authorsById,
                'active_category' => $category,
                'pagination' => [
                    'page' => $pageNumber,
                    'total' => $page->total,
                    'total_pages' => $totalPages,
                    'has_prev' => $pageNumber > 1,
                    'has_next' => $pageNumber < $totalPages,
                ],
            ],
            currentPath: $request->getUri()->getPath(),
        );
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        $slug = is_array($params) && is_string($params['slug'] ?? null)
            ? trim($params['slug'])
            : '';

        if ($slug === '') {
            return $this->renderNotFound($path);
        }

        $result = $this->entities->list(new EntityQuery(
            entityType: 'content',
            bundle: 'article',
            filters: ['slug' => $slug],
            limit: 1,
            state: WorkflowState::Published,
        ));

        $article = $result->items[0] ?? null;
        if ($article === null) {
            return $this->renderNotFound($path);
        }

        $author = null;
        $authorId = $article->fields['author'] ?? null;
        if (is_string($authorId) && $authorId !== '') {
            $candidate = $this->entities->findById($authorId);
            if ($candidate !== null && $candidate->state === WorkflowState::Published) {
                $author = $candidate;
            }
        }

        return $this->responder->html(
            template: 'articles/show.html.twig',
            context: [
                'page_title' => $article->displayLabel(),
                'article' => $article,
                'author' => $author,
            ],
            currentPath: $path,
        );
    }

    /**
     * Batch-loads all referenced published authors in a single EntityQuery (no N+1).
     *
     * @param list<EntityRecord> $articles
     *
     * @return array<string, EntityRecord>
     */
    private function loadPublishedAuthors(array $articles): array
    {
        $authorIds = [];
        foreach ($articles as $article) {
            $authorId = $article->fields['author'] ?? null;
            if (is_string($authorId) && $authorId !== '') {
                $authorIds[$authorId] = true;
            }
        }

        if ($authorIds === []) {
            return [];
        }

        $ids = array_keys($authorIds);
        $authorPage = $this->entities->list(new EntityQuery(
            entityType: 'content',
            bundle: 'author',
            filters: ['id' => $ids],
            limit: count($ids),
            state: WorkflowState::Published,
        ));

        $indexed = [];
        foreach ($authorPage->items as $author) {
            $indexed[$author->id] = $author;
        }

        return $indexed;
    }

    private function renderNotFound(string $path): ResponseInterface
    {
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

> **Multi-value `entity_reference` fields:** If a field such as `tags` has `cardinality: -1` (unlimited) or `> 1`, `$article->fields['tags']` is a `list<string>`. Flatten all tag IDs across `$page->items` into the same `array_keys($tagIds)` set and resolve them with one `EntityQuery(..., filters: ['id' => $ids], limit: count($ids), state: WorkflowState::Published)` call.

### Alternative: RBAC-Enforced Public Reads via `OperationBus` + `role_anonymous`

`EntityRepositoryInterface` is fast, strongly typed, and ideal for trusted server-side site controllers that explicitly enforce `WorkflowState::Published`.

If you prefer **runtime RBAC enforcement** — so administrators can enable or disable public access to individual bundles through `role_anonymous` (`entity.<type>.<bundle>.read_published`) without redeploying PHP code, and so unauthorized read attempts are written to `phrame_audit_log` — execute `entity.list` (or `entity.get`) through `OperationBus` using `AuthenticatedActor::anonymous()`:

```php
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\User\Security\AuthenticatedActor;

$correlationId = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);
$result = $this->operationBus->execute(new OperationRequest(
    operation: 'entity.list',
    input: [
        'entity_type' => 'content',
        'bundle' => 'article',
        'state' => 'published',
        'sort' => [['field' => 'published_at', 'direction' => 'desc']],
        'limit' => 12,
        'offset' => 0,
    ],
    context: new ExecutionContext(
        actor: AuthenticatedActor::anonymous(),
        correlationId: is_string($correlationId) && $correlationId !== '' ? $correlationId : 'site-read',
    ),
));

/** @var list<array<string, mixed>> $items */
$items = $result->data['items'];
```

Two important notes when using `OperationBus` for public reads:

1. **Grant `role_anonymous` explicitly**: `./bin/phrame site:install` pre-seeds `role_anonymous` with zero permissions (`permissions: []`, deny-by-default). Grant `entity.content.article.read_published` (and `entity.content.author.read_published` if resolving authors) either in **`/admin/roles`** (which provides safe `*.read_published` checkboxes plus an **Initialize Anonymous Role (`role_anonymous`)** button if the role is absent) or via `role.update` (MCP tool `role_update`):

   ```bash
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

   If `role_anonymous` does not yet exist (for example, on an upgraded database or custom kernel without `site:install`), call `role.create` (MCP tool `role_create`) with **`"id": "role_anonymous"`** explicitly — omitting `"id"` generates a random `role_<hex>` ID that `AuthenticatedActor::anonymous()` never resolves. When only `read_published` is granted, `EntityListOperation` and `EntityGetOperation` enforce `WorkflowState::Published` automatically. See [Users, RBAC, and AI Agent Tokens](../guides/users-rbac-tokens.md#anonymous-public-reads-role_anonymous--optional_auth) for full Admin UI, CLI, and MCP examples.
2. **Zero audit-table write amplification by default**: With `PHRAME_AUDIT_READS=0` (the default), successful read-only (`mutatesState: false`) calls through `OperationBus` do **not** write rows to `phrame_audit_log`, while authorization denials (`AuthorizationException`) and execution failures are still audited. See [Users, RBAC, and AI Agent Tokens](../guides/users-rbac-tokens.md#immutable-audit-trail) and [Environment Variables Reference](../reference/env-vars.md).

---

## Step 3: Render Markdown Content with the Built-In `|markdown` Filter

`ThemeModule` automatically registers the built-in `markdown` Twig filter (`PhrameCms\Theme\Bridge\MarkdownFilterProvider` backed by `CommonMarkRenderer`) across both `site` and `admin` renderer scopes.

What `{{ value|markdown }}` provides out of the box:

- **CommonMark + GFM extensions**: headings, lists, blockquotes, fenced code blocks, autolinks, strikethrough (`~~text~~`), and tables.
- **XSS-hardened by default**: raw HTML tags in Markdown input are stripped (`HtmlFilter::STRIP`), unsafe link and image URL schemes (`javascript:`, `vbscript:`, `file:`, `data:`) are neutralized/removed, nesting depth is capped (`32`), and `null`, empty strings, or unsupported values safely coerce to `''`.
- **Safe HTML output (`isSafeHtml: true`)**: Twig treats the filter's return value as already sanitized HTML — **never** chain `|raw` after `|markdown`.

Create `templates/layout.html.twig` (using auto-injected `theme.*` and `current_path` variables):

```twig
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ page_title|default(theme.site_name) }} — {{ theme.site_name }}</title>
    <link rel="icon" type="image/svg+xml" href="/theme/assets/favicon.svg">
    {% for stylesheet in theme.stylesheets %}
        <link rel="stylesheet" href="{{ stylesheet }}">
    {% endfor %}
</head>
<body data-theme="{{ theme.id ?? 'none' }}">
    <header>
        <nav aria-label="Main navigation">
            <a href="/">{{ theme.site_name }}</a>
            <a href="/articles"{{ current_path starts with '/articles' ? ' aria-current="page"' : '' }}>Articles</a>
        </nav>
    </header>
    <main>
        {% block content %}{% endblock %}
    </main>
</body>
</html>
```

Create `templates/articles/index.html.twig`:

```twig
{% extends 'layout.html.twig' %}

{% block content %}
    <h1>{{ active_category is not null ? 'Category: ' ~ active_category : 'Articles' }}</h1>

    {% if articles is empty %}
        <p>No published articles yet.</p>
    {% else %}
        <ul class="article-list">
            {% for article in articles %}
                {% set author_id = article.fields.author|default('') %}
                {% set author = author_id is not empty and authors_by_id[author_id] is defined ? authors_by_id[author_id] : null %}
                <li>
                    <h2>
                        <a href="/articles/{{ article.fields.slug|url_encode }}">{{ article.fields.title }}</a>
                    </h2>
                    {% if author is not null %}
                        <p class="byline">By {{ author.fields.name }}</p>
                    {% endif %}
                    {% if article.fields.summary is defined and article.fields.summary %}
                        <p>{{ article.fields.summary }}</p>
                    {% endif %}
                </li>
            {% endfor %}
        </ul>

        {% if pagination.total_pages > 1 %}
            <nav class="pagination" aria-label="Pagination">
                {% if pagination.has_prev %}
                    <a href="/articles?page={{ pagination.page - 1 }}{{ active_category is not null ? '&category=' ~ active_category|url_encode : '' }}">Previous</a>
                {% endif %}
                <span>Page {{ pagination.page }} of {{ pagination.total_pages }}</span>
                {% if pagination.has_next %}
                    <a href="/articles?page={{ pagination.page + 1 }}{{ active_category is not null ? '&category=' ~ active_category|url_encode : '' }}">Next</a>
                {% endif %}
            </nav>
        {% endif %}
    {% endif %}
{% endblock %}
```

Create `templates/articles/show.html.twig`:

```twig
{% extends 'layout.html.twig' %}

{% block content %}
    <article>
        <header>
            <h1>{{ article.fields.title }}</h1>
            {% if author is not null %}
                <p class="byline">By {{ author.fields.name }}</p>
            {% endif %}
        </header>

        <div class="prose">
            {{ article.fields.body|markdown }}
        </div>
    </article>
{% endblock %}
```

> **Remember `strict_variables: true`:** Because `TwigTemplateRenderer` enables strict variables, always check optional fields with `is defined` or `|default(...)` (for example, `article.fields.summary is defined and article.fields.summary` or `article.fields.author|default('')`) instead of assuming optional keys exist on `$record->fields`.

---

## Step 4: Register Draft-Aware `EntityUrlProviderInterface` Links

Implement `PhrameCms\Entity\Contract\EntityUrlProviderInterface` (`phrame.entity_url_provider`) so PhrameCMS knows the canonical public URL for every `content/article` entity.

When `phramecms/admin` is installed, `ContentAdminController` resolves every row and edit-page URL through `EntityUrlResolver::resolve()` (sanitized by `SafeUrlValidator::sanitizeUrl()`) and automatically displays a **"View on site"** link whenever a non-null URL is returned. Returning `null` for non-published states ensures editors never get broken 404 links for drafts:

Create `src/Url/EditorialUrlProvider.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialSite\Url;

use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\Workflow\WorkflowState;

final readonly class EditorialUrlProvider implements EntityUrlProviderInterface
{
    /**
     * @param array<string, mixed> $fields
     */
    public function resolveUrl(
        string $entityType,
        string $bundle,
        string $id,
        array $fields,
        string $state,
    ): ?string {
        if ($entityType !== 'content' || $bundle !== 'article') {
            return null;
        }

        // Draft-aware: only published articles have a public route.
        // Return a dedicated authenticated preview path here if your site supports draft previews.
        if ($state !== WorkflowState::Published->value) {
            return null;
        }

        $slug = is_string($fields['slug'] ?? null) ? trim($fields['slug']) : '';

        return $slug !== '' ? '/articles/' . rawurlencode($slug) : null;
    }
}
```

> **Tip:** You can also inject `PhrameCms\Entity\Url\EntityUrlResolver` into your own public controllers or sitemap generators and call `$resolver->resolveForRecord($article)` so URL rules live in a single place.

---

## Step 5: Register Routes and Wire the Module

Create `src/Routing/EditorialRouteProvider.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialSite\Routing;

use Acme\EditorialSite\Http\ArticleController;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class EditorialRouteProvider implements RouteProviderInterface
{
    public function __construct(
        private ArticleController $articles,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'editorial.articles.index',
            methods: ['GET'],
            path: '/articles',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->articles->index($r),
            meta: ['public' => true],
        ));

        $routes->add(new Route(
            name: 'editorial.articles.show',
            methods: ['GET'],
            path: '/articles/{slug}',
            handler: fn(ServerRequestInterface $r): ResponseInterface => $this->articles->show($r),
            requirements: ['slug' => '[a-z0-9-]+'],
            meta: ['public' => true],
        ));
    }
}
```

Create `src/EditorialSiteModule.php` (assuming you also have `EditorialSiteTheme` implementing `SiteThemeInterface` and `templates/404.html.twig` as shown in [Standalone Composer-Packaged Public Site Theme](standalone-public-site-theme.md)):

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialSite;

use Acme\EditorialSite\Http\ArticleController;
use Acme\EditorialSite\Routing\EditorialRouteProvider;
use Acme\EditorialSite\Url\EditorialUrlProvider;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Entity\Contract\EntityUrlProviderInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Contract\SiteThemeInterface;
use PhrameCms\Theme\ThemeModule;
use Psr\Container\ContainerInterface;

final readonly class EditorialSiteModule implements ModuleInterface
{
    public const string NAME = 'acme.editorial_site';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [
            EntityModule::NAME,
            RoutingModule::NAME,
            ThemeModule::NAME,
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->autowire(EditorialSiteTheme::class, [SiteThemeInterface::SERVICE_TAG]);
        $builder->autowire(EditorialUrlProvider::class, [EntityUrlProviderInterface::SERVICE_TAG]);
        $builder->autowire(ArticleController::class);
        $builder->autowire(EditorialRouteProvider::class, [RouteProviderInterface::SERVICE_TAG]);
    }

    public function boot(ContainerInterface $container): void {}
}
```

---

## Step 6: Verify End-to-End In-Process with PHPUnit

Boot `Kernel` on `DatabaseModule('memory://')` with zero external database server and zero `AdminModule` dependency to verify filtering, author resolution, XSS-hardened Markdown rendering, draft hiding, and `EntityUrlResolver`:

```php
<?php

declare(strict_types=1);

namespace Acme\EditorialSite\Tests;

use Acme\EditorialSite\EditorialSiteModule;
use Acme\EditorialSite\EditorialSiteTheme;
use Nyholm\Psr7\ServerRequest;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Entity\Contract\EntityRepositoryInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Entity\Url\EntityUrlResolver;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\ThemeModule;
use PHPUnit\Framework\TestCase;

final class DataDrivenPublicSiteTest extends TestCase
{
    public function testPublishedArticlesFilterResolveAuthorsRenderMarkdownAndResolveUrls(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new EntityModule(),
            new RoutingModule(),
            new ThemeModule(
                defaultSiteTheme: EditorialSiteTheme::ID,
                defaultSiteName: 'Acme Journal',
            ),
            new EditorialSiteModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $container->getTyped(SchemaInstallRunner::class, SchemaInstallRunner::class)->installAll();

        $schema = $container->getTyped(EntitySchemaRegistryInterface::class, EntitySchemaRegistryInterface::class);
        $entities = $container->getTyped(EntityRepositoryInterface::class, EntityRepositoryInterface::class);
        $urlResolver = $container->getTyped(EntityUrlResolver::class, EntityUrlResolver::class);
        $http = $container->getTyped(HttpKernel::class, HttpKernel::class);

        // 1. Register minimal content/author and content/article schema
        $schema->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $schema->saveBundle(new BundleDefinition('content', 'author', 'Author', labelTemplate: '{name}'));
        $schema->saveBundle(new BundleDefinition('content', 'article', 'Article', labelTemplate: '{title}'));

        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'name', 'string'));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'slug', 'slug', settings: ['indexed' => true, 'maxLength' => 120]));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'summary', 'string'));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'body', 'text', settings: ['format' => 'markdown']));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'category', 'string', settings: ['indexed' => true]));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'published_at', 'datetime', settings: ['indexed' => true]));
        $schema->saveFieldStorage(new FieldStorageDefinition('content', 'author', 'entity_reference', settings: [
            'target_entity_type' => 'content',
            'target_bundles' => ['author'],
            'indexed' => true,
        ]));

        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'author', 'name', 'Name', required: true));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'author', 'slug', 'Slug', required: true, constraints: ['unique' => true]));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', required: true));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'slug', 'Slug', required: true, constraints: ['unique' => true]));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'summary', 'Summary'));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'body', 'Body', required: true));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'category', 'Category'));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'published_at', 'Published At'));
        $schema->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'author', 'Author'));

        // 2. Seed a published author, a published article, and a draft article
        $author = $entities->create(
            entityType: 'content',
            bundle: 'author',
            fields: ['name' => 'Ada Lovelace', 'slug' => 'ada-lovelace'],
            actorId: 'usr_seed',
            actorType: ActorType::System,
            state: WorkflowState::Published,
        );

        $published = $entities->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'Hello PhrameCMS',
                'slug' => 'hello-phramecms',
                'summary' => 'Database-backed public site.',
                'body' => "## Intro\n\nBuilt with **PhrameCMS**.\n\n<script>alert('xss')</script>",
                'category' => 'guides',
                'published_at' => '2026-06-01T09:00:00Z',
                'author' => $author->id,
            ],
            actorId: 'usr_seed',
            actorType: ActorType::System,
            state: WorkflowState::Published,
        );

        $draft = $entities->create(
            entityType: 'content',
            bundle: 'article',
            fields: [
                'title' => 'Unpublished Draft',
                'slug' => 'unpublished-draft',
                'body' => 'Should never appear on public routes.',
                'category' => 'guides',
                'author' => $author->id,
            ],
            actorId: 'usr_seed',
            actorType: ActorType::System,
            state: WorkflowState::Draft,
        );

        // 3. List page shows published article + resolved author, hides draft, highlights active nav
        $listResponse = $http->handle(new ServerRequest('GET', '/articles?category=guides'));
        self::assertSame(200, $listResponse->getStatusCode());
        $listHtml = (string) $listResponse->getBody();
        self::assertStringContainsString('Hello PhrameCMS', $listHtml);
        self::assertStringContainsString('By Ada Lovelace', $listHtml);
        self::assertStringContainsString('aria-current="page"', $listHtml);
        self::assertStringNotContainsString('Unpublished Draft', $listHtml);

        // 4. Detail page renders sanitized Markdown HTML (XSS script stripped)
        $detailResponse = $http->handle(new ServerRequest('GET', '/articles/hello-phramecms'));
        self::assertSame(200, $detailResponse->getStatusCode());
        $detailHtml = (string) $detailResponse->getBody();
        self::assertStringContainsString('<h2>Intro</h2>', $detailHtml);
        self::assertStringContainsString('<strong>PhrameCMS</strong>', $detailHtml);
        self::assertStringNotContainsString('<script>', $detailHtml);
        self::assertStringContainsString('By Ada Lovelace', $detailHtml);

        // 5. Draft article returns 404 on the public site
        $draftResponse = $http->handle(new ServerRequest('GET', '/articles/unpublished-draft'));
        self::assertSame(404, $draftResponse->getStatusCode());

        // 6. EntityUrlResolver is draft-aware for Admin UI "View on site" links
        self::assertSame('/articles/hello-phramecms', $urlResolver->resolveForRecord($published));
        self::assertNull($urlResolver->resolveForRecord($draft));
    }
}
```

## Related Documentation

- [Standalone Composer-Packaged Public Site Theme](standalone-public-site-theme.md) — `SiteThemeInterface`, auto-injected Twig variables (`theme.*`, `current_path`), `strict_variables: true`, and `favicon.svg`.
- [Content Modeling & Field Types Reference](../reference/content-modeling-field-types.md) — Built-in field types, `settings.indexed`, `entity.list` operators, and `schema.apply`.
- [Service Tags Reference](../reference/service-tags.md) — Registration details for `phrame.entity_url_provider`, `phrame.site_theme`, and `phrame.template_filter_provider`.
- [Users, RBAC, and AI Agent Tokens](../guides/users-rbac-tokens.md) — Configuring `role_anonymous` and `PHRAME_AUDIT_READS` behavior.
- [CSRF-Protected Public Web Form](csrf-protected-public-web-form.md) — Add interactive `phramecms/form` forms inside your public theme.
