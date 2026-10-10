<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Performance;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Forum\Internal\Models\ForumChannel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Ranking\Internal\Enums\ForumFeedSort;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Reactions\Models\Reaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Deterministic CI-scale shapes for the query-budget tests. Cardinality is named; these are not
 * production SLOs and are not a 10M-row laptop stand-in.
 */
final class PerformanceDataset
{
    public const ID = 'DS-CI-CORE';

    public const ACTOR = 'aa010000-0000-4000-8000-000000000001';

    public const PEER = 'aa010000-0000-4000-8000-000000000002';

    public const CHANNEL_COUNT = 40;

    public const HISTORY_COUNT = 120;

    public const MEMBER_COUNT = 80;

    public const FORUM_TOPIC_COUNT = 40;

    public const PIN_COUNT = 12;

    public const OUTBOX_COUNT = 40;

    public const PAGE = 20;

    /** Other users' channels {@see seedBackground()} adds; each carries three messages, pins and attachments. */
    public const BACKGROUND_CHANNELS = 400;

    public Channel $hotChannel;

    public Channel $rosterChannel;

    public Message $hotLatest;

    public function seed(): void
    {
        $now = Carbon::parse('2026-09-25 12:00:00');
        Carbon::setTestNow($now);

        $this->hotChannel = $this->makeChannel(suffix: 'hot', at: $now);
        $this->rosterChannel = $this->makeChannel(suffix: 'roster', at: $now);
        $this->seat(channel: $this->hotChannel, userId: self::ACTOR, role: MemberRole::Owner);
        $this->seat(channel: $this->rosterChannel, userId: self::ACTOR, role: MemberRole::Owner);

        for ($i = 0; $i < self::CHANNEL_COUNT; $i++) {
            $channel = $this->makeChannel(suffix: 'list-'.$i, at: $now->copy()->addSeconds($i));
            $this->seat(channel: $channel, userId: self::ACTOR, role: MemberRole::Member);
        }

        $this->hotLatest = $this->insertMessages(
            channel: $this->hotChannel,
            count: self::HISTORY_COUNT,
            senderId: self::PEER,
        );

        for ($i = 0; $i < self::MEMBER_COUNT; $i++) {
            $this->seat(
                channel: $this->rosterChannel,
                userId: fakeId('perf-member-'.$i),
                role: MemberRole::Member,
            );
        }

        $this->seedPins();
        $this->seedReactionsAndPoll();
        $this->seedForum();
        $this->seedOutbox();
    }

