<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Schema;

use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategoryTagRule;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/**
 * Forward constraints for an already-published forum schema. Published
 * migrations stay untouched. SQLite cannot add these checks out of band; the
 * model layer rejects the same rows there.
 */
final class ForumIntegritySchema
{
    public function apply(Space $space): void
    {
        $connection = app(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
        $this->addRankKeys($connection);

        if ($connection->getDriverName() === 'sqlite') {
            return;
        }

        if ($connection->getDriverName() === 'mysql') {
            // MySQL forbids CHECK on a column with an ON DELETE SET NULL foreign key.
            // BEFORE triggers preserve both self-parent rejection and the referential action.
            $this->mysqlParentGuard($connection, ForumCategory::TABLE, 'chatom_forum_categories_parent_check');
            $this->mysqlParentGuard($connection, ForumTag::TABLE, 'chatom_forum_tags_parent_check');
        } else {
            $this->check($connection, ForumCategory::TABLE, 'chatom_forum_categories_parent_check', 'parent_id IS NULL OR parent_id <> id');
            $this->check($connection, ForumTag::TABLE, 'chatom_forum_tags_parent_check', 'parent_id IS NULL OR parent_id <> id');
        }
        $this->check(
            $connection,
            ForumCategoryTagRule::TABLE,
            'chatom_forum_category_tag_rules_bounds_check',
            '(min_count IS NULL OR min_count >= 0) AND (max_count IS NULL OR max_count >= 0) AND (min_count IS NULL OR max_count IS NULL OR max_count >= min_count)',
        );
        $this->check(
            $connection,
            ForumTopic::TABLE,
            'chatom_forum_topics_mode_check',
            "forum_mode IN ('flat', 'flat_with_reply_refs')",
        );
        $this->check($connection, ForumMessageVote::TABLE, 'chatom_forum_message_votes_value_check', 'vote IN (-1, 1)');

        $messages = $space->table('messages');
        $this->foreign($connection, ForumTopic::TABLE, 'first_message_id', 'chatom_forum_topics_first_message_fk', $messages);
        $this->foreign($connection, ForumTopic::TABLE, 'accepted_message_id', 'chatom_forum_topics_accepted_message_fk', $messages);

        if ($connection->getDriverName() === 'pgsql') {
            $this->cycleGuard($connection, ForumCategory::TABLE, 'chatom_forum_categories_cycle_guard', 1);
            $this->cycleGuard($connection, ForumTag::TABLE, 'chatom_forum_tags_cycle_guard', 2);
        }
    }

    public function revert(Space $space): void
    {
        $connection = app(SpaceTransactions::class)->connection(SpaceId::from(($space)->getId()));
        $schema = $connection->getSchemaBuilder();

        if ($schema->hasColumn(ForumTopic::TABLE, 'hot_rank_key')) {
            $schema->table(ForumTopic::TABLE, function (Blueprint $table): void {
                $table->dropIndex('chatom_forum_topics_hot_key_idx');
                $table->dropIndex('chatom_forum_topics_top_key_idx');
            });

            $schema->table(ForumTopic::TABLE, function (Blueprint $table): void {
                $table->dropColumn(['hot_rank_key', 'top_rank_key']);
            });
        }

        if ($connection->getDriverName() === 'sqlite') {
            return;
        }

        if ($connection->getDriverName() === 'pgsql') {
            $this->dropCycleGuard($connection, ForumCategory::TABLE, 'chatom_forum_categories_cycle_guard');
            $this->dropCycleGuard($connection, ForumTag::TABLE, 'chatom_forum_tags_cycle_guard');
        }

        foreach ([ForumCategory::TABLE => 'chatom_forum_categories_parent_check', ForumTag::TABLE => 'chatom_forum_tags_parent_check'] as $table => $name) {
            if ($connection->getDriverName() === 'mysql') {
                foreach (['insert', 'update'] as $event) {
                    $connection->statement("DROP TRIGGER IF EXISTS {$name}_{$event}");
                }
            } else {
                $this->dropConstraint($connection, $table, $name);
            }
        }
        $this->dropConstraint($connection, ForumCategoryTagRule::TABLE, 'chatom_forum_category_tag_rules_bounds_check');
        $this->dropConstraint($connection, ForumTopic::TABLE, 'chatom_forum_topics_mode_check');
        $this->dropConstraint($connection, ForumMessageVote::TABLE, 'chatom_forum_message_votes_value_check');
        $schema->table(ForumTopic::TABLE, function (Blueprint $table): void {
            $table->dropForeign('chatom_forum_topics_first_message_fk');
            $table->dropForeign('chatom_forum_topics_accepted_message_fk');
        });
    }

    private function addRankKeys(Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();

        if ($schema->hasColumn(ForumTopic::TABLE, 'hot_rank_key')) {
            return;
        }

        $zero = ForumRankKey::zero();

        $schema->table(ForumTopic::TABLE, function (Blueprint $table) use ($zero): void {
            $table->char('hot_rank_key', 21)->default($zero);
            $table->char('top_rank_key', 21)->default($zero);
            $table->index(['hot_rank_key', 'channel_id'], 'chatom_forum_topics_hot_key_idx');
            $table->index(['top_rank_key', 'channel_id'], 'chatom_forum_topics_top_key_idx');
        });

        $connection->table(ForumTopic::TABLE)->orderBy('channel_id')->lazy()->each(function (object $row) use ($connection): void {
            $connection->table(ForumTopic::TABLE)->where('channel_id', $row->channel_id)->update([
                'hot_rank_key' => ForumRankKey::fromFloat((float) $row->hot_score),
                'top_rank_key' => ForumRankKey::fromFloat((float) $row->top_score),
            ]);
        });

        unset($zero);
    }

    private function mysqlParentGuard(Connection $connection, string $table, string $name): void
    {
        foreach (['insert', 'update'] as $event) {
            $connection->statement("CREATE TRIGGER {$name}_{$event} BEFORE {$event} ON {$table} FOR EACH ROW
                BEGIN
                    IF NEW.parent_id IS NOT NULL AND NEW.parent_id = NEW.id THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$name}';
                    END IF;
                END");
        }
    }

    private function check(Connection $connection, string $table, string $name, string $expression): void
    {
        $connection->statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
    }

    private function foreign(Connection $connection, string $table, string $column, string $name, string $references): void
    {
        $connection->statement(
            "ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$column}) REFERENCES {$references} (id) ON DELETE SET NULL",
        );
    }

    private function dropConstraint(Connection $connection, string $table, string $name): void
    {
        $driver = $connection->getDriverName();
        $sql = $driver === 'mysql'
            ? "ALTER TABLE {$table} DROP CHECK {$name}"
            : "ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}";

        $connection->statement($sql);
    }

    private function cycleGuard(Connection $connection, string $table, string $function, int $lockKey): void
    {
        $connection->statement(sprintf(<<<'SQL'
CREATE OR REPLACE FUNCTION %s() RETURNS trigger AS $guard$
BEGIN
    IF NEW.parent_id IS NULL THEN
        RETURN NEW;
    END IF;

    PERFORM pg_advisory_xact_lock(5361, %d);

    IF EXISTS (
        WITH RECURSIVE ancestors AS (
            SELECT id, parent_id FROM %s WHERE id = NEW.parent_id
            UNION
            SELECT parent.id, parent.parent_id
            FROM %s AS parent
            JOIN ancestors ON parent.id = ancestors.parent_id
        )
        SELECT 1 FROM ancestors WHERE id = NEW.id
    ) THEN
        RAISE EXCEPTION 'A taxonomy parent would close a cycle' USING ERRCODE = '23514';
    END IF;

    RETURN NEW;
END;
$guard$ LANGUAGE plpgsql
SQL, $function, $lockKey, $table, $table));
        $connection->statement("CREATE TRIGGER {$function} BEFORE INSERT OR UPDATE OF parent_id ON {$table} FOR EACH ROW EXECUTE FUNCTION {$function}()");
    }

    private function dropCycleGuard(Connection $connection, string $table, string $function): void
    {
        $connection->statement("DROP TRIGGER IF EXISTS {$function} ON {$table}");
        $connection->statement("DROP FUNCTION IF EXISTS {$function}()");
    }
}
