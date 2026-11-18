#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/package-metadata.php';

/**
 * Non-PHP-Roave public surfaces against an immutable baseline tag.
 *
 *   php scripts/release/surface-diff.php --package=<slug> --from=<ref> [--to=<rev>|worktree] [--output=<file>] [--repo=<dir>]
 *   php scripts/release/surface-diff.php --self-test
 *
 * The old side is always read with `git show <ref>:<path>`; the new side is a revision (default HEAD) or `worktree`.
 * The repository under comparison is --repo (default: the current directory), not the directory of this script, so the
 * script can run from the base SHA of a pull request while it compares the pull request tree.
 *
 * Exit: 0 = no breaking change (or a new major), 3 = breaking, 1 = tool error. Self-contained: no autoloader.
 */

/** Keys that describe a contract but do not change what a consumer can send, read or call. */
const SD_DESCRIPTIVE = ['description', 'summary', 'doc', 'title', 'example', 'examples', 'since', 'externalDocs', 'deprecated'];

/** Containers whose keys are names a consumer uses (properties, methods, paths...): a key spelled like an annotation is still a member. */
const SD_NAME_CONTAINERS = ['properties', 'methods', 'cases', 'enum_cases', 'constants', 'paths', 'exports', 'types', 'symbols', 'vocabularies', 'frozen', 'components', 'schemas', 'responses', 'parameters', 'patternProperties', '$defs', 'definitions', 'platform'];

