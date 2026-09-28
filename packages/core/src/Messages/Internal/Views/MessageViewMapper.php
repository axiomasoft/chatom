<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Views;

use Chatom\Actors\Internal\Services\ActorRefs;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\MessageExtensionResolver;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Reactions\Internal\Views\ReactionViewMapper;
use Chatom\Spaces\Space;
use DateTimeImmutable;
use DateTimeInterface;

final readonly class MessageViewMapper
{
    public function __construct(
        private ActorRefs $actors,
        private ReactionViewMapper $reactions,
        private MessageExtensionResolver $nodes,
    ) {}

    public function map(Message $message, Space $space): MessageView
    {
        $message->loadMissing(LegacyRegistration::messageEagerLoads(app(), $space));
        $content = $message->getAttribute('content');
        $summary = $message->getAttribute('reaction_summary');

        return new MessageView(
            id: MessageId::from($message->getKey()),
            channel: ChannelId::from($message->getAttribute('channel_id')),
            sender: $this->actors->fromStoredId($message->getAttribute('sender_id')),
            type: $message->type,
            status: $message->status,
            content: MessageDocument::fromArray(is_array($content) ? $content : ['type' => 'doc', 'content' => []]),
            body: (string) $message->getAttribute('body'),
            silent: (bool) $message->getAttribute('silent'),
            replyTo: $this->id($message->getAttribute('reply_to_id')),
            parent: $this->id($message->getAttribute('parent_id')),
            replyCount: (int) $message->getAttribute('reply_count'),
            reactions: $this->reactions->summary(is_array($summary) ? $summary : []),
            clientMessageId: $this->nullableString($message->getAttribute('client_message_id')),
            position: (int) $message->getAttribute('position'),
            revision: (int) $message->getAttribute('revision'),
            extraData: $this->array($message->getAttribute('extra_data')),
            nodes: $this->nodes->resolve(message: $message, space: $space->getId()),
            contributions: $this->contributions($message),
            extra: [],
            editedAt: $this->date($message->getAttribute('edited_at')),
            createdAt: $this->date($message->getAttribute('created_at')) ?? new DateTimeImmutable('@0'),
            updatedAt: $this->date($message->getAttribute('updated_at')) ?? new DateTimeImmutable('@0'),
        );
    }

    private function id(mixed $value): ?MessageId
    {
        return is_string($value) || is_int($value) ? MessageId::from($value) : null;
    }

    private function date(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeInterface ? DateTimeImmutable::createFromInterface($value) : null;
    }

    /** @return array<string, mixed> */
    private function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** @return array<string, mixed> */
    private function contributions(Message $message): array
    {
        $fields = [];

        foreach (LegacyRegistration::messageContributions(app()) as $contribution) {
            $fields = array_merge($fields, $contribution->viewFields($message));
        }

        return $fields;
    }
}
