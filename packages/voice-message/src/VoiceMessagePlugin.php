<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage;

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attributes\Spi;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\VoiceMessage\Internal\FfprobeHealthCheck;
use Chatom\VoiceMessage\Internal\Sections\VoiceProbeSection;
use Chatom\VoiceMessage\Internal\Sections\VoiceWaveformSection;
use Chatom\VoiceMessage\Internal\VoiceMessageNode;

/** Voice messages: the `chatom.voice-message` node and the probe settings of voice-message uploads. */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class VoiceMessagePlugin implements Plugin
{
    public const string ID = 'chatom.voice-message';

    public const array CONFIG_SECTIONS = [VoiceProbeSection::class, VoiceWaveformSection::class];

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, package: 'axiomasoft/chatom-voice-message', requires: [AttachmentsPlugin::ID]);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(...self::CONFIG_SECTIONS)
            ->node(VoiceMessageNode::definition())
            ->healthCheck(FfprobeHealthCheck::class);
    }
}
