---
title: "Custom Field Type and Form Widget"
slug: custom-field-type-and-widget
category: content-modeling
difficulty: intermediate
weight: 10
summary: "Build a structured money FieldTypeInterface with a shared FieldFormWidgetInterface (phrame.field_widget), Admin and public site Twig template namespaces, module registration, and an in-process PHPUnit test."
prerequisites: "PHP 8.5, Composer, and a working PhrameCMS project or module package."
packages_used:
  - phramecms/core
  - phramecms/entity
  - phramecms/theme
  - phramecms/form
  - phramecms/admin
related:
  - guide/custom-modules
  - reference/service-tags
  - recipe/csrf-protected-public-web-form
---

# Custom Field Type and Form Widget

This recipe builds a complete `money` field type (`{ amount_cents: int, currency: string }`) that works seamlessly across `field_storage.create`, compiled bundle JSON Schemas, JSON:API, MCP, `/admin/content` forms, and public `phramecms/form` forms with a dedicated Twig widget partial.

## What You Will Build

1. `MoneyFieldType` implementing `FieldTypeInterface` (`phrame.field_type`)
2. `MoneyFieldWidget` implementing `PhrameCms\Form\Contract\FieldFormWidgetInterface` (`phrame.field_widget`)
3. `CommerceAdminTemplateNamespaceProvider` (`phrame.admin_template_namespace`) and `CommerceSiteTemplateNamespaceProvider` (`phrame.site_template_namespace`) so `@acme_commerce/widgets/money.html.twig` resolves on both `/admin` and public site forms
4. `@acme_commerce/widgets/money.html.twig` Twig widget partial using `field.input_id` and `field.input_name`
5. `CommerceModule` wiring all module services with `ModuleInterface`
6. An in-process PHPUnit test verifying schema compilation, entity persistence, and form coercion + rendering

---

## Step 1: Implement `FieldTypeInterface`

Create `src/Field/MoneyFieldType.php`. A custom field type defines its machine name, compiled JSON Schema fragment, domain validation, and storage normalization:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Field;

use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;

