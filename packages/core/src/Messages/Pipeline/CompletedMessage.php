<?php

declare(strict_types=1);

namespace Chatom\Messages\Pipeline;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Messages\Data\MessageView;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class CompletedMessage
{
    public function __construct(public MessageView $message) {}
}
