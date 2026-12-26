<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Events\MessageDeleted;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Messages\Events\MessageSent;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Pipeline\ParseMentions;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Operations\Internal\Data\MessageMutationResult;
use Chatom\Operations\Internal\Pipeline\Facts\TransitionOutcome;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * Drives the message vertical end-to-end on the default space against the real
 * SQLite schema with Null drivers: MessageService -> OperationRunner -> the
 * 10 pipes -> EloquentMessageRepository / EloquentChannelRepository, plus the
 * contributed validation gate and the transactional webhook outbox.
 * No real users table — the sender is a Actor stub.
 */
uses(RefreshDatabase::class);

/**
 * Run the side-effect pipes on Null transports (no echo/redis/flysystem in the
 * package scaffold): the broadcast driver defaults to 'echo' in config, which is
 * not registered here, so the realtime fan-out must use the shipped Null driver.
 * Push already defaults to 'null'.
 */
beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers — Actor stub + channel/member fixtures on the default space
// ---------------------------------------------------------------------------

/**
 * Minimal Actor test double: the send pipeline takes a member object
 * (not an id), so any model implementing the contract resolves uniformly.
 */
function messageSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a', string $name = 'Alice'): Actor
{
    return new class($id, $name) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
            private readonly string $name,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return $this->name;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A persisted channel of the given type plus an active membership for the
 * sender at the given role. Returns the channel; the membership is created as a
 * side-effect so AuthorizeSender finds it.
 */
function messagingChannelWithMember(
    Actor $sender,
    string $type = 'messaging',
    MemberRole $role = MemberRole::Member,
    array $memberAttributes = [],
): Channel {
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create(array_merge([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user',
        'actor_id' => $sender->getChatomId(),
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ], $memberAttributes));

    return $channel;
}

/**
 * Replace the container's ChannelTypeRegistry with one that also knows the given
 * custom types, so AuthorizeSender / EnforceRateLimit resolve them. The built-in
 * presets are kept so 'messaging' still works.
 *
 * @param  array<string, ChannelTypeDefinition>  $customTypes
 */
function registerChannelTypes(array $customTypes): void
{
    $registry = channelTypesFixture(config('chatom.channel_types', []));

    foreach ($customTypes as $type => $definition) {
        $registry = channelTypeRegistryFixture($registry, $type, $definition);
    }

    app()->instance(ChannelTypeRegistry::class, $registry);
}

function messageService(): MessageService
{
    return app(MessageService::class);
}

// ---------------------------------------------------------------------------
// send — happy path
// ---------------------------------------------------------------------------

it('persists a Sent message and fires MessageSent on the happy path', function (): void {
    Event::fake([MessageSent::class]);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $data = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '   hello   world   ',
    );

    $message = messageService()->send($data);

    expect($message)->toBeInstanceOf(Message::class)
        ->and($message->exists)->toBeTrue()
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and((string) $message->channel_id)->toBe((string) $channel->getKey())
        ->and((string) $message->sender_id)->toBe((string) $sender->getChatomId())
        // The derived plaintext is verbatim (only trimmed) — inner runs of
        // whitespace are PRESERVED, no longer collapsed.
        ->and($message->body)->toBe('hello   world');

    expect(Message::query()->count())->toBe(1);

    Event::assertDispatched(MessageSent::class, function (MessageSent $event) use ($message): bool {
        return $event->message->id->value === (string) $message->getKey();
    });
});

// ---------------------------------------------------------------------------
// Idempotency — same client_message_id => one row, same id
// ---------------------------------------------------------------------------

