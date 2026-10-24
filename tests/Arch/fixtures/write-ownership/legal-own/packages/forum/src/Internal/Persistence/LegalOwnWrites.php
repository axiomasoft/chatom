<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Persistence;

use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Spaces\Space;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/** Source probe: a feature writes its own tables only. Never executed. */
final class LegalOwnWrites
{
    public function __construct(private readonly ConnectionInterface $connection, private readonly Space $space) {}

    public function viaFacade(): void
    {
        DB::table('chatom_forum_topics')->where('channel_id', 1)->update(['slug' => 'a']);
    }

    public function viaSpaceTable(): void
    {
        $table = $this->space->table('topics');
        $this->connection->table($table)->insert(['channel_id' => 1]);
        $this->connection->table($this->space->table('categories'))->delete();
    }

    public function viaOwnModel(ForumTopic $topic): void
    {
        $topic->forceFill(['slug' => 'b'])->save();
        ForumTopic::query()->where('slug', 'x')->increment('view_count');
        (new ForumTopic)->newQuery()->truncate();
    }
}
