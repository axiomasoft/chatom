<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Configuration\Contracts\ConfigSection;
use Illuminate\Contracts\Foundation\Application;
use InvalidArgumentException;

/**
 * Registers sections in ServiceProvider::register(): tags the section for the loader and binds its
 * settings class to the compiled definitions. Settings are resolved per call from the one immutable
 * RuntimeDefinitions instance, so resetting that instance (tests) resets every settings object.
 * Companions reach this through LegacyRegistration::configSections() until the plugin registrar (PLAN3.P08).
 */
final class SectionRegistrar
{
    public const TAG = 'chatom.config-sections';

    /** @param class-string<ConfigSection> ...$sections */
    public static function register(Application $app, string ...$sections): void
    {
        foreach ($sections as $class) {
            if (! is_a($class, ConfigSection::class, true)) {
                throw new InvalidArgumentException("{$class} is not a ConfigSection.");
            }
            $settings = (new $class)->settingsClass();
            $app->tag([$class], self::TAG);
            $app->bind($settings, static fn (Application $app): object => $app->make(RuntimeDefinitions::class)->get($settings));
        }
    }
}
