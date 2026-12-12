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
            $outsideFile = sys_get_temp_dir() . '/phrame-docs-outside-' . bin2hex(random_bytes(8)) . '.md';
            file_put_contents($outsideFile, "# Outside\n");

            try {
                $outsideBasename = basename($outsideFile);
                $this->writeFixture($root, 'guides/broken-link.md', <<<MD
---
title: "Broken Link"
slug: broken-link
section: security
weight: 10
summary: "Summary"
audience: both
since_version: "0.1"
---
See [Missing](./missing.md) and [Escape](../../{$outsideBasename}).
MD);

                $result = (new DocsValidator($root, $this->schema))->validate();
                $this->assertHasErrorContaining($result['errors'], 'guides/broken-link.md:link: Broken relative Markdown link "./missing.md"');
                $this->assertHasErrorContaining($result['errors'], sprintf('guides/broken-link.md:link: Relative Markdown link "../../%s" escapes repository root.', $outsideBasename));
            } finally {
                if (file_exists($outsideFile)) {
                    unlink($outsideFile);
                }
            }
        });

        $this->test('enforces UTF-8 maxLength constraints matching website doc model', function (string $root): void {
            $exact255Utf8 = str_repeat('é', 255);
            $exact500Utf8 = str_repeat('ü', 500);
            $exact1000Utf8 = str_repeat('ñ', 1000);

            $this->writeFixture($root, 'cookbook/exact-bounds.md', <<<MD
---
title: "{$exact255Utf8}"
slug: exact-bounds
category: "{$exact255Utf8}"
difficulty: beginner
weight: 10
summary: "{$exact500Utf8}"
prerequisites: "{$exact1000Utf8}"
packages_used:
  - phramecms/core
---
Valid body at exact UTF-8 character caps.
MD);

            $okResult = (new DocsValidator($root, $this->schema))->validate();
            $this->assertSame([], $okResult['errors'], 'exact UTF-8 maxLength bounds pass');

            $over255 = str_repeat('é', 256);
            $over500 = str_repeat('ü', 501);
            $over1000 = str_repeat('ñ', 1001);

            $this->writeFixture($root, 'guides/over-bounds.md', <<<MD
---
title: "{$over255}"
slug: over-bounds
section: architecture
weight: 10
summary: "{$over500}"
audience: both
since_version: "{$over255}"
---
Body
MD);

            $this->writeFixture($root, 'cookbook/over-bounds.md', <<<MD
---
title: "Valid"
slug: over-recipe
category: "{$over255}"
difficulty: beginner
weight: 20
summary: "Valid"
prerequisites: "{$over1000}"
packages_used:
  - phramecms/core
---
Body
MD);

            $this->writeFixture($root, 'reference/over-bounds.md', <<<MD
---
title: "Valid"
slug: over-ref
package: "{$over255}"
category: contracts
weight: 10
summary: "{$over500}"
---
Body
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'guides/over-bounds.md:title: String length 256 exceeds maximum length of 255');
            $this->assertHasErrorContaining($result['errors'], 'guides/over-bounds.md:summary: String length 501 exceeds maximum length of 500');
            $this->assertHasErrorContaining($result['errors'], 'guides/over-bounds.md:since_version: String length 256 exceeds maximum length of 255');
            $this->assertHasErrorContaining($result['errors'], 'cookbook/over-bounds.md:category: String length 256 exceeds maximum length of 255');
            $this->assertHasErrorContaining($result['errors'], 'cookbook/over-bounds.md:prerequisites: String length 1001 exceeds maximum length of 1000');
            $this->assertHasErrorContaining($result['errors'], 'reference/over-bounds.md:package: String length 256 exceeds maximum length of 255');
            $this->assertHasErrorContaining($result['errors'], 'reference/over-bounds.md:summary: String length 501 exceeds maximum length of 500');
        });

        $this->test('rejects empty and whitespace-only markdown bodies', function (string $root): void {
            $this->writeFixture($root, 'guides/empty-body.md', <<<'MD'
---
title: "Empty Body"
slug: empty-body
section: getting-started
weight: 10
summary: "Valid summary."
audience: both
since_version: "0.1"
---
MD);

            $this->writeFixture($root, 'guides/whitespace-body.md', <<<'MD'
---
title: "Whitespace Body"
slug: whitespace-body
section: getting-started
weight: 20
summary: "Valid summary."
audience: both
since_version: "0.1"
---

   	
  
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'guides/empty-body.md:body: Markdown body must contain at least 1 non-whitespace character.');
            $this->assertHasErrorContaining($result['errors'], 'guides/whitespace-body.md:body: Markdown body must contain at least 1 non-whitespace character.');
        });

        $this->test('aligns YAML frontmatter parsing edge cases and /uD pattern matching with website parser', function (string $root): void {
            // Valid YAML edge cases: trailing horizontal whitespace on ---, trailing comments on quoted/flow values, '' escapes
            $this->writeFixture($root, 'guides/yaml-valid.md', "---  \t\ntitle: \"Quoted \\\"Title\\\" \\u2014 Guide\" # trailing comment\nslug: yaml-valid\nsection: architecture\nweight: 10 # weight comment\nsummary: 'It''s a valid single-quoted summary' # single-quote comment\naudience: both\nsince_version: \"0.2\"\nrelated: [recipe/yaml-flow] # flow comment\n---   \nValid body.\n");

            $this->writeFixture($root, 'cookbook/yaml-flow.md', <<<'MD'
---
title: "Flow Recipe"
slug: yaml-flow
category: modules
difficulty: beginner
weight: 10
summary: "Uses flow arrays with escapes and comments."
prerequisites: 'PHP 8.5 & ''composer''' # comment
packages_used: ['phramecms/core', "phramecms/cli"] # comment
related: ['guide/yaml-valid'] # comment
---
Body.
MD);

            $validRes = (new DocsValidator($root, $this->schema))->validate();
            $this->assertSame([], $validRes['errors'], 'valid YAML edge cases pass');

            // Invalid YAML edge cases
            $this->writeFixture($root, 'guides/empty-block-key.md', <<<'MD'
---
title: "Empty Block Key"
slug: empty-block-key
section: architecture
weight: 10
summary: "Summary"
audience: both
since_version: "0.2"
related:
---
Body.
MD);

            $this->writeFixture($root, 'guides/inline-flow-map.md', <<<'MD'
---
title: {foo: bar}
slug: inline-flow-map
section: architecture
weight: 10
summary: "Summary"
audience: both
since_version: "0.2"
---
Body.
MD);

            $this->writeFixture($root, 'guides/malformed-quoted.md', <<<'MD'
---
title: "Foo" bar "baz"
slug: malformed-quoted
section: architecture
weight: 10
summary: "Summary"
audience: both
since_version: "0.2"
---
Body.
MD);

            $this->writeFixture($root, 'cookbook/empty-flow-slot.md', <<<'MD'
---
title: "Empty Flow Slot"
slug: empty-flow-slot
category: modules
difficulty: beginner
weight: 10
summary: "Summary"
prerequisites: "None"
packages_used: [phramecms/core, , phramecms/cli]
---
Body.
MD);

            $this->writeFixture($root, 'guides/trailing-newline-slug.md', <<<'MD'
---
title: "Newline Slug"
slug: "valid-slug\n"
section: architecture
weight: 10
summary: "Summary"
audience: both
since_version: "0.2"
---
Body.
MD);

            $this->writeFixture($root, 'guides/empty-list-item.md', <<<'MD'
---
title: "Empty List Item"
slug: empty-list-item
section: architecture
weight: 10
summary: "Summary"
audience: both
since_version: "0.2"
related:
  - 
---
Body.
MD);

            $invalidRes = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($invalidRes['errors'], 'guides/empty-block-key.md:related: Expected list, got null.');
            $this->assertHasErrorContaining($invalidRes['errors'], 'guides/inline-flow-map.md:frontmatter: Line 1: Inline flow mappings are not supported in frontmatter.');
            $this->assertHasErrorContaining($invalidRes['errors'], 'guides/malformed-quoted.md:frontmatter: Line 1: Unexpected trailing content after quoted string.');
            $this->assertHasErrorContaining($invalidRes['errors'], 'cookbook/empty-flow-slot.md:frontmatter: Line 8: Empty item in flow array.');
            $this->assertHasErrorContaining($invalidRes['errors'], 'guides/trailing-newline-slug.md:slug: Value "valid-slug');
            $this->assertHasErrorContaining($invalidRes['errors'], 'guides/empty-list-item.md:frontmatter: Line 9: Empty list item is not allowed.');
        });

        $this->test('rejects duplicate array items when uniqueItems is true', function (string $root): void {
            $this->writeFixture($root, 'cookbook/dup-items.md', <<<'MD'
---
title: "Duplicate Items"
slug: dup-items
category: modules
difficulty: beginner
weight: 10
summary: "Tests uniqueItems."
prerequisites: "None"
packages_used:
  - phramecms/core
  - phramecms/core
related:
  - recipe/dup-items
  - recipe/dup-items
---
Body.
MD);

            $result = (new DocsValidator($root, $this->schema))->validate();
            $this->assertHasErrorContaining($result['errors'], 'cookbook/dup-items.md:packages_used[1]: Duplicate array item "phramecms/core".');
            $this->assertHasErrorContaining($result['errors'], 'cookbook/dup-items.md:related[1]: Duplicate array item "recipe/dup-items".');
        });

        $this->test('handles nested code fences and multi-backtick inline code spans when checking links', function (string $root): void {
            $this->writeFixture($root, 'guides/fences.md', <<<'MD'
---
title: "Nested Fences"
slug: nested-fences
section: operations
weight: 10
summary: "Tests 4-backtick fences and multi-backtick inline code."
audience: both
since_version: "0.2"
---
# Nested Fences

````markdown
Outer 4-backtick fence:

```markdown
Inner 3-backtick example
```

Still inside outer 4-backtick fence so [Not A Real Link](./still-inside-fence.md) must be ignored!
````

Inline multi-backtick span: `` `[Also Ignored](./inline-double-backtick.md)` `` and ``` ``[Triple](./triple.md)`` ```.

Actual valid link to [self](./fences.md).
MD);

            $okResult = (new DocsValidator($root, $this->schema))->validate();
            $this->assertSame([], $okResult['errors'], 'nested fence and multi-backtick inline links ignored');

            $this->writeFixture($root, 'guides/fences-broken.md', <<<'MD'
---
title: "After Fence Broken"
slug: after-fence-broken
section: operations
weight: 20
summary: "Ensures real broken links after nested fences are still caught."
audience: both
since_version: "0.2"
---
````markdown
```
[Ignored](./ignored.md)
```
````

Outside fence [Real Broken](./real-broken.md).

```inline-code-at-line-start``` followed by [Second Broken](./second-broken.md).
MD);

            $brokenResult = (new DocsValidator($root, $this->schema))->validate();
            $this->assertSame(2, count($brokenResult['errors']), 'both real broken links reported');
            $this->assertHasErrorContaining($brokenResult['errors'], 'guides/fences-broken.md:link: Broken relative Markdown link "./real-broken.md".');
            $this->assertHasErrorContaining($brokenResult['errors'], 'guides/fences-broken.md:link: Broken relative Markdown link "./second-broken.md".');
        });

        $this->test('rejects symlinks escaping repository root and strips root prefix strictly', function (string $root): void {
            $outsideDir = sys_get_temp_dir() . '/phrame-docs-outside-dir-' . bin2hex(random_bytes(8));
            mkdir($outsideDir, 0o777, true);
            $outsideDoc = $outsideDir . '/secret.md';
            file_put_contents($outsideDoc, <<<'MD'
---
title: "Secret"
slug: secret
section: security
weight: 10
summary: "Outside root"
audience: both
since_version: "0.2"
---
Outside content.
MD);

            try {
                mkdir($root . '/guides', 0o777, true);
                symlink($outsideDoc, $root . '/guides/escape-file.md');
                symlink($outsideDir, $root . '/guides/escape-dir');
                symlink($root, $root . '/cookbook');

                // Nested subdirectory matching root basename ensures strict prefix stripping (not global str_replace)
                $rootBase = basename($root);
                $this->writeFixture($root, 'guides/' . $rootBase . '/nested.md', <<<'MD'
---
title: "Nested"
slug: nested-doc
section: security
weight: 20
summary: "Valid nested doc"
audience: both
since_version: "0.2"
---
See [missing](./does-not-exist.md).
MD);

                $result = (new DocsValidator($root, $this->schema))->validate();
                $this->assertHasErrorContaining($result['errors'], 'guides/escape-file.md:path: Symlink target escapes repository root.');
                $this->assertHasErrorContaining($result['errors'], 'guides/escape-dir:path: Symlink target escapes repository root.');
                $this->assertHasErrorContaining($result['errors'], 'cookbook:path: Symlink target escapes repository root.');
                $this->assertHasErrorContaining($result['errors'], sprintf('guides/%s/nested.md:link: Broken relative Markdown link "./does-not-exist.md".', $rootBase));
            } finally {
                $this->removeDir($outsideDir);
            }
        });

        $this->test('CLI exits with code 2 on malformed schema structure', function (string $root): void {
            $badSchemaPath = $root . '/bad-schema.json';
            file_put_contents($badSchemaPath, '{"title":"Missing bundle dirs"}');

            $script = dirname(__DIR__) . '/scripts/validate.php';
            $cmd = sprintf(
                '%s %s --root=%s --schema=%s 2>&1',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($script),
                escapeshellarg($root),
                escapeshellarg($badSchemaPath),
            );
            $output = [];
            $exitCode = 0;
            exec($cmd, $output, $exitCode);

            $this->assertSame(2, $exitCode, 'CLI exit code on malformed schema');
            $combined = implode("\n", $output);
            if (!str_contains($combined, 'Invalid schema file')) {
                throw new RuntimeException(sprintf('Expected clean schema error message, got: %s', $combined));
            }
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

            if (!$item->isLink() && $item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($dir);
    }
}

exit((new DocsValidatorTestRunner())->run());
