<?php

declare(strict_types=1);

namespace Chatom\Plugins\Legacy;

use Chatom\Errors\Enums\ErrorCode;

/** @internal Temporary seam; replaced by the plugin registrar. */
interface ProvidesErrorCode
{
    public function errorCode(): ErrorCode;
}
