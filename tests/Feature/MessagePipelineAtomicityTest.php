<?php

declare(strict_types=1);

use Chatom\ChatManager;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\Drivers\BroadcastDriver;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Members\MemberRole;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Enums\Messages\MessageType;
use Chatom\Exceptions\RateLimitExceededException;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Models\Webhooks\OutboxMessage;
use Chatom\Services\Messages\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Pins the Unit 9a fix (commit d3f646f): the Persist<->Outbox write is atomic
 * (single DB::transaction, broadcast/push deferred via DB::afterCommit),
 * idempotency is race-safe, the broadcast driver defaults to 'null' out of the
 * box, and an idempotent retry does NOT burn the slow-mode rate limit.
 *
 * Distinct from MessagePipelineTest: that file proves the happy path + per-pipe
 * rejections under a forced 'null' broadcast driver; this file proves the
 * transactional + after-commit guarantees and the rate-limit/idempotency
 * precedence. Deliberately NO file-level `config()->set('chatom.drivers.broadcast')`
 * here so the shipped default carries the broadcast-out-of-the-box assertion.
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Helpers — Chatable stub + channel/member fixtures on the default panel,
// mirroring MessagePipelineTest (kept local so the two files stay independent).
// ---------------------------------------------------------------------------

function atomicitySender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a', string $name = 'Alice'): Chatable
{
    return new class($id, $name) implements Chatable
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

function atomicityChannelWithMember(
    Chatable $sender,
    string $type = 'messaging',
    MemberRole $role = MemberRole::Member,
): Channel {
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $sender->getChatomId(),
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function atomicityService(): MessageService
{
    return app(MessageService::class);
}

/**
 * A spy BroadcastDriver registered under the name 'spy' on the singleton
 * ChatManager, plus pointing chatom.drivers.broadcast at it. The shared counter
 * lets the test observe whether the after-commit fan-out actually ran.
 */
function registerBroadcastSpy(): stdClass
{
    $spy = new stdClass;
    $spy->calls = 0;

    /** @var ChatManager $manager */
    $manager = app(ChatManager::class);

    $manager->extend('broadcast', 'spy', static function () use ($spy): BroadcastDriver {
        return new class($spy) implements BroadcastDriver
        {
            public function __construct(private readonly stdClass $spy) {}

            public function toChannel(string $channelId, string $event, array $payload): void
            {
                $this->spy->calls++;
            }

            public function toUser(string|int $userId, string $event, array $payload): void
            {
                $this->spy->calls++;
            }

            public function toPresence(string $channelId, string $event, array $payload): void
            {
                $this->spy->calls++;
            }
        };
    });

    config()->set('chatom.drivers.broadcast', 'spy');

    return $spy;
}

/**
 * Append a custom pipe to the END of the send pipeline so it runs INSIDE the
 * send transaction, after both PersistMessage (the message row) AND
 * TriggerWebhooks (the outbox row) have written. Used to model a mid-transaction
 * failure that must roll BOTH rows back together.
 *
 * @param  class-string<MessagePipe>  $pipe
 */
function appendSendPipe(string $pipe): void
{
    config()->set('chatom.pipeline.send_message', [
        ...config('chatom.pipeline.send_message'),
        $pipe,
    ]);
}

/**
 * A pipe that detonates inside the transaction once the message + outbox rows
 * exist. Appended last so the failure is strictly post-persist, post-outbox.
 */
final class BoomPipe implements MessagePipe
{
    public function handle(SendMessageData $data, Closure $next): mixed
    {
        throw new RuntimeException('boom inside the send transaction');
    }
}

/**
 * A pipe that snapshots the live message + outbox counts FROM INSIDE the send
 * transaction (it runs after TriggerWebhooks). The shared holder lets the test
 * confirm both rows really exist mid-transaction, so the post-rollback zero
 * counts are a genuine rollback rather than a write that never happened.
 */
final class CaptureInTxnCountsPipe implements MessagePipe
{
    /** @var object{messages: ?int, outbox: ?int} */
    public static object $seen;

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        self::$seen->messages = Message::query()->count();
        self::$seen->outbox = OutboxMessage::query()->count();

        return $next($data);
    }
}

// ---------------------------------------------------------------------------
// Atomicity / rollback — a failure inside the transaction after Persist must
// roll the message row AND the outbox row back together.
// ---------------------------------------------------------------------------

it('rolls back the message AND the outbox row together when the transaction fails after persist', function (): void {
    // Sanity-check the wiring: a row exists right up until the boom, so the
    // rollback (not a never-written row) is what produces the zero counts below.
    appendSendPipe(BoomPipe::class);

    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender);

    $data = new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'atomic or nothing',
    );

    expect(fn () => atomicityService()->send($data))
        ->toThrow(RuntimeException::class, 'boom inside the send transaction');

    // Both writes that happened inside the transaction were rolled back as a unit.
    expect(Message::query()->count())->toBe(0)
        ->and(OutboxMessage::query()->count())->toBe(0);
})->note('rollback modelled via a BoomPipe appended after PersistMessage + TriggerWebhooks, throwing inside DB::transaction');

