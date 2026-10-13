<?php

declare(strict_types=1);

namespace Chatom\Testkit\Exceptions;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class SharedConnectionDetectedException extends RuntimeException {}
