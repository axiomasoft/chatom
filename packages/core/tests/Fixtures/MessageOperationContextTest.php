<?php

declare(strict_types=1);

use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Pipeline\SentMessageRow;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;

final class NestedSendStage implements Stage
{
    public static bool $inside = false;

    public static array $observed = [];

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof SendMessageInput);
        $fact = $context->get(SentMessageRow::class);
        self::$observed[] = ['operation' => $context->operationId(), 'message' => (string) $fact->message->getKey()];

        if (! self::$inside) {
            self::$inside = true;
            app(MessageService::class)->send(new SendMessageInput(
                channelId: $data->channelId, sender: $data->sender, body: 'nested', space: $data->space,
            ));
            self::$inside = false;
            expect($context->get(SentMessageRow::class))->toBe($fact);
        }
    }
}
