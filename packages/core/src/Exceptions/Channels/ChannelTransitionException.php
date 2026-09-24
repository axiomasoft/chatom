<?php

declare(strict_types=1);

namespace Chatom\Exceptions\Channels;

use Chatom\Enums\Channels\ChannelTransitionCode;
use Chatom\Exceptions\ChatomException;

final class ChannelTransitionException extends ChatomException
{
    public function __construct(
        public readonly ChannelTransitionCode $outcome,
        string $message,
    ) {
        parent::__construct($message);
    }
}
