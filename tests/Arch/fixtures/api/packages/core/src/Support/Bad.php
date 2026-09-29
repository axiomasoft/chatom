<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Support;

use Chatom\Attributes\Spi;

#[Spi(kind: 'weird', since: '1.0')]
final class Bad {}
