#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__.'/package-source-hash.php';

/**
 * Executable documentation / release-truth gate.
 *
 * One harness. The claim manifest is the contract source. Fence metadata
 * (`chatom-claim=` / `class=`) is a pointer into that manifest, not a second
 * inventory. Path repositories, npm workspaces and generated HTML are not
 * release proof.
 */
function chatomDocsRoot(?string $root = null): string
{
    return $root ?? dirname(__DIR__);
}

/**
 * @return array<string, mixed>
 */
function chatomDocsLoadJson(string $path): array
{
    $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded)) {
        throw new RuntimeException("invalid JSON: {$path}");
    }

    return $decoded;
}

/**
 * @return list<string>
 */
function chatomDocsMarkdownFiles(string $docsDir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($docsDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if (! $file instanceof SplFileInfo || $file->getExtension() !== 'md') {
            continue;
        }
        $path = $file->getPathname();

        if (str_contains($path, '/node_modules/') || str_contains($path, '/.vitepress/')) {
            continue;
        }
        $out[] = $path;
    }
    sort($out);

    return $out;
}

/**
 * @return list<array{file: string, info: string, body: string, claim: ?string, class: ?string}>
 */
function chatomDocsExtractFences(string $file): array
{
    $text = (string) file_get_contents($file);

    if (preg_match_all('/^```([^\n]*)\n(.*?)(?:^```)/ms', $text, $matches, PREG_SET_ORDER) === 0) {
        return [];
    }
    $rows = [];
    foreach ($matches as $match) {
        $info = trim($match[1]);
        $claim = null;
        $class = null;

        if (preg_match('/chatom-claim=([A-Z0-9-]+)/', $info, $c) === 1) {
            $claim = $c[1];
        }

        if (preg_match('/class=(current|experimental|target|historical|illustrative)/', $info, $k) === 1) {
            $class = $k[1];
        }
        $rows[] = [
            'file' => $file,
            'info' => $info,
            'body' => $match[2],
            'claim' => $claim,
            'class' => $class,
        ];
    }

    return $rows;
}

/**
 * @return list<string>
 */
function chatomDocsPhpSymbols(string $body): array
{
    $symbols = [];

    if (preg_match_all('/\b(Chatom\\\\[A-Za-z0-9_\\\\]+)/', $body, $m) === 1 || isset($m[1])) {
        foreach ($m[1] ?? [] as $symbol) {
            $symbols[] = $symbol;
        }
    }

    return array_values(array_unique($symbols));
}

/**
 * @return list<string>
 */
function chatomDocsArtisanCommands(string $body): array
{
    $commands = [];

    if (preg_match_all('/\bchatom:[a-z0-9:-]+/', $body, $m) === 1 || isset($m[0])) {
        foreach ($m[0] ?? [] as $command) {
            $commands[] = $command;
        }
    }

    return array_values(array_unique($commands));
}

function chatomDocsResolveLink(string $fromFile, string $href, string $docsDir): ?string
{
    $href = trim($href);
    $href = preg_replace('/\s+".*"$/', '', $href) ?? $href;
    $href = explode('#', $href, 2)[0];

    if ($href === '' || preg_match('#^(https?:|mailto:|tel:)#', $href) === 1) {
        return null;
    }

    if (str_starts_with($href, '/')) {
        $rel = ltrim($href, '/');
        $candidates = [
            $docsDir.'/'.$rel.'.md',
            $docsDir.'/'.$rel,
            $docsDir.'/'.$rel.'/index.md',
        ];
    } else {
        $base = dirname($fromFile);
        $candidates = [
            $base.'/'.$href,
            $base.'/'.$href.'.md',
        ];
    }
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return '__missing__';
}

/**
 * Format a php-api/1 method array into the canonical signature string used by doc claims.
 *
 * @param  array<string, mixed>  $method
 */
