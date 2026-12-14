<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Internal\Services\ActorRegistry;
use Chatom\Audit\Contracts\AuditIds;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Audit\Internal\AuditContent;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Core\Tests\Fixtures\CoreQueryCapture;
use Chatom\Core\Tests\Fixtures\CoreTestActor;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Data\PinTransitionContext;
use Chatom\Pins\Internal\Enums\PinTransitionCode;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    app()->instance(ActorDirectory::class, new ActorRegistry([
        new class implements ActorProvider
        {
            public function type(): string
            {
                return 'user';
            }

            public function kind(): ActorKind
            {
                return ActorKind::Human;
            }

            public function resolveMany(array $ids): array
            {
                return array_combine($ids, array_map(static fn (string $id): CoreTestActor => new CoreTestActor($id), $ids));
            }

            public function recognizes(Actor $actor): bool
            {
                return $actor instanceof CoreTestActor;
            }

            public function fromRequest(Request $request): ?Actor
            {
                return null;
            }
        },
        new class implements ActorProvider
        {
            public function type(): string
            {
                return 'bot';
            }

            public function kind(): ActorKind
            {
                return ActorKind::Agent;
            }

            public function resolveMany(array $ids): array
            {
                return array_combine($ids, array_map(static fn (string $id): Actor => new class($id) implements Actor
                {
                    public function __construct(private readonly string $id) {}

                    public function getChatomId(): string
                    {
                        return $this->id;
                    }

                    public function getChatomName(): string
                    {
                        return 'Bot';
                    }

                    public function getChatomAvatar(): ?string
                    {
                        return null;
                    }
                }, $ids));
            }

            public function recognizes(Actor $actor): bool
            {
                return ! $actor instanceof CoreTestActor && $actor->getChatomName() === 'Bot';
            }

            public function fromRequest(Request $request): ?Actor
            {
                return null;
            }
        },
    ]));
});

function hotPathActor(int $n, string $type = 'user'): ActorRef
{
    return ActorRef::of($type, sprintf('aa%06d-0000-4000-8000-%012d', $n, $n));
}

function hotPathChannel(int $memberCount, string $name): ChannelView
{
    return app(Chatom::class)->channels()->create(new CreateChannel(
        type: 'messaging',
        createdBy: hotPathActor(0),
        members: array_map(static fn (int $n): ActorRef => hotPathActor($n), range(1, $memberCount)),
        name: $name,
    ));
}

it('paginates channel members by actor types without scanning human members', function (): void {
    $channel = hotPathChannel(120, 'actor-type-filter');
    $bot = hotPathActor(999, 'bot');
    ChannelMember::query()->create([
        'channel_id' => $channel->id->value,
        'actor_type' => $bot->type,
        'actor_id' => $bot->id,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $page = null;
    $trace = CoreQueryCapture::capture(function () use ($channel, &$page): void {
        $page = app(ChannelRepository::class)->paginateMembersByActorTypes(
            channelId: $channel->id->value,
            actorTypes: ['bot'],
            limit: 50,
        );
    });

    expect($page->items())->toHaveCount(1)
        ->and($page->items()[0]->actor_type)->toBe('bot')
        ->and($trace->count())->toBe(1);

    $emptyPage = null;
    $empty = CoreQueryCapture::capture(function () use ($channel, &$emptyPage): void {
        $emptyPage = app(ChannelRepository::class)->paginateMembersByActorTypes(
            channelId: $channel->id->value,
            actorTypes: [],
            limit: 50,
        );
    });

    expect($emptyPage->items())->toBe([])
        ->and($empty->count())->toBe(0);
});

it('skips idempotent lookup when slow mode is disabled and isolates rate limits by actor type', function (): void {
    $channel = hotPathChannel(2, 'slowmode-isolation');

    $trace = CoreQueryCapture::capture(fn () => app(Chatom::class)->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: hotPathActor(1),
        content: MessageDocument::fromPlainText('fast send'),
        clientMessageId: 'cid-no-slowmode',
    )));

    expect($trace->count())->toBeLessThanOrEqual(16);
    $sql = str_replace(['"', '`'], '', $trace->sqlBlob());
    expect($sql)->not->toContain('client_message_id = ?');

    $user = hotPathActor(42, 'user');
    $bot = hotPathActor(42, 'bot');
    $sameIdChannel = app(Chatom::class)->channels()->create(new CreateChannel(
        type: 'support',
        createdBy: $user,
        members: [$bot],
        name: 'same-id-different-type',
    ));

    app(Chatom::class)->messages()->send(SendMessage::text($sameIdChannel->id, $user, 'from user'));
    app(Chatom::class)->messages()->send(SendMessage::text($sameIdChannel->id, $bot, 'from bot'));

    expect(fn () => app(Chatom::class)->messages()->send(SendMessage::text($sameIdChannel->id, $user, 'second user')))
        ->toThrow(RateLimitExceededException::class);
});

it('stores mentions in bulk with insertOrIgnore and ignores duplicates', function (): void {
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user',
        'created_by_id' => hotPathActor(0)->id,
    ]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user',
        'sender_id' => hotPathActor(0)->id,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'hello',
    ]);

    $mentions = array_map(static fn (int $n): ActorRef => hotPathActor($n), range(1, 10));
    $mentions[] = hotPathActor(1);

    $trace = CoreQueryCapture::capture(fn () => app(MentionRepository::class)->storeForMessage(
        messageId: (string) $message->getKey(),
        userIds: $mentions,
    ));

    expect($trace->count())->toBe(1)
        ->and(Mention::query()->where('message_id', $message->getKey())->count())->toBe(10);
});

