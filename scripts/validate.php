#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Zero-dependency PHP 8.5 validator for PhrameCMS/docs.
 *
 * Validates:
 *   1. YAML frontmatter in guides/, cookbook/, and reference/ against schema/frontmatter.schema.json
 *   2. Unique URL-safe slugs per bundle
 *   3. All `related` references resolve to existing documents
 *   4. All relative Markdown links resolve to existing files inside the docs root
 *
 * Usage:
 *   php scripts/validate.php [--root=<dir>] [--schema=<path>]
 */

final class DocsValidator
{
    /** @var array<string, string> */
    private array $bundleDirs;

    /** @var array<string, mixed> */
    private array $defs;

    /**
     * @param array<string, mixed> $schema
     */
    public function __construct(
        private readonly string $rootDir,
        array $schema,
    ) {
        $bundleDirs = $schema['x-bundle-directories'] ?? null;
        if (!is_array($bundleDirs) || $bundleDirs === []) {
            throw new RuntimeException('Schema is missing x-bundle-directories mapping.');
        }

        $this->bundleDirs = [];
        foreach ($bundleDirs as $dir => $bundle) {
            if (!is_string($dir) || !is_string($bundle)) {
                throw new RuntimeException('Schema x-bundle-directories must map directory strings to bundle strings.');
            }
            $this->bundleDirs[$dir] = $bundle;
        }

        $defs = $schema['$defs'] ?? null;
        if (!is_array($defs)) {
            throw new RuntimeException('Schema is missing $defs definitions.');
        }

        /** @var array<string, mixed> $defs */
        $this->defs = $defs;
    }

    /**
     * @return array{files: int, errors: list<string>}
     */
    public function validate(): array
    {
        $realRoot = realpath($this->rootDir);
        if ($realRoot === false || !is_dir($realRoot)) {
            return [
                'files' => 0,
                'errors' => [sprintf('Docs root directory does not exist: %s', $this->rootDir)],
            ];
        }

        $errors = [];
        $documents = [];
        $slugsByBundle = [];

        foreach ($this->bundleDirs as $dirName => $bundle) {
            $bundleDir = $realRoot . DIRECTORY_SEPARATOR . $dirName;
            if (!is_dir($bundleDir)) {
                continue;
            }

            $bundleSchema = $this->defs[$bundle] ?? null;
            if (!is_array($bundleSchema)) {
                $errors[] = sprintf('schema: Missing $defs.%s definition.', $bundle);
                continue;
            }

            $files = $this->collectMarkdownFiles($bundleDir);
            foreach ($files as $absPath) {
                $relPath = ltrim(str_replace($realRoot, '', $absPath), DIRECTORY_SEPARATOR);
                $relPath = str_replace(DIRECTORY_SEPARATOR, '/', $relPath);

                $raw = file_get_contents($absPath);
                if ($raw === false) {
                    $errors[] = sprintf('%s: Unable to read file.', $relPath);
                    continue;
                }

                $parsed = $this->splitFrontmatter($raw);
                if ($parsed['error'] !== null) {
                    $errors[] = sprintf('%s:frontmatter: %s', $relPath, $parsed['error']);
                    continue;
                }

                $yaml = $this->parseYamlMapping($parsed['frontmatter']);
                if ($yaml['errors'] !== []) {
                    foreach ($yaml['errors'] as $yamlError) {
                        $errors[] = sprintf('%s:frontmatter: %s', $relPath, $yamlError);
                    }
                    continue;
                }

                $data = $yaml['data'];
                /** @var array<string, mixed> $bundleSchema */
                $schemaErrors = $this->validateObjectAgainstSchema($data, $bundleSchema, $relPath);
                foreach ($schemaErrors as $schemaError) {
                    $errors[] = $schemaError;
                }

                $slug = isset($data['slug']) && is_string($data['slug']) ? $data['slug'] : null;
                if ($slug !== null && $slug !== '') {
                    if (isset($slugsByBundle[$bundle][$slug])) {
                        $errors[] = sprintf(
                            '%s:slug: Duplicate slug "%s" in bundle "%s" (already defined in %s).',
                            $relPath,
                            $slug,
                            $bundle,
                            $slugsByBundle[$bundle][$slug],
                        );
                    } else {
                        $slugsByBundle[$bundle][$slug] = $relPath;
                    }
                }

                $documents[] = [
                    'relPath' => $relPath,
                    'absPath' => $absPath,
                    'bundle' => $bundle,
                    'data' => $data,
                    'body' => $parsed['body'],
                ];
            }
        }

        foreach ($documents as $doc) {
            $related = $doc['data']['related'] ?? null;
            if (is_array($related)) {
                foreach ($related as $ref) {
                    if (!is_string($ref)) {
                        continue;
                    }

                    $parts = explode('/', $ref, 2);
                    if (count($parts) !== 2) {
                        continue;
                    }

                    [$targetBundle, $targetSlug] = $parts;
                    if (!isset($slugsByBundle[$targetBundle][$targetSlug])) {
                        $errors[] = sprintf(
                            '%s:related: Target "%s" does not match any document in the corpus.',
                            $doc['relPath'],
                            $ref,
                        );
                    }
                }
            }

            $linkErrors = $this->validateRelativeLinks($doc['body'], $doc['absPath'], $doc['relPath'], $realRoot);
            foreach ($linkErrors as $linkError) {
                $errors[] = $linkError;
            }
        }

        return [
            'files' => count($documents),
            'errors' => $errors,
        ];
    }

