<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Data\ConfigSectionDefinition;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Internal\FfprobeHealthCheck;
use Chatom\VoiceMessage\Internal\Probes\FfprobeMediaProbe;
use Chatom\VoiceMessage\Internal\Sections\VoiceProbeSection;
use Chatom\VoiceMessage\Internal\Sections\VoiceWaveformSection;
use Chatom\VoiceMessage\Internal\VoiceMessageNode;

/** Voice messages: the `chatom.voice-message` node and the probe settings of voice-message uploads. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class VoiceMessagePlugin implements Plugin
{
    public const string ID = 'chatom.voice-message';

    public const array CONFIG_SECTIONS = [VoiceProbeSection::class, VoiceWaveformSection::class];

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, resourceRoot: dirname(__DIR__).'/resources');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->configDefinitions(new ConfigSectionDefinition('chatom-voice-message.probe', VoiceProbeSection::class), new ConfigSectionDefinition('chatom-voice-message.waveform', VoiceWaveformSection::class))
            ->mediaProbe(MediaKind::Voice, FfprobeMediaProbe::class)
            ->node(VoiceMessageNode::definition())
            ->healthCheckDefinition(new HealthCheckDefinition('voice-message.ffprobe', FfprobeHealthCheck::class));
    }
}
