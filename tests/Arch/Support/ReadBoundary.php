<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Support;

/**
 * Read-boundary gate (T/A5, boundary-enforcement#read-boundary-gate). One detector for ORM and SQL reads: the shared
 * AST engine of {@see WriteOwnership} resolves owners, this class classifies what it found. A package consumes foreign
 * data through classified ports and immutable view/criteria types; a foreign model class in a public signature, a query
 * started on a foreign model, a lazy foreign relation, and a raw table read, join or sub-select of a foreign or
 * unresolvable table are crossings.
 *
 * A crossing is classified:
 * - `migration_pending`: an exact row of read-seams.json (caller, kind, target, slot, members, ordinal): the frozen
 *   starting debt, never "safe". Growth, a changed member set and a stale row fail;
 * - `adapter`: an exact owner-issued listing/aggregate seam of read-adapters.json (digest-pinned);
 * - `host-adapter`: a guarded legacy-host method of legacy-host-adapters.json, only for an unresolved target;
 * - otherwise a violation. Writes are the write gate's: a builder that ends in a write sink is not a read crossing.
 *
 * Host model subclasses bound to a core entity are SPI definitions, legal only when they hold the approved
 * space-binding hooks and nothing else (type-bindings.json lists them exactly). Model-backed pipeline facts keep to
 * recorded attribute reads: a `phase: pipeline` row never permits save/update/newQuery/load/refresh.
 *
 * @phpstan-type Read array{kind: string, file: string, line: int, caller: string, package: string, target: string, target_owner: ?string, reason: ?string, members: list<string>, slot?: string, origin: ?int, status?: string}
 * @phpstan-type Registries array{seams: list<array<string, mixed>>, adapters: list<array<string, mixed>>, legacy: list<array<string, mixed>>, bindings: list<array<string, mixed>>}
 * @phpstan-type Report array{reads: list<Read>, violations: list<string>, pending: list<string>, bindings: list<array<string, mixed>>}
 */
final class ReadBoundary
{
    /** Members a pipeline fact must never use: a fact is read, not queried or written. */
    private const array PIPELINE_FORBIDDEN = ['save', 'saveQuietly', 'saveOrFail', 'update', 'updateQuietly', 'delete', 'forceDelete', 'push', 'newQuery', 'newModelQuery', 'query', 'load', 'loadMissing', 'refresh', 'fresh', 'fill', 'forceFill', 'setAttribute', 'touch', 'increment', 'decrement'];

    /** The space-binding shape a host model definition may have. */
    private const array BINDING_TRAITS = ['Chatom\\Spaces\\Models\\Concerns\\HasChatomSpace', 'Chatom\\Spaces\\Models\\Concerns\\HasChatomKey'];

    private const array BINDING_PROPS = ['chatomEntity', 'chatomSpace'];

    private const array BINDING_METHODS = ['chatomSpaceName'];

    /** The migration item that removes a package's rows (plan: P2.3 Forum, P2.5 every other first-party producer). */
    private const array MIGRATION_ITEMS = ['forum' => 'P2.3'];

    private const array HOST_METHODS = [
        'Chatom\\Attachments\\Internal\\Services\\AttachmentService::upload',
        'Chatom\\Attachments\\Testing\\StagedAttachment::forSend',
        'Chatom\\Attachments\\Models\\Attachment::message',
        'Chatom\\Poll\\Models\\Internal\\PollExtension::message',
    ];

    /**
     * The registries committed in tests/Fixtures/Ownership (an absent legacy or adapter registry is empty).
     *
     * @return Registries
     */
    public static function registries(): array
    {
        $read = static function (string $file, string $key): array {
            $path = dirname(__DIR__, 2).'/Fixtures/Ownership/'.$file;

            if (! is_file($path)) {
                return [];
            }

            return array_values((array) (json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)[$key] ?? []));
        };