it('persists the outbox row in the SAME transaction as the message before the boom', function (): void {
    // Proves the outbox write really happens before the failure point (so the
    // zero-outbox assertion above is a rollback, not a no-op). The capture pipe
    // runs after TriggerWebhooks and snapshots the live in-transaction counts.
    CaptureInTxnCountsPipe::$seen = (object) ['messages' => null, 'outbox' => null];

    appendSendPipe(CaptureInTxnCountsPipe::class);

    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender);

    atomicityService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'both rows live inside the txn',
    ));

    // Inside the transaction, after TriggerWebhooks, both rows were present.
    expect(CaptureInTxnCountsPipe::$seen->messages)->toBe(1)
        ->and(CaptureInTxnCountsPipe::$seen->outbox)->toBe(1);
});

// ---------------------------------------------------------------------------
// broadcast out of the box — the shipped default 'null' must just work with no
// config override. (This file sets no broadcast config of its own.)
// ---------------------------------------------------------------------------

it('sends with the shipped broadcast default (null) without any config override', function (): void {
    // Prove we really are on the packaged default, not a leaked override.
    expect(config('chatom.drivers.broadcast'))->toBe('null');

    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender);

    $message = atomicityService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'out of the box',
    ));

    expect($message->exists)->toBeTrue()
        ->and($message->status)->toBe(MessageStatus::Sent)
        ->and(Message::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// after-commit side-effects — the broadcast fan-out runs AFTER the commit on a
// successful send, and NOT AT ALL when the transaction rolls back.
// ---------------------------------------------------------------------------

it('runs the broadcast side-effect after commit on a successful send', function (): void {
    $spy = registerBroadcastSpy();

    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender);

    atomicityService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'fan me out',
    ));

    // The afterCommit callback fired once the send transaction committed.
    expect($spy->calls)->toBe(1);
});

it('does NOT run the broadcast side-effect when the transaction rolls back', function (): void {
    $spy = registerBroadcastSpy();
    appendSendPipe(BoomPipe::class);

    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender);

    expect(fn () => atomicityService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'never broadcast',
    )))->toThrow(RuntimeException::class);

    // The deferred broadcast was never flushed because the transaction rolled back.
    expect($spy->calls)->toBe(0)
        ->and(Message::query()->count())->toBe(0);
});

// ---------------------------------------------------------------------------
// rate-limit + idempotency precedence — an idempotent retry passes slow mode and
// returns the SAME message; a genuinely new send in the window is rejected.
// ---------------------------------------------------------------------------

it('lets an idempotent retry through slow mode and returns the same message', function (): void {
    // 'support' ships slow_mode_seconds = 5 and grants member send_message.
    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender, type: 'support');

    $payload = [
        'channelId' => (string) $channel->getKey(),
        'sender' => $sender,
        'body' => 'retry under slow mode',
        'clientMessageId' => 'cmid-retry',
    ];

    $first = atomicityService()->send(new SendMessageData(...$payload));

    // Same client_message_id, immediately — must NOT trip the rate limit, and
    // must return the original row (idempotent, race-safe short-circuit).
    $second = atomicityService()->send(new SendMessageData(...$payload));

    expect($second->getKey())->toBe($first->getKey())
        ->and(Message::query()->count())->toBe(1);
});

it('still rejects a genuinely new send inside the slow-mode window (control)', function (): void {
    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender, type: 'support');

    $first = atomicityService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'first',
        clientMessageId: 'cmid-A',
    ));

    expect($first->exists)->toBeTrue();

    // A DIFFERENT client_message_id immediately = a new attempt = rejected.
    expect(fn () => atomicityService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'too soon, new id',
        clientMessageId: 'cmid-B',
    )))->toThrow(RateLimitExceededException::class);

    // Only the first send made it through.
    expect(Message::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// race-safe idempotency — a row already present for this client_message_id is
// returned as-is, no duplicate insert.
// ---------------------------------------------------------------------------

it('returns the pre-existing row for a client_message_id without inserting a duplicate', function (): void {
    $sender = atomicitySender();
    $channel = atomicityChannelWithMember($sender);

    // A message already persisted for this idempotency key (e.g. by a racing
    // request that won the insert before this send arrives).
    $existing = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => $sender->getChatomId(),
        'type' => MessageType::Regular,
        'body' => 'already here',
        'status' => MessageStatus::Sent,
        'client_message_id' => 'cmid-race',
    ]);

    $result = atomicityService()->send(new SendMessageData(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: 'second arrival',
        clientMessageId: 'cmid-race',
    ));

    expect($result->getKey())->toBe($existing->getKey())
        // Body is the original winner's, not the retried payload — no overwrite.
        ->and($result->body)->toBe('already here')
        ->and(Message::query()->count())->toBe(1);
});
