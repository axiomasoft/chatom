<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Provides the files of messages instead of the attachments package. */
final class AcmeFilesPlugin implements Plugin
{
    public const string ID = 'acme.files';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->capability(new CapabilityDefinition('attachments', defaultEnabled: true))
            ->messageFiles(AcmeFileSource::class);
    }
}
