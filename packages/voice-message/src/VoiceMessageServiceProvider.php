<?php

declare(strict_types=1);

namespace Chatom\VoiceMessage;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Attributes\Spi;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Plugins\LegacyRegistration;
use Chatom\VoiceMessage\Data\VoiceMessageData;
use Chatom\VoiceMessage\Internal\Probes\FfprobeAttachmentProbe;
use Chatom\VoiceMessage\Internal\Sections\VoiceProbeSection;
use Chatom\VoiceMessage\Internal\Sections\VoiceWaveformSection;
use Illuminate\Support\ServiceProvider;

/**
 * Register cache-safe definitions while preserving explicit host overrides.
 */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class VoiceMessageServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const SLUG = 'chatom.voice-message';

    public const CONFIG_SECTIONS = [VoiceProbeSection::class, VoiceWaveformSection::class];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-voice-message.php', 'chatom-voice-message');
        LegacyRegistration::configSections($this->app, ...self::CONFIG_SECTIONS);
        $this->registerDefinition();
        $this->registerProbe();
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-voice-message.php' => config_path('chatom-voice-message.php')], 'chatom-voice-message-config');
        }
    }

    /** Preserve an explicit host declaration. */
    private function registerDefinition(): void
    {
        LegacyRegistration::extension($this->app, self::SLUG, self::definition());
    }

    /**
     * Bind the real duration probe over core's NullAttachmentProbe default so a
     * voice upload gains a server-authoritative duration_ms. A host app that binds
     * its own AttachmentProbe after this provider still wins.
     */
    private function registerProbe(): void
    {
        $this->app->bind(AttachmentProbe::class, FfprobeAttachmentProbe::class);
    }

    /**
     * The config-cache-safe definition block for chatom.voice-message — scalars and FQCN
     * strings only, hydrated by ExtensionTypeDefinition::fromArray. A render-only,
     * storage:attachment, snapshot-policy block, identical in shape to chatom.image
     * but for audio: VoiceMessageData validates the node's attachmentIndex, the referenced
     * attachment carries the binary and its probed duration. No handler, no model.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'version' => 1,
            'payload' => VoiceMessageData::class,
            'interactive' => false,
            'storage' => ExtensionTypeDefinition::STORAGE_ATTACHMENT,
            'reference_policy' => ExtensionTypeDefinition::POLICY_SNAPSHOT,
            'node_kind' => ExtensionTypeDefinition::NODE_BLOCK,
        ];
    }
}
