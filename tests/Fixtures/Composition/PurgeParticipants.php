<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Messages\Contracts\MessagePurgeMember;
use Chatom\Messages\Contracts\MessagePurgeParticipant;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Support\Facades\DB;

class PurgeParticipant implements MessagePurgeParticipant
{
    public static array $calls = [];

    public static bool $veto = false;

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        self::$calls[] = ['veto', $space->value, $message->value];

        return false;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void
    {
        self::$calls[] = ['purge', $space->value, $message->id->value, DB::connection()->transactionLevel()];
        DB::table('p25_purge_rows')->where('message_id', $message->id->value)->delete();
    }
}

final class PurgeVeto extends PurgeParticipant
{
    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        self::$calls[] = ['veto-last', $space->value, $message->value];

        return self::$veto;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void {}
}

/** External-host compatibility fixture keeps the original Implement signature and contribution order. */
final class LegacyPurgeHost implements MessagePurgeMember
{
    public function blocksPurge(Space $space, string $messageId): bool
    {
        PurgeParticipant::$calls[] = ['legacy-veto', $space->getId(), $messageId];

        return false;
    }

    public function purge(Space $space, Message $message): void
    {
        PurgeParticipant::$calls[] = ['legacy-purge', $space->getId(), (string) $message->getKey()];
    }
}
