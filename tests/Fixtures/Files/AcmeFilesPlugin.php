<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Files;

use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Provides the files of messages instead of the attachments module. */
final class AcmeFilesPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.files', package: 'acme/files');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->capability(new CapabilityDefinition('attachments', defaultEnabled: true))
            ->messageFiles(AcmeFileSource::class);
    }
}
