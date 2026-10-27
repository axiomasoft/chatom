<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Tests\TestCase;

uses(TestCase::class);

pest()->group('database-free');

/**
 * Work that must not be lost is done in the transaction of the operation or by an outbox consumer, so a first-party stage
 * in the AfterCommit phase is a deliberate exception. Every one is listed in after-commit-allowlist.php with the reason
 * it runs after commit and the way the state is restored when it fails; a stage outside the list fails, and so does a
 * row whose stage no longer exists. First-party stages are the ones whose handler lives in a package of this repository:
 * `packages/<name>/src` (core, later every extracted package) and `packages/core/modules/<name>/src`. Stages of
 * `examples/` and of the tests are not.
 */
const AFTER_COMMIT_FIRST_PARTY_SOURCE = '#^packages/(?:core/modules/[^/]+|[^/]+)/src/#';

/** Whether a source file (path relative to the repository root) belongs to a first-party package. */
function isFirstPartySource(string $relativePath): bool
{
    return preg_match(AFTER_COMMIT_FIRST_PARTY_SOURCE, $relativePath) === 1;
}

/**
 * The first-party stages of the compiled pipelines that run after commit.
 *
 * @return array<string, array{handler: string, operations: list<string>}> stage id => handler and the operations it runs in
 */
function firstPartyAfterCommitStages(RuntimeDefinitions $definitions): array
{
    $root = dirname(__DIR__, 2);
    $stages = [];

    foreach ($definitions->pipelines->pipelines as $pipeline) {
        foreach ($pipeline->phase(Phase::AfterCommit) as $stage) {
            $file = (new ReflectionClass($stage->handler))->getFileName();

            if ($file === false || ! str_starts_with((string) realpath($file), $root.'/') || ! isFirstPartySource(substr((string) realpath($file), strlen($root) + 1))) {
                continue;
            }

            $stages[$stage->id]['handler'] = $stage->handler;
            $stages[$stage->id]['operations'][] = $pipeline->operation;
        }
    }

    ksort($stages);

    return $stages;
}

/**
 * @param  array<string, array{handler: string, operations: list<string>}>  $stages
 * @param  array<string, array{reason?: mixed, recovery?: mixed}>  $allowlist
 * @return list<string>
 */
function afterCommitViolations(array $stages, array $allowlist): array
{
    $violations = [];

    foreach ($stages as $id => $stage) {
        if (! isset($allowlist[$id])) {
            $violations[] = "{$id} ({$stage['handler']}, ".implode(', ', $stage['operations']).') runs after commit and has no row in after-commit-allowlist.php';
        }
    }

    foreach ($allowlist as $id => $row) {
        foreach (['reason', 'recovery'] as $field) {
            if (! is_string($row[$field] ?? null) || trim($row[$field]) === '') {
                $violations[] = "allowlist row {$id} has no {$field}";
            }
        }

        if (! isset($stages[$id])) {
            $violations[] = "allowlist row {$id} is stale: no first-party stage with this id runs after commit";
        }
    }

    sort($violations);

    return $violations;
}

it('lists every first-party after-commit stage in the allowlist with a reason and a recovery', function (): void {
    $allowlist = require __DIR__.'/after-commit-allowlist.php';
    $stages = firstPartyAfterCommitStages(app(RuntimeDefinitions::class));

    expect($stages)->not->toBeEmpty()
        ->and(afterCommitViolations($stages, $allowlist))->toBe([]);
});

it('finds the stages of core, broadcasting and the forum module among the first-party ones', function (): void {
    $stages = firstPartyAfterCommitStages(app(RuntimeDefinitions::class));

    expect(array_keys($stages))->toContain('core.dispatch-events', 'core.notify-offline', 'agents.trigger', 'broadcasting.publish-message-created', 'forum.rescore-deleted')
        // Local search and rerank markers must share the domain transaction.
        ->and(array_keys($stages))->not->toContain('forum.record-audit', 'forum.project-search', 'forum.mark-rerank', 'forum.mark-rerank-deleted');
    foreach (app(RuntimeDefinitions::class)->pipelines->pipelines as $pipeline) {
        if (in_array($pipeline->operation, ['message.send', 'message.edit', 'message.delete'], true)) {
            $project = array_filter($pipeline->phase(Phase::Project), static fn ($stage): bool => $stage->id === 'forum.project-search');
            expect($project)->toHaveCount(1);
        }

        if (in_array($pipeline->operation, ['forum.accept-answer', 'forum.hide-post', 'forum.restore-post'], true)) {
            $audit = array_values(array_filter($pipeline->phase(Phase::Record), static fn ($stage): bool => $stage->id === 'forum.record-audit'));
            expect($audit)->toHaveCount(1)->and($audit[0]->effects)->toBe(Effects::Db);
        }
    }
});

it('reports a stage outside the allowlist, a row without reason or recovery and a stale row', function (): void {
    $stages = [
        'acme.notify' => ['handler' => 'Chatom\\Acme\\Notify', 'operations' => ['message.send', 'message.edit']],
        'acme.listed' => ['handler' => 'Chatom\\Acme\\Listed', 'operations' => ['message.send']],
        'acme.no-reason' => ['handler' => 'Chatom\\Acme\\NoReason', 'operations' => ['message.send']],
        'acme.no-recovery' => ['handler' => 'Chatom\\Acme\\NoRecovery', 'operations' => ['message.send']],
    ];
    $allowlist = [
        'acme.listed' => ['reason' => 'a network call', 'recovery' => 'a client reads again'],
        'acme.no-reason' => ['reason' => '  ', 'recovery' => 'a client reads again'],
        'acme.no-recovery' => ['reason' => 'a network call'],
        'acme.gone' => ['reason' => 'a network call', 'recovery' => 'a client reads again'],
    ];

    expect(afterCommitViolations($stages, $allowlist))->toBe([
        'acme.notify (Chatom\\Acme\\Notify, message.send, message.edit) runs after commit and has no row in after-commit-allowlist.php',
        'allowlist row acme.gone is stale: no first-party stage with this id runs after commit',
        'allowlist row acme.no-reason has no reason',
        'allowlist row acme.no-recovery has no recovery',
    ]);
});

it('counts the sources of the packages as first-party and the examples, tests and vendor trees as not', function (): void {
    expect(isFirstPartySource('packages/core/src/Agents/Internal/Pipeline/TriggerAgents.php'))->toBeTrue()
        ->and(isFirstPartySource('packages/forum/src/ForumPlugin.php'))->toBeTrue()
        ->and(isFirstPartySource('packages/billing/src/BillingPlugin.php'))->toBeTrue()
        ->and(isFirstPartySource('examples/acme-badge/src/AcmeBadgePlugin.php'))->toBeFalse()
        ->and(isFirstPartySource('packages/core/tests/Support/Stages/Capture.php'))->toBeFalse()
        ->and(isFirstPartySource('tests/Fixtures/Plugins/SeatOps/SeatOpsPlugin.php'))->toBeFalse()
        ->and(isFirstPartySource('vendor/laravel/framework/src/Illuminate/Support/Str.php'))->toBeFalse();
});
