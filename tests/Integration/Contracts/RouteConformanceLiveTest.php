<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\OpenApiResponse;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

// An upload refuses to run inside a transaction, so this one test needs real migrations instead of RefreshDatabase.
uses(DatabaseMigrations::class);

require_once dirname(__DIR__, 2).'/Support/ConformanceSetUp.php';

beforeEach(function (): void {
    conformanceSetUp();
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

it('validates successful live responses for every operation and finalizes coverage', function (): void {
    $owner = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $friend = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $headers = ['X-Chatom-Actor' => $owner];
    $request = function (string $id, array $parameters = [], array $body = [], ?string $actor = null) use ($headers): TestResponse {
        $route = Route::getRoutes()->getByName($id);
        $response = $this->json($route->methods()[0], route($id, $parameters), $body, $actor === null ? $headers : ['X-Chatom-Actor' => $actor]);
        $response->assertSuccessful();
        OpenApiResponse::assert($response, $id);

        return $response;
    };

    $channel = $request('chatom.channels.store', body: ['type' => 'messaging', 'name' => 'conformance'])->json('data');
    $channelId = $channel['id'];
    $channelParameters = ['channel' => $channelId];
    $request('chatom.channels.index');
    $request('chatom.channels.show', $channelParameters);
    $channel = $request('chatom.channels.update', $channelParameters, ['name' => 'updated', 'revision' => $channel['revision']])->json('data');
    $request('chatom.channels.members.store', $channelParameters, ['user_id' => $friend]);
    $sent = $request('chatom.messages.store', $channelParameters, ['content' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hello '], ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => (string) $friend]]]]]]])->json('data');
    $messageParameters = ['message' => $sent['id']];
    $request('chatom.messages.show', $messageParameters);
    $request('chatom.messages.index', $channelParameters);
    $request('chatom.channels.recovery', $channelParameters);
    $request('chatom.mentions.index', actor: $friend);
    $sent = $request('chatom.messages.update', $messageParameters, ['body' => 'hello edited', 'revision' => $sent['revision']])->json('data');
    $request('chatom.reactions.store', $messageParameters, ['emoji' => '👍']);
    $request('chatom.reactions.destroy', $messageParameters, ['emoji' => '👍']);
    $request('chatom.pins.store', $messageParameters);
    $request('chatom.channels.pins', $channelParameters);
    $request('chatom.pins.destroy', $messageParameters);
    $request('chatom.reads.store', $channelParameters, ['up_to' => $sent['id']]);
    $request('chatom.reads.unread', $channelParameters);
    $request('chatom.presence.heartbeat');
    $request('chatom.typing.start', $channelParameters);
    $request('chatom.typing.stop', $channelParameters);
    $request('chatom.presence.online', $channelParameters);
    $request('chatom.channels.search', [...$channelParameters, 'q' => 'hello']);
    Storage::fake('local');
    $upload = $this->post(route('chatom.channels.attachments', $channelParameters), ['file' => UploadedFile::fake()->create('contract.txt', 1, 'text/plain')], [...$headers, 'Accept' => 'application/json'])->assertCreated();
    OpenApiResponse::assert($upload, 'chatom.channels.attachments');

    CounterExtensionFixture::install();
    $counter = $request('chatom.messages.store', $channelParameters, ['content' => ['type' => 'doc', 'content' => [[
        'type' => 'extension', 'attrs' => ['ext' => CounterExtensionFixture::SLUG, 'instanceId' => 'counter', 'version' => 1, 'fallbackText' => '[counter]', 'data' => ['label' => 'Votes', 'count' => 0]],
    ]]]])->json('data');
    $request('chatom.nodes.actions', ['message' => $counter['id'], 'instance' => 'counter'], ['action_id' => 'increment', 'idempotency_key' => 'conformance']);
    $request('chatom.nodes.actions.replay', ['message' => $counter['id'], 'instance' => 'counter'], ['action_id' => 'increment', 'idempotency_key' => 'conformance']);

    ForumCategory::query()->create(['slug' => 'contracts', 'title' => 'Contracts', 'position' => 0, 'config' => []]);
    ForumTag::query()->create(['slug' => 'contracts', 'title' => 'Contracts', 'type' => 'facet', 'is_restricted' => false]);
    $topic = $request('chatom.forum.topics.store', body: ['title' => 'Contract topic', 'body' => 'hello forum', 'category' => 'contracts', 'tags' => ['contracts']])->json('data');
    $topicParameters = ['slug' => $topic['slug']];
    $postParameters = ['id' => $topic['first_message_id']];
    $request('chatom.forum.topics.index');
    $request('chatom.forum.topics.show', $topicParameters);
    $request('chatom.forum.categories.index');
    $request('chatom.forum.tags.index');
    $request('chatom.forum.search', ['q' => 'hello']);
    $request('chatom.forum.messages.vote', $postParameters, ['value' => 1]);
    $request('chatom.forum.topics.accept', $topicParameters, ['message_id' => $topic['first_message_id']]);
    $flag = $request('chatom.forum.messages.flag', $postParameters, ['reason' => 'contract report'])->json('data');
    $request('chatom.forum.topics.flags', $topicParameters);
    $request('chatom.forum.flags.resolve', ['id' => $flag['id']]);
    $revision = (int) ForumMessage::query()->findOrFail($topic['first_message_id'])->revision;
    $hidden = $request('chatom.forum.messages.hide', $postParameters, ['revision' => $revision, 'reason_code' => 'contract']);
    $request('chatom.forum.messages.restore', $postParameters, ['revision' => $hidden->json('data.revision')]);
    $request('chatom.forum.topics.read', $topicParameters, ['post_number' => 1]);
    $target = ['target_type' => 'topic', 'target_id' => $topic['channel_id']];
    $request('chatom.forum.subscriptions.store', body: [...$target, 'level' => 'watching']);
    $request('chatom.forum.subscriptions.index');
    $request('chatom.forum.subscriptions.update', body: [...$target, 'level' => 'tracking']);
    $request('chatom.forum.subscriptions.destroy', body: $target);

    $request('chatom.messages.destroy', $messageParameters, ['revision' => $sent['revision']]);
    $request('chatom.channels.members.destroy', [...$channelParameters, 'member' => $friend]);
    $channel = $request('chatom.channels.archive', $channelParameters, ['revision' => $channel['revision']])->json('data');
    $channel = $request('chatom.channels.unarchive', $channelParameters, ['revision' => $channel['revision']])->json('data');
    $request('chatom.channels.destroy', $channelParameters, ['revision' => $channel['revision']]);
    OpenApiResponse::assertCoverage();
    expect(fn () => OpenApiResponse::assertCoverage(['chatom.missing']))->toThrow(RuntimeException::class, 'chatom.missing');
});
