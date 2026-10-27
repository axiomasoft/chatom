<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\OwnersCatalogue;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * Closed registry of lifecycle writers (contracts#secrets, F08/F21): a model `save()` in production code lives in a
 * persistence adapter that a Persist/Project/Record stage calls, or in one of the files below. A new writer is a
 * deliberate registry change, never a side effect of a feature.
 */
const LIFECYCLE_WRITERS = [
    'forum' => ['Internal/Repair/ForumRankRebuilder.php'],
    'poll' => ['Internal/Repair/PollTallyRebuilder.php', 'Internal/Handlers/PollHandler.php'],
    // P2.5/P2.6 F1: the delegator no longer saves; only the exact external-host bridge owns legacy saves.
    'core' => ['Documents/Internal/Compatibility/LegacyHostNodeStateAdapter.php'],
    'attachments' => ['Internal/Services/AttachmentService.php', 'Internal/Console/SweepAttachmentsCommand.php'],
    'webhooks' => ['Internal/Services/EndpointAudience.php', 'Internal/Services/EncryptedColumnSecretStore.php', 'Internal/Jobs/DeliverWebhook.php'],
];

/** @return list<string> paths relative to packages/ */
function lifecycleWriters(): array
{
    $catalogue = OwnersCatalogue::repository();
    $paths = [];

    foreach (LIFECYCLE_WRITERS as $unit => $files) {
        $source = substr($catalogue->sourceRoots()[$unit], strlen($catalogue->root.'/packages/'));
        foreach ($files as $file) {
            $paths[] = $source.'/'.$file;
        }
    }

    return $paths;
}

const LIFECYCLE_SAVE_METHODS = ['save', 'saveQuietly', 'saveOrFail', 'push'];

/** @return list<int> lines of model save calls in the source */
function lifecycleSaveLines(string $source): array
{
    $tree = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];

    return array_values(array_map(
        static fn (Node $node): int => $node->getStartLine(),
        (new NodeFinder)->find($tree, static fn (Node $node): bool => $node instanceof MethodCall
            && $node->name instanceof Node\Identifier
            && in_array($node->name->toString(), LIFECYCLE_SAVE_METHODS, true)
            && $node->args === []),
    ));
}

function lifecycleIsPersistenceAdapter(string $relative): bool
{
    return str_contains($relative, '/Persistence/') || str_contains($relative, '/Stages/');
}

/** @return array<string, list<int>> save lines per production file, relative to packages/ */
function lifecycleProductionSaves(): array
{
    $packages = dirname(__DIR__, 2).'/packages';
    $found = [];

    foreach (OwnersCatalogue::repository()->sourceRoots() as $unit => $root) {
        if ($unit === 'testkit') {
            continue;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = substr((string) $file->getPathname(), strlen($packages) + 1);

            if (! $file->isFile() || $file->getExtension() !== 'php' || str_contains($relative, '/Testing/')) {
                continue;
            }

            $lines = lifecycleSaveLines((string) file_get_contents($file->getPathname()));

            if ($lines !== []) {
                $found[$relative] = $lines;
            }
        }
    }

    return $found;
}

/**
 * @param  array<string, list<int>>  $saves  save lines per file, relative to packages/
 * @return list<string>
 */
function lifecycleViolations(array $saves): array
{
    $violations = [];

    foreach ($saves as $relative => $lines) {
        if (! lifecycleIsPersistenceAdapter($relative) && ! in_array($relative, lifecycleWriters(), true)) {
            $violations[] = $relative.':'.implode(',', $lines);
        }
    }

    return $violations;
}

it('keeps model saves inside persistence adapters, stages and the closed writer registry', function (): void {
    expect(lifecycleViolations(lifecycleProductionSaves()))->toBe([]);
});

it('lists no writer that stopped writing', function (): void {
    $saves = lifecycleProductionSaves();

    expect(array_values(array_filter(lifecycleWriters(), static fn (string $path): bool => ! isset($saves[$path]))))->toBe([]);
});

it('reports a save outside the registry and accepts a registered writer and a persistence adapter', function (): void {
    $saves = [
        'webhooks/src/Http/Controllers/EndpointController.php' => [12],
        substr(OwnersCatalogue::repository()->sourceRoots()['webhooks'], strlen(OwnersCatalogue::repository()->root.'/packages/')).'/Internal/Services/EndpointAudience.php' => [40],
        'core/src/Messages/Internal/Persistence/EloquentMessageRepository.php' => [70],
        'core/src/Messages/Internal/Pipeline/Stages/PersistNew.php' => [9],
    ];

    expect(lifecycleViolations($saves))->toBe(['webhooks/src/Http/Controllers/EndpointController.php:12']);
});

it('recognises a save in a controller as a violation and ignores a query-builder write', function (): void {
    $controller = '<?php final class C { public function store(): void { $this->model->forceFill([\'a\' => 1])->save(); } }';
    $builder = '<?php final class B { public function run(): void { $this->db->table(\'t\')->update([\'a\' => 1]); $this->x->save($y); } }';

    expect(lifecycleSaveLines($controller))->toHaveCount(1)
        ->and(lifecycleSaveLines($builder))->toBe([])
        ->and(lifecycleIsPersistenceAdapter('webhooks/src/Http/Controllers/EndpointController.php'))->toBeFalse()
        ->and(lifecycleIsPersistenceAdapter('core/src/Messages/Internal/Persistence/EloquentMessageRepository.php'))->toBeTrue();
});
