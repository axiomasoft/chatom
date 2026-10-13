<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Files;

use Chatom\Plugins\Plugins;
use Illuminate\Foundation\Application;

/** The acme provider takes the place of the attachments module. */
trait WithAcmeFiles
{
    use WithoutAttachmentsPlugin;

    /** @param  Application  $app */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, AcmeFilesPlugin::class);
    }
}