    /**
     * @return list<string>
     */
    private function collectMarkdownFiles(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }

            if (strtolower($file->getExtension()) !== 'md') {
                continue;
            }

            $realPath = $file->getRealPath();
            if ($realPath !== false) {
                $files[] = $realPath;
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return array{frontmatter: string, body: string, error: ?string}
     */
    private function splitFrontmatter(string $content): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        if (str_starts_with($normalized, "\xEF\xBB\xBF")) {
            $normalized = substr($normalized, 3);
        }

        if (!preg_match('/\A---\n(.*?)\n---(?:\n|\z)(.*)\z/s', $normalized, $matches)) {
            return [
                'frontmatter' => '',
                'body' => '',
                'error' => 'Missing or unclosed YAML frontmatter delimited by "---" lines.',
            ];
        }

        return [
            'frontmatter' => $matches[1],
            'body' => $matches[2],
            'error' => null,
        ];
    }

    /**
     * Strict YAML subset parser supporting flat mappings, scalars, flow lists, and block sequences.
     *
     * @return array{data: array<string, mixed>, errors: list<string>}
     */
    private function parseYamlMapping(string $yaml): array
    {
        $lines = explode("\n", $yaml);
        $data = [];
        $errors = [];
        $currentListKey = null;

        foreach ($lines as $index => $rawLine) {
            $lineNo = $index + 1;

            if (trim($rawLine) === '' || preg_match('/^\s*#/', $rawLine) === 1) {
                continue;
            }

            if (preg_match('/^\s*-\s+(.*)$/', $rawLine, $itemMatch) === 1) {
                if ($currentListKey === null) {
                    $errors[] = sprintf('Line %d: Unexpected list item outside a sequence field.', $lineNo);
                    continue;
                }

                $parsedValue = $this->parseScalar(trim($itemMatch[1]), $lineNo, $errors);
                if (!is_array($data[$currentListKey])) {
                    $data[$currentListKey] = [];
                }
                $data[$currentListKey][] = $parsedValue;
                continue;
            }

            if (preg_match('/^\s+/', $rawLine) === 1) {
                $errors[] = sprintf('Line %d: Unsupported indentation "%s".', $lineNo, trim($rawLine));
                continue;
            }

            if (preg_match('/^([A-Za-z0-9_-]+)\s*:(?:\s*(.*))?$/', $rawLine, $kvMatch) !== 1) {
                $errors[] = sprintf('Line %d: Malformed YAML entry "%s".', $lineNo, trim($rawLine));
                continue;
            }

            $key = $kvMatch[1];
            $rawValue = isset($kvMatch[2]) ? trim($kvMatch[2]) : '';

            if (array_key_exists($key, $data)) {
                $errors[] = sprintf('Line %d: Duplicate frontmatter key "%s".', $lineNo, $key);
                continue;
            }

            if ($rawValue === '' || str_starts_with($rawValue, '#')) {
                $data[$key] = [];
                $currentListKey = $key;
                continue;
            }

            $currentListKey = null;

            if (str_starts_with($rawValue, '[') && str_ends_with($rawValue, ']')) {
                $data[$key] = $this->parseFlowArray($rawValue, $lineNo, $errors);
                continue;
            }

            $data[$key] = $this->parseScalar($rawValue, $lineNo, $errors);
        }

        return [
            'data' => $data,
            'errors' => $errors,
        ];
    }

