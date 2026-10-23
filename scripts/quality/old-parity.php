<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use FilesystemIterator;
use JsonException;
use PhpParser\Error;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Static preservation audit of the previous chatom layouts against the current packages.
 *
 * Two immutable references are compared with `packages/*` (and the root `tests/` and `docs/` trees): the last
 * committed split packages under `old/<package>` and the full snapshot of the previous monorepo. Every type, public
 * member, global helper, test name, platform identity, contract property, JS export, documentation page and documented
 * capability of a reference must exist in the new tree or be explicitly accounted for by a reviewed ledger entry with a
 * concrete basis. Nothing is executed: the audit parses sources, JSON contracts and Markdown only.
 */
final class OldParity
{
    public const string SCHEMA = 'chatom.old-parity/1';

    public const string LEDGER_SCHEMA = 'chatom.old-parity-ledger/1';

    /** @var list<string> */
    public const array STATUSES = ['same', 'moved', 'renamed', 'retired', 'MISSING'];

    /** Boilerplate headings that describe the README or link elsewhere rather than name a capability. */
    private const array BOILERPLATE_HEADINGS = ['installation', 'usage', 'documentation', 'changelog', 'license', 'unreleased', 'added', 'changed', 'deprecated', 'removed', 'fixed', 'security', 'see also', 'related', 'notes & related', 'features', 'packages', 'contributing and security'];

    /** Sections whose tables and lists point at other pages. */
    private const array LINK_SECTIONS = ['documentation', 'see also', 'related', 'notes & related', 'changelog', 'license', 'contributing and security'];

    /** Commands of the host framework a page asks to run; they are no capability of a chatom package. */
    private const array HOST_COMMANDS = ['queue', 'reverb', 'route', 'config', 'optimize', 'make'];

    private const array SKIP_DIRECTORIES = ['vendor', 'node_modules', 'dist', '.git', 'var', 'coverage', '.cursor'];

    private readonly Parser $parser;

    private readonly Standard $printer;

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /** @var array<string, array<string, mixed>> */
    private array $ledger;

    /** @var array<string, true> ledger entry keys consumed by a row */
    private array $used = [];

    /** @var array<string, true> capability ids matched by a ledger entry */
    private array $featureIds = [];

    /** @var array<string, array{source: string, unit: array<string, mixed>, kind: string, file: string, members: array<string, string>, parents: list<string>}> */
    private array $oldTypes = [];

    /** @var array<string, array{source: string, unit: array<string, mixed>, kind: string, file: string, members: array<string, string>, parents: list<string>}> */
    private array $newTypes = [];

    /** @var array<string, string> old FQCN => new FQCN for every mapped type */
    private array $typeMap = [];

    /** @var array<string, array<string, string>> per tree, function name => signature */
    private array $functions = ['old' => [], 'new' => []];

    /** @var array<string, array<string, true>> test name => new files declaring it */
    private array $newTests = [];

    /** @var array<string, mixed> */
    private array $targetMap;

    /** @var array<string, mixed> */
    private array $transitionMap;

    /** @var array<string, mixed> */
    private array $boundarySignatures;

    /** @var array<string, array<string, mixed>> */
    private array $parsed = [];

    /** @var array<string, array<string, array{owner: string, value: string}>>|null */
    private ?array $newPlatform = null;

    /** @var array<string, list<string>>|null */
    private ?array $newJs = null;

    /**
     * @param  array{old?: string, baseline?: string, ledger?: string, target_map?: string, transition_map?: string, signatures?: string}  $paths
     */
    public function __construct(private readonly string $root, array $paths = [])
    {
        $this->parser = new ParserFactory()->createForNewestSupportedVersion();
        $this->printer = new Standard;
        $this->paths = [
            'old' => $paths['old'] ?? $root.'/old',
            'baseline' => $paths['baseline'] ?? $root.'/var/quality/plan5/baseline-5cce7d0f',
            'ledger' => $paths['ledger'] ?? $root.'/tests/Fixtures/Quality/old-parity/ledger.json',
            'target_map' => $paths['target_map'] ?? $root.'/tests/Fixtures/Ownership/target-map.json',
            'transition_map' => $paths['transition_map'] ?? $root.'/tests/Fixtures/Api/transition-map.json',
            'signatures' => $paths['signatures'] ?? $root.'/tests/Fixtures/Api/testing-boundary-signatures.json',
        ];
        $this->ledger = self::json($this->paths['ledger']);

        if (($this->ledger['schema'] ?? null) !== self::LEDGER_SCHEMA) {
            throw new RuntimeException('Unexpected ledger schema in '.$this->paths['ledger']);
        }

        // Capability links are reviewed per owner in files next to the ledger.
        foreach ($this->ledger['capabilities'] ?? [] as $file) {
            foreach (self::json(dirname($this->paths['ledger']).'/'.$file)['features'] ?? [] as $row) {
                $this->ledger['features'][] = $row + ['file' => $file];
            }
        }
        $this->targetMap = self::json($this->paths['target_map']);
        $this->transitionMap = self::json($this->paths['transition_map']);
        $this->boundarySignatures = self::json($this->paths['signatures']);
    }

    /** @var array{old: string, baseline: string, ledger: string, target_map: string, transition_map: string, signatures: string} */
    private array $paths;

    /** @return array<string, mixed> */
    public function run(): array
    {
        foreach (['old', 'baseline'] as $source) {
            if (! is_dir($this->paths[$source])) {
                throw new RuntimeException('Reference tree missing: '.$this->paths[$source]);
            }
        }
        $units = $this->units();
        $this->indexNew();

        foreach ($units as $unit) {
            $this->indexTypes($unit);
        }
        $this->buildTypeMap();

        foreach ($units as $unit) {
            $this->auditTypes($unit);
        }
        $this->auditMembers();
        $this->auditFunctions();

        foreach ($units as $unit) {
            $this->auditTests($unit);
            $this->auditPlatform($unit);
            $this->auditContracts($unit);
            $this->auditJs($unit);
            $this->auditDocs($unit);
            $this->auditFeatures($unit);
        }
        $this->auditUnusedLedger();

        usort($this->rows, static fn (array $a, array $b): int => [$a['source'], $a['package'], $a['kind'], $a['old_ref']] <=> [$b['source'], $b['package'], $b['kind'], $b['old_ref']]);

        $references = [
            'old' => $this->reference($this->paths['old'], 'old/'),
            'baseline' => $this->reference($this->paths['baseline'], './'),
        ];

        return [
            'schema' => self::SCHEMA,
            'references' => $references,
            'reference_integrity' => $this->referenceIntegrity($references),
            'capability_scope' => [
                'extracted' => ['section headings', 'table rows', 'list items', 'bold rules', 'named artisan commands', 'CHANGELOG entries'],
                'section_review' => ['plain prose', 'admonitions', 'blockquotes', 'non-command code examples'],
                'limitation' => 'These prose forms are represented by their section heading, not individual rows. Each linked proof must cover the claims in that section through manual content review; a green static scan verifies references and test links, not semantic completeness. Navigation links and host commands are excluded.',
            ],
            'summary' => $this->summary(),
            'rows' => $this->rows,
        ];
    }

    /**
     * Reference units: every old split package and every owner of the previous monorepo, each with the current owner
     * its sources moved to.
     *
     * @return list<array{source: string, package: string, dir: string, owner: string, scope: string}>
     */
    private function units(): array
    {
        $owners = $this->ledger['owners'] ?? [];
        $units = [];

        foreach (self::directories($this->paths['old']) as $package) {
            $owner = $owners['old/'.$package]['owner'] ?? null;

            if (! is_string($owner)) {
                throw new RuntimeException('Ledger owners lack old/'.$package);
            }
            $units[] = ['source' => 'old', 'package' => $package, 'dir' => $this->paths['old'].'/'.$package, 'owner' => $owner, 'scope' => 'package'];
        }
        $baseline = $this->paths['baseline'];

        foreach (self::directories($baseline.'/packages') as $package) {
            $units[] = ['source' => 'baseline', 'package' => $package, 'dir' => $baseline.'/packages/'.$package, 'owner' => $package, 'scope' => 'package'];
        }

        foreach (self::directories($baseline.'/packages/core/modules') as $module) {
            $units[] = ['source' => 'baseline', 'package' => 'core/modules/'.$module, 'dir' => $baseline.'/packages/core/modules/'.$module, 'owner' => $module, 'scope' => 'package'];
        }
        $units[] = ['source' => 'baseline', 'package' => 'root', 'dir' => $baseline, 'owner' => 'root', 'scope' => 'root'];

        return $units;
    }

    // ---------------------------------------------------------------- indexing

    private function indexNew(): void
    {
        foreach (self::directories($this->root.'/packages') as $package) {
            foreach ($this->phpFiles($this->root.'/packages/'.$package.'/src') as $file) {
                $this->collectTypes($file, ['source' => 'new', 'package' => $package, 'dir' => $this->root.'/packages/'.$package, 'owner' => $package, 'scope' => 'package'], $this->newTypes);
            }

            foreach ($this->helperFiles($this->root.'/packages/'.$package) as $file) {
                $this->collectFunctions($file, 'new');
            }
        }

        foreach ($this->helperFiles($this->root, true) as $file) {
            $this->collectFunctions($file, 'new');
        }

        foreach ($this->newTestFiles() as $file) {
            foreach ($this->testNames($file) as $name) {
                $this->newTests[$name][$this->relative($file)] = true;
            }
        }
    }

    /** @param array<string, mixed> $unit */
    private function indexTypes(array $unit): void
    {
        foreach ($unit['scope'] === 'root' ? [] : $this->phpFiles($unit['dir'].'/src') as $file) {
            $this->collectTypes($file, $unit, $this->oldTypes);
        }

        foreach ($this->helperFiles($unit['dir'], $unit['scope'] === 'root') as $file) {
            $this->collectFunctions($file, 'old');
        }
    }

    /**
     * @param  array<string, mixed>  $unit
     * @param  array<string, array<string, mixed>>  $types
     */
    private function collectTypes(string $file, array $unit, array &$types): void
    {
        foreach (new NodeFinder()->findInstanceOf($this->ast($file), Stmt\ClassLike::class) as $class) {
            if ($class->namespacedName === null) {
                continue;
            }
            $fqcn = $class->namespacedName->toString();
            $types[$unit['source'] === 'new' ? $fqcn : $unit['source'].':'.$unit['package'].'|'.$fqcn] = [
                'fqcn' => $fqcn,
                'source' => $unit['source'],
                'unit' => $unit,
                'kind' => $this->kind($class),
                'file' => $this->relative($file),
                'members' => $this->members($class),
                'parents' => $this->parents($class),
            ];
        }
    }

    private function collectFunctions(string $file, string $tree): void
    {
        foreach ($this->ast($file) as $statement) {
            $functions = $statement instanceof Stmt\Namespace_ ? $statement->stmts : [$statement];

            foreach ($functions as $function) {
                if ($function instanceof Stmt\Function_ && $function->namespacedName !== null) {
                    $this->functions[$tree][$function->namespacedName->toString()] = $function->namespacedName->toString().'('.$this->params($function->params).')'.$this->returns($function->returnType, $function->byRef);
                }
            }
        }
    }

