<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Contracts\Attachments\AttachmentStoreRepository;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pipe 7d — persists the attachment rows for the just-stored message (F3). Runs
 * AFTER PersistMessage (the boundary) but BEFORE the side-effect pipes, so it
 * executes SYNCHRONOUSLY inside the send transaction: the attachment rows commit
 * together with their message, never as a deferred afterCommit side-effect, and a
 * rejected send (rolled back before the boundary) leaves no orphan rows.
 *
 * ValidateAttachments has already checked each AttachmentData against the panel's
 * type/size limits before the boundary, so this pipe only writes them. Each
 * attachment's meta is persisted AS-IS — it was validated and enriched at UPLOAD
 * time (AttachmentProbe populated e.g. duration_ms while the raw temp file was
 * still probeable); it is NOT re-probed or re-verified here. storeForMessage is
 * idempotent on message_id, so an idempotent resend — where PersistMessage
 * returned the existing message — re-writes the same rows without duplicating them.
 */
final readonly class PersistAttachments implements MessagePipe
{
    public function __construct(
        private AttachmentStoreRepository $attachments,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->context->hasMessage()) {
            $message = $this->context->message();

            // Guard only the WRITE on a non-empty payload: an idempotent resend
            // carrying an empty attachments[] must NOT wipe the rows the first send
            // persisted (storeForMessage replaces by message_id), so we skip the
            // delete-then-reinsert when there is nothing to write.
            if ($data->attachments !== []) {
                $this->attachments->storeForMessage(
                    messageId: (string) $message->getKey(),
                    attachments: $data->attachments,
                    panel: $data->panel,
                );
            }

            // ALWAYS eager-load the relation (even when nothing was written) so the
            // send response (MessageResource) exposes attachments[] the SAME way a
            // history read-back does — the resource omits the key otherwise, and a
            // client would otherwise see the key on history but not on send.
            $message->load('attachments');
        }

        return $next($data);
    }
}
