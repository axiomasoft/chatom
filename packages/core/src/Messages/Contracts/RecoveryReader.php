<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

/**
 * Current-rights read of one channel scope on the panel connection.
 * History pagination, the private read mark, and the recovery checkpoint
 * stay distinct fields of the returned array.
 *
 * @phpstan-type RecoveryRead array{
 *     found: bool,
 *     panel_id: string,
 *     active_member: bool,
 *     channel: array<string, mixed>|null,
 *     members: list<array<string, mixed>>,
 *     removed_member_ids: list<string>,
 *     messages: list<array<string, mixed>>,
 *     history_continuation: string|null,
 *     reactions: list<array<string, mixed>>,
 *     pins: list<array<string, mixed>>,
 *     extensions: list<array<string, mixed>>,
 *     viewer_read_position: int|null,
 *     high_position: int
 * }
 */
interface RecoveryReader
{
    /**
     * @return RecoveryRead
     */
    public function read(string $panelId, string $channelId, string $actorId, int $messageLimit): array;
}
