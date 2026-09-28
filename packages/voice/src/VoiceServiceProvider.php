<?php

declare(strict_types=1);

namespace Chatom\Voice;

use Chatom\Attachments\Contracts\AttachmentProbe;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Plugins\LegacyRegistration;
use Chatom\Voice\Data\VoiceData;
use Chatom\Voice\Probes\FfprobeAttachmentProbe;
use Illuminate\Support\ServiceProvider;

/**
 * Register cache-safe definitions while preserving explicit host overrides.
 */
final class VoiceServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const SLUG = 'chatom.voice';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom-voice.php', 'chatom-voice');
        $this->registerDefinition();
        $this->registerProbe();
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
     * The config-cache-safe definition block for chatom.voice — scalars and FQCN
     * strings only, hydrated by ExtensionTypeDefinition::fromArray. A render-only,
     * storage:attachment, snapshot-policy block, identical in shape to chatom.image
     * but for audio: VoiceData validates the node's attachmentIndex, the referenced
     * attachment carries the binary and its probed duration. No handler, no model.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'version' => 1,
            'payload' => VoiceData::class,
            'interactive' => false,
            'storage' => ExtensionTypeDefinition::STORAGE_ATTACHMENT,
            'reference_policy' => ExtensionTypeDefinition::POLICY_SNAPSHOT,
            'node_kind' => ExtensionTypeDefinition::NODE_BLOCK,
        ];
    }
}
