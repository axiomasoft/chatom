<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Persistence;

use BackedEnum;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Config;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\RecoveryReader;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Models\Pin;
use Chatom\Reactions\Models\Reaction;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Chatom\Spaces\PanelTransaction;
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
    public function __construct(private PanelRegistry $panels) {}

    public function read(string $panelId, string $channelId, string $actorId, int $messageLimit): array
    {
        if (! $this->panels->has($panelId)) {
            return $this->emptyRead($panelId);
        }

        $panel = $this->panels->get($panelId);

        return PanelTransaction::connection($panel)->transaction(
            fn (): array => $this->readPanel($panel, $channelId, $actorId, $messageLimit),
        );
    }

    /** @return array<string, mixed> */
    private function readPanel(Panel $panel, string $channelId, string $actorId, int $messageLimit): array
    {
        $panelId = $panel->getId();
        $empty = $this->emptyRead($panelId);
        $channelModel = $this->model($panel, 'channel', 'channels');
        $memberModel = $this->model($panel, 'member', 'members');
        $messageModel = $this->model($panel, 'message', 'messages');
        $reactionModel = $this->model($panel, 'reaction', 'reactions');
        $pinModel = $this->model($panel, 'pin', 'pins');

        if (! $channelModel instanceof Channel || ! $memberModel instanceof ChannelMember
            || ! $messageModel instanceof Message || ! $reactionModel instanceof Reaction
            || ! $pinModel instanceof Pin) {
            throw new LogicException("Invalid recovery model map for panel [{$panelId}].");
        }

        $connection = PanelTransaction::connection($panel);
        $channelRow = $connection->table($panel->table('channels'))->where('id', $channelId)->first();

        /** @var Channel|null $channel */
        $channel = $channelRow === null ? null : $channelModel->newFromBuilder((array) $channelRow, $panel->connectionName());

        if ($channel === null || $channel->trashed()) {
            return $empty;
        }

        $members = $panel->featureEnabled('participants')
            ? $connection->table($panel->table('members'))->where('channel_id', $channelId)->get()->map(
                fn (object $row): ChannelMember => $memberModel->newFromBuilder((array) $row, $panel->connectionName()),
            )
            : new Collection;
        $actor = $members->first(
            fn (ChannelMember $member): bool => (string) $member->getAttribute('user_id') === $actorId && $member->left_at === null,
        );

        if ($actor === null) {
            return [...$empty, 'found' => true];
        }

        $limit = max(1, min($messageLimit, Config::paginationMax()));
        $messages = $connection->table($panel->table('messages'))
            ->where('channel_id', $channelId)
            ->orderByDesc('position')
            ->limit($limit + 1)
            ->get()->map(
                fn (object $row): Message => $messageModel->newFromBuilder((array) $row, $panel->connectionName()),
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

        $reactions = $visibleIds === [] || ! $panel->featureEnabled('reactions')
            ? []
            : $connection->table($panel->table('reactions'))->whereIn('message_id', $visibleIds)->get()->map(
                fn (object $row): array => [
                    'id' => (string) $row->id,
                    'message_id' => (string) $row->message_id,
                    'user_id' => (string) $row->user_id,
                    'emoji' => (string) $row->emoji,
                ],
            )->values()->all();

        $pins = $panel->featureEnabled('pins')
            ? $connection->table($panel->table('pins'))->where('channel_id', $channelId)->get()->map(
                fn (object $row): array => [
                    'id' => (string) $row->id,
                    'message_id' => (string) $row->message_id,
                ],
            )->values()->all()
            : [];

        $extensions = [];

        foreach ($projectedMessages as $row) {
            if ($row['visible'] !== true || ! is_array($row['content'])) {
                continue;
            }

            $extensions[] = [
                'message_id' => $row['id'],
                'revision' => $row['revision'],
                'content' => $row['content'],
            ];
        }

        $active = [];
        $removed = [];

        foreach ($members as $member) {
            if ($member->left_at !== null) {
                $removed[] = (string) $member->getAttribute('user_id');

                continue;
            }

            $role = $member->getAttribute('channel_role');

            $active[] = [
                'channel_id' => $channelId,
                'user_id' => (string) $member->getAttribute('user_id'),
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
            'panel_id' => $panelId,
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
            'removed_member_ids' => $removed,
            'messages' => $projectedMessages,
            'history_continuation' => $continuation,
            'reactions' => $reactions,
            'pins' => $pins,
            'extensions' => $extensions,
            'viewer_read_position' => $actor->last_read_position !== null ? (int) $actor->last_read_position : null,
            'high_position' => $high,
        ];
    }

    private function model(Panel $panel, string $entity, string $table): Model
    {
        $class = $panel->model($entity);
        $model = new $class;
        $model->setConnection($panel->connectionName());
        $model->setTable($panel->table($table));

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

        return [
            'id' => (string) $message->getKey(),
            'channel_id' => (string) $message->getAttribute('channel_id'),
            'sender_id' => (string) $message->getAttribute('sender_id'),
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

    private function timestamp(Model $message, string $attribute): ?string
    {
        $value = $message->getAttribute($attribute);

        return $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyRead(string $panelId): array
    {
        return [
            'found' => false,
            'panel_id' => $panelId,
            'active_member' => false,
            'channel' => null,
            'members' => [],
            'removed_member_ids' => [],
            'messages' => [],
            'history_continuation' => null,
            'reactions' => [],
            'pins' => [],
            'extensions' => [],
            'viewer_read_position' => null,
            'high_position' => 0,
        ];
    }
}
