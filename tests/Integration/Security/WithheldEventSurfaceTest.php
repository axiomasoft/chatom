<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Facades\Chatom;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Models\Reaction;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * Event surfaces (D18): a message the stream does not show is no target of a content operation — edit, reaction,
 * pin, node action — so nothing about it fans out to the channel (realtime) or the outbox (webhooks), whoever calls:
 * the HTTP gate answers 404 before the operation, and the operation decides again on the locked row, which also
 * catches a trusted PHP API caller and a hide that commits after the route resolved the message. Delete stays
 * possible (its fan-out carries the id only, as recovery does) and moderation transitions are the forum's.
 */
uses(RefreshDatabase::class);

const WITHHELD_AUTHOR = '5e5e5e5e-0000-7000-8000-00000000000e';
const WITHHELD_OWNER = '6f6f6f6f-0000-7000-8000-00000000000f';

beforeEach(function (): void {
    $provider = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            return null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return withheldActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$provider::class]);
    app()->instance($provider::class, $provider);
    ChatomConfig::set('chatom.drivers.broadcast', 'withheld-spy');
    $this->spy = new stdClass;
    $this->spy->calls = [];
    $spy = $this->spy;
    DriverTesting::register(app(), 'broadcast', 'withheld-spy', static fn (): BroadcastDriver => new class($spy) implements BroadcastDriver
    {
        public function __construct(private readonly stdClass $spy) {}

        public function toChannel(string $channelId, string $event, array $payload): void
        {
            $this->spy->calls[] = $event;
        }

        public function toUser(string|int $userId, string $event, array $payload): void
        {
            $this->spy->calls[] = $event;
        }

        public function toPresence(string $channelId, string $event, array $payload): void {}
    });
});

function withheldActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Withheld '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/** The author's message in a messaging channel the owner moderates, withheld with $status. */
function withheldMessage(MessageStatus $status): Message
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => WITHHELD_OWNER]);

    foreach ([WITHHELD_OWNER => MemberRole::Owner, WITHHELD_AUTHOR => MemberRole::Member] as $actor => $role) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $actor, 'channel_role' => $role,
            'joined_at' => now(), 'notifications' => true,
        ]);
    }

    return Message::query()->create([
        'channel_id' => $channel->getKey(), 'sender_type' => 'user', 'sender_id' => WITHHELD_AUTHOR,
        'type' => MessageType::Regular, 'status' => $status, 'body' => 'withheld body',
        'content' => MessageDocument::fromPlainText('withheld body')->toArray(),
        'silent' => false, 'position' => 1, 'position_source' => 'commit',
    ]);
}

it('refuses a content operation on a withheld message, fanning out nothing', function (Closure $operation, MessageStatus $status): void {
    $message = withheldMessage($status);
    $id = MessageId::from((string) $message->getKey());
    $outbox = OutboxMessage::query()->count();

    $refused = null;

    try {
        $operation($id);
    } catch (Throwable $exception) {
        $refused = $exception::class;
    }

    expect($refused)->not->toBeNull();

    $fresh = Message::query()->findOrFail($message->getKey());
    expect($this->spy->calls)->toBe([])
        ->and(OutboxMessage::query()->count())->toBe($outbox)
        ->and([$fresh->body, $fresh->revision])->toBe(['withheld body', 1])
        ->and(Reaction::query()->count())->toBe(0)
        ->and(Pin::query()->count())->toBe(0);
})->with([
    'author edits' => [static fn (MessageId $id) => Chatom::messages()->edit(new EditMessage($id, ActorRef::of('user', WITHHELD_AUTHOR), MessageDocument::fromPlainText('new secret body'), 1))],
    'author reacts' => [static fn (MessageId $id) => Chatom::reactions()->add(new AddReaction($id, ActorRef::of('user', WITHHELD_AUTHOR), '👍'))],
    'moderator reacts' => [static fn (MessageId $id) => Chatom::reactions()->add(new AddReaction($id, ActorRef::of('user', WITHHELD_OWNER), '👍'))],
    'moderator pins' => [static fn (MessageId $id) => Chatom::pins()->pin(new PinMessage($id, ActorRef::of('user', WITHHELD_OWNER)))],
    'author acts on a node' => [static fn (MessageId $id) => Chatom::documents()->act(new ActOnNode($id, 'poll-1', 'vote', 'a', ActorRef::of('user', WITHHELD_AUTHOR), 'k-1'))],
])->with(['hidden' => [MessageStatus::Hidden], 'pending' => [MessageStatus::Pending]]);

it('still deletes a withheld message, fanning out its id only', function (): void {
    $message = withheldMessage(MessageStatus::Hidden);

    Chatom::messages()->delete(new DeleteMessage(MessageId::from((string) $message->getKey()), ActorRef::of('user', WITHHELD_OWNER), DeleteScope::Everyone, 1));

    expect(Message::query()->withTrashed()->findOrFail($message->getKey())->trashed())->toBeTrue()
        ->and(json_encode(OutboxMessage::query()->pluck('payload')->all(), JSON_THROW_ON_ERROR))->not->toContain('withheld body');
});
