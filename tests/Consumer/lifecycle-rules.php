<?php

declare(strict_types=1);

/**
 * Pure checks for the packed core → forum lifecycle. The disposable consumer
 * (tests/Consumer/lifecycle.php) gathers observations; these rules decide them.
 * They do not boot Laravel and they do not read the monorepo.
 */

/**
 * @param  array<string, mixed>  $observation
 * @param  array<string, mixed>  $state
 * @return array{ok: bool, problems: list<string>, state: array<string, mixed>, lines: list<string>}
 */
function consumerLifecycleEvaluate(string $stage, array $observation, array $state): array
{
    $problems = [];
    $lines = [];

    switch ($stage) {
        case 'core-only':
            $problems = consumerLifecycleAbsent($observation);

            if (($observation['core_message_id'] ?? '') === '' || ($observation['core_body_sha256'] ?? '') === '') {
                $problems[] = 'core message was not created';
            }

            if (($observation['doctor_errors'] ?? 1) !== 0) {
                $problems[] = 'doctor reports errors';
            }
            $state['core'] = consumerLifecycleCoreSnapshot($observation);
            $state['forum_space'] = 'forum';
            $lines[] = 'lifecycle: forum-source=unautoloadable';

            break;

        case 'forum-installed':
            $problems = array_merge(
                consumerLifecycleCoreDrift($state, $observation),
                ($observation['forum_class'] ?? false) === true ? [] : ['forum archive did not register'],
                ($observation['topic_slug'] ?? '') !== '' ? [] : ['forum topic was not created'],
                consumerLifecycleForumContentCaptured($observation),
            );
            $state['forum_space'] = (string) ($observation['forum_space'] ?? 'forum');
            $state['topic_slug'] = (string) ($observation['topic_slug'] ?? '');
            $state['forum_channel_id'] = (string) ($observation['forum_channel_id'] ?? '');
            $state['enabled_digest'] = (string) ($observation['definitions_digest'] ?? '');
            $state['enabled_route_contract_sha256'] = (string) ($observation['route_contract_sha256'] ?? '');
            $state['journal'] = array_values($observation['journal'] ?? []);
            $state['forum_tables'] = $observation['forum_tables'] ?? [];
            $state['forum_core_channel_rows'] = (int) ($observation['forum_core_channel_rows'] ?? 0);
            $state['registry_installed'] = array_values($observation['registry'] ?? []);
            $state['forum_content'] = is_array($observation['forum_content'] ?? null) ? $observation['forum_content'] : [];

            if ($state['forum_core_channel_rows'] < 1) {
                $problems[] = 'forum space has no core channel row';
            }

            break;

        case 'cache-parity':
            if (($observation['definitions_digest'] ?? '') !== ($state['enabled_digest'] ?? null)) {
                $problems[] = 'definitions digest changed under the route cache';
            }

            if (($observation['route_contract_sha256'] ?? '') !== ($state['enabled_route_contract_sha256'] ?? null)) {
                $problems[] = 'route contract changed under the route cache';
            }
            $problems = array_merge($problems, consumerLifecycleCoreDrift($state, $observation));

            break;

        case 'disabled-retain':
            $problems = array_merge(
                consumerLifecycleCoreDrift($state, $observation),
                consumerLifecycleDisabled($observation),
                consumerLifecycleRetainedForumContent($state, $observation),
            );
            $lines[] = 'lifecycle: disabled contributions=unregistered data=retained schema-component=unregistered';

            break;

        case 'code-removed':
            // Status still lists the forum component: the package is gone, so those rows are
            // unregistered and the tables stay. That is not the core-only "no schema" probe.
            $problems = array_merge(
                consumerLifecycleRuntimeAbsent($observation),
                consumerLifecycleCoreDrift($state, $observation),
                consumerLifecycleRetainedDiagnosis($observation),
                ($observation['forum_schema_state'] ?? '') === 'unregistered' ? [] : ['removed package was not reported as unregistered schema'],
                ($observation['topic_present'] ?? false) === true ? [] : ['forum topic row was deleted with the code'],
                consumerLifecycleRetainedForumContent($state, $observation),
                consumerLifecycleActiveRoutes($observation['active_route_names'] ?? []),
            );

            if (! str_contains((string) ($observation['stale_route_cache'] ?? ''), 'chatom.forum')) {
                $problems[] = 'stale route cache fixture lost the forum routes';
            }
            $lines[] = 'lifecycle: removed-routes=absent retained-schema=unregistered';

            break;

        case 'reinstalled':
            $problems = array_merge(
                consumerLifecycleCoreDrift($state, $observation),
                consumerLifecycleDuplicateMigrations($observation['journal'] ?? []),
                consumerLifecycleRetainedForumContent($state, $observation),
                ($observation['topic_present'] ?? false) === true ? [] : ['reinstall did not recover the forum topic'],
            );
            $saved = $state['journal'] ?? [];
            $current = array_values($observation['journal'] ?? []);
            sort($saved);
            $sorted = $current;
            sort($sorted);

            if ($sorted !== $saved) {
                $problems[] = 'reinstall changed the schema journal';
            }

            if (preg_match('/Migrating:/', (string) ($observation['migrate_output'] ?? '')) === 1) {
                $problems[] = 'reinstall ran schema steps that were already journaled';
            }

            break;

        case 'uninstall-component':
            $problems = array_merge(
                consumerLifecycleCoreDrift($state, $observation),
                consumerLifecycleUninstallPartition($state, $observation),
                consumerLifecycleRetainedForumSpaceCore($state, $observation),
            );

            if (($observation['dependent_uninstall_failed'] ?? false) !== true) {
                $problems[] = 'uninstall of forum-space core was allowed while forum still depends on it';
            }

            if (($observation['dependent_registry_unchanged'] ?? false) !== true) {
                $problems[] = 'failed dependent uninstall changed the registry';
            }
            $lines[] = 'lifecycle: uninstall forum-owned=removed forum-space-core=kept default-core=kept';

            break;

        case 'core-after-removal':
            $problems = array_merge(
                consumerLifecycleAbsent($observation),
                consumerLifecycleCoreDrift($state, $observation),
            );

            if (($observation['definitions_digest'] ?? '') !== ($state['core']['definitions_digest'] ?? null)) {
                $problems[] = 'core public surface changed after forum removal';
            }

            break;

        case 'fresh-reinstall':
            $problems = array_merge(
                consumerLifecycleCoreDrift($state, $observation),
                ($observation['topic_present'] ?? true) === false ? [] : ['fresh forum schema still has the uninstalled topic'],
                ($observation['forum_owned_tables_present'] ?? false) === true ? [] : ['fresh forum schema did not create forum-owned tables'],
                ($observation['forum_core_tables_present'] ?? false) === true ? [] : ['fresh install lost forum-space core tables'],
            );

            break;

        default:
            $problems[] = 'unknown lifecycle stage ['.$stage.']';
    }

    if ($problems === []) {
        $lines[] = 'lifecycle: stage='.$stage.' ok';
    }

    return ['ok' => $problems === [], 'problems' => $problems, 'state' => $state, 'lines' => $lines];
}

