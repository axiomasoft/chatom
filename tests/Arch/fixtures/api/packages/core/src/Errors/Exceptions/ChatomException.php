<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Api\Errors\Exceptions;

use Packman\Attributes\Api;
use RuntimeException;

#[Api(since: '1.0')]
abstract class ChatomException extends RuntimeException {}
