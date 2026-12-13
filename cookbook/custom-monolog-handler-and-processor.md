---
title: "Custom Monolog Handler and Processor"
slug: custom-monolog-handler-and-processor
category: observability
difficulty: intermediate
weight: 90
summary: "Attach Sentry, Datadog, or Slack Monolog v3 handlers via phrame.log_handler (LogHandlerProviderInterface) and enrich log records via phrame.log_processor (LogProcessorProviderInterface) while preserving mandatory final-stage secret redaction."
prerequisites: "PHP 8.5, Composer, Monolog v3, and a PhrameCMS project with phramecms/logging installed."
packages_used:
  - phramecms/core
  - phramecms/logging
related:
  - guide/operational-logging
  - guide/custom-modules
  - reference/service-tags
  - reference/env-vars
---

# Custom Monolog Handler and Processor

`phramecms/logging` deliberately does not bundle third-party observability SDKs. Instead, `MonologChannelFactory` discovers custom Monolog v3 handlers and processors via two official DI container service tags:

- **`phrame.log_handler`** (`PhrameCms\Logging\Contract\LogHandlerProviderInterface::SERVICE_TAG`)
- **`phrame.log_processor`** (`PhrameCms\Logging\Contract\LogProcessorProviderInterface::SERVICE_TAG`)

Every custom handler is automatically wrapped in `PhrameCms\Logging\Handler\FaultTolerantHandler` (so a broken external transport logs a throttled warning to `stderr` instead of crashing user requests), every custom processor is wrapped in `PhrameCms\Logging\Processor\FaultTolerantProcessor`, and `SecretRedactionProcessor` **always** runs strictly last after all custom processors before any handler receives the record.

---

## Step 1: Implement a Custom `LogHandlerProviderInterface`

Create a provider implementing `PhrameCms\Logging\Contract\LogHandlerProviderInterface`. Return handlers selectively by `$channel` (or attach a handler across all channels) and read credentials strictly from environment variables — never hardcode DSNs, API keys, or webhook URLs in PHP source or `config/sync/`.

### Example A: Slack Alert Webhook Handler (Built Into `monolog/monolog`)

`monolog/monolog` ships `SlackWebhookHandler` out of the box, requiring zero extra Composer packages. Here we forward `critical`+ events from any channel — and `error`+ events from `database` and `routing` — to a Slack incoming webhook configured via `SLACK_WEBHOOK_URL`:

```php
<?php

declare(strict_types=1);

namespace Acme\Observability\Logging;

use Monolog\Handler\HandlerInterface;
use Monolog\Handler\SlackWebhookHandler;
use Monolog\Level;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;

final readonly class SlackAlertHandlerProvider implements LogHandlerProviderInterface
{
    public function __construct(
        private ?string $webhookUrl,
        private string $slackChannel = '#cms-alerts',
    ) {}

    /**
     * @return list<HandlerInterface>
     */
    public function handlersForChannel(string $channel): array
    {
        $webhookUrl = $this->webhookUrl !== null ? trim($this->webhookUrl) : '';
        if ($webhookUrl === '') {
            return [];
        }

        $minLevel = match ($channel) {
            'database', 'routing', 'php' => Level::Error,
            default => Level::Critical,
        };

        return [
            new SlackWebhookHandler(
                webhookUrl: $webhookUrl,
                channel: $this->slackChannel,
                username: 'phramecms',
                useAttachment: true,
                iconEmoji: null,
                useShortAttachment: true,
                includeContextAndExtra: true,
                level: $minLevel,
            ),
        ];
    }
}
```

### Example B: Plugging In Sentry or Datadog Handlers

Because `LogHandlerProviderInterface::handlersForChannel()` accepts any `Monolog\Handler\HandlerInterface`, third-party observability SDKs plug in with the exact same pattern once installed in your project's `composer.json`:

- **Sentry** (`composer require sentry/sentry`):