/**
 * Forum class, provider, routes and schema are absent.
 *
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
function consumerLifecycleRuntimeAbsent(array $observation): array
{
    $problems = [];

    if (($observation['forum_class'] ?? true) !== false) {
        $problems[] = 'forum class is autoloadable';
    }

    if (($observation['forum_provider'] ?? true) !== false) {
        $problems[] = 'forum provider is loaded';
    }

    if (($observation['forum_routes'] ?? []) !== []) {
        $problems[] = 'forum routes are present';
    }

    return $problems;
}

function consumerLifecycleAbsent(array $observation): array
{
    $problems = consumerLifecycleRuntimeAbsent($observation);

    if (($observation['forum_schema'] ?? false) !== false) {
        $problems[] = 'forum schema component is present';
    }

    return $problems;
}

/**
 * @param  list<string>  $routeNames
 * @return list<string>
 */
function consumerLifecycleActiveRoutes(array $routeNames): array
{
    $left = array_values(array_filter($routeNames, static fn (string $name): bool => str_starts_with($name, 'chatom.forum')));

    return $left === [] ? [] : ['rebuilt cache preserved removed forum routes: '.implode(', ', $left)];
}

/**
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
function consumerLifecycleDisabled(array $observation): array
{
    $problems = [];

    if (in_array('chatom.forum', $observation['graph'] ?? [], true)) {
        $problems[] = 'disabled forum plugin stayed in the graph';
    }

    if (($observation['forum_routes'] ?? []) !== []) {
        $problems[] = 'disabled forum plugin left routes';
    }

    if (($observation['topic_present'] ?? false) !== true) {
        $problems[] = 'disabling the plugin dropped forum rows';
    }

    // The forum space leaves the compiled graph with the plugin, so status reports
    // the installed tables as unregistered. The rows themselves stay.
    if (($observation['forum_schema_state'] ?? '') !== 'unregistered') {
        $problems[] = 'disabling the plugin did not report the retained schema as unregistered';
    }

    return $problems;
}

/**
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
function consumerLifecycleRetainedDiagnosis(array $observation): array
{
    $warning = (string) ($observation['schema_warning'] ?? '');

    if (! str_contains($warning, 'package not registered') && ! str_contains($warning, 'SCHEMA_COMPONENT_UNREGISTERED')) {
        return ['removed package was not reported as an unregistered component with tables kept'];
    }

    if (($observation['topic_present'] ?? false) !== true) {
        return ['retained schema diagnosis was reported but the topic row is gone'];
    }

    return [];
}

/**
 * @param  list<string>  $names
 * @return list<string>
 */
