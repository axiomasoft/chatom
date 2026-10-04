<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use BackedEnum;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Actors\Exceptions\UnknownActorTypeException;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Internal\Contracts\RecoveryReader;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Authoritative current projection for one channel. Soft-deleted messages stay
 * as tombstones without body. Hidden moderation rows omit content. The history
 * continuation is the oldest included position, not a read mark or checkpoint.
 */
final readonly class EloquentRecoveryReader implements RecoveryReader
{
    public function __construct(
        private SpaceTransactions $transactions, private SpaceRegistry $spaces, private PaginationLimits $pagination,
        private ActorDirectory $actors) {}

    public function read(string $spaceId, string $channelId, ActorRef $actorId, int $messageLimit): array
    {
        if (! $this->spaces->has($spaceId)) {
            return $this->emptyRead($spaceId);
        }

        $space = $this->spaces->get($spaceId);

        return $this->transactions->run($space->spaceId(),
            fn (): array => $this->readSpace($space, $channelId, $actorId, $messageLimit),
        );
    }

    /** @return array<string, mixed> */
    private function readSpace(Space $space, string $channelId, ActorRef $actorId, int $messageLimit): array
    {
        $spaceId = $space->getId();
        $empty = $this->emptyRead($spaceId);
        $channelModel = $this->model($space, 'channel', 'channels');
        $memberModel = $this->model($space, 'member', 'members');
        $messageModel = $this->model($space, 'message', 'messages');
        $reactionModel = $this->model($space, 'reaction', 'reactions');
        $pinModel = $this->model($space, 'pin', 'pins');

        if (! $channelModel instanceof Channel || ! $memberModel instanceof ChannelMember
            || ! $messageModel instanceof Message || ! $reactionModel instanceof Reaction
            || ! $pinModel instanceof Pin) {
            throw new LogicException("Invalid recovery model map for space [{$spaceId}].");
        }

        $connection = $this->transactions->connection($space->spaceId());
        $channelRow = $connection->table($space->table('channels'))->where('id', $channelId)->first();

        /** @var Channel|null $channel */
        $channel = $channelRow === null ? null : $channelModel->newFromBuilder((array) $channelRow, $space->connectionName());

        if ($channel === null || $channel->trashed()) {
            return $empty;
        }

        $members = $space->featureEnabled('members')
            ? $connection->table($space->table('members'))->where('channel_id', $channelId)->get()->map(
                fn (object $row): ChannelMember => $memberModel->newFromBuilder((array) $row, $space->connectionName()),
            )
            : new Collection;
        $actor = $members->first(
            fn (ChannelMember $member): bool => ActorRef::of((string) $member->getAttribute('user_type'), (string) $member->getAttribute('user_id'))->equals($actorId) && $member->left_at === null,
        );

        if ($actor === null) {
            return [...$empty, 'found' => true];
        }

        $limit = max(1, min($messageLimit, $this->pagination->maxLimit));
        $messages = $connection->table($space->table('messages'))
            ->where('channel_id', $channelId)
            ->orderByDesc('position')
            ->limit($limit + 1)
            ->get()->map(
                fn (object $row): Message => $messageModel->newFromBuilder((array) $row, $space->connectionName()),
            );

        $continuation = null;

        if ($messages->count() > $limit) {
            $oldest = $messages->pop();
            $continuation = $oldest !== null ? (string) $oldest->position : null;
        }

        $visibleIds = [];
        $projectedMessages = [];
        $high = 0;

        foreach ($messages as $message) {
            $high = max($high, (int) $message->position);
            $row = $this->messageRow($message);
            $projectedMessages[] = $row;

            if ($row['visible'] === true) {
                $visibleIds[] = (string) $message->getKey();
            }
        }

        $reactions = $visibleIds === [] || ! $space->featureEnabled('reactions')
            ? []
            : $connection->table($space->table('reactions'))->whereIn('message_id', $visibleIds)->get()->map(
                fn (object $row): array => [
                    'id' => (string) $row->id,
                    'message_id' => (string) $row->message_id,
                    'reactor' => ['type' => (string) $row->user_type, 'id' => (string) $row->user_id],
                    'emoji' => (string) $row->emoji,
                ],
            )->values()->all();

        $pins = $space->featureEnabled('pins')
            ? $connection->table($space->table('pins'))->where('channel_id', $channelId)->get()->map(
                fn (object $row): array => [
                    'id' => (string) $row->id,
                    'message_id' => (string) $row->message_id,
                ],
            )->values()->all()
            : [];

        $nodes = [];

        foreach ($projectedMessages as $row) {
            if ($row['visible'] !== true || ! is_array($row['content'])) {
                continue;
            }

            $nodes[] = [
                'message_id' => $row['id'],
                'revision' => $row['revision'],
                'content' => $row['content'],
            ];
        }

        $active = [];
        $removed = [];

        foreach ($members as $member) {
            if ($member->left_at !== null) {
                $removed[] = ['type' => (string) $member->getAttribute('user_type'), 'id' => (string) $member->getAttribute('user_id')];

                continue;
            }

            $role = $member->getAttribute('channel_role');

            $active[] = [
                'channel_id' => $channelId,
                'member' => ['type' => (string) $member->getAttribute('user_type'), 'id' => (string) $member->getAttribute('user_id')],
                'role' => $role instanceof MemberRole ? $role->value : (string) $role,
                'revision' => (int) $member->revision,
                'unread_count' => (int) $member->unread_count,
                'notifications' => (bool) $member->notifications,
                'joined_at' => $member->joined_at->toIso8601String(),
                'left_at' => null,
                'muted_until' => $member->muted_until?->toIso8601String(),
                'last_read_at' => $member->last_read_at?->toIso8601String(),
                'last_read_message_id' => $member->getAttribute('last_read_message_id') !== null ? (string) $member->getAttribute('last_read_message_id') : null,
            ];
        }

        return [
            'found' => true,
            'space' => $spaceId,
            'active_member' => true,
            'channel' => [
                'id' => (string) $channel->getKey(),
                'type' => (string) $channel->type,
                'name' => $channel->name,
                'revision' => (int) $channel->revision,
                'frozen' => (bool) $channel->frozen,
                'member_count' => (int) $channel->member_count,
                'settings' => $channel->settings,
                'extra_data' => $channel->getAttribute('extra_data'),
                'last_message_at' => $channel->last_message_at?->toIso8601String(),
                'archived_at' => $channel->archived_at?->toIso8601String(),
                'created_at' => $this->timestamp($channel, 'created_at'),
                'updated_at' => $this->timestamp($channel, 'updated_at'),
            ],
            'members' => $active,
            'removed_members' => $removed,
            'messages' => $projectedMessages,
            'history_continuation' => $continuation,
            'reactions' => $reactions,
            'pins' => $pins,
            'nodes' => $nodes,
            'viewer_read_position' => $actor->last_read_position !== null ? (int) $actor->last_read_position : null,
            'high_position' => $high,
        ];
    }

    private function model(Space $space, string $entity, string $table): Model
    {
        $class = $space->model($entity);
        $model = new $class;
        $model->setConnection($space->connectionName());
        $model->setTable($space->table($table));

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function messageRow(Message $message): array
    {
        $deleted = $message->trashed();
        $rawStatus = $message->getAttribute('status');
        $status = $rawStatus instanceof MessageStatus ? $rawStatus : MessageStatus::tryFrom((string) $rawStatus);
        $hidden = $status instanceof MessageStatus && $status->isHiddenFromStream();
        $visible = ! $deleted && ! $hidden;
        $sender = ActorRef::of((string) $message->getAttribute('sender_type'), (string) $message->getAttribute('sender_id'));

        return [
            'id' => (string) $message->getKey(),
            'channel_id' => (string) $message->getAttribute('channel_id'),
            'sender' => ['type' => $sender->type, 'id' => $sender->id],
            'sender_kind' => $this->senderKind($sender)?->value,
            'type' => $message->getAttribute('type') instanceof BackedEnum ? $message->getAttribute('type')->value : (string) $message->getAttribute('type'),
            'status' => $status->value,
            'created_at' => $this->timestamp($message, 'created_at'),
            'updated_at' => $this->timestamp($message, 'updated_at'),
            'edited_at' => $message->edited_at?->toIso8601String(),
            'silent' => (bool) $message->silent,
            'reply_to_id' => $message->getAttribute('reply_to_id') !== null ? (string) $message->getAttribute('reply_to_id') : null,
            'parent_id' => $message->getAttribute('parent_id') !== null ? (string) $message->getAttribute('parent_id') : null,
            'reply_count' => (int) $message->reply_count,
            'client_message_id' => $message->client_message_id,
            'extra_data' => $message->getAttribute('extra_data'),
            'position' => (int) $message->position,
            'revision' => (int) $message->revision,
            'visible' => $visible,
            'deleted' => $deleted,
            'body' => $visible ? $message->body : null,
            'content' => $visible ? $message->content : null,
        ];
    }

    private function senderKind(ActorRef $sender): ?ActorKind
    {
        try {
            return $this->actors->kindOf($sender);
        } catch (UnknownActorTypeException) {
            return null;
        }
    }

    private function timestamp(Model $message, string $attribute): ?string
    {
        $value = $message->getAttribute($attribute);

        return $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyRead(string $spaceId): array
    {
        return [
            'found' => false,
            'space' => $spaceId,
            'active_member' => false,
            'channel' => null,
            'members' => [],
            'removed_members' => [],
            'messages' => [],
            'history_continuation' => null,
            'reactions' => [],
            'pins' => [],
            'nodes' => [],
            'viewer_read_position' => null,
            'high_position' => 0,
        ];
    }
}
