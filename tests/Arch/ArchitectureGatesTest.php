<?php

declare(strict_types=1);

use Chatom\Events\Reactions\ReactionAdded;
use Chatom\Http\Controllers\ReactionController;
use Chatom\Http\Requests\AddReactionRequest;
use Chatom\Http\Resources\ReactionResource;
use Chatom\Models\Reactions\Reaction;
use Chatom\Reactions\EloquentReactionRepository;
use Chatom\Reactions\Http\ReactionController as ReactionsController;
use Chatom\Reactions\Reaction as ReactionsReaction;
use Chatom\Reactions\ReactionAdded as ReactionsReactionAdded;
use Chatom\Reactions\ReactionService as ReactionsReactionService;
use Chatom\Repositories\Reactions\EloquentReactionRepository as LegacyEloquentReactionRepository;
use Chatom\Services\Reactions\ReactionService;
use Chatom\Tests\Arch\Support\ArchitectureGateScanner;

function p09ArchitectureRepo(): string
{
    return dirname(__DIR__, 2);
}

function p09ArchitectureCoreSrc(): string
{
    return p09ArchitectureRepo().'/packages/core/src';
}

function p09ArchitectureFixtures(): string
{
    return __DIR__.'/fixtures/gates';
}

test('L2: engine composer.json does not require a companion', function (): void {
    /** @var array{require?: array<string, string>} $json */
    $json = json_decode((string) file_get_contents(p09ArchitectureRepo().'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $require = array_keys($json['require'] ?? []);
    $companions = array_filter(
        $require,
        static fn (string $name): bool => str_starts_with($name, 'axiomasoft/chatom-')
            || str_starts_with($name, 'chatom/'),
    );

    expect($companions)->toBe([]);
});

test('companions require the engine and only forum and voice may require attachments', function (): void {
    $repo = p09ArchitectureRepo();
    $edges = [
        'forum' => ['axiomasoft/chatom', 'axiomasoft/chatom-attachments'],
        'poll' => ['axiomasoft/chatom'],
        'voice' => ['axiomasoft/chatom', 'axiomasoft/chatom-attachments'],
        'webhooks' => ['axiomasoft/chatom'],
        'broadcasting' => ['axiomasoft/chatom'],
        'attachments' => ['axiomasoft/chatom'],
        'presence' => ['axiomasoft/chatom'],
        'search' => ['axiomasoft/chatom'],
    ];

    foreach ($edges as $package => $allowed) {
        $path = $repo.'/packages/'.$package.'/composer.json';

        if (! is_file($path)) {
            continue;
        }

        /** @var array{require?: array<string, string>} $json */
        $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $internal = array_values(array_filter(
            array_keys($json['require'] ?? []),
            static fn (string $name): bool => str_starts_with($name, 'axiomasoft/chatom')
                || str_starts_with($name, 'chatom/'),
        ));
        sort($internal);
        $expected = $allowed;
        sort($expected);

        expect($internal)->toBe($expected, $package.' composer require drifted');
    }
});

test('L1 mutation: injected core→companion import is detected, then the live tree stays clean', function (): void {
    expect(ArchitectureGateScanner::companionImports(p09ArchitectureFixtures().'/core-companion'))->not->toBe([])
        ->and(ArchitectureGateScanner::companionImports(p09ArchitectureCoreSrc()))->toBe([]);
});

test('L3: companions do not import internal core prefixes', function (): void {
    $repo = p09ArchitectureRepo();
    $coreSrc = p09ArchitectureCoreSrc();
    $hits = [];

    foreach (['forum', 'poll', 'voice', 'webhooks', 'broadcasting', 'attachments', 'presence', 'search', 'push'] as $package) {
        $hits = array_merge($hits, ArchitectureGateScanner::internalCoreImports($repo.'/packages/'.$package.'/src', $coreSrc));
    }

    expect($hits)->toBe([]);
});

test('L3 mutation: injected internal-core import is detected, then companions stay clean', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();

    expect(ArchitectureGateScanner::internalCoreImports(p09ArchitectureFixtures().'/internal-core', $coreSrc))->not->toBe([])
        ->and(ArchitectureGateScanner::internalCoreImports(p09ArchitectureRepo().'/packages/forum/src', $coreSrc))->toBe([]);
});

test('L4: core does not write companion-owned tables', function (): void {
    $foreign = array_merge(
        ArchitectureGateScanner::OWNED_TABLES['forum'],
        ArchitectureGateScanner::OWNED_TABLES['poll'],
        ArchitectureGateScanner::OWNED_TABLES['attachments'],
        ArchitectureGateScanner::OWNED_TABLES['webhooks'],
    );

    expect(ArchitectureGateScanner::foreignTableWrites(p09ArchitectureCoreSrc(), $foreign))->toBe([]);
});

test('L4 mutation: injected foreign-table write is detected, then core stays clean', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();

    expect(ArchitectureGateScanner::foreignTableWrites(p09ArchitectureFixtures().'/foreign-table', ['chatom_forum_topics']))->not->toBe([])
        ->and(ArchitectureGateScanner::foreignTableWrites($coreSrc, ['chatom_forum_topics']))->toBe([]);
});