function consumerLifecycleDuplicateMigrations(array $names): array
{
    $counts = array_count_values($names);
    $duplicates = array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));

    return $duplicates === [] ? [] : ['duplicate schema steps: '.implode(', ', $duplicates)];
}

/**
 * Forum-owned tables go away. Forum-space core tables and the default-space message stay.
 *
 * @param  array<string, mixed>  $state
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
function consumerLifecycleUninstallPartition(array $state, array $observation): array
{
    $problems = [];
    $space = (string) ($state['forum_space'] ?? 'forum');

    foreach ($observation['registry'] ?? [] as $row) {
        if (($row['space'] ?? '') === $space && ($row['component'] ?? '') === 'forum') {
            $problems[] = 'forum component journal row survived uninstall: '.($row['migration'] ?? '');
        }
    }

    $coreLeft = false;

    foreach ($observation['registry'] ?? [] as $row) {
        if (($row['space'] ?? '') === $space && ($row['component'] ?? '') === 'core') {
            $coreLeft = true;
        }
    }

    if (! $coreLeft) {
        $problems[] = 'forum-space core journal rows were removed with the forum component';
    }

    if (($observation['forum_owned_tables_present'] ?? true) !== false) {
        $problems[] = 'forum-owned tables are still present';
    }

    if (($observation['forum_core_tables_present'] ?? false) !== true) {
        $problems[] = 'forum-space core tables were removed';
    }

    if ((int) ($observation['forum_core_channel_rows'] ?? -1) !== (int) ($state['forum_core_channel_rows'] ?? -2)) {
        $problems[] = 'forum-space core channel rows changed';
    }

    return $problems;
}

/**
 * @param  array<string, mixed>  $observation
 * @return array<string, mixed>
 */
function consumerLifecycleCoreSnapshot(array $observation): array
{
    return [
        'message_id' => (string) ($observation['core_message_id'] ?? ''),
        'channel_id' => (string) ($observation['core_channel_id'] ?? ''),
        'body_sha256' => (string) ($observation['core_body_sha256'] ?? ''),
        'definitions_digest' => (string) ($observation['definitions_digest'] ?? ''),
        'default_core_schema_sha256' => (string) ($observation['default_core_schema_sha256'] ?? ''),
        'core_route_contract_sha256' => (string) ($observation['core_route_contract_sha256'] ?? ''),
    ];
}

/**
 * @param  array<string, mixed>  $state
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
/** @return list<string> */
function consumerLifecycleForumContentKeys(): array
{
    return [
        'topic_slug',
        'topic_channel_id',
        'first_message_id',
        'first_post_sha256',
        'forum_channel_id',
        'forum_message_id',
        'forum_message_sha256',
    ];
}

/**
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
function consumerLifecycleForumContentCaptured(array $observation): array
{
    $content = $observation['forum_content'] ?? null;
    $problems = [];

    foreach (consumerLifecycleForumContentKeys() as $key) {
        if (! is_array($content) || (string) ($content[$key] ?? '') === '') {
            $problems[] = 'forum content '.$key.' was not observed';
        }
    }

    return $problems;
}

/**
 * @param  array<string, mixed>  $state
 * @param  array<string, mixed>  $observation
 * @param  list<string>  $keys
 * @return list<string>
 */
