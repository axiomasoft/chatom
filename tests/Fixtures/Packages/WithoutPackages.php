<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Packages;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\VoiceMessage\VoiceMessageServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;

/**
 * Keeps every first-party package installed but not registered, as a host gets from `extra.laravel.dont-discover`:
 * no provider of the five packages runs, so the core stands alone on the same autoloader.
 */
trait WithoutPackages
{
    /** Providers are registered only when the case lists them: nothing comes back through discovery. */
    public function ignorePackageDiscoveriesFrom()
    {
        return ['*'];
    }

    /** @return array<int, class-string> */
    protected function chatomProviders(): array
    {
        return array_values(array_diff(parent::chatomProviders(), [
            AttachmentsServiceProvider::class,
            VoiceMessageServiceProvider::class,
            PollServiceProvider::class,
            WebhooksServiceProvider::class,
            ForumServiceProvider::class,
        ]));
    }
}
