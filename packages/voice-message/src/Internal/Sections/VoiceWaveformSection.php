<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\VoiceMessage\Internal\Settings\VoiceWaveformSettings;

final class VoiceWaveformSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-voice-message.waveform';
    }

    public function settingsClass(): string
    {
        return VoiceWaveformSettings::class;
    }

    public function compile(ConfigReader $config): VoiceWaveformSettings
    {
        return new VoiceWaveformSettings(
            peaks: $config->int('peaks', 64, 1, 1024),
            maxSeconds: $config->int('max_seconds', 300, 1, 300),
        );
    }
}
