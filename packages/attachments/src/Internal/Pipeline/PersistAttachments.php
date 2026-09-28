<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Pipeline;

use Chatom\Attachments\Contracts\AttachmentStoreRepository;
use Chatom\Attachments\Contracts\FinalizesValidatedAttachments;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Pipeline\SendContext;
use Chatom\Spaces\SpaceRegistry;
use Closure;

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
final readonly class PersistAttachments implements MessagePipe
{
    public function __construct(
        private AttachmentStoreRepository $attachments,
        private SendContext $context,
        private CapabilityRegistry $capabilities,
        private SpaceRegistry $spaces,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        /** @var list<AttachmentData> $items */
        $items = $data->contributions()['attachments'] ?? [];

        if ($this->context->hasMessage()) {
            $message = $this->context->message();
            $space = $this->spaces->get($data->space() ?? 'default');
            $attachmentsEnabled = $this->capabilities->forSpace($space->getId())->allowsWrite(Capability::Attachments);

            if ($attachmentsEnabled && $items !== []) {
                if (! $this->attachments instanceof FinalizesValidatedAttachments) {
                    throw new MessageRejectedException(reason: 'attachment_store_not_secure');
                }

                $this->attachments->finalizeForMessage(
                    messageId: (string) $message->getKey(),
                    attachments: $items,
                    actor: $data->sender(),
                    channelId: $data->channelId(),
                    space: $data->space(),
                );
            }

            if ($attachmentsEnabled) {
                $message->load('attachments');
            }
        }

        return $next($data);
    }
}