/** JSON Schema / OpenAPI keywords that narrow what a client may send: adding one to a request is breaking. */
const SD_NARROWING = ['maxLength', 'minLength', 'pattern', 'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'minItems', 'maxItems', 'uniqueItems', 'multipleOf', 'minProperties', 'maxProperties', 'format', 'enum', 'const', 'additionalProperties', 'required', 'security', 'type'];

/** Fields that identify an element of a list of objects, in order of preference. */
const SD_IDENTITY = [['name', 'in'], ['operationId'], ['path'], ['slug'], ['$ref'], ['id'], ['name']];

/** @param list<string> $arguments */
function sdGit(string $repo, array $arguments, bool $allowFailure = false): string
{
    $command = 'git -C '.escapeshellarg($repo).' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1';
    exec($command, $lines, $code);
    $output = implode("\n", $lines);

    if ($code !== 0 && ! $allowFailure) {
        throw new RuntimeException('git '.$arguments[0].' failed: '.trim($output));
    }

    return $code === 0 ? $output : '';
}

/** Binary-safe `git show`. */
function sdShow(string $repo, string $rev, string $path): ?string
{
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(['git', '-C', $repo, 'show', $rev.':'.$path], $descriptors, $pipes);

    if (! is_resource($process)) {
        throw new RuntimeException('Cannot start git');
    }
    $content = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($process) === 0 ? (string) $content : null;
}

/** @return list<string> */
function sdPaths(string $repo, string $rev): array
{
    if ($rev === 'worktree') {
        $raw = sdGit($repo, ['ls-files', '-z', '--cached', '--others', '--exclude-standard']);
        $paths = array_values(array_filter(explode("\0", $raw), static fn (string $path): bool => is_file($repo.'/'.$path)));
    } else {
        $paths = array_values(array_filter(explode("\0", sdGit($repo, ['ls-tree', '-r', '--name-only', '-z', $rev]))));
    }
    sort($paths);

    return $paths;
}

function sdRead(string $repo, string $rev, string $path): ?string
{
    if ($rev === 'worktree') {
        $file = $repo.'/'.$path;

        return is_file($file) ? (string) file_get_contents($file) : null;
    }

    return sdShow($repo, $rev, $path);
}

/** @return string|null the surface a path belongs to */
function sdSurface(string $path): ?string
{
    return match (true) {
        (bool) preg_match('#^packages/(?:.+/)?resources/contracts/php-api\.json$#', $path) => 'php-api',
        (bool) preg_match('#^packages/(?:.+/)?resources/contracts/openapi\.json$#', $path) => 'openapi',
        (bool) preg_match('#^packages/(?:.+/)?resources/contracts/json-schema/.+\.json$#', $path) => 'json-schema',
        (bool) preg_match('#^packages/(?:.+/)?resources/contracts/(?:events/.+|asyncapi)\.json$#', $path) => 'events',
        (bool) preg_match('#^packages/(?:.+/)?resources/contracts/nodes\.json$#', $path) => 'nodes',
        (bool) preg_match('#^packages/(?:.+/)?resources/contracts/config-schema\.json$#', $path) => 'config',
        (bool) preg_match('#^tests/Fixtures/Identities/[^/]+\.json$#', $path) => 'identities',
        (bool) preg_match('#^packages/(?:.+/)?database/migrations/[^/]+_chatom_[^/]+\.php$#', $path) => 'schema-steps',
        (bool) preg_match('#^packages/[^/]+/package\.json$#', $path) => 'npm',
        (bool) preg_match('#^packages/[^/]+/resources/contracts/.+\.json$#', $path) => 'contracts',
        (bool) preg_match('#^packages/[^/]+/composer\.json$#', $path) => 'ownership',
        default => null,
    };
}

final class SdReport
{
    /** @var list<array{surface: string, path: string, change: string}> */
    public array $breaking = [];

    /** @var list<array{surface: string, path: string, change: string}> */
    public array $added = [];

    public function breaking(string $surface, string $path, string $change): void
    {
        $this->breaking[] = ['surface' => $surface, 'path' => $path, 'change' => $change];
    }

    public function added(string $surface, string $path, string $change): void
    {
        $this->added[] = ['surface' => $surface, 'path' => $path, 'change' => $change];
    }
}

function sdPointer(string $base, string|int $key): string
{
    return $base.'/'.str_replace(['~', '/'], ['~0', '~1'], (string) $key);
}

/** Split a PHP parameter list at the commas outside brackets, parentheses and quotes. @return list<string> */
function sdSplitTopLevel(string $text): array
{
    $parts = [];
    $depth = 0;
    $quote = null;
    $current = '';

    for ($i = 0, $length = strlen($text); $i < $length; $i++) {
        $char = $text[$i];

        if ($quote !== null) {
            $current .= $char;

            if ($char === '\\' && $i + 1 < $length) {
                $current .= $text[++$i];
            } elseif ($char === $quote) {
                $quote = null;
            }

            continue;
        }

        if ($char === '\'' || $char === '"') {
            $quote = $char;
        } elseif (in_array($char, ['(', '[', '{', '<'], true)) {
            $depth++;
        } elseif (in_array($char, [')', ']', '}', '>'], true)) {
            $depth--;
        } elseif ($char === ',' && $depth === 0) {
            $parts[] = trim($current);
            $current = '';

            continue;
        }
        $current .= $char;
    }

    if (trim($current) !== '') {
        $parts[] = trim($current);
    }

    return $parts;
}

/** @return array{head: string, params: list<string>, return: string}|null */
function sdParseSignature(string $signature): ?array
{
    $open = strpos($signature, '(');

    if ($open === false) {
        return null;
    }
    $depth = 0;
    $quote = null;
    $close = null;

    for ($i = $open, $length = strlen($signature); $i < $length; $i++) {
        $char = $signature[$i];

        if ($quote !== null) {
            if ($char === '\\') {
                $i++;
            } elseif ($char === $quote) {
                $quote = null;
            }

            continue;
        }

        if ($char === '\'' || $char === '"') {
            $quote = $char;
        } elseif ($char === '(') {
            $depth++;
        } elseif ($char === ')' && --$depth === 0) {
            $close = $i;

            break;
        }
    }

    if ($close === null) {
        return null;
    }

    return [
        'head' => trim(substr($signature, 0, $open)),
        'params' => sdSplitTopLevel(substr($signature, $open + 1, $close - $open - 1)),
        'return' => trim(ltrim(trim(substr($signature, $close + 1)), ':')),
    ];
}

/** A signature change as 'added' (compatible), 'breaking' (with the reason) or null (identical). @return array{string, string}|null */
function sdSignatureChange(string $old, string $new): ?array
{
    if ($old === $new) {
        return null;
    }
    $a = sdParseSignature($old);
    $b = sdParseSignature($new);

    if ($a === null || $b === null) {
        return ['breaking', 'signature changed: '.$old.' -> '.$new];
    }

    if ($a['head'] !== $b['head']) {
        return ['breaking', 'head changed: '.$a['head'].' -> '.$b['head']];
    }

    if ($a['return'] !== $b['return']) {
        return ['breaking', 'return type changed: '.$a['return'].' -> '.$b['return']];
    }

    foreach ($a['params'] as $index => $param) {
        if (! isset($b['params'][$index])) {
            return ['breaking', 'parameter removed: '.$param];
        }

        if ($b['params'][$index] !== $param) {
            return ['breaking', 'parameter changed: '.$param.' -> '.$b['params'][$index]];
        }
    }

    foreach (array_slice($b['params'], count($a['params'])) as $param) {
        if (! str_contains($param, '=') && ! str_starts_with($param, '...') && ! preg_match('/^[^$]*\.\.\.\$/', $param)) {
            return ['breaking', 'required parameter added: '.$param];
        }
    }

    return ['added', 'optional parameter appended'];
}

/** @return string|int|null the identity of a list element, null when the list is positional */
function sdElementKey(mixed $element): string|int|null
{
    if (! is_array($element)) {
        return null;
    }

    foreach (SD_IDENTITY as $fields) {
        $values = [];

        foreach ($fields as $field) {
            if (! isset($element[$field]) || ! is_scalar($element[$field])) {
                continue 2;
            }
            $values[] = (string) $element[$field];
        }

        return implode('|', $fields).'='.implode('|', $values);
    }

    return null;
}

/** 'response' when the server produces the value (events, responses, data schemas), 'request' when a client sends it. */
function sdDirection(string $surface, string $pointer): string
{
    return match ($surface) {
        'events' => 'response',
        'json-schema' => str_contains($pointer, '/json-schema/requests/') ? 'request' : 'response',
        // Shared component schemas may serve both sides; they count as output, the stricter reading of `required`.
        'openapi' => str_contains($pointer, '/responses/') || str_contains($pointer, '/components/schemas/') ? 'response' : 'request',
        default => 'request',
    };
}

function sdWalk(SdReport $report, string $surface, string $pointer, mixed $old, mixed $new, string $parentKey = ''): void
{
    if ($old === $new) {
        return;
    }

    if (is_array($old) && is_array($new)) {
        $oldList = array_is_list($old);
        $newList = array_is_list($new);

        if ($oldList && $newList) {
            sdWalkList($report, $surface, $pointer, $old, $new, $parentKey);

            return;
        }

        if ($old === [] || $new === [] || (! $oldList && ! $newList)) {
            sdWalkMap($report, $surface, $pointer, $old, $new, $parentKey);

            return;
        }
    }

    if ($parentKey === 'required' && is_bool($old) && is_bool($new)) {
        $response = sdDirection($surface, $pointer) === 'response';
        $report->{$new || $response ? 'breaking' : 'added'}($surface, $pointer, $new ? 'became required' : 'no longer required');

        return;
    }

    $report->breaking($surface, $pointer, 'changed: '.json_encode($old, JSON_UNESCAPED_SLASHES).' -> '.json_encode($new, JSON_UNESCAPED_SLASHES));
}

/**
 * @param  array<string|int, mixed>  $old
 * @param  array<string|int, mixed>  $new
 */
function sdWalkMap(SdReport $report, string $surface, string $pointer, array $old, array $new, string $parentKey): void
{
    foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
        $value = $old[$key] ?? $new[$key] ?? null;

        // An annotation (a description, a title) is prose; a member that happens to be called `title` is not.
        if (is_string($key) && in_array($key, SD_DESCRIPTIVE, true) && ! in_array($parentKey, SD_NAME_CONTAINERS, true)
            && (is_scalar($value) || in_array($key, ['example', 'examples', 'externalDocs'], true))) {
            continue;
        }
        $child = sdPointer($pointer, $key);
        $constraint = is_string($key) && in_array($key, SD_NARROWING, true) && $value !== false && $value !== [] && ! in_array($parentKey, SD_NAME_CONTAINERS, true)
            && sdDirection($surface, $pointer) === 'request' && in_array($surface, ['openapi', 'json-schema'], true);

        if (! array_key_exists($key, $new)) {
            $report->{$constraint ? 'added' : 'breaking'}($surface, $child, $constraint ? 'constraint removed' : 'removed');
        } elseif (! array_key_exists($key, $old)) {
            $report->{$constraint ? 'breaking' : 'added'}($surface, $child, $constraint ? 'constraint added to a request' : 'added');
        } elseif ($surface === 'php-api' && $parentKey === 'methods' && is_string($old[$key]) && is_string($new[$key])) {
            if (($change = sdSignatureChange($old[$key], $new[$key])) !== null) {
                $report->{$change[0]}($surface, $child, $change[1]);
            }
        } else {
            sdWalk($report, $surface, $child, $old[$key], $new[$key], (string) $key);
        }
    }
}

/**
 * @param  list<mixed>  $old
 * @param  list<mixed>  $new
 */
