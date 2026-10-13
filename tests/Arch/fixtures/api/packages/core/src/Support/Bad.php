<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Support;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: 'weird')]
final class Bad {}