    private function kind(Stmt\ClassLike $class): string
    {
        return match (true) {
            $class instanceof Stmt\Interface_ => 'interface',
            $class instanceof Stmt\Trait_ => 'trait',
            $class instanceof Stmt\Enum_ => 'enum'.($class->scalarType !== null ? ':'.$class->scalarType->toString() : ''),
            default => 'class',
        };
    }

    /** @return list<string> */
    private function parents(Stmt\ClassLike $class): array
    {
        $parents = [];

        if ($class instanceof Stmt\Class_ && $class->extends !== null) {
            $parents[] = $class->extends->toString();
        }

        foreach ($class instanceof Stmt\Class_ || $class instanceof Stmt\Enum_ ? $class->implements : ($class instanceof Stmt\Interface_ ? $class->extends : []) as $name) {
            $parents[] = $name->toString();
        }

        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $parents[] = $trait->toString();
            }
        }

        return $parents;
    }

    /**
     * Public (and, for extensible classes and traits, protected) members with their full signatures.
     *
     * @return array<string, string>
     */
    private function members(Stmt\ClassLike $class): array
    {
        $extensible = $class instanceof Stmt\Trait_ || ($class instanceof Stmt\Class_ && ! $class->isFinal());
        $visible = static fn (int $flags): bool => ($flags & Modifiers::PRIVATE) === 0 && (($flags & Modifiers::PROTECTED) === 0 || $extensible);
        $prefix = static fn (int $flags): string => ($flags & Modifiers::PROTECTED) !== 0 ? 'protected ' : '';
        $members = [];

        foreach ($class->getMethods() as $method) {
            if ($class instanceof Stmt\Interface_ || $visible($method->flags)) {
                $members['methods.'.$method->name->toString()] = $prefix($method->flags).($method->isStatic() ? 'static ' : '').$method->name->toString().'('.$this->params($method->params).')'.$this->returns($method->returnType, $method->byRef);
            }

            if ($method->name->toLowerString() === '__construct') {
                foreach ($method->params as $param) {
                    if ($param->flags !== 0 && $visible($param->flags) && $param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        $members['properties.'.$param->var->name] = $prefix($param->flags).(($param->flags & Modifiers::READONLY) !== 0 || ($class instanceof Stmt\Class_ && $class->isReadonly()) ? 'readonly ' : '').$this->type($param->type).' $'.$param->var->name;
                    }
                }
            }
        }

        foreach ($class->getProperties() as $property) {
            if (! $visible($property->flags)) {
                continue;
            }

            foreach ($property->props as $item) {
                $members['properties.'.$item->name->toString()] = $prefix($property->flags).($property->isStatic() ? 'static ' : '').($property->isReadonly() || ($class instanceof Stmt\Class_ && $class->isReadonly()) ? 'readonly ' : '').$this->type($property->type).' $'.$item->name->toString().($item->default !== null ? ' = '.$this->expression($item->default) : '');
            }
        }

        foreach ($class->getConstants() as $constants) {
            if (! $visible($constants->flags)) {
                continue;
            }

            foreach ($constants->consts as $constant) {
                $members['constants.'.$constant->name->toString()] = $prefix($constants->flags).($constants->type !== null ? $this->type($constants->type).' ' : '').$constant->name->toString().' = '.$this->expression($constant->value);
            }
        }

        foreach ($class->stmts as $statement) {
            if ($statement instanceof Stmt\EnumCase) {
                $members['cases.'.$statement->name->toString()] = $statement->name->toString().($statement->expr !== null ? ' = '.$this->expression($statement->expr) : '');
            }
        }
        ksort($members);

        return $members;
    }

    /** @param array<Node\Param> $params */
    private function params(array $params): string
    {
        return implode(', ', array_map(function (Node\Param $param): string {
            $name = $param->var instanceof Expr\Variable && is_string($param->var->name) ? $param->var->name : '?';

            return trim($this->type($param->type).' '.($param->byRef ? '&' : '').($param->variadic ? '...' : '').'$'.$name.($param->default !== null ? ' = '.$this->expression($param->default) : ''));
        }, $params));
    }

    private function returns(?Node $type, bool $byRef = false): string
    {
        return ($byRef ? '&' : '').($type !== null ? ': '.$this->type($type) : '');
    }

    private function type(?Node $type): string
    {
        return match (true) {
            $type === null => '',
            $type instanceof Node\NullableType => '?'.$this->type($type->type),
            $type instanceof Node\UnionType => implode('|', array_map($this->type(...), $type->types)),
            $type instanceof Node\IntersectionType => implode('&', array_map($this->type(...), $type->types)),
            $type instanceof Node\Name => $type->toString(),
            $type instanceof Node\Identifier => $type->toString(),
            default => $this->printer->prettyPrint([$type]),
        };
    }

    private function expression(Expr $expression): string
    {
        return ltrim(str_replace(['(\\', ' \\', '[\\', 'new \\'], ['(', ' ', '[', 'new '], $this->printer->prettyPrintExpr($expression)), '\\');
    }

    /** @return array<Node> */
    private function ast(string $file): array
    {
        if (isset($this->parsed[$file])) {
            return $this->parsed[$file];
        }

        try {
            $ast = $this->parser->parse((string) file_get_contents($file)) ?? [];
        } catch (Error $error) {
            throw new RuntimeException('Cannot parse '.$file.': '.$error->getMessage(), previous: $error);
        }
        $traverser = new NodeTraverser(new NameResolver);

        return $this->parsed[$file] = $traverser->traverse($ast);
    }

    // ---------------------------------------------------------------- C1 types

    private function buildTypeMap(): void
    {
        foreach ($this->targetMap['types'] ?? [] as $row) {
            if (is_string($row['fqcn'] ?? null) && is_string($row['target'] ?? null)) {
                $this->typeMap[$row['fqcn']] = $row['target'];
            }
        }

        // A retired type names its successor for readers only; its members are not compared with the successor.
        foreach ($this->ledger['types'] ?? [] as $row) {
            if (is_string($row['replacement'] ?? null) && ($row['status'] ?? null) !== 'retired') {
                $this->typeMap[$row['old']] = $row['replacement'];
            }
        }
    }

    private function newType(string $fqcn): ?string
    {
        if (isset($this->newTypes[$fqcn])) {
            return $fqcn;
        }
        $target = $this->typeMap[$fqcn] ?? null;

        return $target !== null && isset($this->newTypes[$target]) ? $target : null;
    }

    /** @param array<string, mixed> $unit */
    private function auditTypes(array $unit): void
    {
        foreach ($this->oldTypes as $type) {
            if ($type['unit'] !== $unit) {
                continue;
            }
            $fqcn = $type['fqcn'];

            if (isset($this->newTypes[$fqcn])) {
                $this->row($unit, 'type', $fqcn, 'same', $fqcn.' @ '.$this->newTypes[$fqcn]['file'], 'same FQCN');

                continue;
            }
            $mapped = $this->targetRow($fqcn);
            $action = $mapped['action'] ?? null;

            if (in_array($action, ['rename', 'move', 'move+change', 'relocate', 'close+move'], true) && is_string($mapped['target'] ?? null) && isset($this->newTypes[$mapped['target']])) {
                $this->row($unit, 'type', $fqcn, $action === 'rename' ? 'renamed' : 'moved', $mapped['target'].' @ '.$this->newTypes[$mapped['target']]['file'], 'target-map '.$action);

                continue;
            }
            $entry = $this->ledgerEntry('types', static fn (array $row): bool => ($row['old'] ?? null) === $fqcn);

            if ($entry !== null && ($entry['status'] ?? null) === 'retired' && ($mapped['action'] ?? 'retire') === 'retire' && $this->retirementApproved($fqcn, $entry)) {
                $basis = $this->basis($entry);
                $successor = $entry['replacement'] ?? null;

                if ($basis !== null && ($successor === null || isset($this->newTypes[$successor]))) {
                    $this->row($unit, 'type', $fqcn, 'retired', $successor, $basis);

                    continue;
                }
            }
            $this->row($unit, 'type', $fqcn, 'MISSING', null, $mapped === null ? 'no type with this FQCN, no target-map row and no reviewed retirement' : 'target-map '.$action.' without an existing target or a reviewed retirement');
        }
    }

    /**
     * An internal type may retire on a reviewed basis alone; a public one also needs its retire row in the transition
     * map or a cited surface row.
     *
     * @param  array<string, mixed>  $entry
     */
    private function retirementApproved(string $fqcn, array $entry): bool
    {
        if (is_array($entry['transition'] ?? null)) {
            return $this->surfaceRow($entry['transition']['surface'] ?? null);
        }

        foreach ($this->transitionMap['types'] ?? [] as $row) {
            if (($row['baseline'] ?? null) === $fqcn && ($row['action'] ?? null) === 'retire') {
                return true;
            }
        }

        return str_contains($fqcn, '\\Internal\\');
    }

    /** @return array<string, mixed>|null */
    private function targetRow(string $fqcn): ?array
    {
        foreach ($this->targetMap['types'] ?? [] as $row) {
            if (($row['fqcn'] ?? null) === $fqcn) {
                return $row;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- C2 members

    private function auditMembers(): void
    {
        foreach ($this->oldTypes as $key => $type) {
            $fqcn = $type['fqcn'];
            $target = $this->newType($fqcn);

            if ($target === null) {
                continue;
            }
            $old = $this->effectiveMembers($key, 'old');
            $new = $this->effectiveMembers($target, 'new');
            $old['type.kind'] = $type['kind'];
            $new['type.kind'] = $this->newTypes[$target]['kind'];

            foreach ($type['parents'] as $parent) {
                $old['type.parent.'.$this->mapNames($parent)] = 'yes';
            }

            foreach ($this->newTypes[$target]['parents'] as $parent) {
                $new['type.parent.'.$parent] = 'yes';
            }

            foreach ($old as $member => $signature) {
                $mapped = $this->mapNames($signature);
                $ref = $fqcn.'::'.$member;

                if (($new[$member] ?? null) === $mapped) {
                    $this->row($type['unit'], 'member', $ref.' '.$signature, $target === $fqcn ? 'same' : 'moved', $target.'::'.$member, 'identical signature');

                    continue;
                }
                $entry = $this->ledgerEntry('members', static fn (array $row): bool => ($row['type'] ?? null) === $fqcn && ($row['member'] ?? null) === $member);
                $actual = $new[$member] ?? null;

                if ($entry !== null && ($entry['old'] ?? null) === $signature && ($entry['new'] ?? null) === $actual && $this->memberApproval($entry, $target, $member, $signature, $actual)) {
                    $basis = $this->basis($entry);

                    if ($basis !== null) {
                        $this->row($type['unit'], 'member', $ref.' '.$signature, $actual === null ? 'retired' : 'renamed', $actual === null ? null : $target.'::'.$member.' '.$actual, $basis);

                        continue;
                    }
                }
                $this->row($type['unit'], 'member', $ref.' '.$signature, 'MISSING', $actual === null ? null : $target.'::'.$member.' '.$actual, $actual === null ? 'member removed without approval' : 'signature changed without an exact reviewed mapping');
            }
        }
    }

    /**
     * Public members a type exposes, including members inherited from parents and traits of the same tree.
     *
     * @return array<string, string>
     */
    private function effectiveMembers(string $key, string $tree, int $depth = 0): array
    {
        $type = $tree === 'old' ? $this->oldTypes[$key] ?? null : $this->newTypes[$key] ?? null;

        if ($type === null || $depth > 20) {
            return [];
        }
        $members = [];

        foreach (array_reverse($type['parents']) as $parent) {
            $parentKey = $tree === 'old' ? $this->oldKey($parent, $type['source']) : $parent;
            $parentTree = $tree === 'old' && $parentKey === null ? 'new' : $tree;

            foreach ($this->effectiveMembers($parentKey ?? $this->typeMap[$parent] ?? $parent, $parentTree, $depth + 1) as $member => $signature) {
                if (! str_starts_with($member, 'type.')) {
                    $members[$member] = $signature;
                }
            }
        }

        return array_merge($members, $type['members']);
    }

    /** Key of a reference type by FQCN, preferring the same reference tree. */
    private function oldKey(string $fqcn, string $source): ?string
    {
        if ($this->oldIndex === []) {
            foreach ($this->oldTypes as $key => $type) {
                $this->oldIndex[$type['source']][$type['fqcn']] ??= $key;
            }
        }

        return $this->oldIndex[$source][$fqcn] ?? $this->oldIndex[$source === 'old' ? 'baseline' : 'old'][$fqcn] ?? null;
    }

    /** @var array<string, array<string, string>> */
    private array $oldIndex = [];

    /** Old type names inside a signature replaced by their mapped current names. */
    private function mapNames(string $signature): string
    {
        return (string) preg_replace_callback('/(?<![\w\\\\$])\\\\?([A-Z][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+)/', fn (array $match): string => $this->typeMap[$match[1]] ?? $match[1], $signature);
    }

    /**
     * A reviewed member change cites the approving transition: a member row, a type row, an approved testing-boundary
     * signature (exact before and after) or a surface row of the transition map; none for an internal type.
     *
     * @param  array<string, mixed>  $entry
     */
    private function memberApproval(array $entry, string $target, string $member, string $before, ?string $after): bool
    {
        $transition = $entry['transition'] ?? null;

        if (is_array($transition)) {
            return $this->surfaceRow($transition['surface'] ?? null);
        }

        if ($transition === null) {
            return str_contains($target, '\\Internal\\');
        }

        if ($transition === 'members') {
            foreach ($this->transitionMap['members'] ?? [] as $row) {
                if (($row['type'] ?? null) === $target && ($row['member'] ?? null) === $member && in_array($row['change'] ?? null, ['changed', 'removed'], true)) {
                    return true;
                }
            }

            return false;
        }

        if ($transition === 'types') {
            foreach ($this->transitionMap['types'] ?? [] as $row) {
                if (($row['target'] ?? null) === $target && in_array($row['action'] ?? null, ['change', 'move+change'], true)) {
                    return true;
                }
            }

            return false;
        }

        if ($transition === 'signatures') {
            $change = $this->boundaryChange($target.'::'.substr($member, (int) strpos($member, '.') + 1));

            return $change !== null && $change['before'] === $before && $change['after'] === $after;
        }

        return false;
    }

    /** A surface row of the transition map whose text starts with the cited prefix. */
    private function surfaceRow(mixed $prefix): bool
    {
        if (! is_string($prefix) || strlen($prefix) < 20) {
            return false;
        }

        foreach ($this->transitionMap['surfaces'] ?? [] as $row) {
            if (str_starts_with((string) ($row['row'] ?? ''), $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed>|null */
    private function boundaryChange(string $symbol): ?array
    {
        foreach ($this->boundarySignatures['changes'] ?? [] as $change) {
            if (($change['symbol'] ?? null) === $symbol) {
                return $change;
            }
        }

        return null;
    }

    private function auditFunctions(): void
    {
        $unit = ['source' => 'baseline', 'package' => 'functions', 'dir' => $this->paths['baseline'], 'owner' => 'root', 'scope' => 'root'];

        foreach ($this->functions['old'] as $name => $signature) {
            $actual = $this->functions['new'][$name] ?? null;
            $mapped = $this->mapNames($signature);

            if ($actual === $mapped) {
                $this->row($unit, 'function', $signature, 'same', $actual, 'identical signature');

                continue;
            }
            $change = $this->boundaryChange($name);

            if ($change !== null && $change['before'] === $signature && $change['after'] === $actual) {
                $this->row($unit, 'function', $signature, 'renamed', $actual, 'testing-boundary-signatures.json '.($this->boundarySignatures['basis'] ?? '').': '.($change['compatibility'] ?? ''));

                continue;
            }
            $entry = $this->ledgerEntry('functions', static fn (array $row): bool => ($row['name'] ?? null) === $name);

            // Helpers outside the shipped testing boundary (a package's own test bootstrap) need an exact reviewed mapping.
            if ($entry !== null && $change === null && ($entry['old'] ?? null) === $signature && ($entry['new'] ?? null) === $actual && $this->basis($entry) !== null) {
                $this->row($unit, 'function', $signature, $actual === null ? 'retired' : 'renamed', $actual, (string) $this->basis($entry));

                continue;
            }
            $this->row($unit, 'function', $signature, 'MISSING', $actual, $actual === null ? 'global helper removed' : 'global helper signature changed without an approved boundary change');
        }
    }

    // ---------------------------------------------------------------- C3 tests

    /** @param array<string, mixed> $unit */
    private function auditTests(array $unit): void
    {
        $declared = [];
        $occurrences = [];

        foreach ([...$this->phpFiles($unit['dir'].'/tests'), ...$this->jsTestFiles($unit['dir'])] as $file) {
            $declared[$file] = $this->testNames($file);

            foreach ($declared[$file] as $name) {
                $occurrences[$name] = ($occurrences[$name] ?? 0) + 1;
            }
        }

        foreach ($declared as $file => $names) {
            $relative = substr($file, strlen($unit['dir']) + 1);

            foreach ($names as $name) {
                $ref = $relative.'::'.$name;
                $found = array_keys($this->newTests[$name] ?? []);
                $preferred = $found === [] ? null : $this->preferredTestFile($found, $unit, $relative);

                // A name the reference declares in several files only matches a file of the same name.
                if ($preferred !== null && ($occurrences[$name] === 1 || basename($preferred) === basename($relative))) {
                    $this->row($unit, 'test', $ref, $preferred === $this->samePath($unit, $relative) ? 'same' : 'moved', $preferred.'::'.$name, 'same test name');

                    continue;
                }
                $entry = $this->ledgerEntry('tests', static fn (array $row): bool => ($row['source'] ?? null) === $unit['source'] && ($row['package'] ?? null) === $unit['package'] && ($row['name'] ?? null) === $name);

                if ($entry !== null) {
                    $evidence = $this->testEvidence($entry['evidence'] ?? []);
                    $basis = $this->basis($entry);

                    if ($evidence !== null && $basis !== null && in_array($entry['status'] ?? null, ['renamed', 'retired'], true)) {
                        $this->row($unit, 'test', $ref, $entry['status'], $evidence, $basis);

                        continue;
                    }
                }
                $this->row($unit, 'test', $ref, 'MISSING', null, 'no test with this name in the current tree and no reviewed equivalent');
            }
        }
    }

    /**
     * @param  list<string>  $files
     * @param  array<string, mixed>  $unit
     */
    private function preferredTestFile(array $files, array $unit, string $relative): string
    {
        sort($files);

        foreach ($files as $file) {
            if ($file === $this->samePath($unit, $relative)) {
                return $file;
            }
        }

        foreach ($files as $file) {
            if (str_ends_with($file, '/'.$relative)) {
                return $file;
            }
        }

        foreach ($files as $file) {
            if (basename($file) === basename($relative)) {
                return $file;
            }
        }

        foreach ($files as $file) {
            if (str_starts_with($file, 'packages/'.$unit['owner'].'/')) {
                return $file;
            }
        }

        return $files[0];
    }

    /**
     * Every reviewed test reference must name an existing test of the current tree.
     *
     * @param  mixed  $evidence
     */
    private function testEvidence($evidence): ?string
    {
        if (! is_array($evidence) || $evidence === []) {
            return null;
        }
        $refs = [];

        foreach ($evidence as $reference) {
            if (! is_array($reference) || ! is_string($reference['file'] ?? null) || ! is_string($reference['name'] ?? null)) {
                return null;
            }

            if (! isset($this->newTests[$reference['name']][$reference['file']])) {
                return null;
            }
            $refs[] = $reference['file'].'::'.$reference['name'];
        }

        return implode(' | ', $refs);
    }

    /**
     * Vitest files of a package or of the root tree: `*.test.ts(x)` and `*.spec.ts(x)` below `js/` and `tests/`.
     *
     * @return list<string>
     */
    private function jsTestFiles(string $dir): array
    {
        $files = [];

        foreach (['js', 'tests'] as $top) {
            foreach (self::files($dir.'/'.$top, ['ts', 'tsx']) as $file) {
                if (preg_match('/\.(test|spec)\.tsx?$/', $file)) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    /** @return list<string> */
    private function testNames(string $file): array
    {
        if (! str_ends_with($file, '.php')) {
            preg_match_all('/\b(?:it|test)(?:\.(?:each\([^)]*\)|only|skip|concurrent))?\(\s*([\'"`])((?:\\\\.|(?!\1).)*)\1/s', (string) file_get_contents($file), $matches);

            return array_values(array_unique(array_map(static fn (string $name): string => stripcslashes($name), $matches[2])));
        }
        $names = [];
        $finder = new NodeFinder;

        foreach ($finder->find($this->ast($file), static fn (Node $node): bool => $node instanceof Expr\FuncCall || $node instanceof Stmt\ClassMethod) as $node) {
            if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && in_array($node->name->getLast(), ['it', 'test'], true) && isset($node->args[0]) && $node->args[0] instanceof Node\Arg) {
                $names[] = $node->args[0]->value instanceof Node\Scalar\String_ ? $node->args[0]->value->value : 'expr:'.$this->expression($node->args[0]->value);
            }

            if ($node instanceof Stmt\ClassMethod && $node->isPublic() && (str_starts_with($node->name->toString(), 'test') || $this->hasTestMarker($node))) {
                $names[] = $node->name->toString();
            }
        }

        return array_values(array_unique($names));
    }

    private function hasTestMarker(Stmt\ClassMethod $method): bool
    {
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->getLast() === 'Test') {
                    return true;
                }
            }
        }

        return str_contains((string) $method->getDocComment()?->getText(), '@test');
    }

    // ---------------------------------------------------------------- C4 platform

    /** @param array<string, mixed> $unit */
    private function auditPlatform(array $unit): void
    {
        if ($unit['scope'] === 'root') {
            return;
        }
        $old = $this->platform($unit['dir']);
        $new = $this->newPlatform ??= $this->newPlatform();

        foreach ($old as $kind => $values) {
            foreach ($values as $key => $value) {
                $current = $new[$kind][$key] ?? null;

                // A route keeps its verb, URI and name; the other identities are compared by key.
                if ($current !== null && ($kind !== 'route' || $current['value'] === $value)) {
                    $this->row($unit, $kind, $key.($value !== '' ? ' => '.$value : ''), $current['owner'] === $unit['owner'] ? 'same' : 'moved', $key.($current['value'] !== '' ? ' => '.$current['value'] : '').' @ packages/'.$current['owner'], 'present in the current tree');

                    continue;
                }
                $this->platformLedger($unit, $kind, $key, $value, $new);
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $new
     */
    private function platformLedger(array $unit, string $kind, string $key, string $value, array $new): void
    {
        $entry = $this->ledgerEntry('platform', static fn (array $row): bool => ($row['source'] ?? null) === $unit['source'] && ($row['package'] ?? null) === $unit['package'] && ($row['kind'] ?? null) === $kind && ($row['key'] ?? null) === $key);

        // A frozen identity leaves the current set only through a removed/changed row or a surface row of the transition map.
        if ($entry !== null) {
            $basis = $this->basis($entry);
            $replacement = $entry['replacement'] ?? null;
            $replaced = $replacement === null || isset($new[$entry['replacement_kind'] ?? $kind][$replacement]);

            if ($basis !== null && $this->platformTransition($entry['transition'] ?? null) && $replaced && in_array($entry['status'] ?? null, ['renamed', 'retired'], true) && ($entry['status'] === 'retired') === ($replacement === null)) {
                $this->row($unit, $kind, $key.($value !== '' ? ' => '.$value : ''), $entry['status'], $replacement, $basis);

                return;
            }
        }
        $this->row($unit, $kind, $key.($value !== '' ? ' => '.$value : ''), 'MISSING', null, 'absent from the current tree without an approved transition');
    }

    private function platformTransition(mixed $transition): bool
    {
        if (! is_array($transition)) {
            return false;
        }

        if (isset($transition['surface'])) {
            return $this->surfaceRow($transition['surface']);
        }

        foreach ($this->transitionMap['platform'] ?? [] as $row) {
            if (($row['key'] ?? null) === ($transition['key'] ?? false) && ($row['package'] ?? null) === ($transition['package'] ?? false) && ($row['change'] ?? null) === ($transition['change'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, array<string, array{owner: string, value: string}>> */
    private function newPlatform(): array
    {
        $platform = [];

        foreach (self::directories($this->root.'/packages') as $package) {
            foreach ($this->platform($this->root.'/packages/'.$package) as $kind => $values) {
                foreach ($values as $key => $value) {
                    $platform[$kind][$key] ??= ['owner' => $package, 'value' => $value];
                }
            }
        }

        return $platform;
    }

    /**
     * Commands, routes, configuration keys, event types, tables, migrations, plugin ids and publish tags declared by
     * one package directory.
     *
     * @return array<string, array<string, string>>
     */
    private function platform(string $dir): array
    {
        $platform = ['command' => [], 'route' => [], 'config' => [], 'config-schema' => [], 'event' => [], 'table' => [], 'migration' => [], 'plugin-id' => [], 'publish-tag' => []];
        $finder = new NodeFinder;

        foreach ($this->phpFiles($dir.'/src') as $file) {
            $ast = $this->ast($file);

            foreach ($finder->findInstanceOf($ast, Stmt\Class_::class) as $class) {
                foreach ($class->extends?->getLast() === 'Command' ? $class->getProperties() : [] as $property) {
                    foreach ($property->props as $item) {
                        if (in_array($item->name->toString(), ['signature', 'name'], true) && $item->default instanceof Node\Scalar\String_) {
                            $platform['command'][(string) preg_split('/\s/', trim($item->default->value))[0]] = '';
                        }
                    }
                }

                foreach ($class->getConstants() as $constants) {
                    foreach ($constants->consts as $constant) {
                        if ($constant->name->toString() === 'ID' && $constant->value instanceof Node\Scalar\String_ && $this->implementsPlugin($class)) {
                            $platform['plugin-id'][$constant->value->value] = '';
                        }
                    }
                }

            }

            foreach ($finder->findInstanceOf($ast, Stmt\Enum_::class) as $enum) {
                if ($enum->namespacedName !== null && preg_match('/\\\\Enums\\\\\w*Event$/', $enum->namespacedName->toString())) {
                    foreach ($enum->stmts as $case) {
                        if ($case instanceof Stmt\EnumCase && $case->expr instanceof Node\Scalar\String_) {
                            $platform['event'][$case->expr->value] = '';
                        }
                    }
                }
            }

            foreach ($finder->findInstanceOf($ast, Expr\MethodCall::class) as $call) {
                if ($call->name instanceof Node\Identifier && $call->name->toString() === 'publishes' && isset($call->args[1]) && $call->args[1] instanceof Node\Arg && $call->args[1]->value instanceof Node\Scalar\String_) {
                    $platform['publish-tag'][$call->args[1]->value->value] = '';
                }
            }
            $this->schemaObjects($ast, $platform['table']);
        }

        foreach ($this->phpFiles($dir.'/routes') as $file) {
            foreach ($this->routes($file) as $route => $name) {
                $platform['route'][$route] = $name;
            }
        }

        foreach ($this->phpFiles($dir.'/config') as $file) {
            foreach ($this->configKeys($file) as $key => $default) {
                $platform['config'][$key] = $default;
            }
        }

        foreach ($this->phpFiles($dir.'/database/migrations') as $file) {
            $platform['migration'][basename($file)] = '';
        }
        $schema = $dir.'/resources/contracts/config-schema.json';

        if (is_file($schema)) {
            foreach (self::json($schema)['keys'] ?? [] as $key) {
                if (is_array($key) && is_string($key['path'] ?? null)) {
                    $platform['config-schema'][$key['path']] = json_encode($key['default'] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).' '.($key['type'] ?? '');
                }
            }
        }

        foreach (glob($dir.'/resources/contracts/events/*.json') ?: [] as $file) {
            if (basename($file) !== 'envelope.json') {
                $platform['event'][basename($file, '.json')] = '';
            }
        }

        foreach ($platform as $kind => $values) {
            ksort($platform[$kind]);
        }

        return $platform;
    }

    private function implementsPlugin(Stmt\Class_ $class): bool
    {
        foreach ($class->implements as $interface) {
            if ($interface->getLast() === 'Plugin') {
                return true;
            }
        }

        return false;
    }

    /**
     * Logical tables, their columns and named indexes of every schema step: `$schema->create('t', fn ($table) => ...)`.
     *
     * @param  array<Node>  $ast
     * @param  array<string, string>  $objects
     */
    private function schemaObjects(array $ast, array &$objects): void
    {
        $finder = new NodeFinder;

        foreach ($finder->findInstanceOf($ast, Expr\MethodCall::class) as $call) {
            if (! $call->name instanceof Node\Identifier || ! in_array($call->name->toString(), ['create', 'table'], true) || ! isset($call->args[0], $call->args[1]) || ! $call->args[0] instanceof Node\Arg || ! $call->args[0]->value instanceof Node\Scalar\String_ || ! $call->var instanceof Expr\Variable || $call->var->name !== 'schema') {
                continue;
            }
            $table = $call->args[0]->value->value;

            if ($call->name->toString() === 'create') {
                $objects['table:'.$table] = '';
            }

            foreach ($finder->findInstanceOf([$call->args[1]], Expr\MethodCall::class) as $inner) {
                if (! $inner->name instanceof Node\Identifier || ! $inner->var instanceof Expr\Variable) {
                    continue;
                }
                $method = $inner->name->toString();
                $strings = [];

                foreach ($inner->args as $index => $argument) {
                    if ($argument instanceof Node\Arg) {
                        if ($argument->value instanceof Node\Scalar\String_) {
                            $strings[] = $argument->value->value;
                        } elseif ($argument->value instanceof Expr\Array_ && $index > 0) {
                            $strings[] = '['.implode(',', array_map(fn (?Node\ArrayItem $item): string => $item === null ? '' : $this->expression($item->value), $argument->value->items)).']';
                        }
                    }
                }

                if ($strings === []) {
                    continue;
                }

                if ($inner->var->name === 'table') {
                    $objects['column:'.$table.'.'.$strings[0]] = $method;
                } elseif ($inner->var->name === 'schema') {
                    $objects['schema:'.$table.'.'.$method.'('.implode(', ', $strings).')'] = '';
                }
            }
        }
    }

    /** @return array<string, string> "VERB uri" => route name */
    private function routes(string $file): array
    {
        $routes = [];

        foreach (new NodeFinder()->findInstanceOf($this->ast($file), Expr\StaticCall::class) as $call) {
            if (! $call->class instanceof Node\Name || $call->class->getLast() !== 'Route' || ! $call->name instanceof Node\Identifier || ! in_array($call->name->toLowerString(), ['get', 'post', 'put', 'patch', 'delete', 'options', 'any'], true) || ! isset($call->args[0]) || ! $call->args[0] instanceof Node\Arg || ! $call->args[0]->value instanceof Node\Scalar\String_) {
                continue;
            }
            $routes[strtoupper($call->name->toString()).' '.$call->args[0]->value->value] = '';
        }

        foreach (new NodeFinder()->findInstanceOf($this->ast($file), Expr\MethodCall::class) as $call) {
            if (! $call->name instanceof Node\Identifier || $call->name->toString() !== 'name' || ! $call->var instanceof Expr\StaticCall || ! isset($call->args[0]) || ! $call->args[0] instanceof Node\Arg || ! $call->args[0]->value instanceof Node\Scalar\String_) {
                continue;
            }
            $inner = $call->var;

            if ($inner->class instanceof Node\Name && $inner->class->getLast() === 'Route' && $inner->name instanceof Node\Identifier && isset($inner->args[0]) && $inner->args[0] instanceof Node\Arg && $inner->args[0]->value instanceof Node\Scalar\String_) {
                $routes[strtoupper($inner->name->toString()).' '.$inner->args[0]->value->value] = $call->args[0]->value->value;
            }
        }

        return $routes;
    }

    /** @return array<string, string> dotted configuration path => printed default */
    private function configKeys(string $file): array
    {
        $root = basename($file, '.php');
        $keys = [];

        foreach (new NodeFinder()->findInstanceOf($this->ast($file), Stmt\Return_::class) as $return) {
            if ($return->expr instanceof Expr\Array_) {
                $this->flattenConfig($return->expr, $root, $keys);
            }
        }

        return $keys;
    }

    /** @param array<string, string> $keys */
    private function flattenConfig(Expr\Array_ $array, string $prefix, array &$keys): void
    {
        foreach ($array->items as $item) {
            if ($item === null || ! $item->key instanceof Node\Scalar\String_) {
                continue;
            }
            $path = $prefix.'.'.$item->key->value;
            $keys[$path] = $item->value instanceof Expr\Array_ ? '[...]' : '';

            if ($item->value instanceof Expr\Array_) {
                $this->flattenConfig($item->value, $path, $keys);
            }
        }
    }

    // ---------------------------------------------------------------- C5 contracts

    /** @param array<string, mixed> $unit */
    private function auditContracts(array $unit): void
    {
        if ($unit['scope'] === 'root') {
            return;
        }
        $base = $unit['dir'].'/resources/contracts';

        foreach (self::files($base, ['json']) as $file) {
            $relative = substr($file, strlen($base) + 1);

            if ($relative === 'php-api.json') {
                continue;
            }
            $facts = array_keys($this->contractFacts(self::json($file)));
            $candidates = $this->contractCandidates($unit, $relative);

            foreach ($facts as $fact) {
                $found = null;

                foreach ($candidates as $candidate => $candidateFacts) {
                    if (isset($candidateFacts[$fact])) {
                        $found = $candidate;

                        break;
                    }
                }
                $ref = $relative.' '.$fact;

                if ($found !== null) {
                    $this->row($unit, 'contract', $ref, $found === 'packages/'.$unit['owner'].'/resources/contracts/'.$relative ? 'same' : 'moved', $found, 'property present');

                    continue;
                }
                $entry = $this->ledgerEntry('contracts', static fn (array $row): bool => ($row['source'] ?? null) === $unit['source'] && ($row['package'] ?? null) === $unit['package'] && ($row['file'] ?? null) === $relative
                    && (($row['fact'] ?? null) === $fact || (is_string($row['fact_prefix'] ?? null) && ($fact === $row['fact_prefix'] || str_starts_with($fact, $row['fact_prefix'].'/') || str_starts_with($fact, $row['fact_prefix'].'=')))));

                if ($entry !== null) {
                    $basis = $this->basis($entry);
                    // A prefix mapping must find every fact of the old subtree under the new prefix of the replacement.
                    $replacement = is_string($entry['replacement_prefix'] ?? null) && is_string($entry['fact_prefix'] ?? null)
                        ? $entry['replacement_prefix'].substr($fact, strlen($entry['fact_prefix']))
                        : ($entry['replacement'] ?? null);
                    $replacementFound = ! is_string($replacement) || $this->contractFactExists((string) ($entry['replacement_file'] ?? ''), $replacement);

                    if ($basis !== null && $replacementFound && in_array($entry['status'] ?? null, ['renamed', 'retired'], true) && ($entry['status'] === 'retired') === ! is_string($replacement)) {
                        $this->row($unit, 'contract', $ref, $entry['status'], is_string($replacement) ? ($entry['replacement_file'] ?? '').' '.$replacement : null, $basis);

                        continue;
                    }
                }
                $this->row($unit, 'contract', $ref, 'MISSING', null, 'property or enum value removed from the current contract');
            }
        }
    }

    private function contractFactExists(string $file, string $fact): bool
    {
        if (! is_file($this->root.'/'.$file)) {
            return false;
        }
        $this->contractCache[$file] ??= $this->contractFacts(self::json($this->root.'/'.$file));

        return isset($this->contractCache[$file][$fact]);
    }

    /** @var array<string, array<string, true>> */
    private array $contractCache = [];

    /**
     * Candidate current contracts for an old contract file: the same relative path in the owning package first, then
     * the same relative path in any package.
     *
     * @param  array<string, mixed>  $unit
     * @return array<string, array<string, true>>
     */
    private function contractCandidates(array $unit, string $relative): array
    {
        $candidates = [];
        $packages = self::directories($this->root.'/packages');
        usort($packages, static fn (string $a, string $b): int => ($b === $unit['owner']) <=> ($a === $unit['owner']) ?: $a <=> $b);

        foreach ($packages as $package) {
            $file = $this->root.'/packages/'.$package.'/resources/contracts/'.$relative;

            if (is_file($file)) {
                $key = 'packages/'.$package.'/resources/contracts/'.$relative;
                $candidates[$key] = $this->contractCache[$key] ??= $this->contractFacts(self::json($file));
            }
        }

        return $candidates;
    }

    /**
     * Comparable facts of one JSON contract: every object key path (descriptive keys excluded), every enum or
     * allow-list value and every identity of a keyed list (`path`, `slug`, `name`, `id`).
     *
     * @param  array<mixed>  $data
     * @return array<string, true>
     */
    private function contractFacts(array $data): array
    {
        $facts = [];
        $walk = function (mixed $value, string $pointer) use (&$walk, &$facts): void {
            if (! is_array($value)) {
                return;
            }

            if (array_is_list($value)) {
                foreach ($value as $item) {
                    $identity = is_array($item) ? ($item['path'] ?? $item['slug'] ?? $item['name'] ?? $item['$id'] ?? $item['id'] ?? $item['code'] ?? null) : null;

                    if (is_string($identity)) {
                        $facts[$pointer.'['.$identity.']'] = true;
                        $walk($item, $pointer.'['.$identity.']');
                    } elseif (is_scalar($item) && preg_match('#/(enum|allowed|allowed_keys|required|tags)$#', $pointer)) {
                        $facts[$pointer.'='.json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)] = true;
                    }
                }

                return;
            }

            foreach ($value as $key => $child) {
                if (in_array($key, ['description', 'title', 'doc', 'summary', 'examples', 'example', '$comment', 'x-docs'], true)) {
                    continue;
                }
                $path = $pointer.'/'.str_replace(['~', '/'], ['~0', '~1'], (string) $key);
                $facts[$path] = true;

                // The release version of an OpenAPI document is metadata, not a property of the contract.
                if (in_array($key, ['const', 'type', 'format', 'default', '$ref', '$id', 'kind', 'storage', 'version', 'interactive', 'plugin', 'package', 'root'], true) && is_scalar($child) && $path !== '/info/version') {
                    $facts[$path.'='.json_encode($child, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)] = true;
                }
                $walk($child, $path);
            }
        };
        $walk($data, '');

        return $facts;
    }

    // ---------------------------------------------------------------- C6 JS exports

    /**
     * Every symbol of every npm entry point the reference published (`exports` of its package.json) must be exported by
     * the same entry point today, or by the entry point a reviewed mapping names for it.
     *
     * @param  array<string, mixed>  $unit
     */
    private function auditJs(array $unit): void
    {
        if ($unit['scope'] === 'root') {
            return;
        }
        $new = $this->newJs ??= $this->newJsEntries();

        foreach ($this->jsEntries($unit['dir']) as $specifier => $file) {
            $target = $this->ledger['js_entries'][$specifier]['entry'] ?? $specifier;
            $this->used['js_entries#'.$specifier] = true;
            $current = $new[$target] ?? null;

            foreach ($this->jsExports($file) as $symbol) {
                $ref = $specifier.' '.$symbol;

                if ($current !== null && in_array($symbol, $current, true)) {
                    $this->row($unit, 'js-export', $ref, $target === $specifier ? 'same' : 'moved', $target.' '.$symbol, $target === $specifier ? 'exported by the same entry point' : (string) $this->basis($this->ledger['js_entries'][$specifier]));

                    continue;
                }
                $entry = $this->ledgerEntry('js', static fn (array $row): bool => ($row['entry'] ?? null) === $specifier && ($row['symbol'] ?? null) === $symbol);
                [$replacementEntry, $replacementSymbol] = is_string($entry['replacement'] ?? null) ? array_pad(explode(' ', $entry['replacement'], 2), 2, '') : [null, null];
                $replaced = $replacementEntry === null || in_array($replacementSymbol, $new[$replacementEntry] ?? [], true);

                if ($entry !== null && $this->basis($entry) !== null && $replaced && in_array($entry['status'] ?? null, ['renamed', 'retired'], true) && ($entry['status'] === 'retired') === ($replacementEntry === null)) {
                    $this->row($unit, 'js-export', $ref, $entry['status'], $entry['replacement'] ?? null, (string) $this->basis($entry));

                    continue;
                }
                $this->row($unit, 'js-export', $ref, 'MISSING', null, $current === null ? 'entry point '.$target.' is not published any more' : 'symbol not exported by '.$target);
            }
        }
    }

    /** @return array<string, list<string>> npm specifier => exported symbols */
    private function newJsEntries(): array
    {
        $entries = [];

        foreach (self::directories($this->root.'/packages') as $package) {
            foreach ($this->jsEntries($this->root.'/packages/'.$package) as $specifier => $file) {
                $entries[$specifier] = $this->jsExports($file);
            }
        }

        return $entries;
    }

    /**
     * Script entry points of the npm package in a directory: `exports` subpaths with a `types` file, resolved from the
     * built `dist/` path back to the TypeScript source (`js/<path>` or, for engine module roots, `modules/<m>/js/<rest>`).
     *
     * @return array<string, string> npm specifier => source file
     */
    private function jsEntries(string $dir): array
    {
        if (! is_file($dir.'/package.json')) {
            return [];
        }
        $package = self::json($dir.'/package.json');
        $entries = [];

        foreach (is_array($package['exports'] ?? null) ? $package['exports'] : [] as $subpath => $target) {
            // Only ES module entries carry an API; stylesheets and the script-tag bundle export nothing importable.
            $types = is_array($target) && isset($target['import']) ? ($target['types'] ?? null) : null;

            if (! is_string($types) || ! preg_match('#^\./dist/(.+?)(?:/index)?\.d\.ts$#', $types, $match)) {
                continue;
            }
            [$first, $rest] = array_pad(explode('/', $match[1], 2), 2, '');
            $candidates = [$dir.'/js/'.$match[1].'/index.ts', $dir.'/js/'.$match[1].'.ts', $dir.'/modules/'.$first.'/js/'.$rest.'/index.ts'];
            $source = current(array_filter($candidates, is_file(...)));

            if ($source === false) {
                throw new RuntimeException('Cannot resolve the source of '.$package['name'].' '.$subpath.' in '.$dir);
            }
            $entries[rtrim($package['name'].'/'.ltrim((string) $subpath, './'), '/')] = $source;
        }
        ksort($entries);

        return $entries;
    }

    /**
     * Exported names of a TypeScript module, following `export *` and `export { } from` re-exports.
     *
     * @param  array<string, true>  $seen
     * @return list<string>
     */
    private function jsExports(string $file, array $seen = []): array
    {
        if (isset($seen[$file]) || ! is_file($file)) {
            return [];
        }
        $seen[$file] = true;
        $source = (string) preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m'], '', (string) file_get_contents($file));
        $names = [];

        preg_match_all('/^\s*export\s+(?:declare\s+)?(?:default\s+)?(?:async\s+)?(?:abstract\s+)?(?:const|let|var|function\*?|class|interface|type|enum|namespace)\s+([A-Za-z_$][\w$]*)/m', $source, $declared);
        array_push($names, ...$declared[1]);

        preg_match_all('/export\s+(type\s+)?\{([^}]*)\}(?:\s*from\s*[\'"]([^\'"]+)[\'"])?/s', $source, $lists, PREG_SET_ORDER);

        foreach ($lists as $list) {
            foreach (explode(',', $list[2]) as $item) {
                $item = trim((string) preg_replace('/^type\s+/', '', trim($item)));

                if ($item === '') {
                    continue;
                }
                $parts = preg_split('/\s+as\s+/', $item) ?: [$item];
                $names[] = trim((string) end($parts));
            }
        }

        preg_match_all('/export\s+(?:type\s+)?\*\s+(?:as\s+([A-Za-z_$][\w$]*)\s+)?from\s*[\'"]([^\'"]+)[\'"]/', $source, $stars, PREG_SET_ORDER);

        foreach ($stars as $star) {
            if ($star[1] !== '') {
                $names[] = $star[1];

                continue;
            }
            $target = $this->resolveJs(dirname($file), $star[2]);

            if ($target !== null) {
                array_push($names, ...$this->jsExports($target, $seen));
            }
        }

        if (preg_match('/^\s*export\s+default\b/m', $source)) {
            $names[] = 'default';
        }
        $names = array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
        sort($names);

        return $names;
    }

    private function resolveJs(string $dir, string $specifier): ?string
    {
        if (! str_starts_with($specifier, '.')) {
            return null;
        }
        $base = $dir.'/'.preg_replace('/\.(js|ts)$/', '', $specifier);

        foreach (['.ts', '.tsx', '/index.ts', '.d.ts'] as $suffix) {
            if (is_file($base.$suffix)) {
                return $base.$suffix;
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- C7 documentation

    /** @param array<string, mixed> $unit */
    private function auditDocs(array $unit): void
    {
        $pages = $unit['scope'] === 'root' ? self::files($unit['dir'].'/docs', ['md']) : self::files($unit['dir'].'/docs', ['md']);

        if ($unit['scope'] !== 'root' && is_file($unit['dir'].'/README.md')) {
            $pages[] = $unit['dir'].'/README.md';
        }
        $targets = $this->docTargets($unit);

        foreach ($pages as $page) {
            $relative = substr($page, strlen($unit['dir']) + 1);
            $counterpart = $this->docCounterpart($unit, $relative, $targets);
            $entry = $counterpart === null ? $this->ledgerEntry('docs', static fn (array $row): bool => ($row['source'] ?? null) === $unit['source'] && ($row['package'] ?? null) === $unit['package'] && ($row['page'] ?? null) === $relative && ! isset($row['heading'])) : null;

            if ($counterpart === null && $entry !== null && $this->basis($entry) !== null && is_string($entry['replacement'] ?? null) && is_file($this->root.'/'.$entry['replacement'])) {
                $counterpart = $entry['replacement'];
                $this->row($unit, 'doc-page', $relative, 'moved', $counterpart, (string) $this->basis($entry));
            } elseif ($counterpart !== null) {
                $this->row($unit, 'doc-page', $relative, $counterpart === $this->samePath($unit, $relative) ? 'same' : 'moved', $counterpart, 'page present');
            } else {
                $this->row($unit, 'doc-page', $relative, 'MISSING', null, 'no current page with this name for the owner');
            }
            $headings = $this->headings((string) file_get_contents($page));
            $available = [];

            foreach ($counterpart !== null ? [$this->root.'/'.$counterpart] : [] as $file) {
                foreach ($this->headings((string) file_get_contents($file)) as $heading) {
                    $available[self::normalize($heading)] = $this->relative($file);
                }
            }

            foreach ($targets as $file) {
                foreach ($this->headings((string) file_get_contents($file)) as $heading) {
                    $available[self::normalize($heading)] ??= $this->relative($file);
                }
            }

            foreach ($headings as $heading) {
                $ref = $relative.' # '.$heading;
                $where = $available[self::normalize($heading)] ?? null;

                if ($where !== null) {
                    $this->row($unit, 'doc-heading', $ref, $where === $counterpart ? 'same' : 'moved', $where, 'section heading present');

                    continue;
                }
                $entry = $this->ledgerEntry('docs', static fn (array $row): bool => ($row['source'] ?? null) === $unit['source'] && ($row['package'] ?? null) === $unit['package'] && ($row['page'] ?? null) === $relative && ($row['heading'] ?? null) === $heading);
                $replacement = is_array($entry) ? ($entry['replacement'] ?? null) : null;
                $status = is_array($entry) ? ($entry['status'] ?? null) : null;

                // A renamed section names its current heading; a retired one may point at the page that supersedes it.
                if ($entry !== null && $this->basis($entry) !== null && (($status === 'renamed' && is_string($replacement) && $this->docHeadingExists($replacement)) || ($status === 'retired' && (! is_string($replacement) || $this->docHeadingExists($replacement))))) {
                    $this->row($unit, 'doc-heading', $ref, $status, $replacement, (string) $this->basis($entry));

                    continue;
                }
                $this->row($unit, 'doc-heading', $ref, 'MISSING', null, 'section heading absent from the owner documentation');
            }
        }
    }

    private function docHeadingExists(string $reference): bool
    {
        [$file, $heading] = array_pad(explode(' # ', $reference, 2), 2, '');

        if (! is_file($this->root.'/'.$file)) {
            return false;
        }

        foreach ($this->headings((string) file_get_contents($this->root.'/'.$file)) as $candidate) {
            if (self::normalize($candidate) === self::normalize($heading)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Current documentation of the owner: `docs/packages/<owner>/**`, `packages/<owner>/docs/**` and the package
     * README; the root documentation site for the root unit.
     *
     * @param  array<string, mixed>  $unit
     * @return list<string>
     */
    private function docTargets(array $unit): array
    {
        if ($unit['scope'] === 'root') {
            return self::files($this->root.'/docs', ['md']);
        }
        $targets = [...self::files($this->root.'/docs/packages/'.$unit['owner'], ['md']), ...self::files($this->root.'/packages/'.$unit['owner'].'/docs', ['md'])];

        if (is_file($this->root.'/packages/'.$unit['owner'].'/README.md')) {
            $targets[] = $this->root.'/packages/'.$unit['owner'].'/README.md';
        }

        return $targets;
    }

    /** @param array<string, mixed> $unit */
    private function samePath(array $unit, string $relative): string
    {
        return $unit['scope'] === 'root' ? $relative : 'packages/'.$unit['owner'].'/'.$relative;
    }

    /**
     * @param  array<string, mixed>  $unit
     * @param  list<string>  $targets
     */
    private function docCounterpart(array $unit, string $relative, array $targets): ?string
    {
        // A split package whose pages merged into another owner names the page that carries them now.
        $mapped = $this->ledger['owners'][$unit['source'].'/'.$unit['package']]['pages'][$relative] ?? null;

        if (is_string($mapped)) {
            $this->used['pages#'.$unit['package'].'/'.$relative] = true;

            return is_file($this->root.'/'.$mapped) ? $mapped : null;
        }
        $same = $this->samePath($unit, $relative);

        if (is_file($this->root.'/'.$same)) {
            return $same;
        }

        if ($unit['scope'] !== 'root') {
            $site = 'docs/packages/'.$unit['owner'].'/'.(str_starts_with($relative, 'docs/') ? substr($relative, 5) : $relative);

            if (is_file($this->root.'/'.$site)) {
                return $site;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function headings(string $markdown): array
    {
        $markdown = (string) preg_replace('/^```.*?^```/ms', '', $markdown);
        preg_match_all('/^#{1,6}\s+(.+?)\s*#*\s*$/m', $markdown, $matches);

        return array_values(array_unique(array_map(static fn (string $heading): string => trim($heading), $matches[1])));
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strtolower(str_replace(['`', '*', '_'], '', $text))));
    }

    // ---------------------------------------------------------------- C8 capabilities

    /** @param array<string, mixed> $unit */
    private function auditFeatures(array $unit): void
    {
        foreach ($this->features($unit) as $feature) {
            $entry = $this->ledgerEntry('features', static fn (array $row): bool => in_array($feature['id'], (array) ($row['ids'] ?? []), true));

            if ($entry !== null) {
                $this->featureIds[$feature['id']] = true;
            }

            if ($entry === null) {
                $this->row($unit, 'feature', $feature['id'].' '.$feature['text'], 'MISSING', null, 'capability without a linked current test');

                continue;
            }

            if (($entry['text'] ?? null) !== $feature['text']) {
                $this->row($unit, 'feature', $feature['id'].' '.$feature['text'], 'MISSING', null, 'ledger text does not match the reference capability');

                continue;
            }
            $evidence = $this->testEvidence($entry['tests'] ?? []);
            $status = $entry['status'] ?? 'same';
            $assertion = is_string($entry['assertion'] ?? null) && strlen($entry['assertion']) >= 12 ? $entry['assertion'] : null;
            // A capability an approved decision altered keeps its test link and names the decision; it is never "same".
            $change = $status === 'changed' ? $this->basis(['basis' => $entry['changed'] ?? null]) : null;
            $basis = match ($status) {
                'retired' => $this->basis($entry),
                'changed' => $assertion !== null && $change !== null ? $assertion.' | CHANGED: '.$change : null,
                default => $assertion,
            };

            // A proof that admits a gap is no proof: the gap needs a test or a retirement.
            if ($assertion !== null && preg_match('/\bPARTIAL\b|(?i:\bnot asserted\b)/', $assertion)) {
                $this->row($unit, 'feature', $feature['id'].' '.$feature['text'], 'MISSING', $evidence, 'the recorded assertion admits an unproven part of the capability');

                continue;
            }

            // A reviewed finding: the part of the capability no current test asserts, kept MISSING until a test lands.
            if ($status === 'gap') {
                $this->row($unit, 'feature', $feature['id'].' '.$feature['text'], 'MISSING', $evidence, 'unproven: '.(is_string($entry['gap'] ?? null) ? $entry['gap'] : 'no gap recorded'));

                continue;
            }

            // The documentation claimed more than the reference implementation did; the same behaviour is asserted.
            $divergence = $entry['divergence'] ?? null;

            if ($divergence !== null) {
                $reference = is_array($divergence) ? $this->referenceLine((string) ($divergence['reference'] ?? '')) : null;

                if ($reference === null || $status !== 'same' || ! is_string($divergence['note'] ?? null) || strlen($divergence['note']) < 20) {
                    $this->row($unit, 'feature', $feature['id'].' '.$feature['text'], 'MISSING', $evidence, 'documentation divergence without a reference implementation line and a note');

                    continue;
                }
                $basis = $basis === null ? null : $basis.' | DOC-DIVERGENCE: '.$divergence['note'].' (reference '.$divergence['reference'].': '.$reference.')';
            }

            if ($evidence === null || $basis === null || ! in_array($status, ['same', 'moved', 'changed', 'retired'], true)) {
                $this->row($unit, 'feature', $feature['id'].' '.$feature['text'], 'MISSING', $evidence, 'linked test absent or no asserted behaviour recorded');

                continue;
            }
            $this->row($unit, 'feature', $feature['id'].' '.$feature['text'], $status === 'changed' ? 'renamed' : $status, $evidence, $basis);
        }
    }

    /**
     * Capabilities documented by a reference unit, from `docs/index.md` and the README (the root README for the root
     * unit) and the CHANGELOG:
     *
     * - `heading` — a section heading below the title;
     * - `row` — a row of a table (a capability, limit, field or default);
     * - `item` — a list item, nested items included, with its wrapped lines;
     * - `rule` — a paragraph that opens with bold text, the way the documentation states a constraint;
     * - `command` — every `php artisan namespace:name` the text names, inside a code fence or inline in prose;
     * - `change` — a CHANGELOG entry.
     *
     * Navigation (link-only items, tables and lists of link sections) and the host commands of {@see HOST_COMMANDS}
     * are not capabilities of the package.
     *
     * @param  array<string, mixed>  $unit
     * @return list<array{id: string, text: string}>
     */
    private function features(array $unit): array
    {
        $files = $unit['scope'] === 'root' ? ['README.md', 'CHANGELOG.md'] : ['docs/index.md', 'README.md', 'CHANGELOG.md'];
        $features = [];

        foreach ($files as $file) {
            $path = $unit['dir'].'/'.$file;

            if (! is_file($path)) {
                continue;
            }
            $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
            $fence = false;
            $section = '';
            $table = false;
            $frontMatter = ($lines[0] ?? '') === '---';
            $consumed = -1;

            foreach ($lines as $index => $line) {
                $number = $index + 1;

                if ($frontMatter) {
                    $frontMatter = $index === 0 || $line !== '---';

                    continue;
                }

                if (preg_match('/^\s*```/', $line)) {
                    $fence = ! $fence;

                    continue;
                }
                $id = $unit['source'].':'.$unit['package'].':'.$file.':'.$number;

                if ($fence) {
                    foreach (array_slice($this->commands($line), 0, 1) as $command) {
                        $features[] = ['id' => $id, 'text' => 'command '.$command];
                    }

                    continue;
                }

                // Lines already merged into the previous item or rule still name their commands.
                $merged = $index <= $consumed;

                // A command named in prose keeps its sentence: the constraint stated around it is part of the capability.
                foreach ($this->commands($line) as $command) {
                    $features[] = ['id' => $id.'#'.str_replace(' ', '', $command), 'text' => 'command '.$command.' — '.trim((string) preg_replace('/\s+/', ' ', $line))];
                }

                if ($merged) {
                    continue;
                }
                $navigation = in_array($section, self::LINK_SECTIONS, true);

                if (preg_match('/^(#{1,4})\s+(.+?)\s*$/', $line, $heading)) {
                    $section = self::normalize($heading[2]);
                    $table = false;

                    if (strlen($heading[1]) > 1 && ! in_array($section, self::BOILERPLATE_HEADINGS, true) && ! preg_match('/^\[?\d+\.\d+|^\[unreleased\]/', $section)) {
                        $features[] = ['id' => $id, 'text' => 'heading '.trim($heading[2])];
                    }

                    continue;
                }

                if (preg_match('/^\s*\|(.+)\|\s*$/', $line, $cells)) {
                    if (preg_match('/^[\s|:-]+$/', $line)) {
                        $table = true;

                        continue;
                    }

                    if ($table && ! $navigation) {
                        $features[] = ['id' => $id, 'text' => 'row '.trim((string) preg_replace('/\s+/', ' ', $cells[1]))];
                    }

                    continue;
                }
                $table = false;

                if ($file === 'CHANGELOG.md') {
                    if (preg_match('/^- (.+)$/', $line, $bullet) && trim($bullet[1]) !== 'Initial release candidate.') {
                        $text = $bullet[1];

                        for ($next = $index + 1; isset($lines[$next]) && preg_match('/^\s{2,}\S/', $lines[$next]); $next++) {
                            $text .= ' '.trim($lines[$next]);
                        }
                        $features[] = ['id' => $id, 'text' => 'change '.trim($text)];
                    }

                    continue;
                }

                $isItem = preg_match('/^\s*(?:[-*+]|\d+[.)])\s+(\S.*)$/', $line, $match) === 1;

                // A rule opens its paragraph; a wrapped line that starts with bold text belongs to the prose above it.
                if ($isItem || (trim($lines[$index - 1] ?? '') === '' && preg_match('/^\s*(\*\*\S.*)$/', $line, $match) === 1)) {
                    $text = $match[1];

                    for ($next = $index + 1; isset($lines[$next]) && self::continues($lines[$next]); $next++) {
                        $text .= ' '.trim($lines[$next]);
                        $consumed = $next;
                    }
                    $text = trim((string) preg_replace('/\s+/', ' ', $text));

                    if ($isItem && (! $navigation || ! str_contains($text, '](')) && ! self::linksOnly($text)) {
                        $features[] = ['id' => $id, 'text' => 'item '.$text];
                    } elseif (! $isItem && ! str_ends_with(rtrim($text, '*_ '), ':')) {
                        $features[] = ['id' => $id, 'text' => 'rule '.$text];
                    }
                }
            }
        }

        return $features;
    }

    /**
     * Artisan commands a line names: `php artisan namespace:name`, a publish tag kept with `vendor:publish`.
     *
     * @return list<string>
     */
    private function commands(string $line): array
    {
        preg_match_all('/php artisan ([a-z][\w-]*:[\w:-]+)(\s+--tag[= ][\w.-]+)?/', $line, $matches, PREG_SET_ORDER);
        $commands = [];

        foreach ($matches as $match) {
            if (! in_array(strstr($match[1], ':', true), self::HOST_COMMANDS, true)) {
                $commands[] = $match[1].(isset($match[2]) && $match[1] === 'vendor:publish' ? ' --tag='.substr(trim($match[2]), 6) : '');
            }
        }

        return array_values(array_unique($commands));
    }

    /** A wrapped line of the list item or paragraph above it: not blank and not the start of another block. */
    private static function continues(string $line): bool
    {
        return trim($line) !== '' && ! preg_match('/^\s*(?:[-*+]\s|\d+[.)]\s|#{1,6}\s|\||```|>|<)/', $line);
    }

    /** An item made of links (and separators) only names other pages. */
    private static function linksOnly(string $text): bool
    {
        return trim((string) preg_replace('/\[[^\]]*\]\([^)]*\)|[\s·,;:.|—–-]+/u', '', $text)) === '';
    }

    /**
     * The trimmed text of `old/<path>:<line>` or `baseline/<path>:<line>` in an immutable reference tree, or null when
     * the reference names no such non-blank line.
     */
    private function referenceLine(string $reference): ?string
    {
        if (! preg_match('#^(old|baseline)/(.+):(\d+)$#', $reference, $match) || str_contains($match[2], '..')) {
            return null;
        }
        $path = $this->paths[$match[1]].'/'.$match[2];
        $lines = is_file($path) ? file($path, FILE_IGNORE_NEW_LINES) : false;
        $line = is_array($lines) ? trim($lines[(int) $match[3] - 1] ?? '') : '';

        return $line === '' ? null : $line;
    }

    // ---------------------------------------------------------------- ledger, rows and report

    /**
     * The first ledger entry of a section matching the predicate; it is marked as used.
     *
     * @param  callable(array<string, mixed>): bool  $predicate
     * @return array<string, mixed>|null
     */
    private function ledgerEntry(string $section, callable $predicate): ?array
    {
        foreach ($this->ledger[$section] ?? [] as $index => $row) {
            if (is_array($row) && $predicate($row)) {
                $this->used[$section.'#'.$index] = true;

                return $row;
            }
        }

        return null;
    }

    /**
     * A concrete basis: a decision or ADR reference plus an explanation. A bare "retired" or "obsolete" is refused.
     *
     * @param  array<string, mixed>  $entry
     */
    private function basis(array $entry): ?string
    {
        $basis = $entry['basis'] ?? null;

        if (! is_string($basis) || strlen($basis) < 20 || ! preg_match('/\b(D\d+|ADR[- ]?\d+|transition-map|testing-boundary-signatures)\b/', $basis)) {
            return null;
        }

        return $basis;
    }

    private function auditUnusedLedger(): void
    {
        $unit = ['source' => 'ledger', 'package' => 'ledger', 'dir' => $this->paths['ledger'], 'owner' => 'ledger', 'scope' => 'root'];

        foreach (['types', 'members', 'functions', 'tests', 'platform', 'contracts', 'js', 'docs', 'features'] as $section) {
            foreach ($this->ledger[$section] ?? [] as $index => $row) {
                if (! isset($this->used[$section.'#'.$index])) {
                    $this->row($unit, 'ledger', $section.'#'.$index.' '.json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'MISSING', null, 'stale ledger entry matches no reference item');
                }
            }
        }

        foreach (array_keys($this->ledger['js_entries'] ?? []) as $specifier) {
            if (! isset($this->used['js_entries#'.$specifier])) {
                $this->row($unit, 'ledger', 'js_entries '.$specifier, 'MISSING', null, 'stale entry-point mapping matches no published reference entry point');
            }
        }

        foreach ($this->ledger['owners'] ?? [] as $owner => $row) {
            foreach (array_keys($row['pages'] ?? []) as $page) {
                if (! isset($this->used['pages#'.substr($owner, 4).'/'.$page])) {
                    $this->row($unit, 'ledger', 'owners '.$owner.' page '.$page, 'MISSING', null, 'stale page mapping matches no reference page');
                }
            }
        }

        foreach ($this->ledger['features'] ?? [] as $index => $row) {
            foreach ((array) ($row['ids'] ?? []) as $id) {
                if (isset($this->used['features#'.$index]) && ! isset($this->featureIds[$id])) {
                    $this->row($unit, 'ledger', 'features#'.$index.' '.$id, 'MISSING', null, 'stale capability id matches no reference row');
                }
            }
        }
    }

    /** @param array<string, mixed> $unit */
    private function row(array $unit, string $kind, string $oldRef, string $status, ?string $newRef, string $basis): void
    {
        $this->rows[] = [
            'kind' => $kind,
            'source' => $unit['source'],
            'package' => $unit['package'],
            'old_ref' => $oldRef,
            'status' => $status,
            'new_ref' => $newRef,
            'basis' => $basis,
        ];
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        $empty = array_fill_keys(self::STATUSES, 0);
        $summary = ['total' => count($this->rows), 'status' => $empty, 'packages' => [], 'kinds' => []];

        foreach ($this->rows as $row) {
            $package = $row['source'].'/'.$row['package'];
            $summary['status'][$row['status']]++;
            $summary['packages'][$package] ??= ['total' => 0] + $empty;
            $summary['packages'][$package]['total']++;
            $summary['packages'][$package][$row['status']]++;
            $summary['kinds'][$row['kind']] ??= ['total' => 0] + $empty;
            $summary['kinds'][$row['kind']]['total']++;
            $summary['kinds'][$row['kind']][$row['status']]++;
        }
        ksort($summary['packages']);
        ksort($summary['kinds']);

        return $summary;
    }

    /**
     * The content hash of a reference tree by the formula of its acceptance check: `sha256sum` of every file, named as
     * `find` names it from the directory the check runs in (`old/…` from the root, `./…` inside the baseline), sorted
     * under the en_US.UTF-8 collation, then hashed once more. Without that locale the order falls back to bytes and the
     * report says so, because the hash then differs from the recorded one.
     *
     * @return array{path: string, files: int, sha256: string, collation: string}
     */
    private function reference(string $dir, string $prefix): array
    {
        $hashes = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $hashes[$prefix.substr($file->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
        $previous = setlocale(LC_COLLATE, '0');
        // Some static PHP builds accept the locale name while strcoll remains bytewise.
        $collation = setlocale(LC_COLLATE, 'en_US.UTF-8', 'en_US.utf8') !== false && strcoll('a', 'B') < 0 ? 'en_US.UTF-8' : 'bytes';
        $collation === 'en_US.UTF-8' ? uksort($hashes, strcoll(...)) : ksort($hashes, SORT_STRING);
        setlocale(LC_COLLATE, $previous === false ? 'C' : $previous);
        $lines = '';

        foreach ($hashes as $path => $hash) {
            $lines .= $hash.'  '.$path."\n";
        }

        return ['path' => $this->relative($dir), 'files' => count($hashes), 'sha256' => hash('sha256', $lines), 'collation' => $collation];
    }

    /**
     * @param  array<string, array{path: string, files: int, sha256: string, collation: string}>  $references
     * @return array<string, array{expected: mixed, matches: bool}>
     */
    private function referenceIntegrity(array $references): array
    {
        $checks = [];

        foreach ($references as $name => $reference) {
            $expected = $this->ledger['reference_pins'][$name] ?? null;
            $valid = is_array($expected)
                && is_int($expected['files'] ?? null) && $expected['files'] > 0
                && is_string($expected['sha256'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $expected['sha256']) === 1;
            $checks[$name] = [
                'expected' => $expected,
                'matches' => $valid && $expected['files'] === $reference['files'] && $expected['sha256'] === $reference['sha256'],
            ];
        }

        return $checks;
    }

    /** @param array<string, mixed> $report */
    public static function markdown(array $report): string
    {
        $lines = ['# Old parity report', '', 'Static preservation audit of `'.$report['references']['old']['path'].'` ('.$report['references']['old']['files'].' files) and `'.$report['references']['baseline']['path'].'` ('.$report['references']['baseline']['files'].' files) against the current packages. Source rows: `old-parity.json`.', ''];

        foreach ($report['references'] as $name => $reference) {
            $check = $report['reference_integrity'][$name];
            $lines[] = '- '.$name.' reference `'.$reference['path'].'`: '.$reference['files'].' files, content sha256 `'.$reference['sha256'].'` ('.$reference['collation'].' order), reviewed pin '.($check['matches'] ? 'PASS' : 'FAIL');

            if (! $check['matches']) {
                $lines[] = '  Expected reviewed reference: `'.json_encode($check['expected'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).'`.';
            }
        }
        $lines[] = '';
        $lines[] = '## C8 extraction scope';
        $lines[] = '';
        $lines[] = 'Individual rows: '.implode(', ', $report['capability_scope']['extracted']).'.';
        $lines[] = 'Section-level proof: '.implode(', ', $report['capability_scope']['section_review']).'.';
        $lines[] = $report['capability_scope']['limitation'];
        $lines[] = '';
        $lines[] = '## By reference package';
        $lines[] = '';
        $lines[] = '| Reference package | Rows | same | moved | renamed | retired | MISSING |';
        $lines[] = '| --- | ---: | ---: | ---: | ---: | ---: | ---: |';

        foreach ($report['summary']['packages'] as $package => $counts) {
            $lines[] = '| '.$package.' | '.$counts['total'].' | '.$counts['same'].' | '.$counts['moved'].' | '.$counts['renamed'].' | '.$counts['retired'].' | '.$counts['MISSING'].' |';
        }
        $status = $report['summary']['status'];
        $lines[] = '| **Total** | **'.$report['summary']['total'].'** | **'.$status['same'].'** | **'.$status['moved'].'** | **'.$status['renamed'].'** | **'.$status['retired'].'** | **'.$status['MISSING'].'** |';
        $lines[] = '';
        $lines[] = '## By kind';
        $lines[] = '';
        $lines[] = '| Kind | Rows | same | moved | renamed | retired | MISSING |';
        $lines[] = '| --- | ---: | ---: | ---: | ---: | ---: | ---: |';

        foreach ($report['summary']['kinds'] as $kind => $counts) {
            $lines[] = '| '.$kind.' | '.$counts['total'].' | '.$counts['same'].' | '.$counts['moved'].' | '.$counts['renamed'].' | '.$counts['retired'].' | '.$counts['MISSING'].' |';
        }
        $sections = ['retired' => 'Retired with basis', 'renamed' => 'Renamed or changed with basis', 'MISSING' => 'MISSING'];

        foreach ($sections as $wanted => $title) {
            $selected = array_values(array_filter($report['rows'], static fn (array $row): bool => $row['status'] === $wanted));
            $lines[] = '';
            $lines[] = '## '.$title.' ('.count($selected).')';
            $lines[] = '';

            if ($selected === []) {
                $lines[] = 'None.';

                continue;
            }
            $lines[] = '| Source | Kind | Old reference | New reference | Basis |';
            $lines[] = '| --- | --- | --- | --- | --- |';

            foreach ($selected as $row) {
                $lines[] = '| '.$row['source'].'/'.$row['package'].' | '.$row['kind'].' | '.self::cell($row['old_ref']).' | '.self::cell($row['new_ref'] ?? '—').' | '.self::cell($row['basis']).' |';
            }
        }

        return implode("\n", $lines)."\n";
    }

    private static function cell(string $text): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $text);
    }

    // ---------------------------------------------------------------- filesystem helpers

    /** @return list<string> */
    private function phpFiles(string $dir): array
    {
        return self::files($dir, ['php']);
    }

    /**
     * Files declaring shared helpers: production sources, test support directories, Pest bootstraps and testkit fixtures.
     *
     * @return list<string>
     */
    private function helperFiles(string $dir, bool $root = false): array
    {
        if ($root) {
            return array_values(array_filter(self::files($dir.'/tests', ['php']), static fn (string $file): bool => str_contains($file, '/tests/Support/') || basename($file) === 'Pest.php'));
        }
        $files = [...self::files($dir.'/src', ['php']), ...self::files($dir.'/fixtures', ['php'])];

        foreach (self::files($dir.'/tests', ['php']) as $file) {
            if (str_contains($file, '/tests/Support/') || basename($file) === 'Pest.php') {
                $files[] = $file;
            }
        }

        return $files;
    }

    /** @return list<string> */
    private function newTestFiles(): array
    {
        $files = [...self::files($this->root.'/tests', ['php']), ...$this->jsTestFiles($this->root)];

        foreach (self::directories($this->root.'/packages') as $package) {
            $dir = $this->root.'/packages/'.$package;
            array_push($files, ...self::files($dir.'/tests', ['php']), ...self::files($dir.'/src', ['php']), ...$this->jsTestFiles($dir));
        }

        return $files;
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, $this->root.'/') ? substr($path, strlen($this->root) + 1) : $path;
    }

    /**
     * @param  list<string>  $suffixes
     * @return list<string>
     */
    public static function files(string $dir, array $suffixes): array
    {
        if (! is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $file): bool => ! ($file->isDir() && in_array($file->getFilename(), self::SKIP_DIRECTORIES, true)),
        ));

        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), $suffixes, true)) {
                $files[] = $file->getPathname();
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /** @return list<string> */
    public static function directories(string $dir): array
    {
        $directories = [];

        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $entry) {
            if ($entry[0] !== '.' && is_dir($dir.'/'.$entry)) {
                $directories[] = $entry;
            }
        }

        return $directories;
    }

    /** @return array<string, mixed> */
    public static function json(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('Missing JSON file '.$path);
        }

        try {
            $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid JSON in '.$path.': '.$exception->getMessage(), previous: $exception);
        }

        if (! is_array($data)) {
            throw new RuntimeException('Expected a JSON object in '.$path);
        }

        return $data;
    }

    /**
     * Command line entry: `--check` fails on any MISSING row, `--out` names the JSON report (the Markdown report is
     * written next to it as `old-parity-report.md`).
     *
     * @param  list<string>  $arguments
     */
    public static function main(array $arguments, string $root): int
    {
        $options = ['check' => false, 'out' => $root.'/artifacts/P6.3/old-parity.json', 'paths' => []];

        for ($index = 1; $index < count($arguments); $index++) {
            $argument = $arguments[$index];

            if ($argument === '--check') {
                $options['check'] = true;
            } elseif (in_array($argument, ['--out', '--root', '--old', '--baseline', '--ledger', '--target-map', '--transition-map', '--signatures'], true) && isset($arguments[$index + 1])) {
                $value = $arguments[++$index];

                if ($argument === '--out') {
                    $options['out'] = $value;
                } elseif ($argument === '--root') {
                    $root = rtrim($value, '/');
                } else {
                    $options['paths'][str_replace('-', '_', substr($argument, 2))] = $value;
                }
            } else {
                fwrite(STDERR, "Usage: old-parity.php [--check] [--out file.json] [--root dir] [--old dir] [--baseline dir] [--ledger file]\n");

                return 2;
            }
        }
        $report = new self($root, $options['paths'])->run();
        $out = $options['out'];

        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0777, true);
        }
        file_put_contents($out, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
        file_put_contents(dirname($out).'/old-parity-report.md', self::markdown($report));
        $status = $report['summary']['status'];
        fwrite(STDOUT, sprintf("old-parity: %d rows, same %d, moved %d, renamed %d, retired %d, MISSING %d\n", $report['summary']['total'], $status['same'], $status['moved'], $status['renamed'], $status['retired'], $status['MISSING']));

        $referencesValid = true;

        if ($options['check']) {
            foreach ($report['reference_integrity'] as $name => $integrity) {
                if (! $integrity['matches']) {
                    $referencesValid = false;
                    fwrite(STDERR, 'REFERENCE '.$name.' differs from the reviewed pin: expected '.json_encode($integrity['expected'], JSON_THROW_ON_ERROR).', actual '.json_encode($report['references'][$name], JSON_THROW_ON_ERROR)."\n");
                }
            }
        }

        if ($options['check'] && $status['MISSING'] > 0) {
            foreach (array_slice(array_values(array_filter($report['rows'], static fn (array $row): bool => $row['status'] === 'MISSING')), 0, 50) as $row) {
                fwrite(STDERR, 'MISSING '.$row['source'].'/'.$row['package'].' '.$row['kind'].' '.$row['old_ref'].' — '.$row['basis']."\n");
            }

            return 1;
        }

        return $options['check'] && ! $referencesValid ? 1 : 0;
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    require_once dirname(__DIR__, 2).'/vendor/autoload.php';

    exit(OldParity::main($argv, dirname(__DIR__, 2)));
}