    /**
     * @param list<string> $errors
     *
     * @return list<mixed>
     */
    private function parseFlowArray(string $raw, int $lineNo, array &$errors): array
    {
        $inner = trim(substr($raw, 1, -1));
        if ($inner === '') {
            return [];
        }

        $items = [];
        $buffer = '';
        $inQuote = null;
        $escaped = false;
        $length = strlen($inner);

        for ($i = 0; $i < $length; $i++) {
            $ch = $inner[$i];
            if ($escaped) {
                $buffer .= $ch;
                $escaped = false;
                continue;
            }

            if ($inQuote === '"' && $ch === '\\') {
                $buffer .= $ch;
                $escaped = true;
                continue;
            }

            if ($inQuote !== null) {
                $buffer .= $ch;
                if ($ch === $inQuote) {
                    $inQuote = null;
                }
                continue;
            }

            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
                $buffer .= $ch;
                continue;
            }

            if ($ch === ',') {
                $items[] = $this->parseScalar(trim($buffer), $lineNo, $errors);
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        if ($inQuote !== null) {
            $errors[] = sprintf('Line %d: Unterminated quoted string in flow array.', $lineNo);

            return $items;
        }

        if (trim($buffer) !== '') {
            $items[] = $this->parseScalar(trim($buffer), $lineNo, $errors);
        }

        return $items;
    }

    /**
     * @param list<string> $errors
     */
    private function parseScalar(string $raw, int $lineNo, array &$errors): mixed
    {
        if ($raw === '') {
            return '';
        }

        $first = $raw[0];
        if ($first === '"' || $first === "'") {
            if (strlen($raw) < 2 || $raw[strlen($raw) - 1] !== $first) {
                $errors[] = sprintf('Line %d: Unterminated quoted string %s.', $lineNo, $raw);

                return $raw;
            }

            $inner = substr($raw, 1, -1);
            if ($first === '"') {
                return stripcslashes($inner);
            }

            return str_replace("''", "'", $inner);
        }

        // Strip trailing inline comment preceded by whitespace
        $commentPos = preg_match('/\s+#/', $raw, $m, PREG_OFFSET_CAPTURE);
        if ($commentPos === 1) {
            $raw = rtrim(substr($raw, 0, $m[0][1]));
        }

        if (preg_match('/^-?(?:0|[1-9][0-9]*)$/', $raw) === 1) {
            return (int) $raw;
        }

        if ($raw === 'true') {
            return true;
        }

        if ($raw === 'false') {
            return false;
        }

        if ($raw === 'null' || $raw === '~') {
            return null;
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private function validateObjectAgainstSchema(array $data, array $schema, string $relPath): array
    {
        $errors = [];
        $required = isset($schema['required']) && is_array($schema['required']) ? $schema['required'] : [];
        $properties = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : [];
        $allowAdditional = ($schema['additionalProperties'] ?? true) !== false;

        foreach ($required as $field) {
            if (is_string($field) && !array_key_exists($field, $data)) {
                $errors[] = sprintf('%s:%s: Missing required frontmatter field.', $relPath, $field);
            }
        }

        foreach ($data as $field => $value) {
            if (!array_key_exists($field, $properties)) {
                if (!$allowAdditional) {
                    $errors[] = sprintf('%s:%s: Unknown frontmatter field.', $relPath, $field);
                }
                continue;
            }

            $propSchema = $properties[$field];
            if (!is_array($propSchema)) {
                continue;
            }

            /** @var array<string, mixed> $propSchema */
            $fieldErrors = $this->validateValue($value, $propSchema, sprintf('%s:%s', $relPath, $field));
            foreach ($fieldErrors as $fieldError) {
                $errors[] = $fieldError;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<string>
     */
    private function validateValue(mixed $value, array $schema, string $context): array
    {
        $schema = $this->resolveSchemaRef($schema);
        $errors = [];

        $type = $schema['type'] ?? null;
        if ($type === 'string') {
            if (!is_string($value)) {
                return [sprintf('%s: Expected string, got %s.', $context, get_debug_type($value))];
            }

            if (isset($schema['minLength']) && is_int($schema['minLength']) && strlen(trim($value)) < $schema['minLength']) {
                $errors[] = sprintf('%s: String must be at least %d non-whitespace character(s).', $context, $schema['minLength']);
            }

            if (isset($schema['pattern']) && is_string($schema['pattern'])) {
                $regex = '/' . str_replace('/', '\/', $schema['pattern']) . '/';
                if (preg_match($regex, $value) !== 1) {
                    $errors[] = sprintf('%s: Value "%s" does not match pattern "%s".', $context, $value, $schema['pattern']);
                }
            }

            if (isset($schema['enum']) && is_array($schema['enum']) && !in_array($value, $schema['enum'], true)) {
                $allowed = implode(', ', array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $schema['enum']));
                $errors[] = sprintf('%s: Value "%s" is not in allowed enum [%s].', $context, $value, $allowed);
            }

            return $errors;
        }

        if ($type === 'integer') {
            if (!is_int($value)) {
                return [sprintf('%s: Expected integer, got %s.', $context, get_debug_type($value))];
            }

            return $errors;
        }

        if ($type === 'array') {
            if (!is_array($value) || !array_is_list($value)) {
                return [sprintf('%s: Expected list, got %s.', $context, get_debug_type($value))];
            }

            $itemSchema = isset($schema['items']) && is_array($schema['items']) ? $schema['items'] : null;
            $seen = [];

            foreach ($value as $idx => $item) {
                if ($itemSchema !== null) {
                    /** @var array<string, mixed> $itemSchema */
                    foreach ($this->validateValue($item, $itemSchema, sprintf('%s[%d]', $context, $idx)) as $itemError) {
                        $errors[] = $itemError;
                    }
                }

                if (($schema['uniqueItems'] ?? false) === true && is_scalar($item)) {
                    $serialized = get_debug_type($item) . ':' . (string) $item;
                    if (isset($seen[$serialized])) {
                        $errors[] = sprintf('%s[%d]: Duplicate array item "%s".', $context, $idx, (string) $item);
                    }
                    $seen[$serialized] = true;
                }
            }

            return $errors;
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function resolveSchemaRef(array $schema): array
    {
        if (!isset($schema['$ref']) || !is_string($schema['$ref'])) {
            return $schema;
        }

        $ref = $schema['$ref'];
        if (str_starts_with($ref, '#/$defs/')) {
            $defName = substr($ref, strlen('#/$defs/'));
            $target = $this->defs[$defName] ?? null;
            if (is_array($target)) {
                /** @var array<string, mixed> $target */
                return $target;
            }
        }

        return $schema;
    }

    /**
     * @return list<string>
     */
    private function validateRelativeLinks(string $body, string $absFilePath, string $relPath, string $realRoot): array
    {
        $stripped = $this->stripCodeBlocksAndInlineCode($body);
        $errors = [];

        if (preg_match_all('/(?<!!)\[[^\]]+\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $stripped, $matches) < 1) {
            return [];
        }

        $fileDir = dirname($absFilePath);
        foreach ($matches[1] as $rawTarget) {
            $target = trim($rawTarget, '<>');
            if (
                $target === ''
                || str_starts_with($target, '#')
                || str_starts_with($target, '/')
                || preg_match('/^[a-z][a-z0-9+.-]*:/i', $target) === 1
            ) {
                continue;
            }

            $cleanTarget = preg_replace('/[?#].*$/', '', $target);
            if (!is_string($cleanTarget) || $cleanTarget === '') {
                continue;
            }

            $candidate = realpath($fileDir . DIRECTORY_SEPARATOR . $cleanTarget);
            if ($candidate === false || !is_file($candidate)) {
                $errors[] = sprintf('%s:link: Broken relative Markdown link "%s".', $relPath, $target);
                continue;
            }

            if ($candidate !== $realRoot && !str_starts_with($candidate, $realRoot . DIRECTORY_SEPARATOR)) {
                $errors[] = sprintf('%s:link: Relative Markdown link "%s" escapes repository root.', $relPath, $target);
            }
        }

        return $errors;
    }

    private function stripCodeBlocksAndInlineCode(string $markdown): string
    {
        $lines = explode("\n", $markdown);
        $output = [];
        $inFence = false;
        $fenceChar = '';

        foreach ($lines as $line) {
            if (!$inFence && preg_match('/^\s*(`{3,}|~{3,})/', $line, $m) === 1) {
                $inFence = true;
                $fenceChar = $m[1][0];
                continue;
            }

            if ($inFence) {
                if (preg_match('/^\s*' . preg_quote($fenceChar, '/') . '{3,}\s*$/', $line) === 1) {
                    $inFence = false;
                    $fenceChar = '';
                }
                continue;
            }

            $output[] = preg_replace('/`[^`]*`/', '', $line) ?? $line;
        }

        return implode("\n", $output);
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $rootDir = dirname(__DIR__);
    $schemaPath = null;

    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--root=')) {
            $rootDir = substr($arg, strlen('--root='));
        } elseif (str_starts_with($arg, '--schema=')) {
            $schemaPath = substr($arg, strlen('--schema='));
        } else {
            fwrite(STDERR, sprintf("Unknown argument: %s\n", $arg));
            exit(2);
        }
    }

    $schemaPath ??= $rootDir . DIRECTORY_SEPARATOR . 'schema' . DIRECTORY_SEPARATOR . 'frontmatter.schema.json';
    $schemaRaw = @file_get_contents($schemaPath);
    if ($schemaRaw === false) {
        fwrite(STDERR, sprintf("Unable to read schema file: %s\n", $schemaPath));
        exit(2);
    }

    try {
        $schema = json_decode($schemaRaw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fwrite(STDERR, sprintf("Invalid JSON in schema file %s: %s\n", $schemaPath, $e->getMessage()));
        exit(2);
    }

    if (!is_array($schema)) {
        fwrite(STDERR, "Schema file must decode to a JSON object.\n");
        exit(2);
    }

    /** @var array<string, mixed> $schema */
    $validator = new DocsValidator($rootDir, $schema);
    $result = $validator->validate();

    if ($result['errors'] !== []) {
        foreach ($result['errors'] as $error) {
            fwrite(STDERR, $error . "\n");
        }
        fwrite(STDERR, sprintf("Validation failed with %d error(s) across %d document(s).\n", count($result['errors']), $result['files']));
        exit(1);
    }

    fwrite(STDOUT, sprintf("Validated %d documentation file(s) with 0 errors.\n", $result['files']));
    exit(0);
}
