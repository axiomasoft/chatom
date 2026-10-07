<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Attributes\Spi;
use Chatom\Plugins\Plugins;
use Chatom\VoiceMessage\Internal\Probes\FfprobeAttachmentProbe;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: Spi::CALL, since: '1.0')]
final class VoiceMessageServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const string SLUG = VoiceMessagePlugin::ID;

    public const array CONFIG_SECTIONS = VoiceMessagePlugin::CONFIG_SECTIONS;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-voice-message.php', 'chatom-voice-message');
        Plugins::add($this->app, VoiceMessagePlugin::class);

        // Bind the real duration probe over the NullAttachmentProbe default so a voice-message upload gains a
        // server-authoritative duration_ms. A host app that binds its own AttachmentProbe after this provider still wins.
        $this->app->bind(AttachmentProbe::class, FfprobeAttachmentProbe::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-voice-message.php' => config_path('chatom-voice-message.php')], 'chatom-voice-message-config');
        }
    }
}
