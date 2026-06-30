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
];
