<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Plugins\Internal\PluginContributions;
use Composer\InstalledVersions;
use RuntimeException;

/** On-disk contracts are resolved through their registered package owner. */
final class ContractFiles
{
    public static function directory(string $owner = 'core'): string
    {
        if ($owner === 'core') {
            return dirname(__DIR__, 4).'/resources/contracts';
        }
        $package = resolve(PluginContributions::class)->graph()->packages[$owner]
            ?? throw new RuntimeException('Unknown contract owner: '.$owner);
        $root = InstalledVersions::getInstallPath($package);

        return $root === null ? throw new RuntimeException('Missing contract package: '.$package)
            : $root.'/resources/contracts';
    }

    public static function schema(string $name, string $owner = 'core'): string
    {
        return self::directory($owner).'/json-schema/'.$name.'.json';
    }

    public static function openApi(string $owner = 'core'): string
    {
        return self::directory($owner).'/openapi.json';
    }
}
