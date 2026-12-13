<?php

declare(strict_types=1);

use Chatom\Tests\Golden\Support\GoldenFiles;
use Chatom\Tests\Golden\Support\GoldenWorld;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

afterEach(function (): void {
    app('url')->forceRootUrl(null);
    Carbon::setTestNow();
    Str::createUuidsNormally();
});

it('every route has golden coverage', function (): void {
    $manifest = GoldenFiles::manifest();
    $names = [];
    foreach (app('router')->getRoutes() as $route) {
        if (str_starts_with((string) $route->getName(), 'chatom.')) {
            $name = $route->getName();
            $names[] = $name;
            foreach ($manifest['rest']['cases'] as $case) {
                if ($case['route'] === $name) {
                    expect($case['method'])->toBe($route->methods()[0], $name.' HTTP method');
                }
            }
            $cases = array_column(array_filter($manifest['rest']['cases'], fn (array $case): bool => $case['route'] === $name), 'case');

            if (isset($manifest['rest']['exempt'][$name])) {
                expect($manifest['rest']['exempt'][$name])->toBeString()->not->toBeEmpty();

                continue;
            }
            expect($cases)->toContain('success');

            if (! in_array('GET', $route->methods(), true)) {
                expect($cases)->toContain('error');
            }
            foreach ($cases as $case) {
                expect(is_file(GoldenFiles::directory().'/rest/'.$name.'.'.$case.'.json'))->toBeTrue($name.'.'.$case);
            }
        }
    }
    expect($names)->toHaveCount(49);
    expect(array_values(array_unique(array_column($manifest['rest']['cases'], 'route'))))->toEqualCanonicalizing($names);
});

dataset('rest golden cases', function (): array {
    $cases = [];
    foreach (GoldenFiles::manifest()['rest']['cases'] as $case) {
        if ($case['route'] === 'chatom.channels.attachments' && $case['case'] === 'success') {
            continue; // The committed upload case is in AttachmentGoldenTest.
        }
        $cases[$case['route'].'.'.$case['case']] = [$case];
    }

    return $cases;
});

it('preserves the REST contract', function (array $case): void {
    $world = new GoldenWorld($this);
    $name = $case['route'];
    $parameters = ['channel' => $world->channel, 'message' => $world->messages[0], 'member' => fakeId('bob'), 'instance' => 'poll-1', 'slug' => $world->topic, 'id' => $world->posts[1]];
    $body = [];
    switch ($name) {
        case 'chatom.channels.store': $body = ['type' => 'messaging', 'name' => 'created'];

            break;
        case 'chatom.channels.update': $body = ['name' => 'renamed', 'revision' => $world->channelRevision()];

            break;
        case 'chatom.channels.destroy':
        case 'chatom.channels.archive': $body = ['revision' => $world->channelRevision()];

            break;
        case 'chatom.channels.unarchive':
            $world->request('chatom.channels.archive', ['channel' => $world->channel], ['revision' => $world->channelRevision()])->assertSuccessful();
            $body = ['revision' => $world->channelRevision()];

            break;
        case 'chatom.channels.members.store': $body = ['user_id' => fakeId('carol'), 'role' => 'member'];

            break;
        case 'chatom.messages.store': $body = ['body' => 'Golden send'];

            break;
        case 'chatom.messages.update': $body = ['body' => 'Golden edit', 'revision' => $world->messageRevision($world->messages[0])];

            break;
        case 'chatom.messages.destroy': $body = ['revision' => $world->messageRevision($world->messages[0])];

            break;
        case 'chatom.reactions.store':
        case 'chatom.reactions.destroy': $body = ['emoji' => '👍'];

            break;
        case 'chatom.nodes.actions': $parameters['message'] = $world->poll;
            $body = ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'golden-vote'];

            break;
        case 'chatom.nodes.actions.replay': $parameters['message'] = $world->poll;
            $body = ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'golden-vote'];
            $world->request('chatom.nodes.actions', $parameters, $body)->assertSuccessful();

            break;
        case 'chatom.pins.destroy': $parameters['message'] = $world->messages[1];

            break;
        case 'chatom.reads.store': $body = ['up_to' => $world->messages[2]];

            break;
        case 'chatom.channels.search':
        case 'chatom.forum.search': $body = ['q' => 'Hello'];

            break;
        case 'chatom.forum.topics.store': $body = ['title' => 'Another topic', 'body' => 'Another post'];

            break;
        case 'chatom.forum.topics.accept': $body = ['message_id' => $world->posts[1]];

            break;
        case 'chatom.forum.messages.vote': $body = ['value' => 1];

            break;
        case 'chatom.forum.messages.flag': $body = ['reason' => 'spam'];

            break;
        case 'chatom.forum.messages.hide': $body = ['revision' => $world->messageRevision($world->posts[1])];

            break;
        case 'chatom.forum.messages.restore':
            $world->request('chatom.forum.messages.hide', ['id' => $world->posts[1]], ['revision' => $world->messageRevision($world->posts[1])])->assertSuccessful();
            $body = ['revision' => $world->messageRevision($world->posts[1])];

            break;
        case 'chatom.forum.flags.resolve':
            $parameters['id'] = $world->request('chatom.forum.messages.flag', ['id' => $world->posts[1]], ['reason' => 'spam'])->assertCreated()->json('data.id');

            break;
        case 'chatom.forum.topics.read': $body = ['post_number' => 2];

            break;
        case 'chatom.forum.subscriptions.store':
        case 'chatom.forum.subscriptions.update': $body = ['target_type' => 'topic', 'target_id' => $world->topicChannel, 'level' => 'watching'];

            break;
        case 'chatom.forum.subscriptions.destroy': $body = ['target_type' => 'topic', 'target_id' => $world->topicChannel];

            break;
    }
    // Only pass parameters present in the URI; extra parameters become query strings.
    $route = app('router')->getRoutes()->getByName($name);
    $parameters = array_intersect_key($parameters, array_flip($route->parameterNames()));
    $actor = $case['case'] === 'error' ? 'carol' : 'alice';

    if ($name === 'chatom.channels.store' || $name === 'chatom.forum.topics.store' || str_contains($name, 'subscriptions.')) {
        if ($case['case'] === 'error') {
            $body = ['invalid' => true];
        }
    }

    if ($name === 'chatom.presence.heartbeat' && $case['case'] === 'error') {
        $actor = null;
    }

    $response = $world->request($name, $parameters, $body, $actor);

    if ($case['case'] === 'success') {
        $response->assertSuccessful();
    } else {
        expect($response->status())->toBeIn([401, 403, 404, 422]);
    }
    GoldenFiles::assert('rest/'.$name.'.'.$case['case'].'.json', [
        'request' => ['method' => $route->methods()[0], 'uri_template' => $route->uri(), 'body' => $body],
        'status' => $response->status(), 'headers' => ['content-type' => $response->headers->get('content-type')],
        'body' => $response->getContent() === '' ? null : $response->json(),
    ]);
})->with('rest golden cases');
