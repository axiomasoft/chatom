<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Deprecations;

use Chatom\Documents\Contracts\ExtensionHandler;

final class ForbiddenLegacyCall
{
    public function invoke(ExtensionHandler $handler): void {}
}
