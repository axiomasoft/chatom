<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Members\Models\ChannelMember;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Illuminate\Database\Eloquent\Builder;

/**
 * Per-space member model for the forum space.
 *
 * A thin CONCRETE subclass: HasChatomSpace resolves getTable() to the forum
 * space's "members" table (forum_members) and the space's id strategy, so the
 * core repositories rehydrate forum membership rows to the isolated table — never
 * a runtime $table footgun.
 */
final class ForumMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomEntity = 'members';

    /**
     * Read the space name from config('chatom-forum.space') — the single source the provider
     * and side-table migrations also read — so renaming the forum space re-points this
     * concrete model to the right {space}_* table. 'default' fails fast in the provider.
     */
    protected function chatomSpaceName(): string
    {
        return resolve(ForumSettings::class)->space;
    }

    /**
     * The topic channels where the actor holds an active seat — the ones the channel policy lets it view — as a
     * subquery, so a listing is bounded in SQL and its cursor stays exact.
     *
     * @return Builder<self>
     */
    public static function seatedChannelIds(ActorRef $actor): Builder
    {
        return self::query()->select('channel_id')
            ->where('actor_type', $actor->type)->where('actor_id', $actor->id)
            ->whereNull('left_at');
    }
}
