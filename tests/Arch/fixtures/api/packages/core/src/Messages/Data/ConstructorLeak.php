<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Messages\Data;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Chatom\Tests\Fixtures\Api\Messages\Internal\Services\MessageService;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ConstructorLeak
{
    public MessageService $published;

    public function __construct(private MessageService $service, private string $mode = 'default')
    {
        $this->published = $service;
    }

    public function service(): MessageService
    {
        return $this->service;
    }

    public function mode(): string
    {
        return $this->mode;
    }
}
