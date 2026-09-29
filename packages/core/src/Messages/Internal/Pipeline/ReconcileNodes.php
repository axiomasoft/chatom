<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionChildWriter;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final readonly class ReconcileNodes implements Stage
{
    public function __construct(private ExtensionChildWriter $writer) {}

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput && $input->content instanceof MessageDocument);
        $this->writer->reconcile(document: $input->content, messageId: $input->messageId, space: $context->space()->value);
    }
}
