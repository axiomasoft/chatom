<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Drives the chatom mentions-inbox HTTP slice end-to-end against the
 * real registered route on SQLite + Null drivers, mirroring HttpAccessLayerTest /
 * PinHttpTest: a header-driven ActorProvider bound via config reads the acting
 * actor identifier from X-Chatom-Actor, so each request acts as a distinct subject
 * (absent header => null => 401).
 *
 *   - GET mentions  (chatom.mentions.index -> 200 cursor-paginated collection)
 *
 * The inbox is the actor's OWN mentions (actor_id = the actor), newest first, each
 * with its message eager-loaded — there is no extra grant beyond the middleware
 * resolving the actor. Another user's mentions never surface.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

function mentionsHttpActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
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

            return $id === null || $id === '' ? null : mentionsHttpActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return mentionsHttpActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers — request headers, routes, channel/message/mention fixtures
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function mentionsHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function mentionsUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

function mentionsChannel(): Channel
{
    return Channel::query()->create([
        'type' => 'messaging',
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);
}

function mentionsMessage(Channel $channel, string $body = 'hey @you'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '40e4f843-43db-52b4-6146-28f98abcc391',
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => $body,
    ]);
}

/**
 * Persist a Mention row directly (the model is the source of truth for the inbox
 * read; created_at is stamped explicitly so the desc ordering is deterministic).
 */
function mentionRow(Message $message, string|int $userId, ?CarbonInterface $at = null): Mention
{
    // The inbox lists mentions in channels where the actor holds an active seat only.
    ChannelMember::query()->firstOrCreate(
        ['channel_id' => $message->getAttribute('channel_id'), 'actor_type' => 'user', 'actor_id' => (string) $userId],
        ['channel_role' => MemberRole::Member, 'joined_at' => now()],
    );

    return Mention::query()->create([
        'message_id' => $message->getKey(),
        'actor_type' => 'user', 'actor_id' => $userId,
        'created_at' => $at ?? now(),
    ]);
}

// ===========================================================================
// 6. inbox happy — the actor's mentions, newest first, message included, cursor form
// ===========================================================================

it('lists the actor mentions newest first with the message included, cursor form', function (): void {
    $channel = mentionsChannel();

    $olderMessage = mentionsMessage($channel, 'older @member-1');
    $newerMessage = mentionsMessage($channel, 'newer @member-1');

    // Distinct created_at so the desc order is deterministic.
    $older = mentionRow($olderMessage, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', now()->subMinutes(5));
    $newer = mentionRow($newerMessage, '717982dd-6ff5-72fd-8e4c-2d9ceb205148', now());

    $response = $this->getJson(
        mentionsUrl('mentions.index'),
        mentionsHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk()
        ->assertJsonStructure([
            'data' => [['id', 'message_id', 'message' => ['id', 'body'], 'created_at']],
            'links' => ['first', 'last', 'prev', 'next'],
            'meta' => ['path', 'per_page', 'next_cursor', 'prev_cursor'],
        ]);

    $ids = collect($response->json('data'))->pluck('id')->all();

    // Newest mention first, both present, the nested message is the mentioning one.
    expect($ids)->toBe([(string) $newer->getKey(), (string) $older->getKey()])
        ->and($response->json('data.0.message_id'))->toBe((string) $newerMessage->getKey())
        ->and($response->json('data.0.message.body'))->toBe('newer @member-1')
        ->and($response->json('data.1.message.body'))->toBe('older @member-1');
});

// ===========================================================================
// 7. scoped to actor — another user's mentions are not visible
// ===========================================================================

it('does not surface another user mentions in the actor inbox', function (): void {
    $channel = mentionsChannel();

    $mineMessage = mentionsMessage($channel, 'for @member-1');
    $theirsMessage = mentionsMessage($channel, 'for @member-2');

    $mine = mentionRow($mineMessage, '717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $theirs = mentionRow($theirsMessage, 'dc8f4435-2c64-e562-95f3-3e636b555252');

    $response = $this->getJson(
        mentionsUrl('mentions.index'),
        mentionsHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    $ids = collect($response->json('data'))->pluck('id')->all();

    expect($ids)->toContain((string) $mine->getKey())
        ->and($ids)->not->toContain((string) $theirs->getKey())
        ->and($ids)->toHaveCount(1);
});

it('lists no mention of a message in a channel the actor may not view', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $outsiderChannel = mentionsChannel();
    $leftChannel = mentionsChannel();
    // Mentioned where it never held a seat: the row exists, the channel is invisible to it.
    $neverSeated = Mention::query()->create(['message_id' => mentionsMessage($outsiderChannel, 'private @you')->getKey(), 'actor_type' => 'user', 'actor_id' => $actor, 'created_at' => now()]);
    $afterLeaving = mentionRow(mentionsMessage($leftChannel, 'once visible @you'), $actor);
    $ids = fn (): array => collect($this->getJson(mentionsUrl('mentions.index'), mentionsHeaders($actor))->assertOk()->json('data'))->pluck('id')->all();

    expect($ids())->toBe([(string) $afterLeaving->getKey()])
        ->and($ids())->not->toContain((string) $neverSeated->getKey());

    ChannelMember::query()->where('channel_id', $leftChannel->getKey())->where('actor_id', $actor)->update(['left_at' => now()]);

    expect($ids())->toBe([]);
});

it('lists no mention of a hidden, pending or deleted message, and stays readable', function (): void {
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = mentionsChannel();
    $shown = mentionRow(mentionsMessage($channel, 'shown @you'), $actor);
    $hidden = mentionsMessage($channel, 'hidden @you');
    $pending = mentionsMessage($channel, 'pending @you');
    $deleted = mentionsMessage($channel, 'deleted @you');

    foreach ([$hidden, $pending, $deleted] as $message) {
        mentionRow($message, $actor);
    }

    $hidden->forceFill(['status' => MessageStatus::Hidden])->save();
    $pending->forceFill(['status' => MessageStatus::Pending])->save();
    $deleted->delete();

    $response = $this->getJson(mentionsUrl('mentions.index'), mentionsHeaders($actor))->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([(string) $shown->getKey()]);
});

// ===========================================================================
// 8. no actor — 401
// ===========================================================================

it('401s the mentions inbox when no actor can be resolved', function (): void {
    $this->getJson(mentionsUrl('mentions.index'))
        ->assertStatus(401)
        ->assertJson(['code' => 'unauthenticated']);
});

// ===========================================================================
// 9. empty — an actor with no mentions gets a 200 empty collection
// ===========================================================================

it('returns a 200 empty collection for an actor with no mentions', function (): void {
    $channel = mentionsChannel();
    $message = mentionsMessage($channel, 'for someone else @member-2');
    mentionRow($message, 'dc8f4435-2c64-e562-95f3-3e636b555252');

    $response = $this->getJson(
        mentionsUrl('mentions.index'),
        mentionsHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertOk();

    expect($response->json('data'))->toBe([]);
});
