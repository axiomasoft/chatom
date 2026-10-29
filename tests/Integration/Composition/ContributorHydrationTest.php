<?php

declare(strict_types=1);

use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Tests\Fixtures\Composition\CountingContributor;
use Chatom\Tests\Fixtures\Composition\ReservedKeyContributorPlugin;
use Chatom\Tests\Fixtures\Composition\WithCountingContributor;
use Chatom\Tests\Fixtures\Files\MessageRows;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * A message contributor adds its fields to the views of a page through hydrate(Space, list<Message>): one call per
 * space and page, never a relation on a core model and never a core field name.
 */
uses(RefreshDatabase::class, WithCountingContributor::class);

beforeEach(function (): void {
    CountingContributor::$calls = [];
    CountingContributor::$fields = ['badge' => 'gold'];
});

it('rejects a contributor key that is a core field name when the plugin graph compiles', function (): void {
    expect(fn () => (new PluginGraphCompiler)->compile([ReservedKeyContributorPlugin::class], [], 'fixture'))
        ->toThrow(function (InvalidPluginGraphException $exception): void {
            expect($exception->problems())->toHaveCount(2)
                ->and($exception->problems()[0])->toContain('PLUGIN_DUPLICATE_CONTRIBUTION message contributor key body (core, acme.reserved-key)')
                ->and($exception->problems()[1])->toContain('PLUGIN_DUPLICATE_CONTRIBUTION message output field body (core, acme.reserved-key)');
        });
});

it('hydrates a page of messages with one call per space and puts the fields in each view', function (): void {
    $first = MessageRows::message();
    $second = MessageRows::message('dddddddd-dddd-7ddd-dddd-dddddddddddd');
    $third = MessageRows::message('eeeeeeee-eeee-7eee-eeee-eeeeeeeeeeee');

    $views = app(MessageViewMapper::class)->mapMany([$first, $second, $third], app(SpaceDefinitions::class)->default());

    expect(CountingContributor::$calls)->toHaveCount(1)
        ->and(CountingContributor::$calls[0][0])->toBe('default')
        ->and(CountingContributor::$calls[0][1])->toBe([(string) $first->getKey(), (string) $second->getKey(), (string) $third->getKey()])
        ->and($views[$first->getKey()]->contributions)->toBe(['badge' => 'gold'])
        ->and($views[$third->getKey()]->contributions)->toBe(['badge' => 'gold']);
});

it('hydrates a single message through the same contract, once', function (): void {
    $message = MessageRows::message();

    $view = app(MessageViewMapper::class)->map($message, app(SpaceDefinitions::class)->default());

    expect(CountingContributor::$calls)->toHaveCount(1)
        ->and(CountingContributor::$calls[0][1])->toBe([(string) $message->getKey()])
        ->and($view->contributions)->toBe(['badge' => 'gold']);
});

it('does not call hydrate when the page is empty or contributions are not loaded', function (): void {
    $message = MessageRows::message();

    app(MessageViewMapper::class)->mapMany([], app(SpaceDefinitions::class)->default());
    $view = app(MessageViewMapper::class)->mapMany([$message], app(SpaceDefinitions::class)->default(), loadContributions: false);

    expect(CountingContributor::$calls)->toBe([])
        ->and($view[$message->getKey()]->contributions)->toBe([]);
});

it('does not hydrate a message whose content a replay frame withheld', function (): void {
    $shown = MessageRows::message();
    $withheld = MessageRows::message('dddddddd-dddd-7ddd-dddd-dddddddddddd');
    $withheld->setRelation(MessageViewMapper::WITHHELD_RELATION, new Collection);

    $views = app(MessageViewMapper::class)->mapMany([$shown, $withheld], app(SpaceDefinitions::class)->default());

    expect(CountingContributor::$calls[0][1])->toBe([(string) $shown->getKey()])
        ->and($views[$withheld->getKey()]->contributions)->toBe([]);
});

it('refuses a hydrated field that is named like a core field', function (): void {
    CountingContributor::$fields = ['body' => 'overwritten'];
    $message = MessageRows::message();

    expect(fn () => app(MessageViewMapper::class)->mapMany([$message], app(SpaceDefinitions::class)->default()))
        ->toThrow(LogicException::class, 'reserved core field body');
});

it('refuses a hydrated field named like the thread root of the wire', function (): void {
    CountingContributor::$fields = ['thread_root_id' => 'overwritten'];
    $message = MessageRows::message();

    expect(fn () => app(MessageViewMapper::class)->mapMany([$message], app(SpaceDefinitions::class)->default()))
        ->toThrow(LogicException::class, 'reserved core field thread_root_id');
});
