<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Compatibility;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Source probe of the permanent external-host adapter shape (P2.5 installs the real one). Never executed. */
final class LegacyHostNodeStateAdapter
{
    public function persist(Model $row, string $owner): void
    {
        if ($owner === 'chatom') {
            throw new LogicException('LEGACY_HOST_OWNER_REQUIRED');
        }
        $row->save();
    }

    public function persistUnguarded(Model $row): void
    {
        $row->save();
    }

    public function persistCore(string $id): void
    {
        if ($id === '') {
            throw new LogicException('LEGACY_HOST_OWNER_REQUIRED');
        }
        DB::table('chatom_forum_topics')->where('channel_id', $id)->update(['slug' => 'x']);
    }
}
