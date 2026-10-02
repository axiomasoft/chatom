<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Bridge;

use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Plugins\LegacyRegistration;
use Illuminate\Contracts\Foundation\Application;

/** Stands in for a companion provider that still registers through LegacyRegistration. */
final class SecondLegacyProvider
{
    public static function register(Application $app, StageDefinition $stage): void
    {
        LegacyRegistration::stage($app, $stage);
    }
}
