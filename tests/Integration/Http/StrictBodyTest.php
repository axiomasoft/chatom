<?php

declare(strict_types=1);

use Chatom\Tests\Golden\Support\GoldenWorld;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A write body carries only the fields its endpoint names (O2.7): a misspelled or unknown field is a 422 at its
 * pointer, also where the endpoint takes no body at all — presence heartbeat, typing and forum flag resolve.
 */
uses(DatabaseMigrations::class);

afterEach(function (): void {
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

it('rejects an unknown field in a presence heartbeat, a typing start or stop and a forum flag resolve', function (): void {
    $world = new GoldenWorld($this);
    $flag = $world->request('chatom.forum.messages.flag', ['id' => $world->posts[1]], ['reason' => 'spam'])->assertCreated()->json('data.id');

    $writes = [
        'presence heartbeat' => ['chatom.presence.heartbeat', []],
        'typing start' => ['chatom.typing.start', ['channel' => $world->channel]],
        'typing stop' => ['chatom.typing.stop', ['channel' => $world->channel]],
        'flag resolve' => ['chatom.forum.flags.resolve', ['id' => $flag]],
    ];

    foreach ($writes as $label => [$route, $parameters]) {
        $response = $world->request($route, $parameters, ['online' => true, 'typo_field' => 1]);

        expect($response->status())->toBe(422, $label)
            ->and(array_column($response->json('errors'), 'pointer'))->toEqualCanonicalizing(['#/online', '#/typo_field']);
    }
});

it('still accepts the same writes with an empty body or the space selector', function (): void {
    $world = new GoldenWorld($this);
    $flag = $world->request('chatom.forum.messages.flag', ['id' => $world->posts[1]], ['reason' => 'spam'])->assertCreated()->json('data.id');

    $world->request('chatom.presence.heartbeat')->assertSuccessful();
    $world->request('chatom.typing.start', ['channel' => $world->channel])->assertSuccessful();
    $world->request('chatom.typing.stop', ['channel' => $world->channel], ['space' => 'default'])->assertSuccessful();
    $world->request('chatom.forum.flags.resolve', ['id' => $flag], ['space' => 'forum'])->assertSuccessful();
});
