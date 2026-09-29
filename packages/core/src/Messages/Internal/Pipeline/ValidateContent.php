<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Configuration\Internal\Settings\MessageLimits;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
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
 * per-field reason — exactly like other validation pipes, rolling back the whole
 * send. The plaintext projection (PlainTextRenderer) becomes $data->body, which
 * downstream search/notifications/mention-fallback read.
 *
 * The ExtensionRegistry (a container singleton) is injected and handed to the
 * DocumentValidator so the extension-node allowlist (a doc may only carry
 * registered extension slugs) and each payload's rules() are enforced here.
 * The registry is resolved from the container so this pipe always sees the
 * app-wide, preset-plus-config registry; the validator still works when none is
 * supplied (a minimal/unit context), degrading to the shape-only check.
 */
final readonly class ValidateContent implements MessagePipe
{
    private DocumentValidator $validator;

    private PlainTextRenderer $renderer;

    public function __construct(
        MessageLimits $limits,
        ?DocumentValidator $validator = null,
        ?PlainTextRenderer $renderer = null,
        ?ExtensionRegistry $nodes = null,
    ) {
        $this->validator = $validator ?? new DocumentValidator(limits: $limits, nodes: $nodes);
        $this->renderer = $renderer ?? new PlainTextRenderer;
    }

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
        $document = $this->resolveDocument(data: $data);

        $this->validator->validate(document: $document);

        $body = $this->renderer->render(document: $document);

        if ($body === '' && $document->isEmpty() && ! $data->hasContributions()) {
            throw new MessageRejectedException(reason: 'empty_message');
        }

        return $next($data->with(body: $body, content: $document));
    }

    /**
     * The canonical document for this send: the supplied content, or a
     * single-paragraph wrapper around the plain-string body (back-compat).
     */
    private function resolveDocument(SendMessageInput $data): MessageDocument
    {
        return $data->content ?? MessageDocument::fromPlainText($data->body);
    }
}
