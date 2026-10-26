<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Operations;

use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;

final readonly class NormalizedHandleCommand implements OperationCommand
{
    public function __construct(public string $body, public string $space = 'default', public string $actor = 'reader', public string $channel = 'one') {}

    public function targetSpace(): string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->actor, 'channel' => $this->channel];
    }
}
