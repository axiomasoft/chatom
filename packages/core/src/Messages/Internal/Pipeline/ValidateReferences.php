<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Support\Internal\Values;

/**
 * A reply or thread parent must be a message of the same channel. Without this check any id was stored verbatim: a
 * sender could anchor a message to a message of a channel they cannot read, and a malformed id reached the uuid column
 * as a driver error. Soft-deleted targets stay valid so a reply racing a delete is not rejected.
 */
final readonly class ValidateReferences implements Stage
{
    public function __construct(private MessageRepository $messages) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        foreach (['reply_to_invalid' => $data->replyToId, 'parent_invalid' => $data->parentId] as $reason => $id) {
            if ($id !== null && ! $this->inChannel($id, $data->channelId, $data->space)) {
                throw new MessageRejectedException(reason: $reason);
            }
        }
    }

    private function inChannel(string $id, string $channelId, ?string $space): bool
    {
        $target = $this->messages->findWithTrashed(id: $id, space: $space);

        return $target instanceof Message && Values::string($target->channel_id) === $channelId;
    }
}
