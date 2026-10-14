<?php

declare(strict_types=1);

namespace Acme\ChatomBadge;

use Acme\ChatomBadge\Media\BadgeFileSource;
use Acme\ChatomBadge\Media\BadgeImageProbe;
use Chatom\Capabilities\Data\CapabilityDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Storage\Enums\MediaKind;

/**
 * Optional file provider of the example: the badges of a message become its files, and badge images are probed on
 * upload. A host installs it instead of the built-in attachments module (one provider of message files per app).
 */
final class BadgeMediaPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.badge-media');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->capability(new CapabilityDefinition('attachments', defaultEnabled: true))
            ->messageFiles(BadgeFileSource::class)
            ->mediaProbe(MediaKind::Image, BadgeImageProbe::class);
    }
}
