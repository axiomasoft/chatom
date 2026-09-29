<?php

declare(strict_types=1);

namespace Chatom\Configuration\Internal\Services;

use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Spaces\Internal\SpaceRegistry;
use LogicException;

/**
 * The immutable result of compiling all configuration: one typed settings object per registered section,
 * plus the registries derived from them. Built once per application (or hydrated from bootstrap/cache),
 * never mutated, safe to share across requests and jobs.
 *
 * P05.2 replaces the pre-P05 constructor (spaces, channelTypes, nodes, capabilities, drivers, digest):
 * channel types and nodes become settings objects of their sections; drivers become DriverSettings.
 */
final readonly class RuntimeDefinitions
{
    /**
     * @param  array<class-string, object>  $settings
     * @param  list<array<string, mixed>>  $schema  generated reference data (config-schema.json)
     * @param  array<string, string>  $drivers
     * @param  list<string>  $unsafePaths  unsafe settings that are switched on
     */
    public function __construct(
        public array $settings,
        public SpaceRegistry $spaces,
        public CapabilityRegistry $capabilities,
        public string $digest,
        public array $schema,
        public array $unsafePaths,
        public ChannelTypeRegistry $channelTypes,
        public ExtensionRegistry $nodes,
        public array $drivers,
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
