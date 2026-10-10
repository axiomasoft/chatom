<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : rstateActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return rstateActor((string) $id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function rstateActor(string $id = '4ead0000-0004-4000-8000-000000000004'): Actor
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
            return 'Reader';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function rstateChannel(): Channel
{
    return Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => '4ead0000-0000-4000-8000-000000000000',
    ]);
}

function rstateMember(Channel $channel, string $userId): ChannelMember
{
    return ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $userId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

function rstateMessage(Channel $channel, string $senderId, string $body): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'body' => $body,
        'status' => MessageStatus::Sent,
        'silent' => false,
    ]);
}

/**
 * The private mark moves only forward. An older target does not rewind it, and
 * an unknown up_to is not treated as the latest message.
 */
it('REG-N04: markRead is monotonic and unknown up_to does not become latest', function (): void {
    $channel = rstateChannel();
    $readerId = '4ead0000-0004-4000-8000-000000000004';
    $member = rstateMember($channel, $readerId);
    $senderId = '4ead0000-5e0d-4000-8000-000000000001';

    Carbon::setTestNow('2026-09-23 10:00:00');
    $older = rstateMessage($channel, $senderId, 'older');
    Carbon::setTestNow('2026-09-23 10:00:01');
    $newer = rstateMessage($channel, $senderId, 'newer');

    $service = app(ReadReceiptService::class);
    $reader = rstateActor($readerId);
    $service->markRead($channel, $reader, $newer);
    $service->markRead($channel, $reader, $older);
    $member->refresh();

    expect((string) $member->last_read_message_id)->toBe((string) $newer->getKey());

    $member->forceFill([
        'last_read_message_id' => null,
        'last_read_at' => null,
        'last_read_position' => null,
    ])->save();

    $this->postJson(
        route('chatom.reads.store', ['channel' => $channel->getKey()]),
        ['up_to' => '00000000-0000-4000-8000-ffffffffffff'],
        ['X-Chatom-Actor' => $readerId],
    )->assertSuccessful();

    $member->refresh();

    expect($member->last_read_message_id)->toBeNull();
});

/**
 * readBy follows the cursor identity, not mark-read wall time versus created_at.
 */
it('REG-CH-008: readBy uses the cursor identity rather than created_at', function (): void {
    $channel = rstateChannel();
    $readerId = '4ead0000-0008-4000-8000-000000000008';
    rstateMember($channel, $readerId);
    $senderId = '4ead0000-5e0d-4000-8000-000000000008';

    Carbon::setTestNow('2026-09-23 10:00:00');
    $older = rstateMessage($channel, $senderId, 'older');
    Carbon::setTestNow('2026-09-23 10:00:01');
    $newer = rstateMessage($channel, $senderId, 'newer');
    Carbon::setTestNow('2026-09-23 12:00:00');

    app(ReadReceiptService::class)->markRead($channel, rstateActor($readerId), $older);

    $readNewer = app(ReadReceiptService::class)->readBy($newer)
        ->pluck('actor_id')
        ->map(fn (mixed $id): string => (string) $id)
        ->all();

    expect($readNewer)->toBe([]);
});