function chatomDocsFormatMethod(string $name, array $method): string
{
    $canonicalType = static function (?string $type): string {
        if ($type === null || $type === '') {
            return '';
        }

        if (str_contains($type, '|')) {
            $parts = explode('|', $type);
            sort($parts, SORT_STRING);

            return implode('|', $parts);
        }

        return $type;
    };

    $params = [];
    foreach ($method['parameters'] ?? [] as $param) {
        $typeStr = $canonicalType($param['type'] ?? null);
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
    $return = $canonicalType($method['return'] ?? null);

    return trim($prefix.' '.$name.'('.implode(', ', $params).')'.($return !== '' ? ': '.$return : ''));
}

/** Snapshot-shaped view of the php-api manifests for the claim assertions. */
function chatomDocsSurface(string $root): array
{
    $view = ['contracts' => [], 'exceptions' => [], 'facade' => [], 'commands' => [], 'packages' => []];
    foreach ((glob($root.'/packages/*/resources/contracts/php-api.json') ?: []) as $file) {
        $m = chatomDocsLoadJson($file);
        $types = $m['symbols'] ?? $m['types'] ?? [];
        foreach ($types as $fqcn => $t) {
            if ($t['kind'] === 'interface') {
                $methods = [];
                foreach ($t['methods'] ?? [] as $methodName => $method) {
                    $methods[] = is_string($method) ? $method : chatomDocsFormatMethod((string) $methodName, $method);
                }
                $view['contracts'][$fqcn] = $methods;
            }

            if ($t['kind'] === 'class' && str_contains($fqcn, '\\Exceptions\\')) {
                $extends = $t['extends'] ?? '';
                $view['exceptions'][$fqcn] = is_array($extends) ? (string) ($extends[0] ?? '') : (string) $extends;
            }
        }

        $packageRoot = dirname($file, 3);
        $composer = chatomDocsLoadJson($packageRoot.'/composer.json');
        foreach ($composer['extra']['laravel']['providers'] ?? [] as $provider) {
            $view['packages'][] = ['name' => $composer['name'], 'provider' => $provider];
        }

        $srcDir = $packageRoot.'/src';
        if (is_dir($srcDir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $entry) {
                if (! $entry instanceof SplFileInfo || $entry->getExtension() !== 'php') {
                    continue;
                }
                $path = str_replace('\\', '/', $entry->getPathname());
                if (! str_contains($path, '/Console/') || ! str_ends_with($path, 'Command.php')) {
                    continue;
                }
                $src = (string) file_get_contents($path);
                if (preg_match("/\\\$signature\s*=\s*'([^']+)'/", $src, $cm) === 1) {
                    $sig = preg_split('/\s+/', trim($cm[1]))[0] ?? '';
                    if ($sig !== '') {
                        $view['commands'][] = ['name' => $sig];
                    }
                }
            }
        }
    }
    $core = chatomDocsLoadJson($root.'/packages/core/resources/contracts/php-api.json');
    $coreTypes = $core['symbols'] ?? $core['types'] ?? [];
    $view['facade'] = array_keys($coreTypes['Chatom\\Chatom']['methods'] ?? []);   // accessor names

    return $view;
}

/**
 * @param  array<string, mixed>  $manifest
 * @param  array<string, mixed>  $inputs
 * @return list<string>
 */
function chatomDocsCheckAssertions(string $root, array $manifest, array $inputs): array
{
    $errors = [];
    $snapshot = chatomDocsSurface($root);

    if (! is_array($snapshot)) {
        return ['public API snapshot is unreadable'];
    }

    foreach ($manifest['claims'] as $claim) {
        if (($claim['class'] ?? '') !== 'current') {
            continue;
        }
        $id = (string) $claim['id'];
        $artifact = $claim['artifact'] ?? null;

        if (! is_array($artifact) || ($artifact['package'] ?? '') === '' || ($artifact['receipt'] ?? '') === '') {
            $errors[] = "{$id}: current claim missing packed artifact identity";

            continue;
        }
        $receiptPath = $root.'/'.$artifact['receipt'];

        if (! is_file($receiptPath)) {
            $errors[] = "{$id}: missing packed receipt {$artifact['receipt']}";

            continue;
        }
        $receipt = chatomDocsLoadJson($receiptPath);

        if (($receipt['status'] ?? '') !== 'green') {
            $errors[] = "{$id}: packed receipt is not green";
        }
        $hashes = $receipt['artifact_sha256'] ?? [];
        $archive = (string) ($artifact['archive'] ?? '');

        if ($archive === '' || ! is_array($hashes) || ! isset($hashes[$archive])) {
            $errors[] = "{$id}: receipt does not name archive {$archive}";
        }
        $assertion = (string) ($claim['assertion'] ?? '');
        $errors = array_merge($errors, chatomDocsRunAssertion($root, $id, $assertion, $claim, $snapshot, $inputs));
    }

    return $errors;
}

/**
 * @param  array<string, mixed>  $claim
 * @param  array<string, mixed>  $snapshot
 * @param  array<string, mixed>  $inputs
 * @return list<string>
 */
function chatomDocsRunAssertion(
    string $root,
    string $id,
    string $assertion,
    array $claim,
    array $snapshot,
    array $inputs,
): array {
    return match ($assertion) {
        'composer-package-name' => chatomDocsAssertComposerName($root, $id, $claim, $inputs),
        'provider-discovered' => chatomDocsAssertProvider($id, $claim, $snapshot),
        'snapshot-contract-methods' => chatomDocsAssertContract($id, $claim, $snapshot),
        'snapshot-facade-methods' => chatomDocsAssertFacade($id, $claim, $snapshot),
        'error-schema-required' => chatomDocsAssertErrorSchema($root, $id),
        'webhook-event-wire-key' => chatomDocsAssertWebhookKey($root, $id, $claim),
        'snapshot-command' => chatomDocsAssertCommand($id, $claim, $snapshot),
        'repair-dry-run-default' => chatomDocsAssertRepairDryRun($root, $id),
        default => ["{$id}: unknown assertion {$assertion}"],
    };
}

/**
 * @param  array<string, mixed>  $claim
 * @param  array<string, mixed>  $inputs
 * @return list<string>
 */
function chatomDocsAssertComposerName(string $root, string $id, array $claim, array $inputs): array
{
    $package = (string) ($claim['artifact']['package'] ?? '');
    $names = array_column($inputs['packages'] ?? [], 'name');

    if (! in_array($package, $names, true)) {
        return ["{$id}: package {$package} is not a declared Composer export"];
    }
    foreach ($inputs['packages'] as $row) {
        if ($row['name'] === $package) {
            $composer = chatomDocsLoadJson($root.'/'.$row['source']);

            return $composer['name'] === $package ? [] : ["{$id}: {$row['source']} name drifted from {$package}"];
        }
    }

    return ["{$id}: package row missing"];
}

/**
 * @param  array<string, mixed>  $claim
 * @param  array<string, mixed>  $snapshot
 * @return list<string>
 */
function chatomDocsAssertProvider(string $id, array $claim, array $snapshot): array
{
    $want = (string) ($claim['symbols'][0] ?? '');
    foreach ($snapshot['packages'] as $row) {
        if (($row['provider'] ?? '') === $want) {
            return [];
        }
    }

    return ["{$id}: provider {$want} missing from public snapshot"];
}

/**
 * @param  array<string, mixed>  $claim
 * @param  array<string, mixed>  $snapshot
 * @return list<string>
 */
function chatomDocsAssertContract(string $id, array $claim, array $snapshot): array
{
    $fqcn = (string) ($claim['symbols'][0] ?? '');
    $methods = $snapshot['contracts'][$fqcn] ?? null;

    if (! is_array($methods)) {
        return ["{$id}: {$fqcn} is not in the public contract inventory"];
    }
    foreach ($claim['methods'] ?? [] as $method) {
        if (! in_array($method, $methods, true)) {
            return ["{$id}: {$fqcn} missing method {$method}"];
        }
    }

    return [];
}

/**
 * @param  array<string, mixed>  $claim
 * @param  array<string, mixed>  $snapshot
 * @return list<string>
 */
function chatomDocsAssertFacade(string $id, array $claim, array $snapshot): array
{
    $have = $snapshot['facade'];
    foreach ($claim['methods'] ?? [] as $method) {
        if (! in_array($method, $have, true)) {
            return ["{$id}: facade missing {$method}"];
        }
    }

    return [];
}

/**
 * @return list<string>
 */
function chatomDocsAssertErrorSchema(string $root, string $id): array
{
    $schema = chatomDocsLoadJson($root.'/packages/core/resources/contracts/json-schema/problem.json');
    $required = $schema['required'] ?? [];

    if ($required !== ['type', 'title', 'status', 'detail', 'code', 'instance']) {
        return ["{$id}: problem schema required fields drifted"];
    }

    return [];
}

/**
 * @param  array<string, mixed>  $claim
 * @return list<string>
 */
function chatomDocsAssertWebhookKey(string $root, string $id, array $claim): array
{
    $path = $root.'/packages/core/src/Outbox/Enums/OutboxEvent.php';
    $src = (string) file_get_contents($path);
    $key = (string) ($claim['wire_key'] ?? '');

    if ($key === '' || ! str_contains($src, "'{$key}'")) {
        return ["{$id}: OutboxEvent does not declare {$key}"];
    }

    if (str_contains($src, "'message.sent'")) {
        return ["{$id}: live key must not be message.sent"];
    }

    return [];
}

/**
 * @param  array<string, mixed>  $claim
 * @param  array<string, mixed>  $snapshot
 * @return list<string>
 */
function chatomDocsAssertCommand(string $id, array $claim, array $snapshot): array
{
    $command = (string) ($claim['command'] ?? '');
    $have = array_column($snapshot['commands'], 'name');

    if (! in_array($command, $have, true)) {
        return ["{$id}: command {$command} missing from public snapshot"];
    }

    return [];
}

/**
 * @return list<string>
 */
function chatomDocsAssertRepairDryRun(string $root, string $id): array
{
    $src = (string) file_get_contents($root.'/packages/core/src/Repair/Internal/Console/RepairCommand.php');

    if (! str_contains($src, '{--apply :') || ! str_contains($src, 'omit for dry-run')) {
        return ["{$id}: chatom:repair is no longer dry-run by default"];
    }

    return [];
}

/**
 * PSR-4 prefixes of every package, longest first.
 *
 * @return array<string, string> namespace prefix (no trailing \) => absolute source dir
 */
function chatomDocsPsr4(string $root): array
{
    static $cache = [];

    if (isset($cache[$root])) {
        return $cache[$root];
    }
    $map = [];
    // autoload-dev is included because test namespaces are documented (architecture/structure).
    foreach ([$root.'/composer.json', ...(glob($root.'/packages/*/composer.json') ?: [])] as $composer) {
        $json = chatomDocsLoadJson($composer);
        foreach ([...($json['autoload']['psr-4'] ?? []), ...($json['autoload-dev']['psr-4'] ?? [])] as $prefix => $dir) {
            $map[rtrim((string) $prefix, '\\')] = dirname($composer).'/'.rtrim((string) $dir, '/');
        }
    }
    uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

    return $cache[$root] = $map;
}

/** A class/interface/trait/enum file or a namespace directory exists for the symbol. */
function chatomDocsSymbolResolves(string $root, string $symbol): bool
{
    foreach (chatomDocsPsr4($root) as $prefix => $dir) {
        if ($symbol === $prefix) {
            return is_dir($dir);
        }

        if (str_starts_with($symbol, $prefix.'\\')) {
            $rest = str_replace('\\', '/', substr($symbol, strlen($prefix) + 1));

            return is_file($dir.'/'.$rest.'.php') || is_dir($dir.'/'.$rest);
        }
    }

    return false;
}

/**
 * Every Chatom\… symbol named in a page (prose and fences) must exist, except in ADRs, in the
 * upgrade guide (it names the symbols of the previous release on purpose) and in fences marked
 * class=historical or class=illustrative.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
function chatomDocsCheckSymbols(string $root, array $files, string $docsDir): array
{
    $errors = [];
    foreach ($files as $file) {
        if (str_contains($file, '/architecture/adr/') || str_ends_with($file, '/docs/upgrade.md')) {
            continue;
        }
        $text = (string) file_get_contents($file);
        $text = preg_replace('/^```[^\n]*class=(historical|illustrative)[^\n]*\n.*?^```/ms', '', $text) ?? $text;
        preg_match_all('/(?<![\\\\\w])\\\\?(Chatom(?:\\\\{1,2}[A-Z][A-Za-z0-9_]*)+)/', $text, $m);
        foreach (array_unique($m[1]) as $raw) {
            $symbol = str_replace('\\\\', '\\', $raw);

            if (! chatomDocsSymbolResolves($root, $symbol)) {
                $rel = ltrim(substr($file, strlen($docsDir)), '/');
                $errors[] = "unresolved symbol {$symbol} in {$rel}";
            }
        }
    }

    return $errors;
}

/**
 * Published pages never cite the work plan that produced them: plan, phase and item ids rot and mean nothing to a
 * reader. ADRs are not exempt: the plan tree is not published, so a plan id there dangles too.
 *
 * @param  list<string>  $files
 * @return list<string>
 */
function chatomDocsCheckPlanRefs(array $files, string $docsDir): array
{
    $errors = [];
    foreach ($files as $file) {
        // Plan, phase, item and decision ids (P09.4, D24, CH-201) and links into the plan tree.
        $pattern = '~\b(PLAN[0-9]+|P(?:0[0-9]|1[0-5])(?:\.[0-9]+)?|D[0-9]{2}|CH-[0-9]{3})\b|((?:findings|plans)/[\w.-]+)~';

        if (preg_match($pattern, (string) file_get_contents($file), $m) === 1) {
            $m[1] = $m[1] !== '' ? $m[1] : $m[2];
            $errors[] = "plan reference {$m[1]} in ".ltrim(substr($file, strlen($docsDir)), '/');
        }
    }

    return $errors;
}

/**
 * @param  list<string>  $files
 * @return list<string>
 */
function chatomDocsCheckLinks(array $files, string $docsDir): array
{
    $errors = [];
    $linkRe = '/\[[^\]]*\]\(([^)]+)\)/';
    foreach ($files as $file) {
        $text = (string) file_get_contents($file);

        if (preg_match_all($linkRe, $text, $m) === 0) {
            continue;
        }
        foreach ($m[1] as $href) {
            $resolved = chatomDocsResolveLink($file, $href, $docsDir);

            if ($resolved === '__missing__') {
                $errors[] = "broken link in {$file}: {$href}";
            }
        }
    }

    return $errors;
}

/**
 * @param  array<string, mixed>  $manifest
 * @param  list<array{file: string, info: string, body: string, claim: ?string, class: ?string}>  $fences
 * @param  array<string, mixed>  $inputs
 * @return list<string>
 */
function chatomDocsCheckFences(string $root, array $manifest, array $fences, array $inputs): array
{
    $errors = [];
    $byId = [];
    foreach ($manifest['claims'] as $claim) {
        $byId[$claim['id']] = $claim;
    }
    $phpAllow = array_merge(
        $inputs['php']['contracts'] ?? [],
        $inputs['php']['exceptions'] ?? [],
        $inputs['php']['providers'] ?? [],
        ['Chatom\\Facades\\Chatom', 'Chatom\\Outbox\\Enums\\OutboxEvent'],
    );
    $commandAllow = $inputs['php']['commands'] ?? [];
    $currentIds = [];

    foreach ($fences as $fence) {
        $claimId = $fence['claim'];

        if ($claimId === null) {
            continue;
        }

        if (! isset($byId[$claimId])) {
            $errors[] = "fence {$fence['file']} names unknown claim {$claimId}";

            continue;
        }
        $claim = $byId[$claimId];
        $declared = $fence['class'] ?? $claim['class'];

        if ($declared !== $claim['class']) {
            $errors[] = "fence {$fence['file']} class {$declared} != manifest {$claim['class']} for {$claimId}";
        }

        if ($claim['class'] === 'current') {
            $currentIds[] = $claimId;
            foreach (chatomDocsPhpSymbols($fence['body']) as $symbol) {
                if (! in_array($symbol, $phpAllow, true)) {
                    $errors[] = "stale symbol {$symbol} in current fence {$fence['file']} ({$claimId})";
                }
            }
            foreach (chatomDocsArtisanCommands($fence['body']) as $command) {
                if (! in_array($command, $commandAllow, true)) {
                    $errors[] = "broken command {$command} in current fence {$fence['file']} ({$claimId})";
                }
            }
        }

        if (in_array($claim['class'], ['target', 'historical'], true) && ($fence['class'] ?? null) === 'current') {
            $errors[] = "target/historical claim {$claimId} entered the current suite via {$fence['file']}";
        }
    }

    foreach ($manifest['claims'] as $claim) {
        if ($claim['class'] !== 'current') {
            continue;
        }
        $fixture = $root.'/'.$claim['fixture'];

        if (! is_file($fixture)) {
            $errors[] = "{$claim['id']}: missing fixture {$claim['fixture']}";
        }
    }

    return $errors;
}

/**
 * @return array{ok: bool, errors: list<string>, fences: int, claims: int}
 */
function chatomDocsClaimGateRun(string $root, ?string $docsOverride = null): array
{
    $docsDir = $docsOverride ?? ($root.'/docs');
    $manifest = chatomDocsLoadJson($root.'/tests/Consumers/Docs/claim-manifest.json');
    $inputs = chatomDocsLoadJson($root.'/tests/Consumers/Docs/api-reference-inputs.json');
    $errors = [];

    if (($manifest['schema_version'] ?? '') !== 'chatom-docs-claim-manifest/v1') {
        $errors[] = 'claim manifest schema drifted';
    }

    if (($inputs['schema_version'] ?? '') !== 'chatom-api-reference-inputs/v1') {
        $errors[] = 'api-reference-inputs schema drifted';
    }

    if (str_contains(json_encode($inputs, JSON_THROW_ON_ERROR), 'packages/core/src/')) {
        $errors[] = 'api-reference-inputs must not be a src glob';
    }

    $snapshot = chatomDocsSurface($root);
    foreach ($inputs['php']['contracts'] as $fqcn) {
        if (! isset($snapshot['contracts'][$fqcn])) {
            $errors[] = "api-reference contract {$fqcn} is not in the public API snapshot";
        }
    }
    foreach ($inputs['php']['exceptions'] as $fqcn) {
        if (! isset($snapshot['exceptions'][$fqcn])) {
            $errors[] = "api-reference exception {$fqcn} is not in the public API snapshot";
        }
    }

    $files = chatomDocsMarkdownFiles($docsDir);
    $fences = [];
    foreach ($files as $file) {
        $fences = array_merge($fences, chatomDocsExtractFences($file));
    }
    foreach (chatomDocsMarkdownFiles($root.'/tests/Consumers/Docs/fixtures/current') as $file) {
        $fences = array_merge($fences, chatomDocsExtractFences($file));
    }

    $errors = array_merge(
        $errors,
        chatomDocsCheckFences($root, $manifest, $fences, $inputs),
        chatomDocsCheckLinks($files, $docsDir),
        chatomDocsCheckSymbols($root, $files, $docsDir),
        chatomDocsCheckPlanRefs($files, $docsDir),
        chatomDocsCheckAssertions($root, $manifest, $inputs),
    );

    foreach ($manifest['claims'] as $claim) {
        if (in_array($claim['class'], ['target', 'historical'], true) && ($claim['assertion'] ?? null) !== null) {
            $errors[] = "{$claim['id']}: target/historical claim cannot enter the current assertion suite";
        }
    }

    return [
        'ok' => $errors === [],
        'errors' => $errors,
        'fences' => count($fences),
        'claims' => count($manifest['claims']),
    ];
}

/**
 * @return array{ok: bool, errors: list<string>}
 */
function chatomDocsNegativeControls(string $root): array
{
    $errors = [];
    $cases = [
        'broken-link.md' => 'broken link',
        'stale-symbol.md' => 'stale symbol',
        'broken-command.md' => 'broken command',
        'target-as-current.md' => 'entered the current suite',
        'unresolved-symbol.md' => 'unresolved symbol',
        'plan-reference.md' => 'plan reference',
    ];
    $tmp = sys_get_temp_dir().'/chatom-docs-neg-'.bin2hex(random_bytes(4));
    mkdir($tmp);
    foreach ($cases as $file => $needle) {
        $dir = $tmp.'/'.$file;
        mkdir($dir);
        copy($root.'/tests/Consumers/Docs/fixtures/negatives/'.$file, $dir.'/page.md');
        $result = chatomDocsClaimGateRun($root, $dir);
        $joined = implode("\n", $result['errors']);

        if ($result['ok'] || ! str_contains($joined, $needle)) {
            $errors[] = "negative {$file} was not detected (wanted {$needle})";
        }
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($tmp);

    return ['ok' => $errors === [], 'errors' => $errors];
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === __FILE__) {
    $root = chatomDocsRoot();
    $mode = $argv[1] ?? 'check';

    if ($mode === 'negative') {
        $result = chatomDocsNegativeControls($root);
    } else {
        $result = chatomDocsClaimGateRun($root);
    }
    fwrite(STDOUT, json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    exit($result['ok'] ? 0 : 1);
}
