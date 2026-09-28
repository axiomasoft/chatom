<?php

declare(strict_types=1);

namespace Chatom\Channels\Exceptions;

use Chatom\Channels\Enums\ChannelTransitionCode;
use Chatom\Errors\Exceptions\ChatomException;

final class ChannelTransitionException extends ChatomException
{
    public function __construct(
        public readonly ChannelTransitionCode $outcome,
        string $message,
    ) {
        parent::__construct($message);
    }
}
