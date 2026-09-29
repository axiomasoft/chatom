<?php

declare(strict_types=1);

use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SendContext;
use Illuminate\Support\Facades\DB;

final class OutcomeAfterCommitPipe implements MessagePipe
{
    public static int $scheduled = 0;

    public static int $ran = 0;

    public function __construct(private readonly SendContext $context) {}

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);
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

    public function handle(MessagePipeData $data, Closure $next): mixed
    {
        $data = SendMessageInput::fromPipe($data);

        if (self::$armed) {
            throw new RuntimeException('forced-send-failure');
        }

        return $next($data);
    }
}
