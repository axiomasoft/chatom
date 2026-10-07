<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionChildWriter;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Support\Internal\Values;

final readonly class AttachNodes implements Stage
{
    public function __construct(
        private ExtensionChildWriter $childWriter,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);

        if ($data->content instanceof MessageDocument) {
            $this->childWriter->persist(
                document: $data->content,
                messageId: Values::string($context->get(SentMessage::class)->message->getKey()),
                space: $data->space ?? 'default',
            );
        }

    }
}