it('is idempotent on client_message_id: two sends write one row with the same id', function (): void {
    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $payload = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'retry me',
        'clientMessageId' => 'client-abc',
    ];

    $first = messageService()->send(new SendMessageInput(...$payload));
    $second = messageService()->send(new SendMessageInput(...$payload));

    expect($second->getKey())->toBe($first->getKey())
        ->and(Message::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Authorization — membership, grant, mute
// ---------------------------------------------------------------------------

it('rejects a non-member with NotAMemberException', function (): void {
    $sender = messageSender('bed945e0-718a-8762-91b2-2dd13f70586a');

    // A channel the sender is NOT a member of.
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => '2bb75db2-8b66-54f8-3fa4-be70f6dc6bfc',
    ]);

    $data = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'let me in',
    );

    messageService()->send($data);
})->throws(NotAMemberException::class);

it('rejects a member whose role is not granted send_message', function (): void {
    // A custom type where the member role has no send_message grant.
    registerChannelTypes([
        'readonly' => channelTypeFixture([
            'slow_mode_seconds' => 0,
            'grants' => [
                'member' => ['add_reaction'],
            ],
        ]),
    ]);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender, type: 'readonly');

    $data = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'shh',
    );

    try {
        messageService()->send($data);
        $this->fail('Expected MessageRejectedException for a member without the send_message grant.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('not_allowed')
            ->and(Message::query()->count())->toBe(0);
    }
});

it('rejects a muted member', function (): void {
    $sender = messageSender();
    $channel = messagingChannelWithMember($sender, memberAttributes: [
        'muted_until' => now()->addHour(),
    ]);

    $data = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'while muted',
    );

    try {
        messageService()->send($data);
        $this->fail('Expected MessageRejectedException for a muted member.');
    } catch (MessageRejectedException $e) {
        expect($e->reason()->code())->toBe('muted')
            ->and(Message::query()->count())->toBe(0);
    }
});

// ---------------------------------------------------------------------------
// slow_mode — second immediate send is rate-limited
// ---------------------------------------------------------------------------

it('enforces slow mode: a second immediate send is rate-limited', function (): void {
    // 'support' ships with slow_mode_seconds = 5 and grants member send_message.
    $sender = messageSender();
    $channel = messagingChannelWithMember($sender, type: 'support');

    $data = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'first',
    );

    $first = messageService()->send($data);
    expect($first->exists)->toBeTrue();

    try {
        messageService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: 'too soon',
        ));
        $this->fail('Expected RateLimitExceededException on the second immediate send.');
    } catch (RateLimitExceededException $e) {
        expect($e->retryAfter())->toBeGreaterThan(0)
            // Only the first message made it through.
            ->and(Message::query()->count())->toBe(1);
    }
});

// ---------------------------------------------------------------------------
// ValidateAttachments — oversized attachment
// ---------------------------------------------------------------------------

it('rejects an attachment over the configured size limit', function (): void {
    ChatomConfig::set('chatom-attachments.max_size', ['default' => 1024]);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $data = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'see attachment',
        contributions: ['attachments' => [
            new AttachmentData(
                type: MediaKind::Image,
                url: 'https://example.test/big.png',
                sizeBytes: 2048,
            ),
        ]],
    );

    try {
        messageService()->send($data);
        $this->fail('Expected AttachmentTooLargeException for an oversized attachment.');
    } catch (AttachmentTooLargeException $e) {
        expect($e->maxBytes())->toBe(1024)
            ->and($e->actualBytes())->toBe(2048)
            ->and(Message::query()->count())->toBe(0);
    }
});

// ---------------------------------------------------------------------------
// ParseMentions — mention nodes populate $data->mentions; @text is never parsed (direct pipe; the
// PersistMentions pipe later writes these rows, covered in PersistMentionsTest)
// ---------------------------------------------------------------------------

it('takes mentions from mention nodes only, replacing caller mentions and ignoring @text', function (): void {
    $pipe = app(ParseMentions::class);

    $data = new SendMessageInput(
        channelId: 'ch-1',
        sender: messageSender(),
        body: '',
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'hey @carol '],
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 'alice']],
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 'bob_42']],
            ['type' => 'mention', 'attrs' => ['actorType' => 'user', 'actorId' => 'alice']],
        ]]]]),
        mentions: [ActorRef::of('user', 'preset')],
    );

    $operation = new RunningOperation(app(OperationStarts::class)->for('message.send',
        app(SpaceDefinitions::class)->get(SpaceId::from('default')), $data->sender, $data));
    $operation->enter(Phase::Validate, 'core.parse-mentions');
    $pipe->handle($operation);
    $captured = $operation->command();

    expect($captured)->toBeInstanceOf(SendMessageInput::class)
        ->and($captured->mentions)->toEqual([ActorRef::of('user', 'alice'), ActorRef::of('user', 'bob_42')]);
});