test('resources do not query or persist', function (): void {
    expect(ArchitectureGateScanner::resourceIo(p09ArchitectureCoreSrc()))->toBe([]);
});

test('resource-query mutation is detected, then live resources stay clean', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();

    expect(ArchitectureGateScanner::resourceIo(p09ArchitectureFixtures().'/resource-query'))->not->toBe([])
        ->and(ArchitectureGateScanner::resourceIo($coreSrc))->toBe([]);
});

test('providers keep I/O out of register()', function (): void {
    $repo = p09ArchitectureRepo();
    $hits = ArchitectureGateScanner::invalidRegister($repo.'/packages/core/src');

    foreach (['forum', 'poll', 'voice', 'webhooks', 'broadcasting', 'attachments', 'presence', 'search', 'push'] as $package) {
        $hits = array_merge($hits, ArchitectureGateScanner::invalidRegister($repo.'/packages/'.$package.'/src'));
    }

    expect($hits)->toBe([]);
});

test('invalid-provider mutation is detected, then live providers stay clean', function (): void {
    expect(ArchitectureGateScanner::invalidRegister(p09ArchitectureFixtures().'/invalid-provider'))->not->toBe([])
        ->and(ArchitectureGateScanner::invalidRegister(p09ArchitectureRepo().'/packages/core/src'))->toBe([]);
});

test('D24 public reaction FQCNs stay loadable as real classes over the new implementation', function (): void {
    expect(class_exists(Reaction::class))->toBeTrue()
        ->and(is_subclass_of(Reaction::class, ReactionsReaction::class))->toBeTrue()
        ->and(class_exists(ReactionService::class))->toBeTrue()
        ->and(is_subclass_of(ReactionService::class, ReactionsReactionService::class))->toBeTrue()
        ->and(class_exists(ReactionAdded::class))->toBeTrue()
        ->and(is_subclass_of(ReactionAdded::class, ReactionsReactionAdded::class))->toBeTrue()
        ->and(class_exists(ReactionController::class))->toBeTrue()
        ->and(is_subclass_of(ReactionController::class, ReactionsController::class))->toBeTrue()
        ->and(class_exists(AddReactionRequest::class))->toBeTrue()
        ->and(class_exists(ReactionResource::class))->toBeTrue()
        ->and(class_exists(LegacyEloquentReactionRepository::class))->toBeTrue()
        ->and(is_subclass_of(LegacyEloquentReactionRepository::class, EloquentReactionRepository::class))->toBeTrue();
});

test('the pilot moved only Reactions; Memberships and Messages stay technical-first', function (): void {
    $coreSrc = p09ArchitectureCoreSrc();

    expect(is_dir($coreSrc.'/Reactions'))->toBeTrue()
        ->and(is_dir($coreSrc.'/Members'))->toBeFalse()
        ->and(is_dir($coreSrc.'/Messages'))->toBeFalse()
        ->and(class_exists('Chatom\\Models\\Members\\ChannelMember'))->toBeTrue()
        ->and(class_exists('Chatom\\Models\\Messages\\Message'))->toBeTrue();
});
