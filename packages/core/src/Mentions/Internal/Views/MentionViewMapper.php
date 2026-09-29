<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Views;

use Chatom\Actors\Internal\Services\ActorRefs;
use Chatom\Channels\Data\ChannelId;
use Chatom\Mentions\Data\MentionView;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Spaces\Internal\ScopeResolver;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class MentionViewMapper
{
    public function __construct(
        private ActorRefs $actors,
        private MessageViewMapper $messages,
        private ScopeResolver $scopes,
    ) {}

    public function map(Mention $mention, ?MessageView $messageView = null): MentionView
    {
        $messageLoaded = $mention->relationLoaded('message');
        $message = $messageLoaded ? $mention->message : $mention->message()->firstOrFail();
        $createdAt = $mention->getAttribute('created_at');

        return new MentionView(
            id: (string) $mention->getKey(),
            message: MessageId::from($mention->getAttribute('message_id')),
            channel: ChannelId::from($message->getAttribute('channel_id')),
            mentioned: $this->actors->fromStoredId($mention->getAttribute('user_id')),
            createdAt: $createdAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($createdAt)
                : new DateTimeImmutable('@0'),
            messageView: $messageLoaded && $message !== null
                ? $messageView ?? $this->messages->map($mention->message, $this->scopes->spaceFromModel($mention->message), loadContributions: false)
                : null,
        );
    }

    /** @param list<Mention> $rows
     * @return list<MentionView>
     */
    public function mapMany(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            if ($row->relationLoaded('message') && $row->message !== null) {
                $space = $this->scopes->spaceIdFromModel($row->message);
                $groups[$space][(string) $row->message->getKey()] = $row->message;
            }
        }
        $messages = [];
        foreach ($groups as $space => $group) {
            $messages[$space] = $this->messages->mapMany(array_values($group), $this->scopes->space($space), loadContributions: false);
        }

        return array_map(function (Mention $row) use ($messages): MentionView {
            $view = $row->relationLoaded('message') && $row->message !== null
                ? $messages[$this->scopes->spaceIdFromModel($row->message)][(string) $row->message->getKey()] ?? null
                : null;

            return $this->map($row, $view);
        }, $rows);
    }
}