// ---------------------------------------------------------------------------
// Validate stage — rejection
// ---------------------------------------------------------------------------

it('rejects the send when a contributed validation stage refuses it', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.reject-send')->for('message.send')->in(Phase::Validate)->handledBy(RejectSendStage::class));
    ChatomConfig::override([]);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $data = new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'should be vetoed',
    );

    try {
        messageService()->send($data);
        $this->fail('Expected the ValidationStage veto to throw MessageRejectedException.');
    } catch (MessageRejectedException $e) {
        // Actual behaviour: the veto throws AND nothing is persisted (the veto
        // is checked before the pipeline runs).
        expect($e->reason())->toBe(RejectionCode::BlockedContent)
            ->and(Message::query()->count())->toBe(0);
    }
});

// ---------------------------------------------------------------------------
// Side-effects with Null drivers — Broadcast / NotifyOffline silent, webhook
// outbox row staged
// ---------------------------------------------------------------------------

it('stages a message.created outbox row through the Null-driver side-effects', function (): void {
    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    // A second, notifiable member so NotifyOfflineMembers exercises a real fan-out
    // path (Null push driver = silent, must not throw).
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => '7578fb50-0843-9df3-3709-ddc32d449b49',
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $message = messageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'fan me out',
    ));

    $outbox = OutboxMessage::query()->where('event', 'message.created')->first();

    expect($outbox)->not->toBeNull()
        ->and($outbox->event)->toBe('message.created')
        ->and($outbox->event_id)->toBe("message.created:{$message->getKey()}")
        ->and($outbox->topic)->toBe((string) $channel->getKey())
        ->and($outbox->status)->toBe('settled')
        ->and($outbox->payload['id'])->toBe((string) $message->getKey());
});

it('does not double-stage the outbox row for an idempotent resend', function (): void {
    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $payload = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'resend',
        'clientMessageId' => 'cmid-1',
    ];

    messageService()->send(new SendMessageInput(...$payload));
    messageService()->send(new SendMessageInput(...$payload));

    expect(OutboxMessage::query()->where('event', 'message.created')->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// edit
// ---------------------------------------------------------------------------

it('edits a message body, stamps edited_at and fires MessageEdited', function (): void {
    Event::fake([MessageEdited::class]);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $message = messageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'original',
    ));

    expect($message->edited_at)->toBeNull();

    $edited = messageService()->edit($message, EditMessageInput::forMessage($message, body: 'updated body'), $sender);

    expect($edited->body)->toBe('updated body')
        ->and($edited->edited_at)->toBeInstanceOf(Carbon::class)
        ->and($edited->fresh()->body)->toBe('updated body');

    Event::assertDispatched(MessageEdited::class, function (MessageEdited $event) use ($message): bool {
        return $event->message->id->value === (string) $message->getKey();
    });
});

it('publishes the edit projection only after Project contributions finish', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.project-edit')->for('message.edit')->in(Phase::Project)->effects(Effects::Db)->handledBy(ProjectEditStage::class));
    PipelineTesting::stage(app(), StageDefinition::make('test.observe-edit')->for('message.edit')->in(Phase::AfterCommit)->effects(Effects::None)->handledBy(ObserveEditStage::class));
    ChatomConfig::override([]);
    ProjectEditStage::$sawEarlyProjection = false;
    ObserveEditStage::$extraData = null;

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);
    $message = messageService()->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: $sender, body: 'original'));

    messageService()->edit($message, EditMessageInput::forMessage($message, body: 'updated'), $sender);

    expect(ProjectEditStage::$sawEarlyProjection)->toBeFalse()
        ->and(ObserveEditStage::$extraData)->toBe(['projected' => true]);
});