final readonly class MoneyFieldType implements FieldTypeInterface
{
    public const string TYPE = 'money';

    public function type(): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    public function jsonSchema(FieldStorageDefinition $storage, FieldInstanceDefinition $instance): array
    {
        $schema = [
            'type' => 'object',
            'required' => ['amount_cents', 'currency'],
            'properties' => [
                'amount_cents' => ['type' => 'integer', 'minimum' => 0],
                'currency' => ['type' => 'string', 'pattern' => '^[A-Z]{3}$'],
            ],
            'additionalProperties' => false,
        ];

        $allowedCurrencies = $instance->constraints['currencies'] ?? $storage->settings['currencies'] ?? null;
        if (is_array($allowedCurrencies) && $allowedCurrencies !== []) {
            $schema['properties']['currency']['enum'] = array_values($allowedCurrencies);
        }

        return $schema;
    }

    public function validate(
        mixed $value,
        FieldStorageDefinition $storage,
        FieldInstanceDefinition $instance,
    ): ValidationResult {
        if (!is_array($value)) {
            return ValidationResult::invalid([
                new ValidationError('', 'Money value must be an object with amount_cents and currency.', 'type'),
            ]);
        }

        $errors = [];

        if (!is_int($value['amount_cents'] ?? null) || $value['amount_cents'] < 0) {
            $errors[] = new ValidationError('/amount_cents', 'amount_cents must be a non-negative integer.', 'minimum');
        }

        $currency = $value['currency'] ?? null;
        if (!is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            $errors[] = new ValidationError('/currency', 'currency must be a 3-letter ISO-4217 code (e.g. USD).', 'pattern');
        }

        return $errors === [] ? ValidationResult::valid() : ValidationResult::invalid($errors);
    }

    public function normalize(mixed $value, FieldStorageDefinition $storage): mixed
    {
        if (!is_array($value)) {
            return $value;
        }

        return [
            'amount_cents' => (int) ($value['amount_cents'] ?? 0),
            'currency' => strtoupper(trim((string) ($value['currency'] ?? ''))),
        ];
    }

    public function denormalize(mixed $value, FieldStorageDefinition $storage): mixed
    {
        return $value;
    }
}
```

---

## Step 2: Implement `FieldFormWidgetInterface`

Create `src/Form/MoneyFieldWidget.php`. `SchemaFormMapper` and `FormViewBuilder` in `phramecms/form` resolve services tagged `FieldFormWidgetInterface::SERVICE_TAG` (`phrame.field_widget`) in descending priority order; the first matching widget handles HTML rendering, form formatting, and `POST` coercion across both public site forms and `/admin/content`:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Form;

use Acme\Commerce\Field\MoneyFieldType;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FieldCoercionResult;
use PhrameCms\Form\FormFieldDescriptor;

final readonly class MoneyFieldWidget implements FieldFormWidgetInterface
{
    public function supports(string $fieldType): bool
    {
        return $fieldType === MoneyFieldType::TYPE;
    }

    public function inputType(
        ?FieldStorageDefinition $storage = null,
        ?FieldInstanceDefinition $instance = null,
    ): string {
        // Must be one of FormFieldDescriptor::INPUT_TYPES
        return 'text';
    }

    public function template(): ?string
    {
        return '@acme_commerce/widgets/money.html.twig';
    }

    public function coerce(mixed $rawValue, FormFieldDescriptor $descriptor, string $path): FieldCoercionResult
    {
        if (!is_string($rawValue) || trim($rawValue) === '') {
            return FieldCoercionResult::empty();
        }

        $trimmed = trim($rawValue);
        if (preg_match('/\A(\d+)(?:\.(\d{2}))?\s+([A-Za-z]{3})\z/', $trimmed, $matches) !== 1) {
            return FieldCoercionResult::errors([
                new ValidationError(
                    path: $path,
                    message: 'Enter a price as "19.99 USD" or "25 EUR".',
                    keyword: 'format',
                ),
            ]);
        }

        $whole = (int) $matches[1];
        $cents = $matches[2] !== '' ? (int) $matches[2] : 0;

        return FieldCoercionResult::value([
            'amount_cents' => ($whole * 100) + $cents,
            'currency' => strtoupper($matches[3]),
        ]);
    }

    public function formatForForm(mixed $value, FormFieldDescriptor $descriptor): ?string
    {
        if (
            is_array($value)
            && is_int($value['amount_cents'] ?? null)
            && is_string($value['currency'] ?? null)
        ) {
            return sprintf(
                '%d.%02d %s',
                intdiv($value['amount_cents'], 100),
                $value['amount_cents'] % 100,
                $value['currency'],
            );
        }

        return is_string($value) ? $value : '';
    }
}
```

> **Scoped and presentation-only widgets:**
> - If a widget should apply only in one surface (for example, `'admin'` only or `'site'` only) or depend on field metadata such as `$context->textFormat`, implement `PhrameCms\Form\Contract\ContextAwareFieldFormWidgetInterface` (`supportsContext(FieldWidgetContext $context): bool`) and return `false` from `supports(string $fieldType)`.
> - If a widget customizes only the HTML presentation and wants `SchemaFormMapper`'s built-in type coercion, return `FieldCoercionResult::delegate()` from `coerce()` and `null` from `formatForForm()`.

---

## Step 3: Add the Twig Template Namespaces & Widget Partial

Register your module-scoped Twig namespace (matching `/\A[a-z][a-z0-9_]*\z/`, excluding reserved `admin_base`) on each surface with a small dedicated provider class. Because `AdminTemplateNamespaceProviderInterface` and `SiteTemplateNamespaceProviderInterface` each declare a distinct `SERVICE_TAG` constant, keep them as separate classes pointing at the same `templates/` directory (avoiding PHP constant-inheritance ambiguity while keeping Admin and public site surfaces cleanly decoupled):