function sdWalkList(SdReport $report, string $surface, string $pointer, array $old, array $new, string $parentKey): void
{
    $scalars = array_filter(array_merge($old, $new), 'is_scalar') === array_merge($old, $new);

    if ($scalars) {
        // php-api modifiers are exact: adding `final` or `readonly` narrows what a consumer may do.
        $exact = $surface === 'php-api' && $parentKey === 'modifiers';
        $set = static fn (array $values): array => array_values(array_unique(array_map(static fn (mixed $value): string => json_encode($value), $values)));
        $removed = array_diff($set($old), $set($new));
        $appended = array_diff($set($new), $set($old));

        $response = sdDirection($surface, $pointer) === 'response';

        foreach ($removed as $value) {
            if ($exact && in_array($value, ['"final"', '"readonly"'], true)) {
                $report->added($surface, $pointer, 'modifier dropped: '.$value);
            } elseif ($parentKey === 'required' && ! $response) {
                $report->added($surface, $pointer, 'no longer required: '.$value);
            } elseif ($parentKey === 'required') {
                $report->breaking($surface, $pointer, 'no longer guaranteed in output: '.$value);
            } else {
                $report->breaking($surface, $pointer, 'removed: '.$value);
            }
        }

        foreach ($appended as $value) {
            if ($parentKey === 'required' || $exact) {
                $report->breaking($surface, $pointer, ($exact ? 'modifier added: ' : 'now required: ').$value);
            } else {
                $report->added($surface, $pointer, 'added: '.$value);
            }
        }

        return;
    }

    $keyed = static function (array $list): ?array {
        $result = [];

        foreach ($list as $element) {
            $key = sdElementKey($element);

            if ($key === null || isset($result[$key])) {
                return null;
            }
            $result[$key] = $element;
        }

        return $result;
    };
    $oldKeyed = $keyed($old);
    $newKeyed = $keyed($new);

    if ($oldKeyed === null || $newKeyed === null) {
        // Positional lists (allOf, oneOf, tuples): the original positions are the contract, appended items are new.
        foreach ($old as $index => $element) {
            if (! array_key_exists($index, $new)) {
                $report->breaking($surface, sdPointer($pointer, $index), 'removed');
            } else {
                sdWalk($report, $surface, sdPointer($pointer, $index), $element, $new[$index]);
            }
        }

        foreach (array_slice($new, count($old), null, true) as $index => $element) {
            $report->added($surface, sdPointer($pointer, $index), 'added');
        }

        return;
    }

    foreach ($oldKeyed as $key => $element) {
        if (! array_key_exists($key, $newKeyed)) {
            $report->breaking($surface, sdPointer($pointer, $key), 'removed');
        } else {
            sdWalk($report, $surface, sdPointer($pointer, $key), $element, $newKeyed[$key]);
        }
    }

    foreach ($newKeyed as $key => $element) {
        if (array_key_exists($key, $oldKeyed)) {
            continue;
        }

        if ($parentKey === 'parameters' && is_array($element) && ($element['required'] ?? false) === true) {
            $report->breaking($surface, sdPointer($pointer, $key), 'required parameter added');
        } else {
            $report->added($surface, sdPointer($pointer, $key), 'added');
        }
    }
}

/** @return mixed decoded JSON, or the list of frozen entries for identities */
function sdDecode(string $surface, string $path, string $content): mixed
{
    $data = json_decode($content, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new RuntimeException($path.' is not valid JSON: '.json_last_error_msg());
    }

    if ($surface === 'ownership') {
        return array_intersect_key($data['extra']['chatom']['owns'] ?? [], array_flip(['routes', 'config', 'event-types', 'commands', 'npm-exports']));
    }

    if ($surface === 'identities') {
        // Only the frozen vocabularies are a promise; `unfrozen` ones may change until they are frozen.
        $frozen = [];

        foreach (($data['vocabularies'] ?? []) as $name => $vocabulary) {
            $frozen[$name] = $vocabulary['frozen'] ?? [];
        }

        return $frozen;
    }

    if ($surface === 'npm') {
        return ['name' => $data['name'] ?? null, 'exports' => $data['exports'] ?? []];
    }

    if ($surface === 'config') {
        // Keys are a list keyed by `path`; the walk keys them through SD_IDENTITY.
        return $data;
    }

    return $data;
}

/**
 * @param  array<string, string>  $old  path => content
 * @param  array<string, string>  $new  path => content
 */
function sdCompare(array $old, array $new): SdReport
{
    $report = new SdReport;

    foreach ($old + $new as $path => $_) {
        $surface = sdSurface($path);

        if ($surface === null) {
            continue;
        }

        if (! array_key_exists($path, $new)) {
            $report->breaking($surface, '/'.$path, 'file removed');

            continue;
        }

        if (! array_key_exists($path, $old)) {
            $report->added($surface, '/'.$path, 'file added');

            continue;
        }

        if ($surface === 'schema-steps') {
            // A published step is immutable: the same file name with other content is a rewritten migration.
            if ($old[$path] !== $new[$path]) {
                $report->breaking($surface, '/'.$path, 'published schema step content changed');
            }

            continue;
        }
        $before = sdDecode($surface, $path, $old[$path]);
        $after = sdDecode($surface, $path, $new[$path]);
        if ($surface === 'php-api' && is_array($before) && is_array($after)) {
            $before = sdNormalizePhpApiManifest($before);
            $after = sdNormalizePhpApiManifest($after);
        }
        sdWalk($report, $surface, '/'.$path, $before, $after);

        if ($surface === 'php-api' && is_array($before) && is_array($after)) {
            foreach ($before['types'] ?? [] as $symbol => $type) {
                if (($type['kind'] ?? '') !== 'interface' || ($type['spiKind'] ?? '') !== 'implement') {
                    continue;
                }
                foreach (array_diff_key($after['types'][$symbol]['methods'] ?? [], $type['methods'] ?? []) as $method => $_signature) {
                    $pointer = sdPointer(sdPointer('/'.$path.'/types', $symbol).'/methods', $method);
                    $report->breaking($surface, $pointer, 'required SPI Implement method added');
                    $report->added = array_values(array_filter($report->added, static fn (array $entry): bool => $entry['path'] !== $pointer));
                }
            }
        }
    }

    return $report;
}

function sdMajorOf(string $ref): ?int
{
    if (preg_match('#^(?:refs/tags/)?(?:[a-z][a-z0-9-]*/v|v|candidate/)?(\d+)\.\d+\.\d+#', $ref, $match)) {
        return (int) $match[1];
    }

    return null;
}

/** @param list<string> $paths
 * @return array<string, array<string, list<string>>>
 */
function sdIdentityClaims(string $repo, string $rev, array $paths): array
{
    $claims = [];

    foreach ($paths as $path) {
        if (preg_match('#^packages/([^/]+)/composer\.json$#D', $path, $match) === 1) {
            /** @var array{extra?: array{chatom?: array{owns?: array<string, list<string>>}}} $manifest */
            $manifest = json_decode(sdRead($repo, $rev, $path) ?? throw new RuntimeException('Cannot read '.$path), true, flags: JSON_THROW_ON_ERROR);
            $claims[$match[1]] = $manifest['extra']['chatom']['owns'] ?? [];
        }
    }
    foreach ($paths as $path) {
        if (preg_match('#^packages/([^/]+)/(config/[^/]+\.php|resources/contracts/nodes\.json)$#D', $path, $match) !== 1) {
            continue;
        }
        $content = sdRead($repo, $rev, $path) ?? throw new RuntimeException('Cannot read '.$path);

        if (str_starts_with($match[2], 'config/')) {
            preg_match_all('/\benv\(\s*[\'"]([^\'"]+)[\'"]/', $content, $env);
            $claims[$match[1]]['env'] = array_merge($claims[$match[1]]['env'] ?? [], $env[1]);
        } else {
            /** @var array{nodes?: list<array{slug: string}>} $nodes */
            $nodes = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
            $claims[$match[1]]['nodes'] = array_column($nodes['nodes'] ?? [], 'slug');
        }
    }

    return $claims;
}

