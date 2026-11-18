<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Support;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: 'weird')]
final class Bad {}
