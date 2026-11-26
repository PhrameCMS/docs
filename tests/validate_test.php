<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/scripts/validate.php';

final class DocsValidatorTestRunner
{
    private int $passed = 0;

    private int $failed = 0;

    /** @var array<string, mixed> */
    private array $schema;

    public function __construct()
    {
        $raw = file_get_contents(dirname(__DIR__) . '/schema/frontmatter.schema.json');
        if ($raw === false) {
            throw new RuntimeException('Failed to load frontmatter.schema.json.');
        }

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException('Schema must decode to an array.');
        }

        /** @var array<string, mixed> $decoded */
        $this->schema = $decoded;
    }

    public function run(): int
    {
        $this->test('empty corpus passes cleanly', function (string $root): void {
            mkdir($root . '/guides', 0o777, true);
            mkdir($root . '/cookbook', 0o777, true);
            mkdir($root . '/reference', 0o777, true);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertSame(0, $result['files'], 'file count');
            $this->assertSame([], $result['errors'], 'errors');
        });

        $this->test('valid corpus across all three bundles passes', function (string $root): void {
            $this->writeFixture($root, 'guides/getting-started.md', <<<'MD'
---
title: "Getting Started"
slug: getting-started
section: getting-started
weight: 10
summary: "Install and boot PhrameCMS locally."
audience: both
since_version: "0.1"
related:
  - recipe/first-module
  - reference/service-tags
---
# Getting Started

See [Service Tags](../reference/service-tags.md#tags) and [External](https://example.test/docs).

```markdown
[Ignored Fake Link](./does-not-exist.md)
```

Inline `[also ignored](./nope.md)`.
MD);

            $this->writeFixture($root, 'cookbook/first-module.md', <<<'MD'
---
title: "Build Your First Module"
slug: first-module
category: modules
difficulty: beginner
weight: 20
summary: "Create a custom PhrameCMS module."
prerequisites: "PHP 8.5 and a working PhrameCMS skeleton project."
packages_used:
  - phramecms/core
  - phramecms/cli
related: [guide/getting-started]
---
# First Module

Read the [Getting Started guide](../guides/getting-started.md).
MD);

            $this->writeFixture($root, 'reference/service-tags.md', <<<'MD'
---
title: "Service Tags Reference"
slug: service-tags
package: phramecms/core
category: service-tags
weight: 10
summary: "All official PhrameCMS container service tags."
---
# Service Tags
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertSame(3, $result['files'], 'file count');
            $this->assertSame([], $result['errors'], 'errors');
        });

        $this->test('rejects missing frontmatter', function (string $root): void {
            $this->writeFixture($root, 'guides/no-fm.md', "# No frontmatter here\n");

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'guides/no-fm.md:frontmatter:');
        });

        $this->test('rejects missing required fields and unknown fields', function (string $root): void {
            $this->writeFixture($root, 'guides/bad-fields.md', <<<'MD'
---
title: "Incomplete"
slug: incomplete
section: getting-started
weight: 1
extra_unknown: "nope"
---
Body
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'guides/bad-fields.md:summary: Missing required');
            $this->assertHasErrorContaining($result['errors'], 'guides/bad-fields.md:audience: Missing required');
            $this->assertHasErrorContaining($result['errors'], 'guides/bad-fields.md:extra_unknown: Unknown frontmatter field');
        });

        $this->test('rejects invalid enum, invalid slug pattern, and wrong types', function (string $root): void {
            $this->writeFixture($root, 'cookbook/invalid-recipe.md', <<<'MD'
---
title: "Bad Recipe"
slug: Bad_Slug!
category: modules
difficulty: expert
weight: "not-an-int"
summary: "Test"
prerequisites: "None"
packages_used: "not-a-list"
---
Body
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'cookbook/invalid-recipe.md:slug:');
            $this->assertHasErrorContaining($result['errors'], 'cookbook/invalid-recipe.md:difficulty:');
            $this->assertHasErrorContaining($result['errors'], 'cookbook/invalid-recipe.md:weight: Expected integer');
            $this->assertHasErrorContaining($result['errors'], 'cookbook/invalid-recipe.md:packages_used: Expected list');
        });

        $this->test('rejects duplicate slug in same bundle but allows same slug across different bundles', function (string $root): void {
            $this->writeFixture($root, 'guides/a.md', <<<'MD'
---
title: "Guide A"
slug: shared-slug
section: architecture
weight: 10
summary: "Summary A"
audience: human
since_version: "0.1"
---
Body
MD);

            $this->writeFixture($root, 'guides/b.md', <<<'MD'
---
title: "Guide B"
slug: shared-slug
section: architecture
weight: 20
summary: "Summary B"
audience: human
since_version: "0.1"
---
Body
MD);

            $this->writeFixture($root, 'reference/ref.md', <<<'MD'
---
title: "Ref"
slug: shared-slug
package: phramecms/core
category: contracts
weight: 10
summary: "Ref summary"
---
Body
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertSame(1, count($result['errors']), 'exactly one duplicate slug error');
            $this->assertHasErrorContaining($result['errors'], 'guides/b.md:slug: Duplicate slug "shared-slug"');
        });

        $this->test('rejects broken related references', function (string $root): void {
            $this->writeFixture($root, 'guides/broken-related.md', <<<'MD'
---
title: "Broken Related"
slug: broken-related
section: sdk
weight: 10
summary: "Summary"
audience: ai
since_version: "0.1"
related:
  - guide/non-existent
---
Body
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'guides/broken-related.md:related: Target "guide/non-existent"');
        });

        $this->test('rejects broken relative markdown links and root escape', function (string $root): void {
            $this->writeFixture($root, 'guides/broken-link.md', <<<'MD'
---
title: "Broken Link"
slug: broken-link
section: security
weight: 10
summary: "Summary"
audience: both
since_version: "0.1"
---
See [Missing](./missing.md) and [Escape](../../etc/passwd).
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'guides/broken-link.md:link: Broken relative Markdown link "./missing.md"');
            $this->assertHasErrorContaining($result['errors'], 'guides/broken-link.md:link:');
        });

        fwrite(STDOUT, sprintf("DocsValidator tests: %d passed, %d failed.\n", $this->passed, $this->failed));

        return $this->failed === 0 ? 0 : 1;
    }

    /**
     * @param callable(string): void $fn
     */
    private function test(string $name, callable $fn): void
    {
        $tmpDir = sys_get_temp_dir() . '/phrame-docs-test-' . bin2hex(random_bytes(8));
        mkdir($tmpDir, 0o777, true);

        try {
            $fn($tmpDir);
            $this->passed++;
            fwrite(STDOUT, sprintf("  PASS: %s\n", $name));
        } catch (Throwable $e) {
            $this->failed++;
            fwrite(STDERR, sprintf("  FAIL: %s — %s\n", $name, $e->getMessage()));
        } finally {
            $this->removeDir($tmpDir);
        }
    }

    private function writeFixture(string $root, string $relativePath, string $content): void
    {
        $fullPath = $root . '/' . $relativePath;
        $dir = dirname($fullPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        file_put_contents($fullPath, $content);
    }

    private function assertSame(mixed $expected, mixed $actual, string $label): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf(
                'Assertion failed (%s): expected %s, got %s.',
                $label,
                json_encode($expected),
                json_encode($actual),
            ));
        }
    }

    /**
     * @param list<string> $errors
     */
    private function assertHasErrorContaining(array $errors, string $needle): void
    {
        foreach ($errors as $error) {
            if (str_contains($error, $needle)) {
                return;
            }
        }

        throw new RuntimeException(sprintf(
            'Expected an error containing "%s", got: %s',
            $needle,
            json_encode($errors),
        ));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }
}

exit((new DocsValidatorTestRunner())->run());