it('preserves caller JSON extra data through the send and edit content capability', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.observe-content-data')
        ->for('message.send', 'message.edit')->in(Phase::Validate)->effects(Effects::None)->handledBy(ObserveContentDataStage::class));
    ChatomConfig::override([]);
    ObserveContentDataStage::$extraData = [];
    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);
    $sentData = ['owner' => ['items' => [null, true, 'a', 2]]];
    $editedData = ['owner' => ['selected' => false, 'optional' => null, 'version' => 2]];

    $messages = resolve(Messages::class);
    $actor = ActorRef::of('user', (string) $sender->getChatomId());
    $sent = $messages->send(new SendMessage(
        channel: ChannelId::from((string) $channel->getKey()), sender: $actor,
        content: MessageDocument::fromPlainText('original'), extraData: $sentData,
    ))->message;
    expect($sent->extraData)->toBe($sentData);
    $edited = $messages->edit(new EditMessage($sent->id, $actor, MessageDocument::fromPlainText('edited'),
        $sent->revision, extraData: $editedData));
    $bodyOnly = $messages->edit(new EditMessage($edited->id, $actor, MessageDocument::fromPlainText('body only'), $edited->revision));

    expect(ObserveContentDataStage::$extraData)->toBe([$sentData, $editedData, null])
        ->and($edited->extraData)->toBeSameJson($editedData)
        ->and($bodyOnly->extraData)->toBeSameJson($editedData)
        ->and(Message::query()->findOrFail($sent->id->value)->extra_data->getArrayCopy())->toBeSameJson($editedData);
});

it('rejects editing a message beyond messages.max_length for plain body and structured content', function (): void {
    ChatomConfig::set('chatom.messages.max_length', 10);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);
    $message = messageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'short',
    ));

    try {
        messageService()->edit($message, EditMessageInput::forMessage($message, body: '01234567890'), $sender);
        $this->fail('Expected MessageRejectedException for plain body edit exceeding max_length.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason())->toBe(RejectionCode::MessageTooLong);
    }

    $structuredOver = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '123456']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '78901']]],
        ],
    ]);

    try {
        messageService()->edit($message, EditMessageInput::forMessage($message, body: '', content: $structuredOver), $sender);
        $this->fail('Expected MessageRejectedException for structured edit exceeding max_length.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason())->toBe(RejectionCode::MessageTooLong);
    }

    expect($message->fresh()->body)->toBe('short')
        ->and($message->fresh()->revision)->toBe(1);
});

it('allows editing beyond messages.max_length when unsafe_unbounded is enabled', function (): void {
    ChatomConfig::set('chatom.messages.max_length', 5);
    ChatomConfig::set('chatom.messages.unsafe_unbounded', true);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);
    $message = messageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'ok',
    ));

    $edited = messageService()->edit($message, EditMessageInput::forMessage($message, body: 'longer than five'), $sender);

    expect($edited->body)->toBe('longer than five')
        ->and($edited->revision)->toBe(2);
});

it('rejects editing a message to include a blocklisted term', function (): void {
    ChatomConfig::set('chatom.content_filters.blocklist', ['forbidden-phrase']);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);
    $message = messageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'clean body',
    ));

    try {
        messageService()->edit($message, EditMessageInput::forMessage($message, body: 'Contains FORBIDDEN-PHRASE now'), $sender);
        $this->fail('Expected MessageRejectedException for blocklisted edit.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason())->toBe(RejectionCode::BlockedContent);
    }

    $structuredBlocked = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hidden forbidden-phrase inside doc']]],
        ],
    ]);

    try {
        messageService()->edit($message, EditMessageInput::forMessage($message, body: '', content: $structuredBlocked), $sender);
        $this->fail('Expected MessageRejectedException for structured blocklisted edit.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason())->toBe(RejectionCode::BlockedContent);
    }

    expect($message->fresh()->body)->toBe('clean body')
        ->and($message->fresh()->revision)->toBe(1);
});

