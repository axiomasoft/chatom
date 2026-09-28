<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Legacy;

use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Legacy\MessagePurgeParticipant;
use Chatom\Spaces\Space;
use Chatom\Spaces\SpaceTransaction;

/** @internal Temporary seam; replaced by the plugin registrar. */
final class WebhookPurgeGuard implements MessagePurgeParticipant
{
    public function blocksPurge(Space $space, string $messageId): bool
    {
        $table = $space->table('webhook_deliveries');
        $connection = SpaceTransaction::connection($space);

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

    public function purge(Space $space, Message $message): void
    {
        if ($this->blocksPurge($space, (string) $message->getKey())) {
            throw new MessageRejectedException(reason: 'attachment_purge_blocked');
        }
    }
}
