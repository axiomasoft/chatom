<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

/** Provides the files of messages instead of the attachments package. */
final class AcmeFilesPlugin implements ChatomExtension, ExtensionPlugin
{
    public const string ID = 'acme.files';

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: self::ID);
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->capability(new CapabilityDefinition('attachments', defaultEnabled: true))
            ->messageFiles(AcmeFileSource::class);
    }
}
