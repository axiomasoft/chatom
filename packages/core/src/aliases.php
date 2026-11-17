<?php

declare(strict_types=1);
use Packman\Attributes\Api;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;
use Packman\Config\Contracts\SettingsLookup;
use Packman\Config\Data\CompileContext;

/*
 * Temporary backwards-compatibility class aliases for Slice B subpackages
 * (`attachments`, `forum`, `poll`, `voice-message`, `webhooks`, `testkit`).
 * Removed in Slice B once all subpackages import `Packman\*` directly.
 */

if (! class_exists('Chatom\Attributes\Api', false)) {
    class_alias(Api::class, 'Chatom\Attributes\Api');
}

if (! class_exists('Chatom\Attributes\Spi', false)) {
    class_alias(Spi::class, 'Chatom\Attributes\Spi');
}

if (! enum_exists('Chatom\Attributes\SpiKind', false) && ! class_exists('Chatom\Attributes\SpiKind', false)) {
    class_alias(SpiKind::class, 'Chatom\Attributes\SpiKind');
}

if (! interface_exists('Chatom\Configuration\Contracts\ConfigReader', false)) {
    class_alias(ConfigReader::class, 'Chatom\Configuration\Contracts\ConfigReader');
}

if (! interface_exists('Chatom\Configuration\Contracts\ConfigSection', false)) {
    class_alias(ConfigSection::class, 'Chatom\Configuration\Contracts\ConfigSection');
}

if (! interface_exists('Chatom\Configuration\Contracts\SettingsLookup', false)) {
    class_alias(SettingsLookup::class, 'Chatom\Configuration\Contracts\SettingsLookup');
}

if (! class_exists('Chatom\Configuration\Data\CompileContext', false)) {
    class_alias(CompileContext::class, 'Chatom\Configuration\Data\CompileContext');
}
