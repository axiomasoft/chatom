<?php

declare(strict_types=1);

namespace Chatom\Tests\Support;

use Chatom\Testkit\PackageTestCase;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;

/**
 * Lists every distribution module in `chatom.modules`. Registered first in testbench.yaml, so the module providers
 * that follow find their ids while they register (Larastan analyses the application with every module on).
 */
final class AllModulesProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make('config')->set('chatom.modules', self::moduleIds());
    }

    /** @return array<class-string, string> */
    public static function moduleProviders(): array
    {
        return (new ReflectionClass(PackageTestCase::class))->getConstant('MODULE_PROVIDERS');
    }

    /** @return list<string> */
    public static function moduleIds(): array
    {
        $ids = array_values(self::moduleProviders());
        sort($ids);

        return $ids;
    }
}