/** @param array<string, array<string, list<string>>> $claims */
function sdIdentityOwner(array $claims, string $category, string $identity): string
{
    foreach ($claims as $owner => $owns) {
        foreach ($owns[$category] ?? [] as $pattern) {
            if (fnmatch($pattern, $identity)
                || ($category === 'config' && str_starts_with($identity, $pattern.'.'))
                || ($category === 'paths' && str_starts_with($identity, rtrim($pattern, '/').'/'))
                || ($category === 'npm-exports' && str_starts_with($identity, $pattern.'/'))) {
                return $owner;
            }
        }
    }

    // Shared envelope and core-only vocabularies have no extension ownership claim.
    return 'core';
}

/** @param array<string, array<string, list<string>>> $claims */
function sdPackageIdentities(string $content, string $package, array $claims): ?string
{
    /** @var array{vocabularies?: array<string, array{frozen?: array<array-key, mixed>}>} $data */
    $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    $selected = [];

    foreach ($data['vocabularies'] ?? [] as $name => $vocabulary) {
        $frozen = $vocabulary['frozen'] ?? [];
        $list = array_is_list($frozen);
        $entries = [];

        foreach ($frozen as $key => $value) {
            $identity = $list ? $value : $key;

            if (! is_string($identity) || (in_array($name, ['migrations', 'module_codes'], true) && ! is_string($value))) {
                throw new RuntimeException('Invalid identity in '.$name);
            }
            $category = match ($name) {
                'routes', 'commands', 'env' => $name,
                'keys', 'nested_keys' => 'config',
                'wire_keys' => 'event-types',
                'exports' => 'npm-exports',
                'publish_tags' => 'publish-tags',
                'plugin_ids' => 'plugin-ids',
                'node_slugs', 'node_data' => 'nodes',
                'schema_components', 'migrations', 'columns' => 'schema-components',
                'writers', 'eloquent_morph_api', 'reference_nodes' => 'paths',
                'values', 'space_entities' => 'tables',
                default => '',
            };
            $identity = match ($name) {
                'exports' => str_replace(' .', '', $identity),
                'migrations' => explode('/', $value)[0],
                'columns' => explode('/', $identity)[0],
                'values' => str_replace('.', '_', $identity),
                'space_entities' => $identity.'s',
                default => $identity,
            };
            $owner = match ($name) {
                'module_codes' => $value,
                'webhook_events' => 'webhooks',
                default => sdIdentityOwner($claims, $category, $identity),
            };

            if ($owner === 'core' && $category === 'tables') {
                $owner = sdIdentityOwner($claims, 'tables', 'chatom_'.$identity);

                if ($owner === 'core') {
                    $owner = sdIdentityOwner($claims, 'tables', 'chatom_'.explode('.', (string) $key)[0]);
                }
            }

            if ($owner === $package) {
                if ($list) {
                    $entries[] = $value;
                } else {
                    $entries[$key] = $value;
                }
            }
        }

        if ($entries !== []) {
            $selected[$name] = ['frozen' => $entries];
        }
    }

    return $selected === [] ? null : json_encode(['vocabularies' => $selected], JSON_THROW_ON_ERROR);
}

/** @return array<string, string> */
function sdCollect(string $repo, string $rev, string $package = 'core'): array
{
    $files = [];
    $paths = sdPaths($repo, $rev);
    $claims = sdIdentityClaims($repo, $rev, $paths);

    foreach ($paths as $path) {
        $identity = sdSurface($path) === 'identities';

        if ((str_starts_with($path, 'packages/'.$package.'/') || $identity) && sdSurface($path) !== null && ($content = sdRead($repo, $rev, $path)) !== null) {
            $content = $identity ? sdPackageIdentities($content, $package, $claims) : $content;

            if ($content !== null) {
                $files[$path] = $content;
            }
        }
    }

    return $files;
}

