<?php

declare(strict_types=1);

namespace Chatom\Plugins\Internal;

use Illuminate\Contracts\Foundation\Application;

/**
 * Temporary bridge (removed with LegacyRegistration in PLAN3.P08.5): every LegacyRegistration declaration is recorded
 * here under the class that made it. The graph compiler treats each class as a pseudo-plugin "legacy.<sha8(class)>",
 * so legacy companions go through the same duplicate checks and core consumers have one read path (the graph).
 *
 * The declarations are pure data (class names, scalars, readonly value objects) and part of the graph key.
 *
 * @internal Temporary seam; removed with LegacyRegistration in PLAN3.P08.5.
 */
final class LegacyBridge
{
    private const string KEY = 'chatom.legacy.bridge';

    public static function record(Application $app, string $owner, string $kind, mixed $value): void
    {
        $declarations = self::declarations($app);
        $declarations[$owner][$kind][] = $value;
        $app->instance(self::KEY, $declarations);
    }

    /** Record once per owner: a provider registered again declares nothing twice. */
    public static function recordOnce(Application $app, string $owner, string $kind, mixed $value): void
    {
        if (! in_array($value, self::declarations($app)[$owner][$kind] ?? [], true)) {
            self::record($app, $owner, $kind, $value);
        }
    }

    /** @return array<string, array<string, list<mixed>>> owner class => kind => values, in declaration order */
    public static function declarations(Application $app): array
    {
        return $app->bound(self::KEY) ? $app->make(self::KEY) : [];
    }

    /** @return list<mixed> every value of one kind, regardless of owner */
    public static function all(Application $app, string $kind): array
    {
        $values = [];
        foreach (self::declarations($app) as $kinds) {
            array_push($values, ...($kinds[$kind] ?? []));
        }

        return $values;
    }

    public static function pluginId(string $owner): string
    {
        return 'legacy.'.substr(hash('sha256', $owner), 0, 8);
    }
}
