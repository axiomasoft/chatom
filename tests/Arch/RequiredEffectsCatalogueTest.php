<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\TestCase;

uses(TestCase::class);

pest()->group('database-free');

const REQUIRED_EFFECT_IDS = [
    'broadcast.delivery',
    'push.intent',
    'agent.invocation',
    'audit.intent',
    'search.external',
    'search.local',
    'forum.dirty',
    'integration.subscription',
    'webhooks.delivery',
];

const BEST_EFFORT_EFFECT_IDS = [
    'broadcast.wakeup',
    'push.legacy-wakeup',
    'agents.legacy',
    'forum.rescore',
    'host.listeners',
    'telemetry.observer',
    'presence.typing',
    'reads.transaction-epochs',
    'operations.after-commit',
    'spaces.after-commit',
];

/**
 * @return list<string>
 */
function requiredEffectPackageFiles(string $root): array
{
    $files = [];
    $roots = glob($root.'/packages/*/src') ?: [];
    foreach (glob($root.'/packages/core/modules/*/src') ?: [] as $module) {
        $roots[] = $module;
    }

    foreach ($roots as $src) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }

    sort($files);

    return $files;
}

/**
 * Comments are not a write. Block and line comments become spaces so a token
 * split by a comment cannot rejoin into intent.write.
 */
function requiredEffectSourceWithoutComments(string $source): string
{
    $executable = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $executable .= ' ';

            continue;
        }

        $executable .= is_array($token) ? $token[1] : $token;
    }

    return $executable;
}

function requiredEffectClassName(string $source): ?string
{
    if (preg_match('/^namespace ([^;]+);/m', $source, $namespace) !== 1) {
        return null;
    }

    if (preg_match('/^(?:(?:final|readonly|abstract)\s+)*class\s+([A-Za-z0-9_]+)/m', $source, $class) !== 1) {
        return null;
    }

    return $namespace[1].'\\'.$class[1];
}

/**
 * @return array{stages: list<string>, classes: list<string>, wakeups: list<string>, sources: array<string, string>}
 */
function requiredEffectSubjects(string $root, ?RuntimeDefinitions $definitions = null): array
{
    $stages = [];
    $classes = [];
    $wakeups = [];
    $sources = [];

    foreach (requiredEffectPackageFiles($root) as $path) {
        $source = (string) file_get_contents($path);
        $class = requiredEffectClassName($source);
        $relative = substr($path, strlen($root) + 1);

        if ($class !== null) {
            $sources[$class] = $source;
            $implements = str_contains($source, 'implements OutboxConsumer')
                || str_contains($source, 'implements RestrictedOutboxConsumer')
                || str_contains($source, 'implements DeliveryHandler')
                || str_contains($source, 'implements OperationObserver')
                || str_contains($source, 'extends EventServiceProvider');

            if ($implements) {
                $classes[] = $class;
            }
        }

        if (str_contains($source, '->afterCommit(')) {
            $wakeups[] = $relative;
        }

        if (preg_match_all("/StageDefinition::make\\('([^']+)'\\)(?:(?!StageDefinition::make).){0,800}?Phase::AfterCommit/s", $source, $matches) === false) {
            continue;
        }

        foreach ($matches[1] as $id) {
            $stages[] = $id;
        }
    }

    if ($definitions instanceof RuntimeDefinitions) {
        foreach ($definitions->pipelines->pipelines as $pipeline) {
            foreach ($pipeline->phase(Phase::AfterCommit) as $stage) {
                $file = (new ReflectionClass($stage->handler))->getFileName();
                $relative = is_string($file) ? substr((string) realpath($file), strlen($root) + 1) : '';

                if (preg_match('#^packages/(?:core/modules/[^/]+|[^/]+)/src/#', $relative) === 1) {
                    $stages[] = $stage->id;
                }
            }
        }
    }

    $stages = array_values(array_unique($stages));
    $classes = array_values(array_unique($classes));
    $wakeups = array_values(array_unique($wakeups));
    sort($stages);
    sort($classes);
    sort($wakeups);

    return compact('stages', 'classes', 'wakeups', 'sources');
}

