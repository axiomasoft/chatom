<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Support\Internal\Values;

/**
 * A reply or thread parent must be a message of the same channel. Without this check any id was stored verbatim: a
 * sender could anchor a message to a message of a channel they cannot read, and a malformed id reached the uuid column
 * as a driver error. Soft-deleted targets stay valid so a reply racing a delete is not rejected.
 *
 * A parent additionally needs threads on both the channel type and the space (`threads_disabled` otherwise, checked
 * before the parent is looked up). The stage derives the thread root from the parent it validated and carries it on
 * the command: root = parent's root, or the parent itself when it is top-level. reply_to is independent of threads.
 */
final readonly class ValidateReferences implements Stage
{
    public function __construct(
        private MessageRepository $messages,
        private ChannelTypeRegistry $types,
        private SpaceDefinitions $spaces,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($data->replyToId !== null && ! $this->inChannel($this->target($data->replyToId, $data), $data->channelId)) {
            throw new MessageRejectedException(reason: 'reply_to_invalid');
        }

        $root = $data->parentId === null ? null : $this->threadRoot($context, $data, $data->parentId);

        if ($data->threadRootId !== $root) {
            $context->replaceCommand($data->withThreadRoot($root));
        }
    }

    private function threadRoot(OperationContext $context, SendMessageInput $data, string $parentId): string
    {
        if (! $this->threadsEnabled($context)) {
            throw new MessageRejectedException(reason: 'threads_disabled');
        }

        $parent = $this->target($parentId, $data);

        if (! $parent instanceof Message || ! $this->inChannel($parent, $data->channelId)) {
            throw new MessageRejectedException(reason: 'parent_invalid');
        }

        if ($parent->parent_id === null) {
            return Values::string($parent->getKey());
        }

        // A reply written before thread roots were stored has none yet: derive it from its chain instead.
        $root = $parent->thread_root_id ?? $this->messages->threadRootOf(reply: $parent, space: $data->space);

        return $root === null ? throw new MessageRejectedException(reason: 'parent_invalid') : Values::string($root);
    }

    private function threadsEnabled(OperationContext $context): bool
    {
        $type = $context->channelType();

        return $type !== null
            && $this->types->has($type)
            && $this->types->get($type)->threads
            && $this->spaces->get($context->space())->featureEnabled('threads');
    }

    private function target(string $id, SendMessageInput $data): ?Message
    {
        return $this->messages->findWithTrashed(id: $id, space: $data->space);
    }

    private function inChannel(?Message $target, string $channelId): bool
    {
        return $target instanceof Message && Values::string($target->channel_id) === $channelId;
    }
}
