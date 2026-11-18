<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Data;

use Packman\Attributes\Api;
use Chatom\Tests\Fixtures\Api\Messages\Internal\Services\MessageService;

#[Api(since: '1.0')]
final class LeakyView
{
    public function __construct(private MessageService $service) {}

    public function service(): MessageService
    {
        return $this->hidden();
    }

    /** @return array{count?: list<MessageService>} */
    public function many(): array
    {
        return [];
    }

    private function hidden(): MessageService
    {
        return $this->service;
    }
}
