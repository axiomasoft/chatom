<?php

declare(strict_types=1);

namespace Chatom\Search\Exceptions;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ProjectionContentConflict extends RuntimeException {}
