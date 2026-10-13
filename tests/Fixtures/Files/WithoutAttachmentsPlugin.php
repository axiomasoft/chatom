<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Files;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;

/**
 * Leaves the attachments module out of the application, with the modules that still require it: no provider of
 * message files remains. The providers go, not the plugins: a provider loads its migrations whether its plugin is
 * disabled or not.
 */
trait WithoutAttachmentsPlugin
{
    /** @return array<int, class-string> */
    protected function chatomProviders(): array
    {
        return array_values(array_diff(parent::chatomProviders(), [
            AttachmentsServiceProvider::class,
            ForumServiceProvider::class,
            VoiceMessageServiceProvider::class,
        ]));
    }
}
