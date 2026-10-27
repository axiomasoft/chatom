<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Plugin;

use Chatom\Messages\Contracts\MessagePurgeParticipant;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;

/** Contribution registered through the plugin registrar. */
final class WebhookPurgeGuard implements MessagePurgeParticipant
{
    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        $space = resolve(SpaceDefinitions::class)->get($space);
        $messageId = $message->value;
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

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        if ($this->blocksPurge($space, $message->id)) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentPurgeBlocked);
        }
    }
}