/** @return array{package: string, version: string, from: string, to: string, breaking: list<array{surface: string, path: string, change: string}>, added: list<array{surface: string, path: string, change: string}>, major: bool} */
function sdRun(string $repo, string $from, string $to, string $package = 'core'): array
{
    releaseSlug($package);

    if (sdGit($repo, ['rev-parse', '--verify', '--quiet', '--end-of-options', $from.'^{commit}'], true) === '') {
        throw new RuntimeException('Unknown baseline ref '.$from);
    }

    if ($to !== 'worktree' && sdGit($repo, ['rev-parse', '--verify', '--quiet', '--end-of-options', $to.'^{commit}'], true) === '') {
        throw new RuntimeException('Unknown revision '.$to);
    }
    $report = sdCompare(sdCollect($repo, $from, $package), sdCollect($repo, $to, $package));
    $toLabel = $to === 'worktree' ? 'worktree' : trim(sdGit($repo, ['rev-parse', $to.'^{commit}']));
    $baselineMajor = sdMajorOf($from);
    $content = sdRead($repo, $to, 'composer.json');
    /** @var array<string, mixed> $manifest */
    $manifest = $content === null ? [] : json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    $version = releaseVersion($manifest, $package);
    $headMajor = sdMajorOf($version);
    $major = $baselineMajor !== null && $headMajor !== null && $headMajor > $baselineMajor;

    $manifestPath = 'packages/'.$package.'/resources/contracts/php-api.json';
    $before = json_decode(sdRead($repo, $from, $manifestPath) ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    $after = json_decode(sdRead($repo, $to, $manifestPath) ?? '{}', true, flags: JSON_THROW_ON_ERROR);

    return ['package' => $package, 'version' => $version, 'from' => $from, 'to' => $toLabel, 'breaking' => $report->breaking, 'added' => $report->added, 'major' => $major,
        'public_additions' => sdPublicAdditions($before, $after), 'public_counts' => ['base' => sdPublicCounts($before), 'candidate' => sdPublicCounts($after)]];
}

/**
 * Format a Packman php-api/1 method array into a canonical signature string for diffs.
 *
 * @param  array<string, mixed>  $method
 */
function sdPhpApiMethodSignature(string $name, array $method): string
{
    $params = [];
    foreach ($method['parameters'] ?? [] as $param) {
        $typeStr = (string) ($param['type'] ?? '');
        $piece = $typeStr !== '' ? $typeStr.' ' : '';
        $piece .= ($param['by_reference'] ?? false) ? '&' : '';
        $piece .= ($param['variadic'] ?? false) ? '...' : '';
        $piece .= '$'.($param['name'] ?? '');

        if (($param['optional'] ?? false) && array_key_exists('default', $param) && $param['default'] !== null) {
            $piece .= ' = '.$param['default'];
        }
        $params[] = trim($piece);
    }

    $prefix = implode(' ', array_filter([
        ($method['visibility'] ?? 'public') === 'protected' ? 'protected' : null,
        ($method['static'] ?? false) ? 'static' : null,
        ($method['abstract'] ?? false) ? 'abstract' : null,
    ]));
    $return = $method['return'] ?? null;

    return trim($prefix.' '.$name.'('.implode(', ', $params).')'.(is_string($return) && $return !== '' ? ': '.$return : ''));
}

/**
 * Normalize Packman php-api/1 manifest shape (`symbols`) into comparable `types` shape.
 *
 * @param  array<string, mixed>  $manifest
 * @return array<string, mixed>
 */
function sdNormalizePhpApiManifest(array $manifest): array
{
    if (! isset($manifest['symbols']) || isset($manifest['types'])) {
        return $manifest;
    }

    $types = [];
    foreach ($manifest['symbols'] as $symbol => $raw) {
        if (! is_array($raw)) {
            continue;
        }
        $isFinal = (bool) ($raw['final'] ?? false);
        $isEnum = ($raw['kind'] ?? '') === 'enum';
        $isInterface = ($raw['kind'] ?? '') === 'interface';
        $modifiers = array_values(array_filter([
            $isFinal && ! $isEnum ? 'final' : null,
            ($raw['abstract'] ?? false) && ! $isInterface ? 'abstract' : null,
            ($raw['readonly'] ?? false) && ! $isEnum ? 'readonly' : null,
        ]));

        $methods = [];
        foreach ($raw['methods'] ?? [] as $name => $method) {
            if (! is_array($method)) {
                $methods[(string) $name] = $method;

                continue;
            }
            if ($isFinal && ($method['visibility'] ?? 'public') === 'protected') {
                continue;
            }
            $methods[(string) $name] = sdPhpApiMethodSignature((string) $name, $method);
        }

        $properties = [];
        foreach ($raw['properties'] ?? [] as $name => $prop) {
            if (! is_array($prop)) {
                $properties[(string) $name] = $prop;

                continue;
            }
            if ($isFinal && ($prop['visibility'] ?? 'public') === 'protected') {
                continue;
            }
            $propPrefix = trim(implode(' ', array_filter([
                ($prop['visibility'] ?? 'public') === 'protected' ? 'protected' : null,
                ($prop['static'] ?? false) ? 'static' : null,
                ($prop['readonly'] ?? false) ? 'readonly' : null,
                (string) ($prop['type'] ?? ''),
            ])));
            $properties[(string) $name] = $propPrefix;
        }
        foreach ($raw['methods']['__construct']['parameters'] ?? [] as $param) {
            $flags = (int) ($param['flags'] ?? 0);
            $isPromotedPublic = ($flags & 1) !== 0;
            $isPromotedProtected = ($flags & 2) !== 0 && ! $isFinal;
            if (! ($isPromotedPublic || $isPromotedProtected)) {
                continue;
            }
            $name = (string) ($param['name'] ?? '');
            if ($name === '' || isset($properties[$name])) {
                continue;
            }
            $properties[$name] = trim(implode(' ', array_filter([
                $isPromotedProtected ? 'protected' : null,
                ($raw['readonly'] ?? false) || ($flags & 128) !== 0 ? 'readonly' : null,
                (string) ($param['type'] ?? ''),
            ])));
        }

        $constants = [];
        foreach ($raw['constants'] ?? [] as $key => $const) {
            if (is_array($const) && isset($const['name'])) {
                if ($isFinal && ($const['visibility'] ?? 'public') === 'protected') {
                    continue;
                }
                $constants[(string) $const['name']] = (string) ($const['type'] ?? '');
            } else {
                $constants[(string) $key] = $const;
            }
        }

        $cases = [];
        foreach ($raw['enum_cases'] ?? [] as $key => $case) {
            if (is_array($case) && isset($case['name'])) {
                $cases[(string) $case['name']] = $case['value'] ?? null;
            } else {
                $cases[(string) $key] = $case;
            }
        }

        $entry = [
            'kind' => $raw['kind'] ?? 'class',
            'layer' => $raw['layer'] ?? 'api',
            'since' => $raw['since'] ?? '1.0',
        ];
        if (($entry['layer'] === 'spi') && isset($raw['spi_kind'])) {
            $entry['spiKind'] = $raw['spi_kind'];
        }
        if ($modifiers !== []) {
            $entry['modifiers'] = $modifiers;
        }
        if (isset($raw['extends']) && is_array($raw['extends']) && $raw['extends'] !== []) {
            $entry['extends'] = count($raw['extends']) === 1 ? $raw['extends'][0] : $raw['extends'];
        }
        if (isset($raw['implements']) && is_array($raw['implements']) && $raw['implements'] !== []) {
            $entry['implements'] = $raw['implements'];
        }
        if ($cases !== []) {
            $entry['cases'] = $cases;
        }
        if ($constants !== []) {
            $entry['constants'] = $constants;
        }
        if ($properties !== []) {
            $entry['properties'] = $properties;
        }
        if ($methods !== []) {
            $entry['methods'] = $methods;
        }

        $types[(string) $symbol] = $entry;
    }

    return [
        'schema' => $manifest['schema'] ?? 'php-api/1',
        'package' => $manifest['package'] ?? '',
        'types' => $types,
        'platform' => $manifest['platform'] ?? [],
        '_php_api_v1' => true,
    ];
}

/** Stable manifest identities, shared with the public necessity gate. A new type lists its members explicitly. */
function sdPublicAdditions(array $before, array $after): array
{
    $isV1 = isset($after['symbols']) && ! isset($after['types']);
    $before = sdNormalizePhpApiManifest($before);
    $after = sdNormalizePhpApiManifest($after);

    $added = [];
    foreach ($after['types'] ?? [] as $symbol => $type) {
        $category = sdPublicCategory($symbol, $type);
        $members = [];
        foreach (['methods', 'properties', 'constants', 'cases'] as $family) {
            foreach (array_keys($type[$family] ?? []) as $member) {
                if (! isset($before['types'][$symbol]) || ! array_key_exists($member, $before['types'][$symbol][$family] ?? [])) {
                    $members[] = $family.'/'.$member;
                }
            }
        }
        sort($members);

        if (! isset($before['types'][$symbol])) {
            $added[sdPointer('/types', $symbol)] = ['symbol' => $symbol, 'category' => $category, 'members' => $members, 'compatibility' => 'additive'];
        } else {
            foreach ($members as $member) {
                $required = str_starts_with($member, 'methods/') && ($before['types'][$symbol]['kind'] ?? '') === 'interface' && ($before['types'][$symbol]['spiKind'] ?? '') === 'implement';
                $added[sdPointer('/types', $symbol).'/'.$member] = ['symbol' => $symbol.'::'.substr($member, strpos($member, '/') + 1), 'category' => $category, 'members' => [], 'compatibility' => $required ? 'breaking' : 'additive'];
            }
        }
    }
    if (! $isV1) {
        // Non-PHP host surfaces already owned by each package's authoritative manifest.
        foreach (['config', 'routes', 'commands', 'providers'] as $family) {
            $index = static function (array $values) use ($family): array {
                if ($family === 'config') {
                    return $values;
                }
                $out = [];
                foreach ($values as $value) {
                    $out[is_array($value) ? ($value['name'] ?? json_encode($value)) : $value] = $value;
                }

                return $out;
            };
            $old = $index($before['platform'][$family] ?? []);
            foreach (array_diff_key($index($after['platform'][$family] ?? []), $old) as $key => $_value) {
                $pointer = sdPointer('/platform/'.$family, $key);
                $added[$pointer] = ['symbol' => $pointer, 'category' => 'wire', 'members' => [], 'compatibility' => 'additive'];
            }
        }
    }
    ksort($added);

    return $added;
}

function sdPublicCategory(string $symbol, array $type): string
{
    return match (true) {
        str_contains($symbol, '\\Testing\\'), str_starts_with($symbol, 'Chatom\\Testkit\\') => 'testing',
        ($type['layer'] ?? '') === 'spi' => 'spi.'.($type['spiKind'] ?? $type['spi_kind'] ?? 'invalid'),
        default => $type['layer'] ?? 'invalid',
    };
}

function sdPublicCounts(array $manifest): array
{
    $manifest = sdNormalizePhpApiManifest($manifest);
    $counts = array_fill_keys(['api', 'spi.call', 'spi.implement', 'wire', 'testing'], 0);
    foreach ($manifest['types'] ?? [] as $symbol => $type) {
        $category = sdPublicCategory($symbol, $type);
        $counts[$category] = ($counts[$category] ?? 0) + 1;
    }
    foreach (['config', 'routes', 'commands', 'providers'] as $family) {
        $counts['wire'] += count($manifest['platform'][$family] ?? []);
    }

    return $counts;
}

/** @param array<string, mixed> $options */
function sdMain(array $options): int
{
    if (isset($options['self-test'])) {
        return sdSelfTest();
    }

    if (! isset($options['from']) || ! is_string($options['from']) || $options['from'] === '') {
        throw new RuntimeException('Usage: surface-diff.php --from=<ref> [--to=<rev>|worktree] [--output=<file>] [--repo=<dir>]');
    }
    $repo = realpath(is_string($options['repo'] ?? null) ? $options['repo'] : (getcwd() ?: '.'));

    if ($repo === false) {
        throw new RuntimeException('Repository directory does not exist');
    }
    $result = sdRun($repo, $options['from'], is_string($options['to'] ?? null) ? $options['to'] : 'HEAD', $options['package'] ?? 'core');
    $json = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;

    if (isset($options['output']) && is_string($options['output'])) {
        file_put_contents($options['output'], $json);
    }
    echo $json;

    if ($result['breaking'] !== [] && $result['major']) {
        fwrite(STDERR, 'surface-diff: '.count($result['breaking']).' breaking change(s) accepted: HEAD is a new major over '.$result['from'].PHP_EOL);

        return 0;
    }

    return $result['breaking'] === [] ? 0 : 3;
}

// -------------------------------------------------------------------------------------------------- self-test

/** @return array<string, array<string, string>> fixture files at the baseline tag */
function sdFixtureFiles(): array
{
    $json = static fn (array $data): string => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

    return [
        'composer.json' => $json(['name' => 'fixture/chatom', 'extra' => ['chatom' => ['packages' => ['core' => '1.0.0', 'forum' => '1.0.0']]]]),
        'packages/core/composer.json' => $json(['extra' => ['chatom' => ['owns' => ['routes' => ['chatom.*'], 'commands' => ['chatom:fixture'], 'config' => ['chatom'], 'event-types' => ['message.*'], 'npm-exports' => ['@fixture/chatom']]]]]),
        'packages/core/resources/contracts/php-api.json' => $json(['schema' => 'chatom.php-api/1', 'types' => [
            'Fixture\\Mailer' => ['kind' => 'class', 'layer' => 'api', 'modifiers' => ['final'], 'methods' => ['send' => 'send(string $to, int $retries = 3): bool', 'summary' => 'summary(): string'], 'cases' => []],
            'Fixture\\Mode' => ['kind' => 'enum', 'layer' => 'api', 'cases' => ['Fast' => 'fast', 'Slow' => 'slow']],
        ], 'platform' => ['routes' => [['name' => 'chatom.a', 'uri' => 'a'], ['name' => 'chatom.c', 'uri' => 'c']]]]),
        'packages/core/resources/contracts/openapi.json' => $json(['openapi' => '3.1.0', 'paths' => [
            '/channels' => ['get' => ['operationId' => 'channels.index', 'parameters' => [['name' => 'limit', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'default' => 20]]], 'responses' => ['200' => ['description' => 'ok']]]],
        ]]),
        'packages/core/resources/contracts/json-schema/message.json' => $json(['$id' => 'urn:fixture:message', 'type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string'], 'title' => ['type' => 'string'], 'kind' => ['type' => 'string', 'enum' => ['text', 'image']]]]),
        'packages/core/resources/contracts/json-schema/requests/create.json' => $json(['$id' => 'urn:fixture:create', 'type' => 'object', 'required' => ['name'], 'properties' => ['name' => ['type' => 'string'], 'note' => ['type' => 'string', 'maxLength' => 10]]]),
        'packages/core/resources/contracts/events/message.created.json' => $json(['$id' => 'urn:fixture:event', 'type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]]),
        'packages/core/resources/contracts/errors.json' => $json(['codes' => ['invalid_configuration', 'forbidden']]),
        'packages/core/resources/contracts/nodes.json' => $json(['schema' => 'chatom-nodes/v1', 'nodes' => [['slug' => 'fixture.card', 'version' => 1]]]),
        'packages/core/resources/contracts/config-schema.json' => $json(['package' => 'core', 'keys' => [['path' => 'chatom.limit', 'type' => 'int', 'default' => 10, 'env' => 'CHATOM_LIMIT']]]),
        'tests/Fixtures/Identities/errors.json' => $json(['section' => 'errors', 'vocabularies' => ['core_codes' => ['frozen' => ['not_found', 'forbidden'], 'unfrozen' => []]]]),
        'packages/core/database/migrations/2026_10_01_000001_chatom_default_core_create_channels.php' => "<?php\n// step 1\n",
        'packages/core/package.json' => $json(['name' => '@fixture/chatom', 'exports' => ['.' => ['import' => './dist/index.js'], './react' => ['import' => './dist/react.js']]]),
    ];
}

