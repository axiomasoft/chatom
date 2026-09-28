<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Chatom\Actors\Internal\Http\Resolvers\IdChatable;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Testkit\ContractSchema;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return is_string($id) && $id !== '' ? new IdChatable($id) : null;
        }

        public function resolveById(string|int $id): ?Chatable
        {
            return new IdChatable((string) $id);
        }
    };
    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
});

it('exposes a bounded, schema-valid snapshot and clears on revoked membership', function (): void {
    $actorId = '11111111-1111-7111-8111-111111111111';
    $channel = recoveryChannel([$actorId]);
    $channelId = (string) $channel->getKey();
    app(MessageService::class)->send(new SendMessageData(
        channelId: $channelId,
        sender: new IdChatable($actorId),
        body: 'recover me',
    ));
    app(MessageService::class)->send(new SendMessageData(
        channelId: $channelId,
        sender: new IdChatable($actorId),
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

    ChannelMember::query()->where('channel_id', $channelId)->where('user_id', $actorId)->update(['left_at' => now()]);
    $cleared = $this->getJson($url, $headers)->assertOk();
    ContractSchema::assert('recovery', $cleared->json());
    expect($cleared->json('disposition'))->toBe('clear')
        ->and($cleared->json('reason'))->toBe('not_member')
        ->and($cleared->json('messages'))->toBe([]);

    $this->getJson($url.'?limit=0', $headers)->assertUnprocessable();
    $this->getJson($url)->assertUnauthorized();
});
