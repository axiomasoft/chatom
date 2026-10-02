<?php

declare(strict_types=1);

use Chatom\Documents\Enums\NodeStorage;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\PollServiceProvider;

it('registers the poll node through the plugin graph next to the built-ins', function (): void {
    $registry = app(NodeRegistry::class);

    expect($registry->has('chatom.poll'))->toBeTrue()
        ->and($registry->get('chatom.poll')->storage)->toBe(NodeStorage::ChildState)
        ->and($registry->get('chatom.poll')->isInteractive())->toBeTrue()
        ->and($registry->hasPayload($registry->get('chatom.poll')))->toBeTrue()
        ->and(PollServiceProvider::definition()['payload'])->toBe(PollData::class);

    // The two in-core render-only nodes still resolve.
    expect($registry->has('chatom.image'))->toBeTrue()
        ->and($registry->has('chatom.link-card'))->toBeTrue()
        ->and($registry->get('chatom.image')->isInteractive())->toBeFalse()
        ->and($registry->get('chatom.link-card')->isInteractive())->toBeFalse();
});
