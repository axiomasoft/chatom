<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumVoteTables;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Illuminate\Database\Migrations\Migration;

/**
 * The dedicated forum vote tables — chatom_forum_message_votes (one up/down ballot
 * per post per voter) and chatom_forum_message_vote_stats (the Wilson-ranked
 * aggregate recomputed from the ballots). Votes are a DEDICATED table, NOT two
 * reserved emoji reactions. Their column shape lives in the package's ForumVoteTables
 * helper (parameterised by the space's IdStrategy so message_id / member_id match the
 * messages / actor key type), keeping this migration a one-liner.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumVoteTables)->createVoteTables(space: $this->space());
    }

    public function down(): void
    {
        (new ForumVoteTables)->dropVoteTables();
    }

    private function space(): Space
    {
        return app(SpaceRegistry::class)->get((string) config('chatom-forum.space', 'forum'));
    }
};
