<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Http\Internal\Contract\Problem;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Chatom\Testkit\OpenApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(DatabaseMigrations::class);

function conformanceDocument(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/docs/reference/contracts/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
}

function assertRouteConformance(array $document): void
{
    $prefix = trim(app(RouteSettings::class)->prefix, '/');
    $actual = [];
    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->getName() ?? '', 'chatom.')) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $actual[$method.' /'.ltrim(substr($route->uri(), strlen($prefix)), '/')] = $route->getName();
        }
    }
    $declared = [];
    foreach ($document['paths'] as $uri => $methods) {
        foreach ($methods as $method => $operation) {
            if (isset($operation['operationId'])) {
                $declared[strtoupper($method).' '.$uri] = $operation['operationId'];
            }
        }
    }
    ksort($actual);
    ksort($declared);

    if ($actual !== $declared) {
        throw new RuntimeException('Route/operation mismatch: '.json_encode([
            'missing' => array_diff_assoc($actual, $declared),
            'extra' => array_diff_assoc($declared, $actual),
        ], JSON_THROW_ON_ERROR));
    }
    expect(count(array_unique($declared)))->toBe(count($actual));
}

beforeEach(function (): void {
    OpenApiResponse::useDocument(dirname(__DIR__, 3).'/docs/reference/contracts/openapi.json');
    $provider = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return is_string($id) && $id !== '' ? new TestActor($id) : null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return new TestActor((string) $id);
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$provider::class]);
    app()->instance($provider::class, $provider);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

afterEach(function (): void {
    CounterExtensionFixture::uninstall();
});

it('matches every first-party route to exactly one method, path and operationId', function (): void {
    assertRouteConformance(conformanceDocument());
});

it('detects a missing operation and names its route', function (): void {
    $document = conformanceDocument();
    unset($document['paths']['/channels']['get']);
    expect(fn () => assertRouteConformance($document))->toThrow(RuntimeException::class, 'chatom.channels.index');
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
    $sent = $request('chatom.messages.store', $channelParameters, ['content' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hello '], ['type' => 'mention', 'attrs' => ['userId' => (string) $friend]]]]]]])->json('data');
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
    $request('chatom.reads.store', $channelParameters, ['up_to_message_id' => $sent['id']]);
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

it('renders Laravel failures as safe RFC 9457 responses and preserves headers', function (Closure $failure, int $status, string $code): void {
    Route::get('/contract-failure', static function () use ($failure): never {
        throw $failure();
    })->name('chatom.contract-failure');
    $response = $this->getJson('/contract-failure')->assertStatus($status)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['type' => 'urn:chatom:problem:'.$code, 'status' => $status, 'code' => $code, 'instance' => '/contract-failure']);
    OpenApiResponse::assert($response, 'chatom.channels.show');

    if ($status === 500) {
        $response->assertJsonPath('detail', 'An internal error occurred.');
        expect($response->getContent())->not->toContain('SECRET');
    }

    expect($response->getContent())->not->toContain('SECRET');

    if (in_array($status, [429, 503], true)) {
        $response->assertHeader('Retry-After', '17');
    }
    expect(fn () => OpenApiResponse::assertCoverage(['chatom.channels.show']))->toThrow(RuntimeException::class, 'chatom.channels.show');
})->with([
    'authentication' => [static fn () => new AuthenticationException('SECRET'), 401, 'unauthenticated'],
    'generic HTTP authorization' => [static fn () => new HttpException(403, 'SECRET'), 403, 'unauthorized'],
    'authorization' => [static fn () => new AuthorizationException('SECRET'), 403, 'unauthorized'],
    'missing model' => [static fn () => new ModelNotFoundException('SECRET'), 404, 'not_found'],
    'validation' => [static fn () => ValidationException::withMessages(['items.0.a~/b' => 'Invalid field.']), 422, 'validation_failed'],
    'throttle' => [static fn () => new ThrottleRequestsException('SECRET', null, ['Retry-After' => '17']), 429, 'rate_limit_exceeded'],
    'oversized request' => [static fn () => new PostTooLargeException('SECRET'), 413, 'request_too_large'],
    'maintenance' => [static fn () => new HttpException(503, 'SECRET', null, ['Retry-After' => '17']), 503, 'service_unavailable'],
    'internal' => [static fn () => new RuntimeException('SECRET'), 500, 'internal_error'],
]);

it('normalizes the pre-routing 405 and keeps foreign routes outside the contract', function (): void {
    $response = $this->putJson(route('chatom.channels.index'))->assertStatus(405)
        ->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'method_not_allowed');
    OpenApiResponse::assert($response, 'chatom.channels.index');
    Route::get('/foreign-failure', static fn () => abort(404))->name('host.failure');
    $this->getJson('/foreign-failure')->assertNotFound()->assertHeader('Content-Type', 'application/json')->assertJsonMissingPath('code');
});

it('rejects the wrong error media type and escapes nested validation pointers', function (): void {
    $response = TestResponse::fromBaseResponse(Problem::json('not_found', 404, 'Not found.'));
    $response->headers->set('Content-Type', 'application/json');
    expect(fn () => OpenApiResponse::assert($response, 'chatom.channels.show'))->toThrow(RuntimeException::class, 'content type application/json');
    expect(Problem::errors(['items.0.a~/b' => ['Invalid.', 'Second.']]))->toBe([
        ['pointer' => '#/items/0/a~0~1b', 'detail' => 'Invalid.'],
        ['pointer' => '#/items/0/a~0~1b', 'detail' => 'Second.'],
    ]);
});

it('preserves unclassified HTTP failure statuses without leaking messages', function (int $status, string $code): void {
    Route::get('/unclassified-failure', static function () use ($status): never {
        throw new HttpException($status, 'SECRET');
    })->name('chatom.unclassified-failure');
    $response = $this->getJson('/unclassified-failure')->assertStatus($status)->assertJsonPath('status', $status)->assertJsonPath('code', $code);
    expect($response->getContent())->not->toContain('SECRET');
})->with([[419, 'request_failed'], [502, 'internal_error']]);

it('normalizes oversized requests before route binding', function (): void {
    $request = Request::create(route('chatom.channels.attachments', ['channel' => 'missing']), 'POST');
    expect($request->route())->toBeNull();
    $response = app(ExceptionHandler::class)->render($request, new PostTooLargeException('SECRET'));
    TestResponse::fromBaseResponse($response)->assertStatus(413)->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'request_too_large');
});
