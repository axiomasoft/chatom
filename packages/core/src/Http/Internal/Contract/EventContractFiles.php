<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Events\EventFamily;
use Chatom\Plugins\Internal\PluginContributions;
use Composer\InstalledVersions;
use RuntimeException;

/** Schemas belong to the package registering the event family. */
final class EventContractFiles
{
    public static function directory(): string
    {
        return dirname(__DIR__, 4).'/resources/contracts/events';
    }

    public static function schema(EventFamily|string $name): string
    {
        if (is_string($name)) {
            return self::directory().'/'.$name.'.json';
        }

        if ($name->owner === 'core') {
            return self::directory().'/'.$name->schema.'.json';
        }

        $packages = resolve(PluginContributions::class)->graph()->packages;
        $package = $packages[$name->owner] ?? throw new RuntimeException('Unknown event schema owner: '.$name->owner);
        $path = InstalledVersions::getInstallPath($package);

        return $path === null ? throw new RuntimeException('Missing event schema package: '.$package)
            : $path.'/resources/contracts/events/'.$name->schema.'.json';
    }
}
