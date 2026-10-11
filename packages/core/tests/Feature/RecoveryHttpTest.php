<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Services\ActorRegistry;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\ContractSchema;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');
require_once __DIR__.'/../Fixtures/AgentSenderTest.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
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
    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

it('reports registered agent kind in history and recovery without treating provider aliases as kinds', function (): void {
    $actorId = '11111111-1111-7111-8111-111111111111';
    app()->instance(ActorDirectory::class, new ActorRegistry(providers: [
        new PipelineBotProvider, app(config('chatom.actors.providers.0')),
    ]));
    $channel = recoveryChannel([$actorId]);
    $channelId = (string) $channel->getKey();
    ChannelMember::query()->create([
        'channel_id' => $channelId, 'actor_type' => 'bot', 'actor_id' => 'assistant',
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);
    app(MessageService::class)->send(new SendMessageInput(
        channelId: $channelId, sender: new PipelineBotActor('assistant'), body: 'agent history',
    ));
    $headers = ['X-Chatom-Actor' => $actorId];
    $history = $this->getJson(route('chatom.messages.index', ['channel' => $channelId]), $headers)->assertOk();
    expect($history->json('data.0.sender.type'))->toBe('bot')
        ->and($history->json('data.0.sender_kind'))->toBe('agent');
    $recovery = $this->getJson(route('chatom.channels.recovery', ['channel' => $channelId]), $headers)->assertOk();
    ContractSchema::assert('recovery', $recovery->json());
    expect($recovery->json('messages.0.sender.type'))->toBe('bot')
        ->and($recovery->json('messages.0.sender_kind'))->toBe('agent');
    Message::query()->whereKey($history->json('data.0.id'))->update(['sender_type' => 'retired-provider']);
    $this->getJson(route('chatom.messages.index', ['channel' => $channelId]), $headers)
        ->assertOk()->assertJsonPath('data.0.sender_kind', null);
    $this->getJson(route('chatom.channels.recovery', ['channel' => $channelId]), $headers)
        ->assertOk()->assertJsonPath('messages.0.sender_kind', null);
});

it('exposes a bounded, schema-valid snapshot and clears on revoked membership', function (): void {
    $actorId = '11111111-1111-7111-8111-111111111111';
    $channel = recoveryChannel([$actorId]);
    $channelId = (string) $channel->getKey();
    app(MessageService::class)->send(new SendMessageInput(
        channelId: $channelId,
        sender: new TestActor($actorId),
        body: 'recover me',
    ));
    app(MessageService::class)->send(new SendMessageInput(
        channelId: $channelId,
        sender: new TestActor($actorId),
        body: 'newer',
    ));
    $url = route('chatom.channels.recovery', ['channel' => $channelId]);
    $headers = ['X-Chatom-Actor' => $actorId];

    $response = $this->getJson($url.'?limit=1', $headers)->assertOk();
    ContractSchema::assert('recovery', $response->json());
    expect($response->json('disposition'))->toBe('replace')
        ->and($response->json('messages.0.body'))->toBe('newer')
        ->and($response->json('messages.0.position'))->toBe(2)
        ->and($response->json('history_cursor'))->toBeString()
        ->and($response->json('history_cursor'))->not->toBe($response->json('checkpoint'));
    $older = $this->getJson(
        route('chatom.messages.index', ['channel' => $channelId]).'?cursor='.urlencode($response->json('history_cursor')),
        $headers,
    )->assertOk();
    expect($older->json('data.0.body'))->toBe('recover me');

    ChannelMember::query()->where('channel_id', $channelId)->where('actor_id', $actorId)->update(['left_at' => now()]);
    $cleared = $this->getJson($url, $headers)->assertOk();
    ContractSchema::assert('recovery', $cleared->json());
    // A former member may no longer view the private channel, so the reason is the one a missing channel gets.
    expect($cleared->json('disposition'))->toBe('clear')
        ->and($cleared->json('reason'))->toBe('not_found')
        ->and($cleared->json('messages'))->toBe([]);

    $this->getJson($url.'?limit=0', $headers)->assertUnprocessable();
    $this->getJson($url)->assertUnauthorized();
});
