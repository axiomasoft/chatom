<?php

declare(strict_types=1);

final class ViolatingStage
{
    public function handle(object $message): void
    {
        $message->newQuery()->whereKey(1)->lockForUpdate()->first();
    }
}
