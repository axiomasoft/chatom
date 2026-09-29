<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumSearchTables;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The forum search projection table — chatom_forum_search_document — a denormalised,
 * one-row-per-post index scanned by GET /forum/search. Its column shape lives in the
 * package's ForumSearchTables helper (parameterised by the space's IdStrategy so the
 * key columns match the messages / channels / actor key type), keeping this migration
 * a one-liner. On PostgreSQL the helper ALSO adds a generated tsvector column + GIN
 * index for weighted FTS; on sqlite/mysql only the portable body_text LIKE column is
 * created (the path the test suite exercises).
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumSearchTables)->createSearchTable(space: $this->space());
    }

    public function down(): void
    {
        (new ForumSearchTables)->dropSearchTable();
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
