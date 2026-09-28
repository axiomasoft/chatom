<?php

declare(strict_types=1);

use Chatom\Forum\Internal\Schema\ForumVoteTables;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Database\Migrations\Migration;

/**
 * The dedicated forum vote tables — chatom_forum_message_votes (one up/down ballot
 * per post per voter) and chatom_forum_message_vote_stats (the Wilson-ranked
 * aggregate recomputed from the ballots). Votes are a DEDICATED table, NOT two
 * reserved emoji reactions. Their column shape lives in the package's ForumVoteTables
 * helper (parameterised by the panel's IdStrategy so message_id / member_id match the
 * messages / actor key type), keeping this migration a one-liner.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new ForumVoteTables)->createVoteTables(panel: $this->panel());
    }

    public function down(): void
    {
        (new ForumVoteTables)->dropVoteTables();
    }

    private function panel(): Panel
    {
        return app(PanelRegistry::class)->get((string) config('chatom-forum.panel', 'forum'));
    }
};
