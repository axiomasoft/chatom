<?php

declare(strict_types=1);

namespace Chatom\Plugins\Contracts;

use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A chatom plugin: pure declarations, no I/O, no container lookups, no closures. Core instantiates the class with
 * `new $class()` while compiling the plugin graph and never while serving a request from the definitions cache.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface Plugin
{
    public function manifest(): PluginManifest;

    public function register(PluginRegistrar $registrar): void;
}
