<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Support\Facades\DB;

final class OutcomeAfterCommitStage implements Stage
{
    public static int $scheduled = 0;

    public static int $ran = 0;

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);
        self::$scheduled++;
        DB::connection($context->connection())->afterCommit(static function (): void {
            OutcomeAfterCommitStage::$ran++;
        });

    }
}

final class OutcomeFailureStage implements Stage
{
    public static bool $armed = false;

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);

        if (self::$armed) {
            throw new RuntimeException('forced-send-failure');
        }

    }
}
