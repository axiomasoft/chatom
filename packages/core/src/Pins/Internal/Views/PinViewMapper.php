<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Views;

use Chatom\Actors\Internal\Services\ActorRefs;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Pins\Data\PinView;
use Chatom\Pins\Models\Pin;
use Chatom\Spaces\Internal\ScopeResolver;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class PinViewMapper
{
    public function __construct(
        private ActorRefs $actors,
        private MessageViewMapper $messages,
        private ScopeResolver $scopes,
    ) {}

    public function map(Pin $pin, ?MessageView $messageView = null): PinView
    {
        $pinnedAt = $pin->getAttribute('pinned_at');

        return new PinView(
            id: (string) $pin->getKey(),
            channel: ChannelId::from($pin->getAttribute('channel_id')),
            message: MessageId::from($pin->getAttribute('message_id')),
            pinnedBy: $this->actors->fromStoredId($pin->getAttribute('pinned_by')),
            pinnedAt: $pinnedAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($pinnedAt)
                : new DateTimeImmutable('@0'),
            messageView: $pin->relationLoaded('message') && $pin->message !== null
                ? $messageView ?? $this->messages->map($pin->message, $this->scopes->spaceFromModel($pin->message), loadContributions: false)
                : null,
        );
    }

    /** @param list<Pin> $rows
     * @return list<PinView>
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

        return array_map(function (Pin $row) use ($messages): PinView {
            $view = $row->relationLoaded('message') && $row->message !== null
                ? $messages[$this->scopes->spaceIdFromModel($row->message)][(string) $row->message->getKey()] ?? null
                : null;

            return $this->map($row, $view);
        }, $rows);
    }
}