/**
 * @param  array<string, mixed>  $document
 * @param  array{stages: list<string>, classes: list<string>, wakeups: list<string>}  $subjects
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function requiredEffectViolations(array $document, array $subjects, array $sources): array
{
    $violations = [];
    $entries = $document['entries'] ?? null;

    if (! is_array($entries)) {
        return ['catalogue entries are missing'];
    }

    $coveredStages = [];
    $coveredClasses = [];
    $coveredWakeups = [];

    foreach ($entries as $entry) {
        if (! is_array($entry)) {
            $violations[] = 'catalogue entry is not an object';

            continue;
        }

        $id = (string) ($entry['id'] ?? '');
        $classes = [];
        foreach ([$entry['class'] ?? null, ...((array) ($entry['classes'] ?? []))] as $class) {
            if (is_string($class) && $class !== '') {
                $classes[] = $class;
            }
        }

        foreach ($classes as $class) {
            $coveredClasses[] = $class;

            if (! isset($sources[$class])) {
                $violations[] = "catalogue class {$class} has no source";
            }
        }

        foreach ((array) ($entry['stages'] ?? []) as $stage) {
            $coveredStages[] = (string) $stage;

            if (! in_array($stage, $subjects['stages'], true)) {
                $violations[] = "catalogue stage {$stage} is not an after-commit stage";
            }
        }

        foreach ((array) ($entry['wakeup_files'] ?? []) as $file) {
            $coveredWakeups[] = (string) $file;
        }

        foreach (['owner', 'effect', 'dedup', 'privacy', 'recovery'] as $field) {
            if (! is_string($entry[$field] ?? null) || trim($entry[$field]) === '') {
                $violations[] = "entry {$id} {$field} is empty";
            }
        }

        $required = ($entry['required'] ?? null) === true;
        $guarantee = (string) ($entry['guarantee'] ?? '');

        if ($required && $guarantee === 'best_effort') {
            $violations[] = "entry {$id} is required and best effort";
        } elseif (! $required && $guarantee !== 'best_effort') {
            $violations[] = "entry {$id} must be best effort when it is not required";
        } elseif ($required) {
            $intent = is_array($entry['intent'] ?? null) ? $entry['intent'] : [];
            $producer = (string) ($intent['producer'] ?? '');
            $write = (string) ($intent['write'] ?? '');
            $storage = (string) ($intent['storage'] ?? '');
            $blob = $sources[$producer] ?? '';

            if ($producer === '' || ! isset($sources[$producer])) {
                $violations[] = "entry {$id} producer {$producer} has no source";
            } elseif ($write === '' || ! str_contains(requiredEffectSourceWithoutComments($sources[$producer]), $write)) {
                $violations[] = "entry {$id} producer does not contain {$write}";
            }

            foreach ((array) ($intent['evidence'] ?? []) as $evidence) {
                if (! is_string($evidence) || ! isset($sources[$evidence])) {
                    $violations[] = "entry {$id} evidence {$evidence} has no source";

                    continue;
                }
                $blob .= "\n".$sources[$evidence];
            }

            if ($storage === '' || ! str_contains($blob, $storage)) {
                $violations[] = "entry {$id} does not name durable storage {$storage}";
            }

            $own = '';
            foreach ($classes as $class) {
                $own .= "\n".($sources[$class] ?? '');
            }
            $ledger = (string) ($entry['ledger'] ?? '');

            if ($ledger === 'core' && str_contains($own, 'webhook_deliveries')) {
                $violations[] = "entry {$id} core ledger also mentions webhook_deliveries";
            }

            if ($ledger === 'webhooks' && (str_contains($own, 'outbox_deliveries') || str_contains($own, 'DeliveryWriter'))) {
                $violations[] = "entry {$id} webhooks ledger mentions core delivery storage";
            }
        }

        if (($entry['forbids_durable_write'] ?? false) === true) {
            foreach ($classes as $class) {
                $source = $sources[$class] ?? '';
                foreach (['DeliveryWriter', 'outbox_deliveries', 'webhook_deliveries'] as $token) {
                    if (str_contains($source, $token)) {
                        $violations[] = "entry {$id} forbids durable writes but {$class} contains {$token}";
                    }
                }
            }
        }

        if (($entry['family'] ?? '') === 'push' && $required) {
            foreach (['preference_timing', 'continuation', 'rollout', 'schema'] as $field) {
                if (! is_string($entry[$field] ?? null) || trim($entry[$field]) === '') {
                    $violations[] = "entry {$id} is missing closure field {$field}";
                }
            }
        }
    }

    foreach ($subjects['stages'] as $stage) {
        if (! in_array($stage, $coveredStages, true)) {
            $violations[] = "stage {$stage} has no catalogue row";
        }
    }

    foreach ($subjects['classes'] as $class) {
        if (! in_array($class, $coveredClasses, true)) {
            $violations[] = "class {$class} has no catalogue row";
        }
    }

    foreach ($subjects['wakeups'] as $file) {
        if (! in_array($file, $coveredWakeups, true)) {
            $violations[] = "wakeup {$file} has no catalogue row";
        }
    }

    sort($violations);

    return $violations;
}

it('binds every first-party stage consumer handler observer and hook to a truthful effect contract', function (): void {
    $proofObservations = [];
    $root = dirname(__DIR__, 2);
    $document = json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/effects.json'), true);
    $budgets = json_decode((string) file_get_contents($root.'/tests/Fixtures/Architecture/effect-budgets.json'), true);
    $subjects = requiredEffectSubjects($root, app(RuntimeDefinitions::class));
    $entries = collect($document['entries'])->keyBy('id');

    expect($document['schema'])->toBe('chatom-effects/v1')
        ->and(ConformanceProofControl::observeFindings(requiredEffectViolations($document, $subjects, $subjects['sources']), $proofObservations, 'attempt-1'))->toBe([]);

    foreach (REQUIRED_EFFECT_IDS as $id) {
        expect($entries[$id]['required'] ?? null)->toBeTrue("{$id} is required")
            ->and($entries[$id]['guarantee'] ?? null)->not->toBe('best_effort');
    }

    foreach (BEST_EFFORT_EFFECT_IDS as $id) {
        expect($entries[$id]['required'] ?? null)->toBeFalse("{$id} is best effort")
            ->and($entries[$id]['guarantee'] ?? null)->toBe('best_effort')
            ->and(trim((string) ($entries[$id]['recovery'] ?? '')))->not->toBe('');
    }

    expect($budgets['push']['send']['parent_rows'])->toBe(1)
        ->and($budgets['push']['send']['transaction_roster_reads'])->toBe(0)
        ->and($budgets['push']['send']['transaction_presence_reads'])->toBe(0)
        ->and($budgets['families']['baseline_send']['added_delivery_sql'])->toBe(0)
        ->and($budgets['families']['broadcast']['bulk_delivery_commands_max'])->toBe(1)
        ->and($budgets['families']['broadcast']['identity_conflict_reads_max'])->toBe(1)
        ->and($budgets['families']['webhooks']['core_delivery_rows'])->toBe(0)
        ->and($entries['push.intent']['preference_timing'])->toContain('posting mute')
        ->and($entries['push.intent']['continuation'])->toContain('100')
        ->and($entries['webhooks.delivery']['ledger'])->toBe('webhooks');
    ConformanceProofControl::verifyFindings('tests/Arch/RequiredEffectsCatalogueTest.php::binds every first-party stage consumer handler observer and hook to a truthful effect contract', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('rejects a required effect whose producer does not write durable storage and an unlisted after-commit callback', function (): void {
    $proofObservations = [];
    $document = [
        'entries' => [
            [
                'id' => 'acme.required',
                'kind' => 'consumer',
                'owner' => 'acme',
                'effect' => 'must persist',
                'guarantee' => 'at_least_once',
                'required' => true,
                'ledger' => 'core',
                'class' => 'Chatom\\Acme\\Required',
                'classes' => [],
                'intent' => [
                    'producer' => 'Chatom\\Acme\\Required',
                    'storage' => 'outbox_deliveries',
                    'write' => '->stage(',
                    'evidence' => [],
                ],
                'recovery' => 'relay',
                'dedup' => 'stable id',
                'privacy' => 'no secrets',
                'stages' => [],
                'wakeup_files' => [],
            ],
            [
                'id' => 'acme.comment-only',
                'kind' => 'consumer',
                'owner' => 'acme',
                'effect' => 'must persist',
                'guarantee' => 'at_least_once',
                'required' => true,
                'ledger' => 'core',
                'class' => 'Chatom\\Acme\\CommentOnly',
                'classes' => [],
                'intent' => [
                    'producer' => 'Chatom\\Acme\\CommentOnly',
                    'storage' => 'outbox_deliveries',
                    'write' => '->stage(',
                    'evidence' => ['Chatom\\Outbox\\Internal\\DeliveryStorage'],
                ],
                'recovery' => 'relay',
                'dedup' => 'stable id',
                'privacy' => 'no secrets',
                'stages' => [],
                'wakeup_files' => [],
            ],
            [
                'id' => 'acme.best',
                'kind' => 'stage',
                'owner' => 'acme',
                'effect' => 'optional hint',
                'guarantee' => 'best_effort',
                'required' => true,
                'class' => 'Chatom\\Acme\\Best',
                'classes' => [],
                'recovery' => '   ',
                'dedup' => 'none',
                'privacy' => 'no body',
                'stages' => [],
                'wakeup_files' => [],
            ],
            [
                'id' => 'acme.push',
                'kind' => 'producer',
                'owner' => 'acme',
                'family' => 'push',
                'effect' => 'push',
                'guarantee' => 'at_least_once',
                'required' => true,
                'ledger' => 'core',
                'class' => 'Chatom\\Acme\\Push',
                'classes' => [],
                'intent' => [
                    'producer' => 'Chatom\\Acme\\Push',
                    'storage' => 'outbox_deliveries',
                    'write' => '->stage(',
                    'evidence' => ['Chatom\\Outbox\\Internal\\DeliveryStorage'],
                ],
                'recovery' => 'relay',
                'dedup' => 'parent id',
                'privacy' => 'current visibility',
                'continuation' => 'pages of 100',
                'rollout' => 'docs/upgrade.md#durable-offline-push',
                'schema' => '2026_10_24_000020_add_notification_join_position',
                'stages' => ['acme.stale'],
                'wakeup_files' => [],
            ],
        ],
    ];
    $subjects = [
        'stages' => ['acme.hidden'],
        'classes' => ['Chatom\\Acme\\Hidden'],
        'wakeups' => ['packages/acme/src/Hidden.php'],
    ];
    $sources = [
        'Chatom\\Acme\\Required' => "<?php\nclass Required { public function consume(): bool { return true; } /* webhook_deliveries */ }\n",
        'Chatom\\Acme\\CommentOnly' => "<?php\nclass CommentOnly { public function consume(): bool { return true; } /* ->stage( */ // ->stage(\n}\n",
        'Chatom\\Acme\\Best' => "<?php\nclass Best {}\n",
        'Chatom\\Acme\\Push' => "<?php\nclass Push { public function stage(): void { \$this->deliveries->stage(); } }\n",
        'Chatom\\Outbox\\Internal\\DeliveryStorage' => "<?php\nclass DeliveryStorage { public const string TABLE = 'outbox_deliveries'; }\n",
    ];

    expect(ConformanceProofControl::observeFindings(requiredEffectViolations($document, $subjects, $sources), $proofObservations, 'attempt-1'))->toBe([
        'catalogue stage acme.stale is not an after-commit stage',
        'class Chatom\\Acme\\Hidden has no catalogue row',
        'entry acme.best is required and best effort',
        'entry acme.best recovery is empty',
        'entry acme.comment-only producer does not contain ->stage(',
        'entry acme.push is missing closure field preference_timing',
        'entry acme.required core ledger also mentions webhook_deliveries',
        'entry acme.required does not name durable storage outbox_deliveries',
        'entry acme.required producer does not contain ->stage(',
        'stage acme.hidden has no catalogue row',
        'wakeup packages/acme/src/Hidden.php has no catalogue row',
    ]);
    ConformanceProofControl::verifyFindings('tests/Arch/RequiredEffectsCatalogueTest.php::rejects a required effect whose producer does not write durable storage and an unlisted after-commit callback', 'owning-detector-findings/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});