/**
 * @param  array<string, string|null>  $changes  path => new content (null deletes)
 */
function sdCase(string $repo, string $base, array $changes): array
{
    $branch = 'case-'.bin2hex(random_bytes(4));
    sdGit($repo, ['checkout', '--quiet', '-b', $branch, $base]);

    foreach ($changes as $path => $content) {
        if ($content === null) {
            sdGit($repo, ['rm', '--quiet', '--', $path]);

            continue;
        }

        // git removes emptied directories behind PHP's back, so the cached stat of the last checked directory can be stale.
        clearstatcache();

        if (! is_dir(dirname($repo.'/'.$path))) {
            mkdir(dirname($repo.'/'.$path), 0777, true);
        }
        file_put_contents($repo.'/'.$path, $content);
        sdGit($repo, ['add', '--', $path]);
    }
    sdGit($repo, ['commit', '--quiet', '--allow-empty', '-m', 'case']);
    $process = proc_open([PHP_BINARY, __FILE__, '--from=candidate/1.0.0-1', '--to=HEAD', '--repo='.$repo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $exit = proc_close($process);
    sdGit($repo, ['checkout', '--quiet', $base]);

    return ['exit' => $exit, 'report' => json_decode((string) $stdout, true)];
}

function sdSelfTest(): int
{
    $repo = sys_get_temp_dir().'/chatom-surface-diff-'.bin2hex(random_bytes(6));
    mkdir($repo, 0700);
    $failures = [];

    try {
        sdGit($repo, ['init', '--quiet', '--initial-branch=base']);
        sdGit($repo, ['config', 'user.name', 'surface-diff self-test']);
        sdGit($repo, ['config', 'user.email', 'self-test@localhost']);
        sdGit($repo, ['config', 'commit.gpgsign', 'false']);
        sdGit($repo, ['config', 'tag.gpgsign', 'false']);
        sdGit($repo, ['config', 'core.hooksPath', '/dev/null']);

        foreach (sdFixtureFiles() as $path => $content) {
            if (! is_dir(dirname($repo.'/'.$path))) {
                mkdir(dirname($repo.'/'.$path), 0777, true);
            }
            file_put_contents($repo.'/'.$path, $content);
        }
        sdGit($repo, ['add', '--all']);
        sdGit($repo, ['commit', '--quiet', '-m', 'baseline']);
        sdGit($repo, ['tag', 'candidate/1.0.0-1']);
        $base = 'base';
        $files = sdFixtureFiles();
        $edit = static function (string $path, callable $change) use ($files): string {
            $data = json_decode($files[$path], true);
            $change($data);

            return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
        };
        $php = 'packages/core/resources/contracts/php-api.json';
        $api = 'packages/core/resources/contracts/openapi.json';
        $schema = 'packages/core/resources/contracts/json-schema/message.json';
        $request = 'packages/core/resources/contracts/json-schema/requests/create.json';
        $event = 'packages/core/resources/contracts/events/message.created.json';
        $nodes = 'packages/core/resources/contracts/nodes.json';
        $config = 'packages/core/resources/contracts/config-schema.json';
        $identities = 'tests/Fixtures/Identities/errors.json';
        $step = 'packages/core/database/migrations/2026_10_01_000001_chatom_default_core_create_channels.php';
        $npm = 'packages/core/package.json';

        // [label, changes, expected exit]
        $cases = [
            ['no change', [], 0],
            ['manifest: optional parameter appended', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mailer']['methods']['send'] = 'send(string $to, int $retries = 3, bool $async = false): bool';
            })], 0],
            ['manifest: enum case added', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mode']['cases']['Auto'] = 'auto';
            })], 0],
            ['manifest: parameter renamed', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mailer']['methods']['send'] = 'send(string $recipient, int $retries = 3): bool';
            })], 3],
            ['manifest: default changed', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mailer']['methods']['send'] = 'send(string $to, int $retries = 5): bool';
            })], 3],
            ['manifest: required parameter appended', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mailer']['methods']['send'] = 'send(string $to, int $retries = 3, bool $async): bool';
            })], 3],
            ['manifest: enum case removed', [$php => $edit($php, function (&$d) {
                unset($d['types']['Fixture\\Mode']['cases']['Slow']);
            })], 3],
            ['manifest: marker changed', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mailer']['layer'] = 'internal';
            })], 3],
            ['manifest: modifier final dropped', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mailer']['modifiers'] = [];
            })], 0],
            ['manifest: modifier abstract added', [$php => $edit($php, function (&$d) {
                $d['types']['Fixture\\Mailer']['modifiers'][] = 'abstract';
            })], 3],
            ['manifest: method named like an annotation removed', [$php => $edit($php, function (&$d) {
                unset($d['types']['Fixture\\Mailer']['methods']['summary']);
            })], 3],
            ['manifest: route inserted between named entries', [$php => $edit($php, function (&$d) {
                array_splice($d['platform']['routes'], 1, 0, [['name' => 'chatom.b', 'uri' => 'b']]);
            })], 0],
            ['manifest: route removed', [$php => $edit($php, function (&$d) {
                array_shift($d['platform']['routes']);
            })], 3],
            ['json-schema: property named title removed', [$schema => $edit($schema, function (&$d) {
                unset($d['properties']['title']);
            })], 3],
            ['json-schema: response required relaxed', [$schema => $edit($schema, function (&$d) {
                $d['required'] = [];
            })], 3],
            ['json-schema: request required relaxed', [$request => $edit($request, function (&$d) {
                $d['required'] = [];
            })], 0],
            ['json-schema: request required extended', [$request => $edit($request, function (&$d) {
                $d['required'][] = 'note';
            })], 3],
            ['json-schema: request constraint added', [$request => $edit($request, function (&$d) {
                $d['properties']['name']['maxLength'] = 3;
            })], 3],
            ['json-schema: request constraint removed', [$request => $edit($request, function (&$d) {
                unset($d['properties']['note']['maxLength']);
            })], 0],
            ['events: required relaxed', [$event => $edit($event, function (&$d) {
                $d['required'] = [];
            })], 3],
            ['openapi: operation security added', [$api => $edit($api, function (&$d) {
                $d['paths']['/channels']['get']['security'] = [['bearer' => []]];
            })], 3],
            ['openapi: operation added', [$api => $edit($api, function (&$d) {
                $d['paths']['/channels']['post'] = ['operationId' => 'channels.store', 'responses' => ['201' => ['description' => 'created']]];
            })], 0],
            ['openapi: optional parameter added', [$api => $edit($api, function (&$d) {
                $d['paths']['/channels']['get']['parameters'][] = ['name' => 'cursor', 'in' => 'query', 'required' => false];
            })], 0],
            ['openapi: path removed', [$api => $edit($api, function (&$d) {
                unset($d['paths']['/channels']);
            })], 3],
            ['openapi: required parameter added', [$api => $edit($api, function (&$d) {
                $d['paths']['/channels']['get']['parameters'][] = ['name' => 'space', 'in' => 'query', 'required' => true];
            })], 3],
            ['openapi: default changed', [$api => $edit($api, function (&$d) {
                $d['paths']['/channels']['get']['parameters'][0]['schema']['default'] = 50;
            })], 3],
            ['json-schema: optional property added', [$schema => $edit($schema, function (&$d) {
                $d['properties']['topic'] = ['type' => 'string'];
            })], 0],
            ['json-schema: description edited', [$schema => $edit($schema, function (&$d) {
                $d['properties']['id']['description'] = 'Identifier';
            })], 0],
            ['json-schema: required extended', [$schema => $edit($schema, function (&$d) {
                $d['required'][] = 'kind';
            })], 3],
            ['json-schema: enum narrowed', [$schema => $edit($schema, function (&$d) {
                $d['properties']['kind']['enum'] = ['text'];
            })], 3],
            ['json-schema: $id changed', [$schema => $edit($schema, function (&$d) {
                $d['$id'] = 'urn:fixture:message:2';
            })], 3],
            ['events: event added', ['packages/core/resources/contracts/events/message.pinned.json' => $files[$event]], 0],
            ['events: event removed', [$event => null], 3],
            ['events: property removed', [$event => $edit($event, function (&$d) {
                unset($d['properties']['id']);
            })], 3],
            ['nodes: node added', [$nodes => $edit($nodes, function (&$d) {
                $d['nodes'][] = ['slug' => 'fixture.table', 'version' => 1];
            })], 0],
            ['nodes: node removed', [$nodes => $edit($nodes, function (&$d) {
                $d['nodes'] = [];
            })], 3],
            ['config: key added', [$config => $edit($config, function (&$d) {
                $d['keys'][] = ['path' => 'chatom.other', 'type' => 'bool', 'default' => false];
            })], 0],
            ['config: default changed', [$config => $edit($config, function (&$d) {
                $d['keys'][0]['default'] = 11;
            })], 3],
            ['config: key renamed', [$config => $edit($config, function (&$d) {
                $d['keys'][0]['path'] = 'chatom.max';
            })], 3],
            ['config: env changed', [$config => $edit($config, function (&$d) {
                $d['keys'][0]['env'] = 'CHATOM_MAX';
            })], 3],
            ['identities: entry added', [$identities => $edit($identities, function (&$d) {
                $d['vocabularies']['core_codes']['frozen'][] = 'conflict';
            })], 0],
            ['identities: entry removed', [$identities => $edit($identities, function (&$d) {
                array_pop($d['vocabularies']['core_codes']['frozen']);
            })], 3],
            ['schema steps: step added', ['packages/core/database/migrations/2026_10_01_000002_chatom_default_core_create_members.php' => "<?php\n// step 2\n"], 0],
            ['schema steps: step content changed', [$step => "<?php\n// step 1 rewritten\n"], 3],
            ['schema steps: step basename changed', [$step => null, 'packages/core/database/migrations/2026_10_02_000001_chatom_default_core_create_channels.php' => "<?php\n// step 1\n"], 3],
            ['npm: subpath added', [$npm => $edit($npm, function (&$d) {
                $d['exports']['./vue'] = ['import' => './dist/vue.js'];
            })], 0],
            ['npm: subpath removed', [$npm => $edit($npm, function (&$d) {
                unset($d['exports']['./react']);
            })], 3],
            ['npm: export target changed', [$npm => $edit($npm, function (&$d) {
                $d['exports']['.']['import'] = './dist/other.js';
            })], 3],
            ['other package major cannot accept core break', [
                $php => $edit($php, function (&$d) {
                    unset($d['types']['Fixture\\Mode']);
                }),
                'composer.json' => $edit('composer.json', function (&$d) {
                    $d['extra']['chatom']['packages']['forum'] = '2.0.0';
                }),
            ], 3],
            ['ownership: routes removed', ['packages/core/composer.json' => $edit('packages/core/composer.json', function (&$d) {
                $d['extra']['chatom']['owns']['routes'] = [];
            })], 3],
            ['ownership: config removed', ['packages/core/composer.json' => $edit('packages/core/composer.json', function (&$d) {
                $d['extra']['chatom']['owns']['config'] = [];
            })], 3],
            ['ownership: event-types removed', ['packages/core/composer.json' => $edit('packages/core/composer.json', function (&$d) {
                $d['extra']['chatom']['owns']['event-types'] = [];
            })], 3],
            ['ownership: commands removed', ['packages/core/composer.json' => $edit('packages/core/composer.json', function (&$d) {
                $d['extra']['chatom']['owns']['commands'] = [];
            })], 3],
            ['ownership: npm-exports removed', ['packages/core/composer.json' => $edit('packages/core/composer.json', function (&$d) {
                $d['extra']['chatom']['owns']['npm-exports'] = [];
            })], 3],
            ['contracts: error code removed', ['packages/core/resources/contracts/errors.json' => $edit('packages/core/resources/contracts/errors.json', function (&$d) {
                $d['codes'] = [];
            })], 3],
            ['new major: breaking is reported, exit 0', [
                $php => $edit($php, function (&$d) {
                    unset($d['types']['Fixture\\Mode']);
                }),
                'composer.json' => $edit('composer.json', function (&$d) {
                    $d['extra']['chatom']['packages']['core'] = '2.0.0';
                }),
            ], 0, true],
        ];

        foreach ($cases as $case) {
            [$label, $changes, $expected] = $case;
            $result = sdCase($repo, $base, $changes);

            if ($result['exit'] !== $expected) {
                $failures[] = $label.': exit '.$result['exit'].', expected '.$expected;
            } elseif (($case[3] ?? false) === true && ($result['report']['breaking'] ?? []) === []) {
                $failures[] = $label.': breaking change must still be printed';
            } elseif ($expected === 3 && ($result['report']['breaking'] ?? []) === []) {
                $failures[] = $label.': exit 3 without breaking entries';
            } elseif ($expected === 0 && ($case[3] ?? false) !== true && ($result['report']['breaking'] ?? ['x']) !== []) {
                $failures[] = $label.': unexpected breaking entries';
            }
        }

        // A tool error is exit 1, not a pass.
        $process = proc_open([PHP_BINARY, __FILE__, '--from=candidate/9.9.9-9', '--repo='.$repo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);

        if (proc_close($process) !== 1) {
            $failures[] = 'unknown baseline ref must exit 1';
        }

        // The worktree side reads files that are not committed.
        file_put_contents($repo.'/packages/core/resources/contracts/nodes.json', $edit($nodes, function (&$d) {
            $d['nodes'] = [];
        }));
        $worktree = sdRun($repo, 'candidate/1.0.0-1', 'worktree');

        if ($worktree['breaking'] === []) {
            $failures[] = 'worktree: removed node not reported';
        }
    } catch (Throwable $error) {
        $failures[] = 'self-test error: '.$error->getMessage();
    } finally {
        $temporary = sys_get_temp_dir();

        if (str_starts_with($repo, $temporary.'/chatom-surface-diff-') && is_dir($repo)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() && ! $file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($repo);
        }
    }

    if ($failures !== []) {
        fwrite(STDERR, "surface-diff self-test FAILED:\n - ".implode("\n - ", $failures).PHP_EOL);

        return 1;
    }
    echo 'surface-diff self-test: ok'.PHP_EOL;

    return 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    try {
        exit(sdMain(getopt('', ['package:', 'from:', 'to:', 'output:', 'repo:', 'self-test']) ?: []));
    } catch (Throwable $error) {
        fwrite(STDERR, 'SURFACE_DIFF_ERROR: '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}