Create `src/Theme/CommerceAdminTemplateNamespaceProvider.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Theme;

use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;

final readonly class CommerceAdminTemplateNamespaceProvider implements AdminTemplateNamespaceProviderInterface
{
    /** @return array<string, string> */
    public function namespaces(): array
    {
        return [
            'acme_commerce' => dirname(__DIR__, 2) . '/templates',
        ];
    }
}
```

Create `src/Theme/CommerceSiteTemplateNamespaceProvider.php`:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Theme;

use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;

final readonly class CommerceSiteTemplateNamespaceProvider implements SiteTemplateNamespaceProviderInterface
{
    /** @return array<string, string> */
    public function namespaces(): array
    {
        return [
            'acme_commerce' => dirname(__DIR__, 2) . '/templates',
        ];
    }
}
```

Create `templates/widgets/money.html.twig`. When `partials/form_fields.html.twig` (Admin UI) or `@form/fields.html.twig` (public site forms) renders a custom widget, it executes `{% include field.widget_template with { field: field } only %}` and renders `field.description` and `field.errors` automatically right after your partial. Use `{{ field.input_id }}` and `{{ field.input_name }}` so the widget works in both `fields[...]` Admin forms and unprefixed public forms:

```twig
<label class="form-label" for="{{ field.input_id }}">
    {{ field.label }}
    {% if field.required %}<span class="form-required" aria-hidden="true">*</span>{% endif %}
</label>
<input
    class="form-input"
    id="{{ field.input_id }}"
    type="{{ field.input_type }}"
    name="{{ field.input_name }}"
    value="{{ field.value }}"
    placeholder="19.99 USD"
    autocomplete="off"
    {% if field.required %}required{% endif %}
>
```

> **Override support:** Site owners can override this partial without editing `vendor/` by placing a file at `templates/admin/modules/acme_commerce/widgets/money.html.twig` (for Admin forms) or `templates/site/modules/acme_commerce/widgets/money.html.twig` (for public site forms).

---

## Step 4: Wire Everything in `ModuleInterface`

Create `src/CommerceModule.php` and register it in `config/modules.php` (or via Composer `extra.phramecms.modules`):

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce;

use Acme\Commerce\Field\MoneyFieldType;
use Acme\Commerce\Form\MoneyFieldWidget;
use Acme\Commerce\Theme\CommerceAdminTemplateNamespaceProvider;
use Acme\Commerce\Theme\CommerceSiteTemplateNamespaceProvider;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Admin\Contract\AdminTemplateNamespaceProviderInterface;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Entity\Contract\FieldTypeInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\Contract\FieldFormWidgetInterface;
use PhrameCms\Form\FormModule;
use PhrameCms\Theme\Contract\SiteTemplateNamespaceProviderInterface;
use PhrameCms\Theme\ThemeModule;
use Psr\Container\ContainerInterface;

final readonly class CommerceModule implements ModuleInterface
{
    public const string NAME = 'acme.commerce';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [EntityModule::NAME, ThemeModule::NAME, FormModule::NAME, AdminModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->autowire(MoneyFieldType::class, [FieldTypeInterface::SERVICE_TAG]);
        $builder->autowire(
            CommerceAdminTemplateNamespaceProvider::class,
            [AdminTemplateNamespaceProviderInterface::SERVICE_TAG],
        );
        $builder->autowire(
            CommerceSiteTemplateNamespaceProvider::class,
            [SiteTemplateNamespaceProviderInterface::SERVICE_TAG],
        );

        $builder->autowire(MoneyFieldWidget::class);
        $builder->tag(MoneyFieldWidget::class, FieldFormWidgetInterface::SERVICE_TAG, priority: 10);
    }

    public function boot(ContainerInterface $container): void {}
}
```

Once registered, attach a `money` field to any bundle via CLI, MCP, or `/admin/schema`:

```bash
./bin/phrame op:run field_storage.create \
  --input='{"entity_type":"content","name":"price","type":"money","settings":{"currencies":["USD","EUR"]}}' \
  --scopes=schema.modify --json

./bin/phrame op:run field_instance.attach \
  --input='{"entity_type":"content","bundle":"product","field_name":"price","label":"Price","required":true}' \
  --scopes=schema.modify --json
```

