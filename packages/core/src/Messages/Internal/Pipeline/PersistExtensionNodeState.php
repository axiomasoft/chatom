<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionChildWriter;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SendContext;
use Closure;

/**
 * Pipe 7c — persists the typed child row for every STATEFUL extension node in the
 * just-stored message's document (Part A3/A6). Runs AFTER PersistMessage (the
 * boundary) and alongside PersistMentions, so it executes SYNCHRONOUSLY inside the
 * send transaction: a child row commits together with its message, never as a
 * deferred afterCommit side-effect, and an invalid send (rolled back before the
 * boundary) leaves no orphan rows.
 *
 * The document has already been validated by ValidateContent (the node allowlist,
 * the per-payload rules()), so this pipe only reads the registered definitions and
 * writes state. The per-node child-row write itself lives in the shared
 * ExtensionChildWriter so the SAME logic backs both this send pipe and the
 * edit-path reconcile (review finding #3) — this pipe is only the send-pipeline
 * adapter around it (gate on hasMessage() + content, resolve message id + space).
 *
 * Idempotent on (space, message_id, instance_id) via updateOrCreate: an idempotent
 * resend — where PersistMessage returned the already-stored message — re-writes the
 * same row without duplicating it.
 */
final readonly class PersistExtensionNodeState implements MessagePipe
{
    public function __construct(
        private ExtensionChildWriter $childWriter,
        private SendContext $context,
    ) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

        if ($this->context->hasMessage() && $data->content instanceof MessageDocument) {
            $this->childWriter->persist(
                document: $data->content,
                messageId: (string) $this->context->message()->getKey(),
                space: $data->space ?? 'default',
            );
        }

        return $next($data);
    }
}