```php
<?php

declare(strict_types=1);

namespace Acme\Observability\Logging;

use Monolog\Handler\HandlerInterface;
use Monolog\Level;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use Sentry\Monolog\Handler as SentryMonologHandler;
use Sentry\SentrySdk;

final readonly class SentryHandlerProvider implements LogHandlerProviderInterface
{
    public function __construct(
        private bool $enabled,
    ) {}

    /**
     * @return list<HandlerInterface>
     */
    public function handlersForChannel(string $channel): array
    {
        if (!$this->enabled) {
            return [];
        }

        // Assumes \Sentry\init(['dsn' => getenv('SENTRY_DSN')]) was called during app bootstrap
        return [
            new SentryMonologHandler(
                hub: SentrySdk::getCurrentHub(),
                level: Level::Error,
            ),
        ];
    }
}
```

- **Datadog** (preferred: ship canonical `PHRAME_LOG_SINKS=stderr` JSON Lines through the Datadog Agent; or for direct Monolog forwarding via a custom/vendor HTTP handler configured from `getenv('DD_API_KEY')` and `getenv('DD_SITE')`):

```php
<?php

declare(strict_types=1);

namespace Acme\Observability\Logging;

use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Handler\HandlerInterface;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Logging\Formatter\CanonicalJsonLineFormatter;

final readonly class DatadogHandlerProvider implements LogHandlerProviderInterface
{
    public function __construct(
        private ?HandlerInterface $datadogHandler = null,
    ) {}

    /**
     * @return list<HandlerInterface>
     */
    public function handlersForChannel(string $channel): array
    {
        if ($this->datadogHandler === null) {
            return [];
        }

        if ($this->datadogHandler instanceof FormattableHandlerInterface) {
            $this->datadogHandler->setFormatter(new CanonicalJsonLineFormatter());
        }

        return [$this->datadogHandler];
    }
}
```

> **Tip for Datadog & Loki in containers:** In Docker/Kubernetes, prefer `PHRAME_LOG_SINKS=stderr` + `PHRAME_LOG_FORMAT=json` and let the Datadog Agent, Vector, Fluent Bit, or Promtail tail container `stderr` asynchronously rather than opening outbound HTTP connections from inside PHP-FPM request workers.

---

## Step 2: Implement a Custom `LogProcessorProviderInterface`

Use `PhrameCms\Logging\Contract\LogProcessorProviderInterface` to enrich every log record with deployment metadata such as service name, environment, release SHA, or container region.

```php
<?php

declare(strict_types=1);

namespace Acme\Observability\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;

final readonly class DeploymentMetadataProcessor implements ProcessorInterface
{
    public function __construct(
        private string $service,
        private string $environment,
        private string $release,
    ) {}

    public function __invoke(LogRecord $record): LogRecord
    {
        $extra = $record->extra;
        $extra['service'] = $this->service;
        $extra['environment'] = $this->environment;
        $extra['release'] = $this->release;

        return $record->with(extra: $extra);
    }
}

final readonly class DeploymentProcessorProvider implements LogProcessorProviderInterface
{
    public function __construct(
        private DeploymentMetadataProcessor $processor,
    ) {}

    /**
     * @return list<ProcessorInterface>
     */
    public function processorsForChannel(string $channel): array
    {
        return [$this->processor];
    }
}
```

---

## Step 3: Register Both Providers in a Custom Module

Register both providers inside your `ModuleInterface::register()` method using the official tag constants:

```php
<?php

declare(strict_types=1);

namespace Acme\Observability;

use Acme\Observability\Logging\DeploymentMetadataProcessor;
use Acme\Observability\Logging\DeploymentProcessorProvider;
use Acme\Observability\Logging\SlackAlertHandlerProvider;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;
use PhrameCms\Logging\LoggingModule;
use Psr\Container\ContainerInterface;

final readonly class ObservabilityModule implements ModuleInterface
{
    public const string NAME = 'acme.observability';

    public function __construct(
        private ?string $slackWebhookUrl = null,
        private string $environment = 'production',
        private string $release = 'dev',
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [LoggingModule::NAME];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $webhookUrl = $this->slackWebhookUrl;
        $builder->singleton(
            SlackAlertHandlerProvider::class,
            static fn(): SlackAlertHandlerProvider => new SlackAlertHandlerProvider(
                webhookUrl: $webhookUrl,
                slackChannel: '#cms-alerts',
            ),
            [LogHandlerProviderInterface::SERVICE_TAG],
        );

        $environment = $this->environment;
        $release = $this->release;
        $builder->singleton(
            DeploymentMetadataProcessor::class,
            static fn(): DeploymentMetadataProcessor => new DeploymentMetadataProcessor(
                service: 'acme-cms',
                environment: $environment,
                release: $release,
            ),
        );

        $builder->autowire(
            DeploymentProcessorProvider::class,
            [LogProcessorProviderInterface::SERVICE_TAG],
        );
    }

    public function boot(ContainerInterface $container): void {}
}
```

Enable the module in `config/modules.php`, injecting runtime secrets from environment variables:

```php
<?php

declare(strict_types=1);

use Acme\Observability\ObservabilityModule;

$slackWebhook = getenv('SLACK_WEBHOOK_URL');
$appEnv = getenv('APP_ENV');
$appRelease = getenv('APP_RELEASE');

return [
    new ObservabilityModule(
        slackWebhookUrl: is_string($slackWebhook) && $slackWebhook !== '' ? $slackWebhook : null,
        environment: is_string($appEnv) && $appEnv !== '' ? $appEnv : 'production',
        release: is_string($appRelease) && $appRelease !== '' ? $appRelease : 'dev',
    ),
];
```

> **Never commit real webhook URLs or API keys**: In local `.env` files use obvious placeholders (for example, `SLACK_WEBHOOK_URL=https://example.invalid/webhook`), and inject real production credentials strictly via your deployment platform or secret manager.

---

## Step 4: How Mandatory Final-Stage Secret Redaction Protects Custom Extensions

`MonologChannelFactory::buildProcessorsForChannel()` always constructs the processor pipeline in this exact order:

1. `AmbientContextProcessor` (attaches `correlation_id`, `transport`, `actor_id`, `actor_type`, `operation`, `route`)
2. `SecretRedactionProcessor` (**pre-interpolation** — prevents `{password}` / `{token}` placeholders from interpolating secrets into `$record->message`)
3. `PsrLogMessageProcessor` (interpolates PSR-3 `{key}` placeholders)
4. Custom `phrame.log_processor` providers (each wrapped in `FaultTolerantProcessor`)
5. `SecretRedactionProcessor` (**final stage — ALWAYS LAST** before handlers)

Because Stage 5 always runs **after** every custom `phrame.log_processor` provider, even if a third-party or custom processor accidentally copies a sensitive key (`api_key`, `authorization`, `password`, `secret`, `token`, `dsn`, `cookie`) or an inline `Bearer <token>` / `pgsql://user:pass@host` string into `$record->extra`, `SecretRedactionProcessor` scrubs it to `[REDACTED]` before **any** built-in sink or custom `phrame.log_handler` (Sentry, Datadog, Slack) ever sees the record.

Similarly, every custom handler returned by `LogHandlerProviderInterface::handlersForChannel()` is wrapped in `FaultTolerantHandler`: if Sentry, Datadog, or Slack times out or throws an exception, `FaultTolerantHandler` catches the `Throwable`, emits a throttled fallback warning to `stderr` via `FallbackStreamWriter`, and allows the HTTP/CLI/MCP request to complete normally.

---

## Step 5: Verify With an In-Process PHPUnit Test

Test custom handler attachment, processor enrichment, fault isolation, and mandatory final-stage redaction in memory without touching real webhooks or disk:

```php
<?php

declare(strict_types=1);

namespace Acme\Observability\Tests;

use Acme\Observability\Logging\DeploymentMetadataProcessor;
use Acme\Observability\Logging\DeploymentProcessorProvider;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use PHPUnit\Framework\TestCase;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Logging\Config\LoggingConfig;
use PhrameCms\Logging\Config\LogSink;
use PhrameCms\Logging\Contract\LogHandlerProviderInterface;
use PhrameCms\Logging\Contract\LogProcessorProviderInterface;
use PhrameCms\Logging\LoggingModule;
use Psr\Container\ContainerInterface;

final class CustomLoggingExtensionsTest extends TestCase
{
    public function testCustomHandlerAndProcessorRunWithFinalStageRedaction(): void
    {
        $testHandler = new TestHandler(Level::Debug);

        $handlerProvider = new readonly class($testHandler) implements LogHandlerProviderInterface {
            public function __construct(private TestHandler $handler) {}

            /** @return list<HandlerInterface> */
            public function handlersForChannel(string $channel): array
            {
                return $channel === 'app' ? [$this->handler] : [];
            }
        };

        $leakyCustomProcessorProvider = new class implements LogProcessorProviderInterface {
            /** @return list<ProcessorInterface> */
            public function processorsForChannel(string $channel): array
            {
                return [
                    new class implements ProcessorInterface {
                        public function __invoke(LogRecord $record): LogRecord
                        {
                            $extra = $record->extra;
                            $extra['api_key'] = 'example-placeholder-secret';
                            $extra['upstream_header'] = 'Bearer example-placeholder-token';

                            return $record->with(extra: $extra);
                        }
                    },
                ];
            }
        };

        $testModule = new readonly class($handlerProvider, $leakyCustomProcessorProvider) implements ModuleInterface {
            public function __construct(
                private LogHandlerProviderInterface $handlerProvider,
                private LogProcessorProviderInterface $leakyProvider,
            ) {}

            public function name(): string
            {
                return 'acme.test_observability';
            }

            /** @return list<string> */
            public function dependencies(): array
            {
                return [LoggingModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $builder->singleton('acme.test_handler_provider', fn(): LogHandlerProviderInterface => $this->handlerProvider, [
                    LogHandlerProviderInterface::SERVICE_TAG,
                ]);
                $builder->singleton('acme.deployment_processor_provider', static fn(): LogProcessorProviderInterface => new DeploymentProcessorProvider(
                    new DeploymentMetadataProcessor('acme-cms', 'staging', '2026.12.1'),
                ), [
                    LogProcessorProviderInterface::SERVICE_TAG,
                ]);
                $builder->singleton('acme.leaky_processor_provider', fn(): LogProcessorProviderInterface => $this->leakyProvider, [
                    LogProcessorProviderInterface::SERVICE_TAG,
                ]);
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new LoggingModule(new LoggingConfig(
                sinks: [LogSink::Null],
                level: Level::Info,
                registerErrorHandlers: false,
            )),
            $testModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $factory = $container->getTyped(LoggerChannelFactoryInterface::class, LoggerChannelFactoryInterface::class);
        $factory->channel('app')->error('Webhook sync failed for {token_prefix}', [
            'token_prefix' => 'phm_agent_ab',
            'password' => 'example-placeholder-password',
        ]);

        $records = $testHandler->getRecords();
        self::assertCount(1, $records);
        self::assertSame('Webhook sync failed for phm_agent_ab', $records[0]->message);
        self::assertSame('[REDACTED]', $records[0]->context['password']);
        self::assertSame('acme-cms', $records[0]->extra['service']);
        self::assertSame('staging', $records[0]->extra['environment']);
        self::assertSame('2026.12.1', $records[0]->extra['release']);
        self::assertSame('[REDACTED]', $records[0]->extra['api_key']);
        self::assertSame('Bearer [REDACTED]', $records[0]->extra['upstream_header']);
    }
}
```
