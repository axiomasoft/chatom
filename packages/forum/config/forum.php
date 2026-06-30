<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| chatom/forum configuration
|--------------------------------------------------------------------------
| Tunables for the forum extension. The `forum_topic` channel-type definition
| itself is NOT declared here — ForumServiceProvider pushes it onto
| chatom.channel_types (the core OVERRIDE/EXTEND surface) in a config-cache-safe
| way, so it is hydrated by ChannelTypeDefinition::fromArray exactly like any
| consumer-declared type. A host app may still override `forum_topic` in its own
| chatom.channel_types and that explicit declaration always wins.
*/

return [
    /*
    | The channel type name this package owns and registers on
    | chatom.channel_types. Kept here so other forum code references one constant.
    */
    'channel_type' => 'forum_topic',

    /*
    | The MemberRole the topic author is seated with on the channel they create.
    | The CreateTopic grant is evaluated against THIS role in the forum_topic
    | grant matrix, so the create gate is driven entirely by the typed grants
    | (no ad-hoc role check): an author whose seat-role lacks CreateTopic is 403.
    | Default `member` — a regular member may open topics, a guest may not.
    */
    'creator_role' => 'member',

    /*
    | Default flat-mode for new topics and the allowed set. flat is a single
    | sequential post list; flat_with_reply_refs keeps the flat order but lets a
    | post carry a soft reply pointer (rendered as a quote, not a thread).
    */
    'forum_mode' => 'flat',
    'forum_modes' => ['flat', 'flat_with_reply_refs'],
];
