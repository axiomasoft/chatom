<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy;

use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Models\Messages\Message;
use Chatom\Panels\Panel;
use Chatom\Plugins\Legacy\MessagePurgeParticipant;
use Chatom\Support\PanelTransaction;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class WebhookPurgeGuard implements MessagePurgeParticipant
{
    public function blocksPurge(Panel $panel, string $messageId): bool
    {
        $table = $panel->table('webhook_deliveries');
        $connection = PanelTransaction::connection($panel);

        if (! $connection->getSchemaBuilder()->hasTable($table)) {
            return false;
        }

        $payloads = $connection->table($table)
            ->whereIn('status', ['pending', 'leased'])
            ->pluck('payload');

        foreach ($payloads as $payload) {
            $decoded = is_string($payload) ? json_decode($payload, true) : $payload;

            if (! is_array($decoded)) {
                continue;
            }

            if (($decoded['message_id'] ?? null) === $messageId) {
                return true;
            }
        }

        return false;
    }

    public function purge(Panel $panel, Message $message): void
    {
        if ($this->blocksPurge($panel, (string) $message->getKey())) {
            throw new MessageRejectedException(reason: 'attachment_purge_blocked');
        }
    }
}
