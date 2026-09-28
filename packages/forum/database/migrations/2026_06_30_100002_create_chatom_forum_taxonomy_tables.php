<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumTables;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum taxonomy: categories, tags, tag-groups + members, the applied-tags
 * pivot and the category↔tag-group rules. The column shape lives in the package's
 * ForumTables helper (parameterised by the panel's IdStrategy so the keys match the
 * rest of the panel schema), keeping this migration a one-liner.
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
        (new ForumTables)->createTaxonomyTables(panel: $this->panel());
    }

    public function down(): void
    {
        (new ForumTables)->dropTaxonomyTables();
    }

    private function panel(): Panel
    {
        return app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));
    }
};
