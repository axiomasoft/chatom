<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumTables;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum taxonomy: categories, tags, tag-groups + members, the applied-tags
 * pivot and the category↔tag-group rules. The column shape lives in the package's
 * ForumTables helper (parameterised by the space's IdStrategy so the keys match the
 * rest of the space schema), keeping this migration a one-liner.
 *
 * Runs AFTER the topics table migration: it also wires forum_topics.category_id to
 * forum_categories (the column already exists; here it gains its cascade-null FK on
 * a real RDBMS — see ForumTables::wireTopicCategoryForeignKey for the SQLite note).
 *
 * CATEGORY-FIRST: the category is the security/visibility boundary; tags are pure
 * facets and NEVER change a topic's visibility.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumTables)->createTaxonomyTables(space: $this->space());
    }

    public function down(): void
    {
        (new ForumTables)->dropTaxonomyTables();
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
