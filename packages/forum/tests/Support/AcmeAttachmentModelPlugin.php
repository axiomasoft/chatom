<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

/** Names the `attachment` model key a space may bind a file model under; it provides no files itself. */
final class AcmeAttachmentModelPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'acme.files-model');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->model('attachment', DefaultSpaceAttachment::class);
    }
}
