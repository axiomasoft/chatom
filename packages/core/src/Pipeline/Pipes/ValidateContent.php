<?php

declare(strict_types=1);

namespace Chatom\Pipeline\Pipes;

use Chatom\Content\ChatomDocument;
use Chatom\Content\DocumentValidator;
use Chatom\Content\PlainTextRenderer;
use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Closure;

/**
 * Pipe 0 — the content boundary. Establishes the canonical message document and
 * its derived plaintext BEFORE any other synchronous pipe runs, so the rest of
 * the pipeline (NormalizeContent length-check, ParseMentions, ApplyContentFilters)
 * operates on a validated document and a server-derived `body`.
 *
 * Two inputs collapse to one shape:
 *   - a structured send carries $data->content (the document);
 *   - a plain-string send carries only $data->body — back-compat: it is wrapped
 *     into a single-paragraph document here.
 *
 * The document is validated against the strict v1 node allowlist
 * (DocumentValidator) and rejected via MessageRejectedException with a precise
 * per-field reason — exactly like ValidateAttachments, rolling back the whole
 * send. The plaintext projection (PlainTextRenderer) becomes $data->body, which
 * downstream search/notifications/mention-fallback read.
 *
 * Stateless collaborators (no panel/config state) are constructed directly — the
 * canon for dependency-free helpers — so this pipe needs no container wiring.
 */
final class ValidateContent implements MessagePipe
{
    private DocumentValidator $validator;

    private PlainTextRenderer $renderer;

    public function __construct(
        ?DocumentValidator $validator = null,
        ?PlainTextRenderer $renderer = null,
    ) {
        $this->validator = $validator ?? new DocumentValidator;
        $this->renderer = $renderer ?? new PlainTextRenderer;
    }

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        $document = $this->resolveDocument(data: $data);

        $this->validator->validate(document: $document);

        $body = $this->renderer->render(document: $document);

        if ($body === '' && $document->isEmpty() && $data->attachments === []) {
            throw new MessageRejectedException(reason: 'empty_message');
        }

        return $next($data->with(body: $body, content: $document));
    }

    /**
     * The canonical document for this send: the supplied content, or a
     * single-paragraph wrapper around the plain-string body (back-compat).
     */
    private function resolveDocument(SendMessageData $data): ChatomDocument
    {
        return $data->content ?? ChatomDocument::fromPlainText($data->body);
    }
}
