<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumPanel;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A named bundle of tags. Category↔tag rules (required/min/max/exclusive) are
 * expressed PER GROUP, not per individual tag, so a category can say e.g. "exactly
 * one tag from the 'topic type' group is required". `parent_tag_id` optionally roots
 * the group under a parent tag (a facet tree's node).
 *
 * @property string $id
 * @property string $name
 * @property string|null $parent_tag_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
final class ForumTagGroup extends Model
{
    use \Chatom\Forum\Moderation\Internal\Models\UsesForumPanel, HasChatomKey {
        UsesForumPanel::getConnectionName insteadof \Chatom\Support\Models\Concerns\HasChatomKey;
        UsesForumPanel::chatomIdStrategyKey insteadof \Chatom\Support\Models\Concerns\HasChatomKey;
    }

    public const TABLE = 'chatom_forum_tag_groups';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'parent_tag_id',
    ];

    public function getTable(): string
    {
        return self::TABLE;
    }

    /**
     * The optional parent tag this group is rooted under.
     *
     * @return BelongsTo<ForumTag, $this>
     */
    public function parentTag(): BelongsTo
    {
        return $this->belongsTo(related: ForumTag::class, foreignKey: 'parent_tag_id', ownerKey: 'id');
    }

    /**
     * The tags that belong to this group, via the membership pivot.
     *
     * @return BelongsToMany<ForumTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            related: ForumTag::class,
            table: ForumTagGroupMember::TABLE,
            foreignPivotKey: 'tag_group_id',
            relatedPivotKey: 'tag_id',
        );
    }
}
