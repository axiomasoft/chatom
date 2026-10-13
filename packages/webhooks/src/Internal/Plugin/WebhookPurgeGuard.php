<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Internal\Support\StoredValue;

/** Contribution registered through the plugin registrar. */
final class WebhookPurgeGuard implements MessagePurgeMember
{
    public function blocksPurge(Space $space, string $messageId): bool
    {
        $table = $space->table('webhook_deliveries');
        $connection = resolve(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));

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
        if ($this->blocksPurge($space, StoredValue::string($message->getKey()))) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentPurgeBlocked);
        }
    }
}