// ---------------------------------------------------------------------------
// delete — soft delete
// ---------------------------------------------------------------------------

it('soft-deletes a message and fires MessageDeleted carrying the actor and scope', function (): void {
    Event::fake([MessageDeleted::class]);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $message = messageService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'delete me',
    ));

    messageService()->delete($message, $sender, DeleteScope::Everyone, (int) $message->revision);

    $trashed = Message::withTrashed()->whereKey($message->getKey())->first();

    expect($message->trashed())->toBeTrue()
        // The row is hidden from the default (non-trashed) query...
        ->and(Message::query()->whereKey($message->getKey())->exists())->toBeFalse()
        // ...but still present with a deleted_at stamp under withTrashed().
        ->and($trashed)->not->toBeNull()
        ->and($trashed->deleted_at)->toBeInstanceOf(Carbon::class);

    Event::assertDispatched(MessageDeleted::class, function (MessageDeleted $event) use ($message): bool {
        return $event->message->id->value === (string) $message->getKey()
            && $event->scope === DeleteScope::Everyone;
    });
});

// ---------------------------------------------------------------------------
// history — cursor paginated, newest first
// ---------------------------------------------------------------------------

it('returns a cursor-paginated history newest-first', function (): void {
    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $keys = [];

    foreach (range(1, 3) as $i) {
        Carbon::setTestNow(now()->addSeconds($i));

        $message = messageService()->send(new SendMessageInput(
            channelId: (string) $channel->getKey(),
            sender: $sender,
            body: "message {$i}",
        ));

        $keys[] = $message->getKey();
    }

    Carbon::setTestNow();

    $history = messageService()->history($channel, limit: 2);

    expect($history)->toBeInstanceOf(CursorPaginator::class)
        ->and($history->items())->toHaveCount(2)
        // newest first: last created comes first
        ->and($history->items()[0]->getKey())->toBe($keys[2])
        ->and($history->items()[1]->getKey())->toBe($keys[1])
        ->and($history->hasMorePages())->toBeTrue();

    $next = messageService()->history($channel, cursor: $history->nextCursor()->encode(), limit: 2);

    expect($next->items())->toHaveCount(1)
        ->and($next->items()[0]->getKey())->toBe($keys[0]);
});

it('clamps the history limit to the configured maximum', function (): void {
    ChatomConfig::set('chatom.pagination.default_limit', 5);
    ChatomConfig::set('chatom.pagination.max_limit', 5);

    $sender = messageSender();
    $channel = messagingChannelWithMember($sender);

    $history = messageService()->history($channel, limit: 1000);

    expect($history->perPage())->toBe(5);
});

final class RejectSendStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        throw new MessageRejectedException(reason: RejectionCode::BlockedContent);
    }
}

final class ProjectEditStage implements Stage
{
    public static bool $sawEarlyProjection = false;

    public function handle(OperationContext $context): void
    {
        self::$sawEarlyProjection = $context->has(MessageMutation::class);
        $result = $context->get(TransitionOutcome::class)->result;
        assert($result instanceof MessageMutationResult && $result->message instanceof Message);
        $result->message->extra_data = ['projected' => true];
        $result->message->save();
    }
}

final class ObserveEditStage implements Stage
{
    public static ?array $extraData = null;

    public function handle(OperationContext $context): void
    {
        self::$extraData = $context->get(MessageMutation::class)->message->extraData;
    }
}

final class ObserveContentDataStage implements Stage
{
    public static array $extraData = [];

    public function handle(OperationContext $context): void
    {
        $command = $context->command();

        if (! $command instanceof MessageContentData) {
            throw new LogicException('Message content capability is required by this pipeline scenario.');
        }
        self::$extraData[] = $command->extraData();
    }
}