---

## Step 5: Test Completely In-Process

Verify schema compilation, entity persistence, form coercion, and Twig rendering with zero external database servers:

```php
<?php

declare(strict_types=1);

namespace Acme\Commerce\Tests;

use Acme\Commerce\CommerceModule;
use PhrameCms\Admin\AdminModule;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Form\FormModule;
use PhrameCms\Form\FormViewBuilder;
use PhrameCms\Form\SchemaFormMapper;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\Theme\Contract\TemplateRendererInterface;
use PhrameCms\Theme\ThemeModule;
use PhrameCms\User\Security\AuthenticatedActor;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;

final class MoneyFieldTest extends TestCase
{
    public function testMoneyFieldTypeAndAdminWidgetEndToEnd(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory://'),
            new ConfigModule(),
            new RoutingModule(),
            new ThemeModule(),
            new UserModule(),
            new EntityModule(),
            new FormModule(),
            new AdminModule(),
            new CommerceModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $container->getTyped(SchemaInstallRunner::class, SchemaInstallRunner::class)->installAll();

        $bus = $container->getTyped(OperationBus::class, OperationBus::class);
        $admin = new AuthenticatedActor(id: 'usr_admin', type: ActorType::Human, scopes: ['*']);
        $ctx = new ExecutionContext(actor: $admin, correlationId: 'money-test');

        $bus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $bus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'product', 'label' => 'Product'], $ctx));
        $bus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'price', 'type' => 'money'], $ctx));
        $bus->execute(new OperationRequest('field_instance.attach', [
            'entity_type' => 'content',
            'bundle' => 'product',
            'field_name' => 'price',
            'label' => 'Price',
            'required' => true,
        ], $ctx));

        // 1. Verify Admin-scoped form coercion turns "19.99 usd" into canonical money object
        $compiler = $container->getTyped(BundleSchemaCompilerInterface::class, BundleSchemaCompilerInterface::class);
        $registry = $container->getTyped(EntitySchemaRegistryInterface::class, EntitySchemaRegistryInterface::class);
        $mapper = $container->getTyped(AdminModule::FORM_MAPPER_SERVICE, SchemaFormMapper::class);

        $descriptors = $mapper->mapFields(
            bundleSchema: $compiler->compile('content', 'product'),
            instances: $registry->listFieldInstances('content', 'product'),
            storages: $registry->listFieldStorages('content'),
        );

        $coerced = $mapper->coerceSubmission($descriptors, ['price' => '19.99 usd']);
        self::assertSame(['price' => ['amount_cents' => 1999, 'currency' => 'USD']], $coerced);

        // 2. Persist through OperationBus and verify Admin Twig widget rendering
        $created = $bus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'product',
            'fields' => $coerced,
        ], $ctx));
        self::assertSame(1999, $created->data['entity']['fields']['price']['amount_cents']);

        $viewBuilder = $container->getTyped(AdminModule::FORM_VIEW_BUILDER_SERVICE, FormViewBuilder::class);
        $renderer = $container->getTyped(AdminModule::RENDERER_SERVICE, TemplateRendererInterface::class);
        $html = $renderer->render('partials/form_fields.html.twig', [
            'fields' => $viewBuilder->buildFieldViews($descriptors, $created->data['entity']['fields']),
        ]);

        self::assertStringContainsString('value="19.99 USD"', $html);
        self::assertStringContainsString('name="fields[price]"', $html);
    }
}
```

## Related Documentation

- [Custom Modules Guide](../guides/custom-modules.md) — Module lifecycle, hexagonal Twig boundaries, and template override precedence.
- [Service Tags Reference](../reference/service-tags.md) — Details on `phrame.field_type`, `phrame.field_widget`, and `phrame.admin_template_namespace`.
- [CSRF-Protected Public Web Form](csrf-protected-public-web-form.md) — Reuse `phramecms/form` and `phrame.field_widget` on public site forms.
