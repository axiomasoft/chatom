<?php

declare(strict_types=1);

namespace Chatom\Testkit\Exceptions;

use Chatom\Attributes\Spi;
use RuntimeException;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class SharedConnectionDetectedException extends RuntimeException {}
