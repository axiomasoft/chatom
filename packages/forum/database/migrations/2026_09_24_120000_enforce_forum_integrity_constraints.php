<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumIntegritySchema;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * Forward integrity for forum topics, taxonomy, votes and rank keys.
 * Does not edit the published 2026_06_30 migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumIntegritySchema)->apply(space: $this->space());
    }

    public function down(): void
    {
        (new ForumIntegritySchema)->revert(space: $this->space());
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
