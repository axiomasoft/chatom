<?php

declare(strict_types=1);

namespace Chatom\Repositories\Attachments;

use Chatom\Contracts\Attachments\AttachmentStoreRepository;
use Chatom\Data\Attachments\AttachmentData;
use Chatom\Models\Attachments\Attachment;
use Chatom\Panels\PanelRegistry;
use Chatom\Support\PanelTransaction;

/**
 * Eloquent-backed attachment store, resolved panel-aware (D3/D13). The model class
 * comes from the panel's model map (a per-panel subclass on its own attachments
 * table, or the shared default Attachment on chatom_attachments), so rows always
 * land in the right schema. Opens no transactions and dispatches no events — the
 * write runs inside the send pipeline's surrounding transaction.
 *
 * Attachments are keyed by message_id alone: the attachments table is per-panel
 * (PanelTablesBuilder creates it under the panel's own table map) and carries no
 * panel discriminator column — the panel is encoded in the physical table, exactly
 * like messages and channels.
 */
final readonly class EloquentAttachmentStoreRepository implements AttachmentStoreRepository
{
    public function __construct(
        private PanelRegistry $panels,
    ) {}

    public function storeForMessage(string $messageId, array $attachments, ?string $panel = null): void
    {
        $model = $this->query(panel: $panel);

        // Idempotent replace: an idempotent resend (PersistMessage returned the
        // already-stored message) re-runs this pipe on the SAME message_id — clear
        // the message's rows first so the resend never doubles them. An empty list
        // then simply leaves the message with no attachments.
        $model->newQuery()->where('message_id', $messageId)->delete();

        foreach ($attachments as $attachment) {
            $model->newQuery()->create($this->row(messageId: $messageId, attachment: $attachment));
        }
    }

    /**
     * Map an upload-validated AttachmentData onto the row columns. meta is stored
     * AS-IS — it was validated/enriched at upload time (e.g. duration_ms), not
     * re-verified at send (deferred: server-verified tamper-resistance, Phase 2).
     *
     * @return array<string, mixed>
     */
    private function row(string $messageId, AttachmentData $attachment): array
    {
        return [
            'message_id' => $messageId,
            'type' => $attachment->type,
            'url' => $attachment->url,
            'size_bytes' => $attachment->sizeBytes,
            'name' => $attachment->name,
            'meta' => $attachment->meta === [] ? null : $attachment->meta,
        ];
    }

    /**
     * A fresh model instance of the panel's bound attachment class. Resolving the
     * class through the panel registry (not a hardcoded ::class) is what makes every
     * operation honour the per-panel table/model map (D3/D13).
     */
    private function query(?string $panel): Attachment
    {
        $resolved = $this->panels->get($panel ?? 'default');

        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $attachment = new $class;
        PanelTransaction::assertSame(panel: $resolved, model: $attachment);

        return $attachment;
    }
}