function consumerLifecycleContentDrift(array $state, array $observation, array $keys): array
{
    $saved = $state['forum_content'] ?? null;
    $current = $observation['forum_content'] ?? null;

    if (! is_array($saved) || ! is_array($current)) {
        return ['retained forum content was not observed'];
    }

    $problems = [];

    foreach ($keys as $key) {
        $expected = (string) ($saved[$key] ?? '');
        $actual = (string) ($current[$key] ?? '');

        if ($expected === '' || $actual === '' || $actual !== $expected) {
            $problems[] = 'retained forum '.$key.' changed';
        }
    }

    return $problems;
}

/**
 * @param  array<string, mixed>  $state
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
function consumerLifecycleRetainedForumContent(array $state, array $observation): array
{
    return consumerLifecycleContentDrift($state, $observation, consumerLifecycleForumContentKeys());
}

/**
 * Forum-owned tables may disappear. The forum-space core channel and first post stay.
 *
 * @param  array<string, mixed>  $state
 * @param  array<string, mixed>  $observation
 * @return list<string>
 */
function consumerLifecycleRetainedForumSpaceCore(array $state, array $observation): array
{
    return consumerLifecycleContentDrift($state, $observation, ['forum_channel_id', 'forum_message_id', 'forum_message_sha256']);
}

/**
 * Hash of the canonical definitions payload with one disposable install root
 * removed. The root is the only per-run input proven to change the digest.
 */
function consumerDefinitionsFingerprint(string $canonicalJson, string $disposableRoot): string
{
    $root = rtrim(str_replace('\\', '/', $disposableRoot), '/');

    if ($root !== '') {
        $canonicalJson = str_replace($root, 'consumer-work://app', $canonicalJson);
    }

    return hash('sha256', $canonicalJson);
}

function consumerLifecycleCoreDrift(array $state, array $observation): array
{
    $core = $state['core'] ?? [];
    $problems = [];

    foreach (['message_id', 'channel_id', 'body_sha256', 'default_core_schema_sha256', 'core_route_contract_sha256'] as $key) {
        $actual = $observation['core'][$key] ?? $observation['core_'.$key] ?? $observation[$key] ?? null;

        if ($actual !== ($core[$key] ?? null)) {
            $problems[] = 'default-space core '.$key.' changed';
        }
    }

    return $problems;
}

/**
 * Registry `tables` are already physical names (`chatom_forum_channels`). Prefixing
 * them again looks up a table that was never created, so the forum-space channel
 * count stays zero.
 *
 * @param  list<array<string, mixed>>  $registry
 * @return array{forum: list<string>, core: list<string>}
 */
function consumerLifecyclePhysicalTables(array $registry, string $spaceId): array
{
    $grouped = ['forum' => [], 'core' => []];

    foreach ($registry as $row) {
        if (($row['space'] ?? '') !== $spaceId) {
            continue;
        }

        $component = (string) ($row['component'] ?? '');

        if (! isset($grouped[$component])) {
            continue;
        }

        foreach ($row['tables'] ?? [] as $table) {
            if (is_string($table) && $table !== '') {
                $grouped[$component][] = $table;
            }
        }
    }

    foreach ($grouped as $component => $tables) {
        $grouped[$component] = array_values(array_unique($tables));
    }

    return $grouped;
}

/** @param list<array{name?: string, methods?: list<string>, uri?: string}> $routes */
function consumerLifecycleRouteContract(array $routes, bool $coreOnly): string
{
    $lines = [];

    foreach ($routes as $route) {
        $name = (string) ($route['name'] ?? '');

        if (! str_starts_with($name, 'chatom.')) {
            continue;
        }

        if ($coreOnly && str_starts_with($name, 'chatom.forum')) {
            continue;
        }

        $methods = array_map('strval', $route['methods'] ?? []);
        sort($methods);
        $lines[] = implode('|', $methods).' '.(string) ($route['uri'] ?? '').' '.$name;
    }

    sort($lines);

    return hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
}

/** @param list<array<string, mixed>> $rows */
function consumerLifecycleSchemaIdentity(array $rows): string
{
    $lines = [];

    foreach ($rows as $row) {
        if (($row['space'] ?? '') === 'default' && ($row['component'] ?? '') === 'core') {
            $lines[] = (string) $row['step'].'='.(string) $row['state'];
        }
    }

    sort($lines);

    return hash('sha256', json_encode($lines, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
}