it('handles duplicate pin insert via nested savepoint without poisoning the enclosing transaction', function (): void {
    $actor = hotPathActor(1);
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => $actor->type,
        'created_by_id' => $actor->id,
    ]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => $actor->type,
        'sender_id' => $actor->id,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => 'pin me',
    ]);
    Pin::query()->create([
        'channel_id' => $channel->getKey(),
        'message_id' => $message->getKey(),
        'pinned_by_type' => $actor->type,
        'pinned_by_id' => $actor->id,
        'pinned_at' => now(),
    ]);

    $pins = app(PinRepository::class);
    $connection = app(SpaceTransactions::class)->connection(SpaceId::from('default'));

    $result = $connection->transaction(function () use ($pins, $channel, $message, $actor, $connection) {
        $context = $pins->lockPinTransition((string) $channel->getKey(), (string) $message->getKey(), $actor);
        $staleContext = new PinTransitionContext(
            channel: $context->channel,
            member: $context->member,
            message: $context->message,
            pin: null,
            pinnedBy: $actor,
            space: null,
        );
        $transition = $pins->transitionPin($staleContext);
        $probe = $connection->selectOne('SELECT 1 AS ok');

        return [$transition->code, (int) $probe->ok];
    });

    expect($result)->toBe([PinTransitionCode::Unchanged, 1]);
});

it('locks channel once on edit and skips activity refresh on non-tail message delete', function (): void {
    $channel = hotPathChannel(2, 'edit-delete-locks');
    $first = app(Chatom::class)->messages()->send(SendMessage::text($channel->id, hotPathActor(1), 'first'));
    app(Chatom::class)->messages()->send(SendMessage::text($channel->id, hotPathActor(1), 'second'));

    $edited = null;
    $editTrace = CoreQueryCapture::capture(function () use ($first, &$edited): void {
        $edited = app(Chatom::class)->messages()->edit(new EditMessage(
            message: $first->message->id,
            actor: hotPathActor(1),
            content: MessageDocument::fromPlainText('first edited'),
            expectedRevision: $first->message->revision,
        ));
    });

    $channelLockQueries = array_filter(
        $editTrace->queries,
        static fn (array $q): bool => str_contains(str_replace(['"', '`'], '', strtolower($q['sql'])), 'from chatom_channels where id = ?')
            && str_contains(strtolower($q['sql']), 'update'),
    );
    expect(count($channelLockQueries))->toBeLessThanOrEqual(1);

    $deleteTrace = CoreQueryCapture::capture(fn () => app(Chatom::class)->messages()->delete(new DeleteMessage(
        message: $first->message->id,
        actor: hotPathActor(1),
        scope: DeleteScope::Everyone,
        expectedRevision: $edited->revision,
    )));

    $deleteSql = str_replace(['"', '`'], '', strtolower($deleteTrace->sqlBlob()));
    expect($deleteSql)->not->toContain('order by position desc');
});

it('records UUIDv7 audit ids and prunes aged terminal outbox deliveries in batches', function (): void {
    $recorder = app(DatabaseAuditRecorder::class);
    $record = new AuditRecord(
        action: AuditAction::Repair,
        actor: hotPathActor(1),
        target: ['space' => 'default'],
        outcome: 'ok',
        occurredAt: new DateTimeImmutable('2026-12-01T00:00:00Z'),
        id: app(AuditIds::class)->generate()->value,
    );
    $recorder->append($record, AuditContent::hash($record));
    $id = (string) DB::table('chatom_audit_records')->value('id');
    expect(Str::isUuid($id, 7))->toBeTrue();

    $space = app(SpaceDefinitions::class)->default();
    $old = now()->subDays(45)->format('Y-m-d H:i:s');
    $fresh = now()->format('Y-m-d H:i:s');

    foreach ([
        ['del-old-ok', 'succeeded', $old],
        ['del-old-cancel', 'cancelled', $old],
        ['del-old-dead', 'dead', $old],
        ['del-fresh-ok', 'succeeded', $fresh],
    ] as [$deliveryId, $status, $updatedAt]) {
        DB::table($space->table('outbox_deliveries'))->insert([
            'id' => (string) Str::uuid7(),
            'delivery_id' => (string) Str::uuid7(),
            'source_kind' => 'event',
            'source_id' => $deliveryId,
            'consumer_key' => 'core.broadcast',
            'destination_key' => 'default',
            'originating_space' => 'default',
            'handler_version' => 1,
            'payload' => '{}',
            'scope' => '{}',
            'content_hash' => str_repeat('a', 64),
            'status' => $status,
            'attempts' => 1,
            'available_at' => $updatedAt,
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
            'cancel_requested_at' => null,
            'leased_until' => null,
            'completed_at' => $status === 'succeeded' ? $updatedAt : null,
        ]);
    }

    $this->artisan('chatom:prune', ['--days' => 30])->assertSuccessful();

    $remaining = DB::table($space->table('outbox_deliveries'))->pluck('source_id')->all();
    expect($remaining)->toEqualCanonicalizing(['del-old-dead', 'del-fresh-ok']);
});
