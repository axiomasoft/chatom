<?php

declare(strict_types=1);

namespace Chatom\Voice;

use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Support\ExtensionTypeDefinition;
use Chatom\Voice\Data\VoiceData;
use Chatom\Voice\Probes\FfprobeAttachmentProbe;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the `chatom.voice` extension into a host app: it registers the kind's
 * ExtensionTypeDefinition (config-cache safe) and binds a real duration probe over
 * core's Null default. The package depends on chatom/core; core never depends back.
 *
 * Registration is config-cache safe by DESIGN — the exact pattern PollServiceProvider
 * uses. Rather than re-registering on the already-resolved ExtensionRegistry
 * singleton (timing-fragile) or merging a closure into config (cache-unsafe), it
 * PUSHES the kind's plain scalar/FQCN config block into chatom.extensions in
 * register(), BEFORE the registry singleton is lazily built from config.
 * ExtensionRegistry::fromConfig then hydrates it through
 * ExtensionTypeDefinition::fromArray exactly like any consumer-declared extension —
 * so the registry owns the kind and the document allowlist accepts a `chatom.voice`
 * node. An app that pre-declares chatom.voice in its own config WINS (we never
 * clobber an explicit override).
 *
 * chatom.voice is the audio analogue of the built-in chatom.image: a render-only
 * storage:attachment node that points at an audio attachment already on the message.
 * It ships NO migration and NO child table — the only new logic is the server-
 * authoritative FfprobeAttachmentProbe, bound over the core Null default so uploads
 * gain a measured duration_ms.
 */
final class VoiceServiceProvider extends ServiceProvider
{
    /**
     * The registry slug this package owns.
     */
    public const SLUG = 'chatom.voice';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/voice.php', 'voice');
        $this->registerDefinition();
        $this->registerProbe();
    }

    /**
     * Push the voice definition into chatom.extensions so the lazily-built
     * ExtensionRegistry hydrates it from config. Skipped when the host app already
     * declares the slug (an explicit override always wins).
     */
    private function registerDefinition(): void
    {
        /** @var array<string, array<string, mixed>> $extensions */
        $extensions = $this->app['config']->get('chatom.extensions', []);

        if (array_key_exists(self::SLUG, $extensions)) {
            return;
        }

        $extensions[self::SLUG] = self::definition();

        $this->app['config']->set('chatom.extensions', $extensions);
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
