<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Compatibility;

use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;
use ReflectionClass;

/** Protocol owner IDs, checked against package manifests by the architecture controls. */
#[Internal]
final class FirstPartyOwners
{
    /** @return list<string> */
    public static function ids(): array
    {
        $catalogue = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/resources/ownership/first-party-owners.json'), true, flags: JSON_THROW_ON_ERROR);

        return Values::strings(Values::record($catalogue)['plugin_ids'] ?? []);
    }

    public static function contains(string $owner, ?string $plugin = null): bool
    {
        if (in_array($owner, self::ids(), true)) {
            return true;
        }

        if ($plugin === null || ! class_exists($plugin)) {
            return false;
        }
        $directory = dirname((string) new ReflectionClass($plugin)->getFileName());
        while ($directory !== dirname($directory)) {
            $manifest = $directory.'/composer.json';

            if (is_file($manifest)) {
                $data = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
                $data = Values::record($data);
                $extra = Values::record($data['extra'] ?? []);
                $chatom = Values::record($extra['chatom'] ?? []);
                $owns = Values::record($chatom['owns'] ?? []);
                $ids = Values::strings($owns['plugin-ids'] ?? []);
                $catalogue = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/resources/ownership/first-party-owners.json'), true, flags: JSON_THROW_ON_ERROR);

                return (isset($chatom['owns']) && in_array($data['name'] ?? '', Values::strings(Values::record($catalogue)['composer_packages'] ?? []), true))
                    || array_intersect($ids, self::ids()) !== [];
            }
            $directory = dirname($directory);
        }

        return false;
    }
}
