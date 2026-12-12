#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Zero-dependency PHP 8.5 validator for PhrameCMS/docs.
 *
 * Validates:
 *   1. YAML frontmatter in guides/, cookbook/, and reference/ against schema/frontmatter.schema.json
 *   2. Non-whitespace Markdown body content
 *   3. Unique URL-safe slugs per bundle
 *   4. All `related` references resolve to existing documents
 *   5. All relative Markdown links resolve to existing files inside the docs root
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

        $rootPrefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $errors = [];
        $documents = [];
        $slugsByBundle = [];

        foreach ($this->bundleDirs as $dirName => $bundle) {
            $bundleDir = $realRoot . DIRECTORY_SEPARATOR . $dirName;
            if (!file_exists($bundleDir) && !is_link($bundleDir)) {
                continue;
            }

            $realBundleDir = realpath($bundleDir);
            if ($realBundleDir === false) {
                $errors[] = sprintf('%s:path: Directory cannot be resolved (broken symlink or unreadable entry).', $dirName);
                continue;
            }

            if (!str_starts_with($realBundleDir, $rootPrefix)) {
                $errors[] = sprintf('%s:path: Symlink target escapes repository root.', $dirName);
                continue;
            }

            if (!is_dir($realBundleDir)) {
                continue;
            }

            $bundleSchema = $this->defs[$bundle] ?? null;
            if (!is_array($bundleSchema)) {
                $errors[] = sprintf('schema: Missing $defs.%s definition.', $bundle);
                continue;
            }

            $files = $this->collectMarkdownFiles($realBundleDir, $realRoot, $dirName, $errors);
            foreach ($files as $absPath) {
                $relPath = $this->relativePathFromRoot($absPath, $realRoot);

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

                if (trim($parsed['body']) === '') {
                    $errors[] = sprintf('%s:body: Markdown body must contain at least 1 non-whitespace character.', $relPath);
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
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private function collectMarkdownFiles(
        string $dir,
        string $realRoot,
        string $relativePrefix,
        array &$errors,
    ): array {
        $rootPrefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $files = [];
        /** @var array<string, true> $visitedDirs */
        $visitedDirs = [$dir => true];

        $this->scanDirectory($dir, $rootPrefix, $relativePrefix, $visitedDirs, $files, $errors);
        sort($files);

        return $files;
    }

    /**
     * @param array<string, true> $visitedDirs
     * @param list<string> $files
     * @param list<string> $errors
     */
    private function scanDirectory(
        string $dirPath,
        string $rootPrefix,
        string $relativePrefix,
        array &$visitedDirs,
        array &$files,
        array &$errors,
    ): void {
        $entries = scandir($dirPath);
        if ($entries === false) {
            $errors[] = sprintf('%s:path: Unable to scan directory.', $relativePrefix);

            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $entryPath = $dirPath . DIRECTORY_SEPARATOR . $entry;
            $relativePath = $relativePrefix . '/' . $entry;
            $resolved = realpath($entryPath);

            if ($resolved === false) {
                $errors[] = sprintf('%s:path: Path cannot be resolved (broken symlink or unreadable entry).', $relativePath);
                continue;
            }

            if (!str_starts_with($resolved, $rootPrefix)) {
                $errors[] = sprintf('%s:path: Symlink target escapes repository root.', $relativePath);
                continue;
            }

            if (is_dir($resolved)) {
                if (isset($visitedDirs[$resolved])) {
                    $errors[] = sprintf('%s:path: Detected symlink directory cycle.', $relativePath);
                    continue;
                }

                $visitedDirs[$resolved] = true;
                $this->scanDirectory($resolved, $rootPrefix, $relativePath, $visitedDirs, $files, $errors);
                continue;
            }

            if (is_file($resolved) && strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'md') {
                $files[] = $resolved;
            }
        }
    }

    private function relativePathFromRoot(string $absPath, string $realRoot): string
    {
        $rootPrefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $relPath = str_starts_with($absPath, $rootPrefix)
            ? substr($absPath, strlen($rootPrefix))
            : ltrim($absPath, DIRECTORY_SEPARATOR);

        return str_replace(DIRECTORY_SEPARATOR, '/', $relPath);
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

        if (preg_match('/\A---[ \t]*\n---[ \t]*(?:\n|\z)(.*)\z/s', $normalized, $emptyMatch) === 1) {
            return [
                'frontmatter' => '',
                'body' => $emptyMatch[1],
                'error' => null,
            ];
        }

        if (preg_match('/\A---[ \t]*\n(.*?)\n---[ \t]*(?:\n|\z)(.*)\z/s', $normalized, $matches) !== 1) {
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
        $lines = $yaml === '' ? [] : explode("\n", $yaml);
        $data = [];
        $errors = [];
        /** @var array<string, true> $pendingEmptyKeys */
        $pendingEmptyKeys = [];
        $currentListKey = null;

        foreach ($lines as $index => $rawLine) {
            $lineNo = $index + 1;

            if (trim($rawLine) === '' || preg_match('/^\s*#/', $rawLine) === 1) {
                continue;
            }

            if (preg_match('/^\s*-\s*$/', $rawLine) === 1) {
                $errors[] = sprintf('Line %d: Empty list item is not allowed.', $lineNo);
                continue;
            }

            if (preg_match('/^\s*-\s+(.*)$/', $rawLine, $itemMatch) === 1) {
                if ($currentListKey === null) {
                    $errors[] = sprintf('Line %d: Unexpected list item outside a sequence field.', $lineNo);
                    continue;
                }

                $parsedValue = $this->parseScalar(trim($itemMatch[1]), $lineNo, $errors);
                unset($pendingEmptyKeys[$currentListKey]);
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
                $pendingEmptyKeys[$key] = true;
                $currentListKey = $key;
                continue;
            }

            $currentListKey = null;

            if (str_starts_with($rawValue, '[')) {
                $strippedFlow = $this->stripTrailingCommentOutsideQuotes($rawValue);
                if (!str_ends_with($strippedFlow, ']')) {
                    $errors[] = sprintf('Line %d: Unterminated flow array.', $lineNo);
                    continue;
                }

                $data[$key] = $this->parseFlowArray($strippedFlow, $lineNo, $errors);
                continue;
            }

            if (str_starts_with($rawValue, '{')) {
                $errors[] = sprintf('Line %d: Inline flow mappings are not supported in frontmatter.', $lineNo);
                continue;
            }

            $data[$key] = $this->parseScalar($rawValue, $lineNo, $errors);
        }

        foreach (array_keys($pendingEmptyKeys) as $emptyKey) {
            $data[$emptyKey] = null;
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
                    if ($inQuote === "'" && ($i + 1) < $length && $inner[$i + 1] === "'") {
                        $buffer .= "'";
                        $i++;
                        continue;
                    }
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
                $trimmedBuffer = trim($buffer);
                if ($trimmedBuffer === '') {
                    $errors[] = sprintf('Line %d: Empty item in flow array.', $lineNo);
                } else {
                    $items[] = $this->parseScalar($trimmedBuffer, $lineNo, $errors);
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        if ($inQuote !== null) {
            $errors[] = sprintf('Line %d: Unterminated quoted string in flow array.', $lineNo);

            return $items;
        }

        $trimmedBuffer = trim($buffer);
        if ($trimmedBuffer !== '') {
            $items[] = $this->parseScalar($trimmedBuffer, $lineNo, $errors);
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
            return $this->parseQuotedString($raw, $first, $lineNo, $errors);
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
     * @param list<string> $errors
     */
    private function parseQuotedString(string $raw, string $quote, int $lineNo, array &$errors): string
    {
        $length = strlen($raw);
        $closingIndex = null;

        if ($quote === '"') {
            $escaped = false;
            for ($i = 1; $i < $length; $i++) {
                $ch = $raw[$i];
                if ($escaped) {
                    $escaped = false;
                    continue;
                }
                if ($ch === '\\') {
                    $escaped = true;
                    continue;
                }
                if ($ch === '"') {
                    $closingIndex = $i;
                    break;
                }
            }
        } else {
            for ($i = 1; $i < $length; $i++) {
                if ($raw[$i] === "'") {
                    if (($i + 1) < $length && $raw[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $closingIndex = $i;
                    break;
                }
            }
        }

        if ($closingIndex === null) {
            $errors[] = sprintf('Line %d: Unterminated quoted string %s.', $lineNo, $raw);

            return $raw;
        }

        $trailing = substr($raw, $closingIndex + 1);
        if ($trailing !== '' && preg_match('/^\s*(?:#.*)?$/', $trailing) !== 1) {
            $errors[] = sprintf('Line %d: Unexpected trailing content after quoted string.', $lineNo);

            return $raw;
        }

        $inner = substr($raw, 1, $closingIndex - 1);
        if ($quote === '"') {
            return $this->unescapeYamlDoubleQuoted($inner, $lineNo, $errors);
        }

        return str_replace("''", "'", $inner);
    }

    /**
     * Unescapes YAML 1.2 double-quoted escape sequences including `\xXX`,
     * `\uXXXX` (with UTF-16 surrogate pair decoding), and `\UXXXXXXXX`.
     *
     * @param list<string> $errors
     */
    private function unescapeYamlDoubleQuoted(string $inner, int $lineNo, array &$errors): string
    {
        $length = strlen($inner);
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $ch = $inner[$i];
            if ($ch !== '\\') {
                $result .= $ch;
                continue;
            }

            if ($i + 1 >= $length) {
                $errors[] = sprintf('Line %d: Trailing backslash in double-quoted string.', $lineNo);
                break;
            }

            $next = $inner[++$i];
            $simple = match ($next) {
                '0' => "\0",
                'a' => "\x07",
                'b' => "\x08",
                't', "\t" => "\t",
                'n' => "\n",
                'v' => "\x0B",
                'f' => "\x0C",
                'r' => "\r",
                'e' => "\x1B",
                ' ' => ' ',
                '"' => '"',
                '/' => '/',
                '\\' => '\\',
                'N' => "\u{0085}",
                '_' => "\u{00A0}",
                'L' => "\u{2028}",
                'P' => "\u{2029}",
                default => null,
            };

            if ($simple !== null) {
                $result .= $simple;
                continue;
            }

            if ($next === 'x' || $next === 'u' || $next === 'U') {
                $hexLen = match ($next) {
                    'x' => 2,
                    'u' => 4,
                    'U' => 8,
                };
                $hex = substr($inner, $i + 1, $hexLen);
                if (strlen($hex) !== $hexLen || preg_match('/\A[0-9a-fA-F]+\z/', $hex) !== 1) {
                    $errors[] = sprintf('Line %d: Invalid \\%s escape sequence in double-quoted string.', $lineNo, $next);
                    continue;
                }

                $codePoint = (int) hexdec($hex);
                $i += $hexLen;

                // Decode UTF-16 surrogate pairs when two \uXXXX escapes form a supplementary character.
                if ($next === 'u' && $codePoint >= 0xD800 && $codePoint <= 0xDBFF) {
                    $pair = substr($inner, $i + 1, 6);
                    if (
                        strlen($pair) === 6
                        && str_starts_with($pair, '\\u')
                        && preg_match('/\A[0-9a-fA-F]{4}\z/', substr($pair, 2)) === 1
                    ) {
                        $low = (int) hexdec(substr($pair, 2));
                        if ($low >= 0xDC00 && $low <= 0xDFFF) {
                            $codePoint = 0x10000 + (($codePoint - 0xD800) << 10) + ($low - 0xDC00);
                            $i += 6;
                        }
                    }
                }

                $encoded = $this->encodeUnicodeCodePoint($codePoint);
                if ($encoded === null) {
                    $errors[] = sprintf('Line %d: Invalid Unicode code point in \\%s escape sequence.', $lineNo, $next);
                    continue;
                }

                $result .= $encoded;
                continue;
            }

            $errors[] = sprintf('Line %d: Unsupported escape sequence "\\%s" in double-quoted string.', $lineNo, $next);
            $result .= '\\' . $next;
        }

        return $result;
    }

    private function encodeUnicodeCodePoint(int $codePoint): ?string
    {
        if ($codePoint < 0 || $codePoint > 0x10FFFF || ($codePoint >= 0xD800 && $codePoint <= 0xDFFF)) {
            return null;
        }

        if ($codePoint <= 0x7F) {
            return chr($codePoint);
        }

        if ($codePoint <= 0x7FF) {
            return chr(0xC0 | ($codePoint >> 6))
                . chr(0x80 | ($codePoint & 0x3F));
        }

        if ($codePoint <= 0xFFFF) {
            return chr(0xE0 | ($codePoint >> 12))
                . chr(0x80 | (($codePoint >> 6) & 0x3F))
                . chr(0x80 | ($codePoint & 0x3F));
        }

        return chr(0xF0 | ($codePoint >> 18))
            . chr(0x80 | (($codePoint >> 12) & 0x3F))
            . chr(0x80 | (($codePoint >> 6) & 0x3F))
            . chr(0x80 | ($codePoint & 0x3F));
    }

    private function stripTrailingCommentOutsideQuotes(string $raw): string
    {
        $inQuote = null;
        $escaped = false;
        $length = strlen($raw);

        for ($i = 0; $i < $length; $i++) {
            $ch = $raw[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($inQuote === '"' && $ch === '\\') {
                $escaped = true;
                continue;
            }
            if ($inQuote !== null) {
                if ($ch === $inQuote) {
                    if ($inQuote === "'" && ($i + 1) < $length && $raw[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inQuote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
                continue;
            }
            if ($ch === '#' && $i > 0 && ctype_space($raw[$i - 1])) {
                return rtrim(substr($raw, 0, $i));
            }
        }

        return rtrim($raw);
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

            if (isset($schema['minLength']) && is_int($schema['minLength']) && mb_strlen(trim($value), 'UTF-8') < $schema['minLength']) {
                $errors[] = sprintf('%s: String must be at least %d non-whitespace character(s).', $context, $schema['minLength']);
            }

            if (isset($schema['maxLength']) && is_int($schema['maxLength'])) {
                $charLength = mb_strlen($value, 'UTF-8');
                if ($charLength > $schema['maxLength']) {
                    $errors[] = sprintf(
                        '%s: String length %d exceeds maximum length of %d character(s).',
                        $context,
                        $charLength,
                        $schema['maxLength'],
                    );
                }
            }

            if (isset($schema['pattern']) && is_string($schema['pattern'])) {
                $regex = '/' . str_replace('/', '\/', $schema['pattern']) . '/uD';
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
        $fenceLength = 0;

        foreach ($lines as $line) {
            if (!$inFence && preg_match('/^\s*(?:(`{3,})[^`]*|(~{3,}).*)$/', $line, $m) === 1) {
                $marker = $m[1] !== '' ? $m[1] : $m[2];
                $inFence = true;
                $fenceChar = $marker[0];
                $fenceLength = strlen($marker);
                continue;
            }

            if ($inFence) {
                if (preg_match('/^\s*' . preg_quote($fenceChar, '/') . '{' . $fenceLength . ',}\s*$/', $line) === 1) {
                    $inFence = false;
                    $fenceChar = '';
                    $fenceLength = 0;
                }
                continue;
            }

            $output[] = preg_replace('/(?<!`)(`+)(?!`).*?(?<!`)\1(?!`)/', '', $line) ?? $line;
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

    try {
        /** @var array<string, mixed> $schema */
        $validator = new DocsValidator($rootDir, $schema);
    } catch (RuntimeException $e) {
        fwrite(STDERR, sprintf("Invalid schema file %s: %s\n", $schemaPath, $e->getMessage()));
        exit(2);
    }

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
