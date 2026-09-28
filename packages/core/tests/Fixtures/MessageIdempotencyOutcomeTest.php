<?php

declare(strict_types=1);

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Pipeline\SendContext;
use Illuminate\Support\Facades\DB;

final class OutcomeAfterCommitPipe implements MessagePipe
{
    public static int $scheduled = 0;

    public static int $ran = 0;

    public function __construct(private readonly SendContext $context) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        self::$scheduled++;
        DB::connection($this->context->operation->connection)->afterCommit(static function (): void {
            OutcomeAfterCommitPipe::$ran++;
        });

        return $next($data);
    }
}

final class OutcomeFailurePipe implements MessagePipe
{
    public static bool $armed = false;

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if (self::$armed) {
            throw new RuntimeException('forced-send-failure');
        }

        return $next($data);
    }
}
