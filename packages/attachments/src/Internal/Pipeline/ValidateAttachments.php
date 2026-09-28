<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Pipeline;

use Chatom\Attachments\AttachmentsConfig;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Closure;

/**
 * Pipe 4 — validate each attachment against the configured allow-list and size
 * limits. Runs BEFORE PersistMessage and may reject: an unsupported type or an
 * oversized file. With no attachments it is a no-op. The allow-list and size
 * ceilings are per-panel settings (panel ?? global).
 */
final readonly class ValidateAttachments implements MessagePipe
{
    public function __construct(
        private PanelRegistry $panels,
        private CapabilityRegistry $capabilities,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        /** @var list<AttachmentData> $items */
        $items = $data->contributions['attachments'] ?? [];

        if ($items === []) {
            return $next($data);
        }

        $panel = $this->panels->get($data->panel ?? 'default');

        if (! $this->capabilities->forPanel($panel->getId())->allowsWrite(Capability::Attachments)) {
            throw new MessageRejectedException(reason: 'attachments_disabled');
        }

        foreach ($items as $attachment) {
            $this->validate(attachment: $attachment, panel: $panel);
        }

        return $next($data);
    }

    private function validate(AttachmentData $attachment, Panel $panel): void
    {
        /** @var array<int, string> $allowed */
        $allowed = AttachmentsConfig::setting($panel, 'allowed_types', []);

        if ($allowed !== [] && ! in_array($attachment->type->value, $allowed, strict: true)) {
            throw new MessageRejectedException(reason: 'attachment_type_not_allowed');
        }

        $maxBytes = $this->maxBytes(type: $attachment->type->value, panel: $panel);

        if ($maxBytes > 0 && $attachment->sizeBytes > $maxBytes) {
            throw new AttachmentTooLargeException(maxBytes: $maxBytes, actualBytes: $attachment->sizeBytes);
        }
    }

    /**
     * The per-type byte ceiling, falling back to the global default. A zero or
     * unset limit means "unbounded".
     */
    private function maxBytes(string $type, Panel $panel): int
    {
        /** @var array<string, int> $perType */
        $perType = AttachmentsConfig::setting($panel, 'max_size', []);

        return (int) ($perType[$type] ?? $perType['default'] ?? 0);
    }
}
