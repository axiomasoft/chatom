<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Pipeline;

use Chatom\Attachments\Contracts\Internal\AttachmentStoreRepository;
use Chatom\Attachments\Contracts\Internal\FinalizesValidatedAttachments;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Database\Eloquent\Collection;

/**
 * Pipe 7d — persists the attachment rows for the just-stored message (F3). Runs
 * AFTER PersistMessage (the boundary) but BEFORE the side-effect pipes, so it
 * executes SYNCHRONOUSLY inside the send transaction: the attachment rows commit
 * together with their message, never as a deferred afterCommit side-effect, and a
 * rejected send (rolled back before the boundary) leaves no orphan rows.
 *
 * The store resolves each token against a server-validated upload owned by the
 * sender and channel. Client metadata cannot create or alter a stored blob row.
 */
final readonly class PersistAttachments implements Stage
{
    public function __construct(private AttachmentStoreRepository $attachments) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);
        /** @var list<AttachmentData> $items */
        $items = $data->contributions()['attachments'] ?? [];
        $message = $context->get(SentMessage::class)->message;

        if ($items !== []) {
            if (! $this->attachments instanceof FinalizesValidatedAttachments) {
                throw new MessageRejectedException(reason: 'attachment_store_not_secure');
            }

            $this->attachments->finalizeForMessage(
                messageId: StoredValue::string($message->getKey()),
                attachments: $items,
                actor: $data->sender(),
                channelId: $data->channelId(),
                space: $data->space(),
            );
        }

        if ($items === [] && $message->wasRecentlyCreated) {
            // A message this run created without attachments has none: skip the query that would prove it.
            $message->setRelation('attachments', new Collection);

            return;
        }

        $message->load('attachments');
    }
}
