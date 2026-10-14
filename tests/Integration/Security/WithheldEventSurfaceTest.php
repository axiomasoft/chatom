<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\ActOnNode;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\ExtensionInstanceNotFoundException;
use Chatom\Facades\Chatom;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Exceptions\ReactionNotAllowedException;
use Chatom\Reactions\Models\Reaction;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\Internal\Services\CounterExtension;
use Chatom\Testkit\Internal\Services\CounterExtensionFixture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Event surfaces (D18): a message the stream does not show is no target of a content operation — edit, reaction,
 * pin, node action — so nothing about it fans out to the channel (realtime) or the outbox (webhooks), whoever calls:
 * the HTTP gate answers 404 before the operation, and the operation decides again on the locked row, which also
 * catches a trusted PHP API caller and a hide that commits after the route resolved the message. Delete stays
 * possible (its fan-out carries the id only, as recovery does) and moderation transitions are the forum's.
 */
uses(RefreshDatabase::class);

// The node fixture's table is DDL: on MySQL it outlives the test transaction, so it is dropped after each test.
afterEach(function (): void {
    if (Schema::hasTable((new CounterExtension)->getTable())) {
        CounterExtensionFixture::uninstall();
    }
});

const WITHHELD_AUTHOR = '5e5e5e5e-0000-7000-8000-00000000000e';
const WITHHELD_OWNER = '6f6f6f6f-0000-7000-8000-00000000000f';
const WITHHELD_NODE = 'withheld-counter';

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

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->spy->calls[] = $event;
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->spy->calls[] = $event;
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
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

/**
 * The author's message in a messaging channel the owner moderates, withheld with $status (null keeps it shown). It
 * carries a real interactive node (test.counter, child row written by the send), so a node action on it is refused
 * for its status alone: the shown control below acts on the same node.
 */
function withheldMessage(?MessageStatus $status): Message
{
    CounterExtensionFixture::install();
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => WITHHELD_OWNER]);

    foreach ([WITHHELD_OWNER => MemberRole::Owner, WITHHELD_AUTHOR => MemberRole::Member] as $actor => $role) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $actor, 'channel_role' => $role,
            'joined_at' => now(), 'notifications' => true,
        ]);
    }

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: withheldActor(WITHHELD_AUTHOR), body: 'withheld body',
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'withheld body']]],
            ['type' => 'extension', 'attrs' => [
                'ext' => CounterExtensionFixture::SLUG, 'instanceId' => WITHHELD_NODE, 'version' => 1,
                'fallbackText' => '[counter]', 'data' => ['label' => 'Votes', 'count' => 0],
            ]],
        ]]),
    ));

    if ($status instanceof MessageStatus) {
        Message::query()->whereKey($message->getKey())->update(['status' => $status->value]);
    }

    // The send fanned out; only what the operation under test does counts.
    test()->spy->calls = [];

    return Message::query()->findOrFail($message->getKey());
}

/** What a content operation on $message can change: its row, its reactions and pins, its node state, the outbox. */
function withheldState(Message $message): array
{
    $fresh = Message::query()->findOrFail($message->getKey());

    return [
        'message' => [$fresh->body, $fresh->revision],
        'reactions' => Reaction::query()->where('message_id', $message->getKey())->count(),
        'pins' => Pin::query()->where('message_id', $message->getKey())->count(),
        'node' => CounterExtension::query()->where('message_id', $message->getKey())->value('data'),
        'outbox' => OutboxMessage::query()->count(),
    ];
}

/** @return array<string, array{0: Closure(MessageId): mixed, 1: class-string<Throwable>}> */
function withheldOperations(): array
{
    return [
        'author edits' => [static fn (MessageId $id) => Chatom::messages()->edit(new EditMessage($id, ActorRef::of('user', WITHHELD_AUTHOR), MessageDocument::fromPlainText('new secret body'), 1)), MessageNotFoundException::class],
        'author reacts' => [static fn (MessageId $id) => Chatom::reactions()->add(new AddReaction($id, ActorRef::of('user', WITHHELD_AUTHOR), '👍')), ReactionNotAllowedException::class],
        'moderator reacts' => [static fn (MessageId $id) => Chatom::reactions()->add(new AddReaction($id, ActorRef::of('user', WITHHELD_OWNER), '👍')), ReactionNotAllowedException::class],
        'moderator pins' => [static fn (MessageId $id) => Chatom::pins()->pin(new PinMessage($id, ActorRef::of('user', WITHHELD_OWNER))), ActionNotAllowedException::class],
        'author acts on a node' => [static fn (MessageId $id) => Chatom::documents()->act(new ActOnNode($id, WITHHELD_NODE, 'increment', null, ActorRef::of('user', WITHHELD_AUTHOR), 'k-1')), ExtensionInstanceNotFoundException::class],
    ];
}

it('refuses a content operation on a withheld message for its status, fanning out nothing', function (string $operation, MessageStatus $status): void {
    [$act, $refusal] = withheldOperations()[$operation];
    $message = withheldMessage($status);
    $id = MessageId::from((string) $message->getKey());
    $before = withheldState($message);

    expect(fn () => $act($id))->toThrow($refusal);

    expect($this->spy->calls)->toBe([])
        ->and(withheldState($message))->toBe($before);
})->with(array_keys(withheldOperations()))->with(['hidden' => [MessageStatus::Hidden], 'pending' => [MessageStatus::Pending]]);

it('performs the same content operation on the message while it is shown (control)', function (string $operation): void {
    [$act] = withheldOperations()[$operation];
    $message = withheldMessage(null);
    $before = withheldState($message);

    $act(MessageId::from((string) $message->getKey()));

    expect(withheldState($message))->not->toBe($before);
})->with(array_keys(withheldOperations()));

it('still deletes a withheld message, fanning out its id only', function (): void {
    $message = withheldMessage(MessageStatus::Hidden);

    $sent = OutboxMessage::query()->pluck((new OutboxMessage)->getKeyName())->all();

    Chatom::messages()->delete(new DeleteMessage(MessageId::from((string) $message->getKey()), ActorRef::of('user', WITHHELD_OWNER), DeleteScope::Everyone, 1));

    $deletion = OutboxMessage::query()->whereNotIn((new OutboxMessage)->getKeyName(), $sent)->pluck('payload')->all();
    expect(Message::query()->withTrashed()->findOrFail($message->getKey())->trashed())->toBeTrue()
        ->and($deletion)->not->toBe([])
        ->and(json_encode($deletion, JSON_THROW_ON_ERROR))->not->toContain('withheld body');
});
