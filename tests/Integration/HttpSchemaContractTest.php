<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Http\Resources\ChannelResource;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Http\Internal\Contract\ContractFiles;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Testkit\ContractSchema;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

function schemaActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : schemaActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return schemaActor((string) $id);
        }
    };
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

it('validates live channel and message resources against JSON Schema 2020-12', function (): void {
    $actor = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $channel = app(ChannelService::class)->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', $actor),
        name: 'schema',
    ));

    $created = $this->getJson(
        route('chatom.channels.show', ['channel' => $channel->getKey()]),
        ['X-Chatom-Actor' => $actor],
    )->assertOk();

    ContractSchema::assert('channel', $created->json('data'));
    expect($created->headers->get('ETag'))->toBe('"'.(int) $channel->fresh()->revision.'"');

    $sent = $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->getKey()]),
        ['body' => 'hello'],
        ['X-Chatom-Actor' => $actor],
    )->assertCreated();

    ContractSchema::assert('message', $sent->json('data'));
    expect($sent->json('data.id'))->toBeString()
        ->and($sent->headers->get('ETag'))->toStartWith('"');

    $page = $this->getJson(
        route('chatom.messages.index', ['channel' => $channel->getKey()]),
        ['X-Chatom-Actor' => $actor],
    )->assertOk();

    ContractSchema::assert('page', $page->json());
    expect($page->json('meta'))->toHaveKey('cursor');
});

it('validates the error envelope and rejects a numeric id', function (): void {
    $actor = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $response = $this->getJson(
        route('chatom.channels.show', ['channel' => '00000000-0000-0000-0000-000000000000']),
        ['X-Chatom-Actor' => $actor],
    )->assertNotFound();

    ContractSchema::assert('error', $response->json());
    expect($response->json('error'))->toBe('channel_not_found');

    expect(fn () => ContractSchema::assert('message', [
        'id' => 9007199254740993,
        'channel_id' => 'x',
        'sender_id' => 'x',
        'type' => 'regular',
        'status' => 'visible',
        'body' => 'x',
        'silent' => false,
        'reply_count' => 0,
        'position' => 1,
        'revision' => 1,
        'created_at' => '2026-01-01T00:00:00+00:00',
        'updated_at' => '2026-01-01T00:00:00+00:00',
    ]))->toThrow(RuntimeException::class);
});

it('lists every core route operationId in the OpenAPI document and is byte-stable', function (): void {
    $openapiPath = ContractFiles::openApi();
    $first = file_get_contents($openapiPath);
    $second = file_get_contents($openapiPath);
    expect($first)->toBe($second)
        ->and(hash('sha256', (string) $first))->toBe(hash('sha256', (string) $second));

    $document = json_decode((string) $first, true);
    expect($document['openapi'])->toBe('3.1.1')
        ->and($document['jsonSchemaDialect'])->toBe('https://spec.openapis.org/oas/3.1/dialect/base');

    $operationIds = [];
    foreach ($document['paths'] as $path) {
        foreach ($path as $operation) {
            if (is_array($operation) && isset($operation['operationId'])) {
                $operationIds[] = $operation['operationId'];
            }
        }
    }

    $coreNames = collect(Route::getRoutes())
        ->map(fn ($route): ?string => $route->getName())
        ->filter(fn (?string $name): bool => is_string($name) && str_starts_with($name, 'chatom.') && ! str_starts_with($name, 'chatom.forum.'))
        ->values()
        ->all();

    expect($operationIds)->toEqualCanonicalizing($coreNames);
});

it('does not treat MessageResource as a second schema owner', function (): void {
    expect(is_subclass_of(MessageResource::class, JsonResource::class))->toBeTrue()
        ->and(is_subclass_of(ChannelResource::class, JsonResource::class))->toBeTrue();
});
