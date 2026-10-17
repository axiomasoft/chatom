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

    /** Whether `chatom.modules` lists this module; an inactive module registers and boots nothing. */
    private bool $active = false;

    public function register(): void
    {
        $this->active = Plugins::module($this->app, VoiceMessagePlugin::class);

        if (! $this->active) {
            return;
        }

        $this->mergeConfigFrom(__DIR__.'/../config/chatom-voice-message.php', 'chatom-voice-message');
    }

    public function boot(): void
    {
        if (! $this->active) {
            return;
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-voice-message.php' => config_path('chatom-voice-message.php')], 'chatom-voice-message-config');
        }
    }
}