    /**
     * Rows that real tables carry next to the queried ones: other users' channels with members, messages and pins,
     * dispatched outbox rows, attached and in-flight attachments, finished, leased and scheduled webhook deliveries.
     * None of them matches an owner query of this dataset; they give MySQL the selectivity at which it seeks.
     */
    public function seedBackground(): void
    {
        $now = now();
        $channels = $members = $messages = $pins = $outbox = $attachments = $deliveries = [];

        for ($c = 0; $c < self::BACKGROUND_CHANNELS; $c++) {
            $channelId = fakeId('perf-bg-channel-'.$c);
            $userId = fakeId('perf-bg-user-'.$c);
            $channels[] = [
                'id' => $channelId, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $userId,
                'next_message_position' => 3, 'last_message_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ];
            $members[] = [
                'id' => fakeId('perf-bg-member-'.$c), 'channel_id' => $channelId, 'actor_type' => 'user', 'actor_id' => $userId,
                'channel_role' => MemberRole::Owner->value, 'joined_at' => $now, 'notifications' => true, 'created_at' => $now, 'updated_at' => $now,
            ];

            for ($m = 0; $m < 3; $m++) {
                $messageId = fakeId("perf-bg-msg-{$c}-{$m}");
                $messages[] = [
                    'id' => $messageId, 'channel_id' => $channelId, 'position' => $m + 1, 'position_source' => PositionSource::Commit->value,
                    'revision' => 1, 'sender_type' => 'user', 'sender_id' => $userId, 'type' => MessageType::Regular->value,
                    'body' => 'background '.$m, 'status' => MessageStatus::Sent->value, 'silent' => false, 'created_at' => $now, 'updated_at' => $now,
                ];
                $pins[] = [
                    'id' => fakeId("perf-bg-pin-{$c}-{$m}"), 'channel_id' => $channelId, 'message_id' => $messageId,
                    'pinned_by_type' => 'user', 'pinned_by_id' => $userId, 'pinned_at' => $now,
                ];
                $attachments[] = [
                    'id' => fakeId("perf-bg-attachment-{$c}-{$m}"), 'message_id' => $messageId, 'channel_id' => $channelId,
                    'type' => 'file', 'url' => 'https://files.test/'.$c.'/'.$m, 'size_bytes' => 1024, 'state' => 'finalized', 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            // An upload in flight: unattached, but younger than any sweep cutoff.
            $attachments[] = [
                'id' => fakeId('perf-bg-upload-'.$c), 'message_id' => null, 'channel_id' => $channelId,
                'type' => 'file', 'url' => 'https://files.test/upload/'.$c, 'size_bytes' => 1024, 'state' => 'staging', 'created_at' => $now, 'updated_at' => $now,
            ];
            $outbox[] = [
                'id' => fakeId('perf-bg-outbox-'.$c), 'event_id' => 'perf-bg-event-'.$c, 'space' => 'default', 'event' => 'message.sent',
                'payload' => '{}', 'available_at' => $now->copy()->subHour(), 'status' => 'dispatched', 'attempts' => 1,
                'created_at' => $now, 'updated_at' => $now,
            ];
        }

        $endpointId = fakeId('perf-bg-endpoint');
        DB::table($this->table('webhook_endpoints'))->insert([
            'id' => $endpointId, 'url' => 'https://hooks.test/perf', 'events' => '["*"]', 'signing_secret' => 'unused', 'space' => 'default',
            'created_at' => $now, 'updated_at' => $now,
        ]);

        foreach (['delivered' => [null, null], 'leased' => [null, 'lease'], 'retryable' => ['retry', null]] as $status => [$retry, $lease]) {
            for ($i = 0; $i < self::BACKGROUND_CHANNELS; $i++) {
                $deliveries[] = [
                    'id' => fakeId("perf-bg-delivery-{$status}-{$i}"), 'endpoint_id' => $endpointId, 'event' => 'message.sent', 'payload' => '{}',
                    'status' => $status, 'attempts' => 1,
                    // Scheduled retries and live leases end in the future: none of them is due yet.
                    'next_retry_at' => $retry === null ? null : $now->copy()->addHour(),
                    'lease_token' => $lease === null ? null : 'perf-lease-'.$i,
                    'lease_expires_at' => $lease === null ? null : $now->copy()->addHour(),
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }

        foreach (['channels' => $channels, 'members' => $members, 'messages' => $messages, 'pins' => $pins, 'outbox' => $outbox, 'attachments' => $attachments, 'webhook_deliveries' => $deliveries] as $logical => $rows) {
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table($this->table($logical))->insert($chunk);
            }
        }
    }

    public function channels(): ChannelRepository
    {
        return app(ChannelRepository::class);
    }

    public function messages(): MessageRepository
    {
        return app(MessageRepository::class);
    }

    public function pollHandler(): PollHandler
    {
        return app(PollHandler::class);
    }

    private function table(string $logical): string
    {
        return app(StorageSettings::class)->table($logical);
    }

    private function makeChannel(string $suffix, Carbon $at): Channel
    {
        return Channel::query()->create([
            'id' => fakeId('perf-channel-'.$suffix),
            'type' => 'messaging',
            'created_by_type' => 'user', 'created_by_id' => self::ACTOR,
            'last_message_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function seat(Channel $channel, string $userId, MemberRole $role): ChannelMember
    {
        return ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $userId,
            'channel_role' => $role,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    private function insertMessages(Channel $channel, int $count, string $senderId): Message
    {
        $channelId = (string) $channel->getKey();
        $now = now();
        $rows = [];
        $lastId = fakeId('perf-msg-'.($count - 1));

        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'id' => fakeId('perf-msg-'.$i),
                'channel_id' => $channelId,
                'position' => $i + 1,
                'position_source' => PositionSource::Commit->value,
                'revision' => 1,
                'sender_type' => 'user',
                'sender_id' => $senderId,
                'type' => MessageType::Regular->value,
                'body' => 'needle body '.$i,
                'status' => MessageStatus::Sent->value,
                'silent' => false,
                'created_at' => $now->copy()->addSeconds($i),
                'updated_at' => $now->copy()->addSeconds($i),
            ];
        }

        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table((new (app(StorageSettings::class)->model('message')))->getTable())->insert($chunk);
        }

        $channel->forceFill([
            'last_message_id' => $lastId,
            'last_message_at' => $now->copy()->addSeconds($count - 1),
            'next_message_position' => $count,
        ])->save();

        return Message::query()->findOrFail($lastId);
    }

    private function seedPins(): void
    {
        $channelId = (string) $this->hotChannel->getKey();

        for ($i = 0; $i < self::PIN_COUNT; $i++) {
            Pin::query()->create([
                'channel_id' => $channelId,
                'message_id' => fakeId('perf-msg-'.$i),
                'pinned_by_type' => 'user',
                'pinned_by_id' => self::ACTOR,
                'pinned_at' => now()->addSeconds($i),
            ]);
        }
    }

    private function seedReactionsAndPoll(): void
    {
        $messageId = fakeId('perf-msg-0');

        Reaction::query()->create([
            'message_id' => $messageId,
            'actor_type' => 'user', 'actor_id' => self::ACTOR,
            'emoji' => '👍',
        ]);

        $instance = PollExtension::query()->create([
            'instance_id' => 'perf-poll',
            'message_id' => $messageId,
            'version' => 1,
            'data' => ['tallies' => ['A' => 1], 'totalVotes' => 1],
        ]);

        PollVote::query()->create([
            'poll_instance_id' => $instance->getKey(),
            'actor_type' => 'user', 'actor_id' => self::ACTOR,
            'option_id' => 'A',
        ]);
    }

    private function seedForum(): void
    {
        $now = now();

        for ($i = 0; $i < self::FORUM_TOPIC_COUNT; $i++) {
            $channel = ForumChannel::query()->create([
                'id' => fakeId('perf-forum-ch-'.$i),
                'type' => 'forum_topic',
                'created_by_type' => 'user', 'created_by_id' => self::ACTOR,
                'last_message_at' => $now->copy()->addSeconds($i),
            ]);
            ForumMember::query()->create([
                'channel_id' => $channel->getKey(),
                'actor_type' => 'user', 'actor_id' => self::ACTOR,
                'channel_role' => MemberRole::Owner,
                'joined_at' => $now,
                'notifications' => true,
            ]);
            $message = ForumMessage::query()->create([
                'id' => fakeId('perf-forum-msg-'.$i),
                'channel_id' => $channel->getKey(),
                'sender_type' => 'user', 'sender_id' => self::ACTOR,
                'type' => MessageType::Regular->value,
                'status' => MessageStatus::Sent->value,
                'body' => 'forum needle '.$i,
                'position' => 1,
                'position_source' => PositionSource::Commit->value,
            ]);
            $score = (float) (self::FORUM_TOPIC_COUNT - $i);
            ForumTopic::query()->create([
                'channel_id' => $channel->getKey(),
                'slug' => 'perf-topic-'.$i,
                'first_message_id' => $message->getKey(),
                'forum_mode' => 'flat',
                'hot_score' => $score,
                'top_score' => $score,
                'hot_rank_key' => ForumRankKey::fromFloat($score),
                'top_rank_key' => ForumRankKey::fromFloat($score),
            ]);
            ForumSearchDocument::query()->create([
                'message_id' => $message->getKey(),
                'channel_id' => $channel->getKey(),
                'author_type' => 'user', 'author_id' => self::ACTOR,
                'body_text' => 'forum needle '.$i,
                'created_at' => $now->copy()->addSeconds($i),
            ]);
        }
    }

    private function seedOutbox(): void
    {
        $now = now();
        $rows = [];

        for ($i = 0; $i < self::OUTBOX_COUNT; $i++) {
            $rows[] = [
                'id' => fakeId('perf-outbox-'.$i),
                'event_id' => 'perf-event-'.$i,
                'space' => 'default',
                'event' => 'message.sent',
                'payload' => json_encode(['i' => $i], JSON_THROW_ON_ERROR),
                'available_at' => $now->copy()->subMinute(),
                'status' => 'open',
                'attempts' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::table('chatom_outbox')->insert($rows);
    }

    public static function forumSort(): ForumFeedSort
    {
        return ForumFeedSort::Hot;
    }
}
