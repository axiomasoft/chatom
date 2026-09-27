<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Spaces\SpaceRegistry;
use LogicException;

/**
 * The immutable result of compiling all configuration: one typed settings object per registered section,
 * plus the registries derived from them. Built once per application (or hydrated from bootstrap/cache),
 * never mutated, safe to share across requests and jobs.
 *
 * P05.2 replaces the pre-P05 constructor (spaces, channelTypes, extensions, capabilities, drivers, digest):
 * channel types and nodes become settings objects of their sections; drivers become DriverSettings.
 */
final class RuntimeDefinitions
{
    /**
     * @param  array<class-string, object>  $settings
     * @param  list<array<string, mixed>>  $schema  generated reference data (config-schema.json)
     * @param  list<string>  $unsafePaths  unsafe settings that are switched on
     */
    public function __construct(
        public readonly array $settings,
        public readonly SpaceRegistry $spaces,
        public readonly CapabilityRegistry $capabilities,
        public readonly string $digest,
        public readonly array $schema,
        public readonly array $unsafePaths,
    ) {}

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function get(string $class): object
    {
        $settings = $this->settings[$class] ?? throw new LogicException("No config section produces {$class}; is its package's section registered?");

        /** @var T $settings */
        return $settings;
    }
}
