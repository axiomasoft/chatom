<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Support;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;

/**
 * The acme provider takes the place of the attachments package: the application has no other provider of files, and
 * the acme model plugin only names the `attachment` model key.
 */
trait WithAcmeFiles
{
    /** @return array<int, class-string> */
    protected function chatomProviders(): array
    {
        return array_values(array_diff(parent::chatomProviders(), [AttachmentsServiceProvider::class]));
    }

    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, AcmeAttachmentModelPlugin::class, AcmeFilesPlugin::class);
    }
}
