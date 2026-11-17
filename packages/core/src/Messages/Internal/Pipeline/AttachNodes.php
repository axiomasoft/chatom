<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionChildWriter;
use Chatom\Documents\Internal\Services\OperationNodeStates;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AttachNodes implements Stage
{
    public function __construct(
        private ExtensionChildWriter $childWriter,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        resolve(OperationNodeStates::class)->reconcile($context);

        if ($data->content instanceof MessageDocument) {
            $this->childWriter->persist(
                document: $data->content,
                messageId: $context->get(PersistedMessage::class)->message->id->value,
                space: $data->space ?? 'default',
            );
        }

    }
}
