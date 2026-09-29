<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Schema;

use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Models\Internal\PollExtension;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Forward checks for a nonempty ballot option and cross-space poll storage.
 * The unique (poll_instance_id, user_id, option_id) key already exists. The
 * shared extension table cannot FK to default messages when its `space` also
 * names a dedicated forum message table. SQLite skips the out-of-band check;
 * the handler still rejects an empty option.
 */
final class PollIntegritySchema
{
    public function apply(): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        // One poll sidecar stores extension instances for both the default and
        // forum spaces. A hard FK to default chatom_messages rejects a valid
        // forum_messages id. The owning-space message check stays in the write
        // path; ballots retain their FK to the poll instance.
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement(
                'ALTER TABLE '.PollExtension::TABLE.' DROP CONSTRAINT IF EXISTS chatom_poll_extensions_message_id_foreign',
            );
        }

        DB::statement(
            'ALTER TABLE '.PollVote::TABLE." ADD CONSTRAINT chatom_poll_votes_option_check CHECK (option_id <> '')",
        );
    }

    public function revert(): void
    {
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        $sql = $driver === 'mysql'
            ? 'ALTER TABLE '.PollVote::TABLE.' DROP CHECK chatom_poll_votes_option_check'
            : 'ALTER TABLE '.PollVote::TABLE.' DROP CONSTRAINT IF EXISTS chatom_poll_votes_option_check';

        DB::statement($sql);
        // The cross-space message FK cannot be restored after a forum poll has
        // been written. Recovery of this forward compatibility step is by
        // restoring a backup or removing those rows before an explicit FK add.
    }
}
