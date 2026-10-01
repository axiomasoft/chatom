<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Poll\PollServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

function vpActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string|int $id) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Viewer '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

/**
 * A messaging channel with an active Member membership for every given actor identifier.
 *
 * @param  array<int, string>  $memberIds
 */
function vpChannel(array $memberIds): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => $memberIds[0] ?? 'ee243325-9b0f-e399-b40e-81d2c98a38b6',
    ]);

    foreach ($memberIds as $userId) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'user_type' => 'user', 'user_id' => $userId,
            'channel_role' => MemberRole::Member,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

function vpService(): MessageService
{
    return app(MessageService::class);
}

/**
 * Send a plain message (no extension node) in the channel.
 */
function vpPlainMessage(Channel $channel, Actor $sender, string $body = 'plain post'): Message
{
    return vpService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: $body,
    ));
}

/**
 * Send a message carrying a single chatom.poll node and return it.
 *
 * @param  array<int, array{id: string, label: string}>  $options
 */
function vpPollMessage(
    Channel $channel,
    Actor $sender,
    string $instanceId = 'poll-1',
    bool $allowMultiselect = false,
    array $options = [
        ['id' => 'A', 'label' => 'Apple'],
        ['id' => 'B', 'label' => 'Banana'],
    ],
    ?string $space = null,
): Message {
    return vpService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        space: $space,
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => PollServiceProvider::SLUG,
                    'instanceId' => $instanceId,
                    'version' => 1,
                    'fallbackText' => '[poll]',
                    'data' => [
                        'question' => 'Pick',
                        'options' => $options,
                        'allowMultiselect' => $allowMultiselect,
                    ],
                ],
            ]],
        ]),
    ));
}

/**
 * Cast a vote for the actor on the poll instance via the real action
 * endpoint (the only write path; viewer_state must then surface on READ).
 *
 * @param  string|array<int, string>  $value
 */
function vpVote(Message $message, string $instanceId, string|array $value, string $actor, string $key, ?string $space = null): TestResponse
{
    $payload = ['action_id' => 'vote', 'value' => $value, 'idempotency_key' => $key];

    if ($space !== null) {
        $payload['space'] = $space;
    }

    return test()->postJson(
        route('chatom.nodes.actions', ['message' => $message->getKey(), 'instance' => $instanceId]),
        $payload,
        ['X-Chatom-Actor' => $actor],
    );
}

/**
 * GET channel history as a viewer.
 */
function vpHistory(Channel $channel, string $actor, string $query = ''): TestResponse
{
    return test()->getJson(
        route('chatom.messages.index', ['channel' => $channel->getKey()]).$query,
        ['X-Chatom-Actor' => $actor],
    );
}

/**
 * Plant a member's watermark deterministically for a given moment. The overlay
 * derives `read` from last_read_position (countUnread's reference), so we resolve the
 * cursor the way a real markRead would: the latest channel message at or before
 * $readAt sets both last_read_message_id and last_read_position. Null $readAt clears
 * the mark (a never-read member).
 */
function vpSetCursor(Channel $channel, string $userId, ?Carbon $readAt): void
{
    $member = ChannelMember::query()
        ->where('channel_id', $channel->getKey())
        ->where('user_id', $userId)
        ->firstOrFail();

    $cursorMessageId = null;
    $cursorPosition = null;

    if ($readAt !== null) {
        $cursor = Message::query()
            ->where('channel_id', $channel->getKey())
            ->where('created_at', '<=', $readAt)
            ->orderByDesc('position')
            ->orderByDesc((new (app(StorageSettings::class)->model('message')))->getKeyName())
            ->first();

        if ($cursor instanceof Message) {
            $cursorMessageId = $cursor->getKey();
            $cursorPosition = (int) $cursor->getAttribute('position');
        }
    }

    $member->forceFill([
        'last_read_message_id' => $cursorMessageId,
        'last_read_position' => $cursorPosition,
        'last_read_at' => $readAt,
    ])->save();
}

/**
 * Send a plain message with an explicit created_at so a page carries messages at
 * distinct, orderable moments the cursor can straddle.
 */
function vpMessageAt(Channel $channel, Actor $sender, Carbon $at, string $body = 'post'): Message
{
    Carbon::setTestNow($at);

    $message = vpPlainMessage($channel, $sender, body: $body);

    Carbon::setTestNow();

    return $message;
}

/**
 * The history `data` entry for a message id.
 *
 * @return array<string, mixed>|null
 */
function vpEntry(TestResponse $response, string $messageId): ?array
{
    foreach ((array) $response->json('data') as $entry) {
        if ((string) ($entry['id'] ?? '') === $messageId) {
            return $entry;
        }
    }

    return null;
}

/**
 * Count the DB queries a single GET history request issues for the given viewer.
 */
function vpCountHistoryQueries(Channel $channel, string $actor): int
{
    $queries = 0;
    $listener = function () use (&$queries): void {
        $queries++;
    };

    DB::listen($listener);
    vpHistory($channel, $actor)->assertOk();

    return $queries;
}
