<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Channels\Data\CreateChannelData;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Internal\Services\ChannelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

function pageActor(string $id): Chatable
{
    return new class($id) implements Chatable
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
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : pageActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return pageActor((string) $id);
        }
    };
    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
    config()->set('chatom.drivers.broadcast', 'null');
});

it('rejects non-integer and out-of-range limits instead of coercing them', function (): void {
    $actor = '25f2b827-1f7f-fa7e-5a33-96421f54155f';
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actor,
        name: 'limits',
    ));
    $url = route('chatom.messages.index', ['channel' => $channel->getKey()]);
    $headers = ['X-Chatom-Actor' => $actor];

    foreach ([0, -1, 1.5, 101, '01', [10]] as $limit) {
        $this->getJson($url.'?'.http_build_query(['limit' => $limit]), $headers)
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');
    }

    $this->getJson($url.'?limit=1', $headers)->assertOk();
});

it('rejects malformed, oversized and cross-scope cursors', function (): void {
    $actor = 'a6048cbd-ca02-ecd4-9376-1171122c6735';
    $channel = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actor,
        name: 'cursors',
    ));
    $url = route('chatom.messages.index', ['channel' => $channel->getKey()]);
    $headers = ['X-Chatom-Actor' => $actor];

    $this->getJson($url.'?cursor=not-a-cursor', $headers)
        ->assertStatus(422)
        ->assertJsonPath('error', 'validation_failed');

    $this->getJson($url.'?cursor='.str_repeat('a', 5000), $headers)
        ->assertStatus(422)
        ->assertJsonPath('error', 'validation_failed');

    $other = app(ChannelService::class)->create(new CreateChannelData(
        type: 'messaging',
        createdBy: $actor,
        name: 'other',
    ));
    $this->postJson(route('chatom.messages.store', ['channel' => $other->getKey()]), ['body' => '1'], $headers);
    $this->postJson(route('chatom.messages.store', ['channel' => $other->getKey()]), ['body' => '2'], $headers);
    $stolen = $this->getJson(
        route('chatom.messages.index', ['channel' => $other->getKey()]).'?limit=1',
        $headers,
    )->json('meta.cursor');

    if (is_string($stolen) && $stolen !== '') {
        $this->getJson($url.'?cursor='.urlencode($stolen), $headers)
            ->assertStatus(422)
            ->assertJsonPath('error', 'validation_failed');
    }
});

it('renders package errors on chatom routes for JSON Accept and ignores foreign routes', function (): void {
    Route::get('/app/foreign-chatom-probe', function (): never {
        throw new ChannelNotFoundException('should not be rewritten');
    })->name('app.foreign-chatom-probe');

    $foreign = $this->getJson('/app/foreign-chatom-probe');
    expect($foreign->json('error'))->toBeNull();

    $this->withHeaders(['Accept' => 'application/json'])
        ->get(route('chatom.channels.index'))
        ->assertStatus(401)
        ->assertJsonPath('error', 'unauthenticated');

    $this->withHeaders(['Accept' => 'application/json, */*'])
        ->get(route('chatom.channels.index'))
        ->assertStatus(401)
        ->assertJsonPath('error', 'unauthenticated');
});
