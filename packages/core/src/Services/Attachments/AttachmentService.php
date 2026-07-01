<?php

declare(strict_types=1);

namespace Chatom\Services\Attachments;

use Chatom\ChatManager;
use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Data\Attachments\AttachmentData;
use Chatom\Enums\Attachments\AttachmentType;
use Chatom\Exceptions\Attachments\AttachmentTooLargeException;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Models\Channels\Channel;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Stores an upload behind the StorageDriver and returns its metadata (F3). The
 * binary lives behind the driver; only the resolved url, type and size travel
 * back so a client can later attach it to a message via `attachments[]`.
 *
 * Validation here mirrors the ValidateAttachments send-pipe — same per-panel
 * config keys (attachments.allowed_types / attachments.max_size) and the same
 * exceptions/codes — so an upload that succeeds cannot be rejected at send time
 * for type or size. A read-only evaluator over the panel settings plus the
 * storage driver; it persists no domain entity.
 */
final readonly class AttachmentService
{
    public function __construct(
        private ChatManager $manager,
        private PanelRegistry $panels,
        private AttachmentProbe $probe,
    ) {}

    /**
     * Validate the upload against the channel's panel settings, store the binary
     * via the (panel-aware) StorageDriver and return its metadata. The type is
     * inferred from the file's MIME; the stored path is namespaced per panel and
     * channel (the driver owns the collision-resistant filename).
     */
    public function upload(Channel $channel, UploadedFile $file, ?string $panel = null): AttachmentData
    {
        $resolved = $this->panels->get($panel ?? 'default');

        $type = $this->typeFromMime(file: $file);
        $sizeBytes = (int) $file->getSize();

        $this->assertTypeAllowed(type: $type, panel: $resolved);
        $this->assertWithinSizeLimit(type: $type, sizeBytes: $sizeBytes, panel: $resolved);

        // Enrich the metadata with server-authoritative facts BEFORE the binary is
        // moved behind the driver, while the raw temp file is still probeable
        // ($file->getRealPath()). The default NullAttachmentProbe returns []
        // unchanged, so core stays byte-identical; a real probe (chatom/voice)
        // fills e.g. duration_ms for a Voice file.
        $meta = $this->probe->enrich(file: $file, type: $type, meta: []);

        $url = $this->manager
            ->storageDriver($resolved->driverOverride('storage'))
            ->store($file, $this->pathFor(channel: $channel, panel: $panel));

        return new AttachmentData(
            type: $type,
            url: $url,
            sizeBytes: $sizeBytes,
            name: $file->getClientOriginalName(),
            meta: $meta,
        );
    }

    /**
     * Map the file's MIME type to an AttachmentType: image/* -> Image, video/* ->
     * Video, audio/* -> Voice, anything else -> Document.
     */
    private function typeFromMime(UploadedFile $file): AttachmentType
    {
        $mime = (string) $file->getMimeType();

        return match (true) {
            str_starts_with($mime, 'image/') => AttachmentType::Image,
            str_starts_with($mime, 'video/') => AttachmentType::Video,
            str_starts_with($mime, 'audio/') => AttachmentType::Voice,
            default => AttachmentType::Document,
        };
    }

    /**
     * Reject a type outside the panel's allow-list (empty list = allow all). Same
     * code (attachment_type_not_allowed) the send pipe raises.
     */
    private function assertTypeAllowed(AttachmentType $type, Panel $panel): void
    {
        /** @var array<int, string> $allowed */
        $allowed = $panel->settingValue('attachments.allowed_types', []);

        if ($allowed !== [] && ! in_array($type->value, $allowed, strict: true)) {
            throw new MessageRejectedException(reason: 'attachment_type_not_allowed');
        }
    }

    /**
     * Reject an oversized upload against the per-type ceiling (0/unset = unbounded).
     * Same exception the send pipe raises, carrying both limits for the 413 body.
     */
    private function assertWithinSizeLimit(AttachmentType $type, int $sizeBytes, Panel $panel): void
    {
        $maxBytes = $this->maxBytes(type: $type->value, panel: $panel);

        if ($maxBytes > 0 && $sizeBytes > $maxBytes) {
            throw new AttachmentTooLargeException(maxBytes: $maxBytes, actualBytes: $sizeBytes);
        }
    }

    /**
     * The per-type byte ceiling, falling back to the global default. A zero or
     * unset limit means "unbounded" (mirrors ValidateAttachments).
     */
    private function maxBytes(string $type, Panel $panel): int
    {
        /** @var array<string, int> $perType */
        $perType = $panel->settingValue('attachments.max_size', []);

        return (int) ($perType[$type] ?? $perType['default'] ?? 0);
    }

    /**
     * The storage directory prefix for an upload: namespaced per panel and channel
     * so binaries stay separable. The StorageDriver appends its own collision-
     * resistant filename (keeping the original extension) under this prefix.
     */
    private function pathFor(Channel $channel, ?string $panel): string
    {
        return "chatom/{$this->panelSegment($panel)}/{$channel->getKey()}";
    }

    private function panelSegment(?string $panel): string
    {
        $segment = Str::slug((string) ($panel ?? 'default'));

        return $segment === '' ? 'default' : $segment;
    }
}
