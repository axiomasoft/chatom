<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\DocumentValidator;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Enums\MessageTransitionCode;
use Chatom\Operations\Internal\Pipeline\RunningOperation;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ValidateEdit implements Stage
{
    public function __construct(private DocumentValidator $validator, private PlainTextRenderer $renderer) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput);

        if ($input->expectedRevision === null) {
            throw MessageTransitionException::fromOutcome(outcome: MessageTransitionCode::InvalidIntent->value, message: 'Message edit requires expected revision.');
        }
        $document = $input->content;
        assert($document instanceof MessageDocument);

        $fingerprint = [$document, $input->stored, $input->body, $input->attributes, $input->extraData, $input->expectedRevision];
        if ($context instanceof RunningOperation && $context->alreadyValidated(self::class, $fingerprint)) {
            return;
        }

        $document = $this->validator->validateEdit(document: $document, stored: $input->stored);
        $body = $this->renderer->render(document: $document);
        $attributes = ['content' => $document->toArray(), 'body' => $body, 'edited_at' => now()];

        if ($input->extraData !== null) {
            $attributes['extra_data'] = $input->extraData;
        }
        $normalized = $input->normalized($document, $body, $attributes);
        $context->replaceCommand($normalized);

        if ($context instanceof RunningOperation) {
            $context->markValidated(self::class, [$document, $normalized->stored, $body, $normalized->attributes, $normalized->extraData, $normalized->expectedRevision]);
        }
    }
}
