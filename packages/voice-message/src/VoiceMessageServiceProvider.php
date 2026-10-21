<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class VoiceMessageServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const string SLUG = VoiceMessagePlugin::ID;

    public const array CONFIG_SECTIONS = VoiceMessagePlugin::CONFIG_SECTIONS;

    public function register(): void
    {
        Plugins::add($this->app, VoiceMessagePlugin::class);

        $this->mergeConfigFrom(__DIR__.'/../config/chatom-voice-message.php', 'chatom-voice-message');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-voice-message.php' => config_path('chatom-voice-message.php')], 'chatom-voice-message-config');
        }
    }
}