        return [
            'seams' => $read('read-seams.json', 'seams'),
            'adapters' => $read('read-adapters.json', 'adapters'),
            'legacy' => $read('legacy-host-adapters.json', 'adapters'),
            'bindings' => $read('type-bindings.json', 'bindings'),
            'hosts' => $read('host-model-api.json', 'methods'),
        ];
    }

    /**
     * The migration item and phase of a package's crossing.
     *
     * @return array{phase: string, migration_item: string}
     */
    public static function phaseOf(string $package, string $file): array
    {
        return [
            'phase' => str_contains($file, '/Internal/Pipeline/') ? 'pipeline' : 'ordinary',
            'migration_item' => self::MIGRATION_ITEMS[$package] ?? 'P2.5',
        ];
    }

    /**
     * Scan the declared tree with the overlay applied and classify every crossing against the registries.
     *
     * @param  array<string, string>  $overlay  repository-relative path => source
     * @param  Registries|null  $registries  null reads the committed registries
     * @return Report
     */
    public static function report(OwnersCatalogue $catalogue, array $overlay = [], ?array $registries = null): array
    {
        $registries ??= self::registries();
        $scan = WriteOwnership::reads($catalogue, $overlay);
        $violations = $scan['contract_violations'];
        $pending = [];
        $matched = ['seams' => [], 'adapters' => [], 'legacy' => []];
        $seen = [];
        $reads = $scan['reads'];

        foreach ($reads as $index => $read) {
            $where = "{$read['file']}:{$read['line']} {$read['caller']}";
            $group = implode("\0", [$read['caller'], $read['kind'], $read['target'], $read['slot'] ?? '']);
            $ordinal = $seen[$group] = ($seen[$group] ?? -1) + 1;
            $label = "{$read['kind']} → {$read['target']}".($read['target_owner'] !== null ? " (owner {$read['target_owner']})" : '');

            if ($read['kind'] === 'signature' && self::bindingDeclaration($read['caller'], $scan['classes'])) {
                // The declaration of a host model definition is checked by shape below, not as a crossing.
                $reads[$index]['status'] = 'binding';

                continue;
            }
            $host = array_values(array_filter($registries['hosts'] ?? [], static fn (array $row): bool => ($row['method'] ?? null) === $read['caller'] && $read['kind'] === 'signature'
                && in_array($read['caller'], self::HOST_METHODS, true)
                && ($row['target'] ?? null) === $read['target'] && ($row['members'] ?? []) === $read['members']
                && ($row['structural_digest'] ?? null) === ($scan['methods'][$read['caller']] ?? null)));

            if ($host !== []) {
                $reads[$index]['status'] = 'host-model-api';

                continue;
            }
            $seam = self::findSeam($registries['seams'], $read, $ordinal, $matched['seams']);

            if ($seam !== null) {
                $reads[$index]['status'] = 'migration_pending';
                $pending[] = "{$where} {$label}";

                if (($seam['phase'] ?? 'ordinary') === 'pipeline' && array_intersect(self::memberNames($read['members']), self::PIPELINE_FORBIDDEN) !== []) {
                    $violations[] = "{$where}: a pipeline fact permits recorded attribute reads only, not ".implode(', ', array_intersect(self::memberNames($read['members']), self::PIPELINE_FORBIDDEN));
                }

                continue;
            }
            $adapter = self::findAdapter($registries['adapters'], $read, $scan['methods'], $matched['adapters']);
            $legacy = $adapter === null ? self::findLegacy($registries['legacy'], $read, $scan['methods'], $matched['legacy'], $scan['guards']) : null;

            if ($legacy !== null && ($legacy['file'] ?? '') !== $read['file']) {
                $legacy = null;
            }

            if ($adapter !== null) {
                $reads[$index]['status'] = 'adapter';
            } elseif ($legacy !== null) {
                $reads[$index]['status'] = 'host-adapter';
            } else {
                $reads[$index]['status'] = 'violation';
                $violations[] = "{$where}: {$label} is not a classified port or registered crossing"
                    .($read['reason'] !== null ? " ({$read['reason']}; use an explicit typed owner adapter)" : '');
            }
        }

        array_push($violations, ...self::registryViolations($registries, $matched, $reads, $scan['methods'], $catalogue));
        // Structural-only bridges and SQL bridges share the write engine's exact guard/operation/path policy.
        $writeRegistry = [...WriteOwnership::registries(), 'legacy' => $registries['legacy']];
        $writeReport = WriteOwnership::report($catalogue, $overlay, $writeRegistry);
        array_push($violations, ...array_values(array_filter($writeReport['violations'], static fn (string $violation): bool => str_starts_with($violation, 'legacy-host-adapters.json '))));
        $bindings = self::bindings($scan['classes']);
        array_push($violations, ...self::bindingViolations($bindings, $registries['bindings']));
        sort($violations);
        sort($pending);

        return ['reads' => array_values($reads), 'violations' => array_values(array_unique($violations)), 'pending' => $pending, 'bindings' => $bindings['entries']];
    }

    /**
     * Strict qualification/closure: every migration row and every pending crossing is refused.
     *
     * @param  Report  $report
     * @param  Registries|null  $registries
     * @return list<string>
     */
    public static function strictViolations(array $report, ?array $registries = null): array
    {
        $registries ??= self::registries();
        $violations = $report['violations'];

        if ($registries['seams'] !== []) {
            $violations[] = 'read-seams.json is not empty ('.count($registries['seams']).' migration-pending rows): strict qualification refuses migration debt';
        }

        foreach ($report['pending'] as $pending) {
            $violations[] = 'migration_pending crossing: '.$pending;
        }

        return $violations;
    }

    /**
     * The seam rows of the current scan: exactly what a fresh inventory would contain (used to freeze the baseline and
     * to prove a row is derivable, never to refresh an allowance automatically).
     *
     * @param  Report  $report
     * @return list<array<string, mixed>>
     */
    public static function inventory(array $report, string $baselineHead): array
    {
        $rows = [];
        $seen = [];

        foreach ($report['reads'] as $read) {
            if (in_array($read['status'] ?? '', ['binding', 'adapter', 'host-adapter', 'host-model-api'], true)) {
                continue;
            }
            $group = implode("\0", [$read['caller'], $read['kind'], $read['target'], $read['slot'] ?? '']);
            $ordinal = $seen[$group] = ($seen[$group] ?? -1) + 1;
            $rows[] = [
                'caller' => $read['caller'],
                'package' => $read['package'],
                'file' => $read['file'],
                'line' => $read['line'],
                'kind' => $read['kind'],
                'target' => $read['target'],
                'target_owner' => $read['target_owner'],
                'slot' => $read['slot'] ?? '',
                'ordinal' => $ordinal,
                'members' => $read['members'],
                ...self::phaseOf($read['package'], $read['file']),
                'baseline_head' => $baselineHead,
                'regression_test' => 'tests/Arch/ReadBoundaryTest.php',
            ];
        }

        return $rows;
    }

    /**
     * @param  list<string>  $members
     * @return list<string> member names without call arguments
     */
    private static function memberNames(array $members): array
    {
        return array_map(static fn (string $member): string => explode('(', $member)[0], $members);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  Read  $read
     * @param  array<int, true>  $used
     * @return ?array<string, mixed>
     */
    private static function findSeam(array $rows, array $read, int $ordinal, array &$used): ?array
    {
        foreach ($rows as $index => $row) {
            if (isset($used[$index])
                || ($row['caller'] ?? null) !== $read['caller'] || ($row['kind'] ?? null) !== $read['kind']
                || ($row['target'] ?? null) !== $read['target'] || ($row['slot'] ?? '') !== ($read['slot'] ?? '')
                || ($row['package'] ?? null) !== $read['package'] || (int) ($row['ordinal'] ?? 0) !== $ordinal
                || ($row['members'] ?? []) !== $read['members']) {
                continue;
            }
            $used[$index] = true;

            return $row;
        }

        return null;
    }

    /**
     * An owner-issued listing/aggregate seam: an exact method, digest-pinned, permitted kinds and exact tables.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Read  $read
     * @param  array<string, string>  $methods
     * @param  array<int, true>  $used
     * @return ?array<string, mixed>
     */
    private static function findAdapter(array $rows, array $read, array $methods, array &$used): ?array
    {
        foreach ($rows as $index => $row) {
            if (($row['method'] ?? null) !== $read['caller'] || ! in_array($read['kind'], (array) ($row['kinds'] ?? []), true)
                || ! in_array($read['target'], (array) ($row['targets'] ?? []), true) || ($row['method_ast_digest'] ?? null) !== ($methods[$read['caller']] ?? null)) {
                continue;
            }
            $used[$index] = true;

            return $row;
        }

        return null;
    }

    /**
     * A guarded legacy-host method; only a target no first-party package owns (an unresolved one) may use it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Read  $read
     * @param  array<string, string>  $methods
     * @param  array<int, true>  $used
     * @return ?array<string, mixed>
     */
    private static function findLegacy(array $rows, array $read, array $methods, array &$used, array $guards): ?array
    {
        if ($read['target_owner'] !== null) {
            return null;
        }

        foreach ($rows as $index => $row) {
            if (($row['method'] ?? null) !== $read['caller'] || ! in_array('read-'.$read['kind'], (array) ($row['operations'] ?? []), true)
                || ! in_array(explode('::', $read['caller'])[0], WriteOwnership::LEGACY_HOST_CLASSES, true)
                || ! ($guards[$read['caller']] ?? false)
                || ($row['guard_method_ast_digest'] ?? null) !== ($methods[$row['guard_method'] ?? ''] ?? null)
                || ($row['structural_digest'] ?? $row['method_ast_digest'] ?? null) !== ($methods[$read['caller']] ?? null)) {
                continue;
            }
            $used[$index] = true;

            return $row;
        }

        return null;
    }

    /**
     * Stale, malformed and laundering rows of the three registries.
     *
     * @param  Registries  $registries
     * @param  array{seams: array<int, true>, adapters: array<int, true>, legacy: array<int, true>}  $matched
     * @param  list<Read>  $reads
     * @param  array<string, string>  $methods
     * @return list<string>
     */
    private static function registryViolations(array $registries, array $matched, array $reads, array $methods, OwnersCatalogue $catalogue): array
    {
        $violations = [];
        $owners = $catalogue->owners();

        foreach ($registries['seams'] as $index => $row) {
            $name = 'read-seams.json '.($row['caller'] ?? '?').' ('.($row['kind'] ?? '?').' '.($row['target'] ?? '?').')';

            if (! isset($matched['seams'][$index])) {
                $violations[] = "{$name}: stale row, no crossing with this caller, kind, target and members remains (migrate or remove the debt)";
            }

            if (empty($row['migration_item']) || empty($row['phase']) || empty($row['regression_test'])) {
                $violations[] = "{$name}: migration item, phase and regression test are mandatory";
            }

            if (isset($row['target_owner']) && ! in_array($row['target_owner'], $owners, true)) {
                $violations[] = "{$name}: target_owner must be a first-party package";
            }

            if (($row['phase'] ?? '') === 'pipeline' && array_intersect(self::memberNames((array) ($row['members'] ?? [])), self::PIPELINE_FORBIDDEN) !== []) {
                $violations[] = "{$name}: a pipeline fact permits recorded attribute reads only";
            }
        }

        foreach ($registries['adapters'] as $index => $row) {
            $name = 'read-adapters.json '.($row['method'] ?? '?');
            $planned = ($row['state'] ?? '') === 'planned';

            if ($planned) {
                if (isset($methods[$row['method'] ?? ''])) {
                    $violations[] = "{$name}: the method exists now; install it with its digest and drop state planned";
                }

                continue;
            }

            if (! isset($matched['adapters'][$index])) {
                $violations[] = "{$name}: stale entry or changed method digest";
            }

            if (empty($row['kinds']) || empty($row['targets']) || empty($row['reason']) || empty($row['test'])) {
                $violations[] = "{$name}: kinds, exact targets, reason and test are mandatory";
            }
        }

        foreach ($registries['legacy'] as $index => $row) {
            $name = 'legacy-host-adapters.json '.($row['method'] ?? '?');

            if (! isset($matched['legacy'][$index]) && array_intersect(['read-model-query', 'read-table', 'read-raw-table', 'read-signature', 'read-lazy-relation'], (array) ($row['operations'] ?? [])) !== []
                && array_all((array) $row['operations'], static fn (string $operation): bool => str_starts_with($operation, 'read-'))) {
                $violations[] = "{$name}: stale read entry or changed method digest";
            }

            foreach ($registries['seams'] as $seam) {
                if (($seam['caller'] ?? null) === ($row['method'] ?? '') && isset($methods[$row['method']])) {
                    $violations[] = "{$name}: the method is first-party read debt and cannot be reclassified as host compatibility";
                }
            }
        }

        foreach ($registries['hosts'] ?? [] as $row) {
            $matches = array_filter($reads, static fn (array $read): bool => $read['caller'] === ($row['method'] ?? null) && ($read['status'] ?? '') === 'host-model-api');

            if ($matches === [] || empty($row['test']) || empty($row['reason'])) {
                $violations[] = 'host-model-api.json '.($row['method'] ?? '?').': stale or unproved host-only signature';
            }
        }

        return $violations;
    }

    /**
     * A signature crossing inside a host model definition's own class is the definition, judged by its shape.
     *
     * @param  array<string, array<string, mixed>>  $classes
     */
    private static function bindingDeclaration(string $caller, array $classes): bool
    {
        $class = explode('::', $caller)[0];

        return isset($classes[$class]) && ($classes[$class]['model'] ?? false) && ($classes[$class]['entity_owner'] ?? null) !== null && ($classes[$class]['entity_owner'] ?? null) !== ($classes[$class]['owner'] ?? null);
    }

    /**
     * Host model definitions: model subclasses declared in a package for a core (foreign) entity.
     *
     * @param  array<string, array<string, mixed>>  $classes
     * @return array{entries: list<array<string, mixed>>, shape: list<string>}
     */
    private static function bindings(array $classes): array
    {
        $entries = [];
        $shape = [];

        foreach ($classes as $class => $facts) {
            if (! ($facts['model'] ?? false) || ($facts['entity_owner'] ?? null) === null || $facts['entity_owner'] === $facts['owner']) {
                continue;
            }
            $entries[] = ['class' => $class, 'extends' => $facts['parent'], 'package' => $facts['owner'], 'entity_owner' => $facts['entity_owner']];
            $extra = [
                ...array_map(static fn (string $trait): string => "trait {$trait}", array_diff($facts['traits'], self::BINDING_TRAITS)),
                ...array_map(static fn (string $prop): string => "property {$prop}", array_diff($facts['props'], self::BINDING_PROPS)),
                ...array_map(static fn (string $method): string => "method {$method}", array_diff($facts['methods'], self::BINDING_METHODS)),
            ];

            if ($extra !== []) {
                $shape[] = "{$facts['path']} {$class}: a host model definition for the {$facts['entity_owner']} entity holds more than space-binding hooks (".implode(', ', $extra).')';
            }
        }
        usort($entries, static fn (array $a, array $b): int => $a['class'] <=> $b['class']);

        return ['entries' => $entries, 'shape' => $shape];
    }

    /**
     * @param  array{entries: list<array<string, mixed>>, shape: list<string>}  $detected
     * @param  list<array<string, mixed>>  $listed
     * @return list<string>
     */
    private static function bindingViolations(array $detected, array $listed): array
    {
        $violations = $detected['shape'];
        $have = array_column($detected['entries'], null, 'class');
        $want = array_column($listed, null, 'class');

        foreach (array_diff_key($have, $want) as $class => $entry) {
            $violations[] = "type-bindings.json lacks the host model definition {$class} ({$entry['package']} binding a {$entry['entity_owner']} entity)";
        }

        foreach (array_diff_key($want, $have) as $class => $entry) {
            $violations[] = "type-bindings.json lists {$class}, which is not a host model definition any more";
        }

        return $violations;
    }
}
