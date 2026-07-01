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
    | The chatom panel this package owns and registers on chatom.panels. The forum
    | runs on its OWN panel (D12 per-panel opt-in) so its channels/messages/members
    | live in isolated forum_* tables, separate from the default chat messenger.
    | This is the SINGLE source for the panel name — every other forum reference
    | (the panel provider, the per-panel models, the side-table migrations) reads
    | config('forum.panel'). A host app may RENAME it to any dedicated name before the
    | registry builds. It must NOT be 'default': the forum requires its own panel, and
    | sharing the default messenger panel is unsupported in v1 (the provider throws
    | ForumPanelMisconfiguredException fail-fast rather than silently clobbering it).
    */
    'panel' => 'forum',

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

    /*
    |--------------------------------------------------------------------------
    | Moderation — the pre-publish PIPELINE gate (slice 7b)
    |--------------------------------------------------------------------------
    | The 3-layer moderation model is RBAC (grant matrix on the forum_topic type)
    | + a thin STORED trust band (chatom_forum_member_trust) + the core send
    | pipeline as a publish gate. These are the tunables for the pipeline layer.
    |
    | CONFIG-HONESTY (F4): every gate below is DEFAULT-OFF / permissive. With the
    | shipped defaults a forum post behaves EXACTLY as before this slice — nothing
    | is capped, nothing is held for approval, every post publishes as Sent. A gate
    | only activates when a host app raises a threshold here. The forum gate pipes
    | are registered on the forum_topic channel type's extra_pipes, so they run
    | ONLY for forum posts and never touch chat.
    |
    | DEFERRED (documented, NOT built in 7b): a spam classifier / Akismet pipe and
    | engagement-driven trust AUTO-PROMOTION — the band here is administered, not
    | earned automatically.
    */
    'moderation' => [
        /*
        | The default trust LEVEL a member has when no chatom_forum_member_trust row
        | exists for them. Deliberately HIGH so existing / unseeded members are
        | "trusted enough to post freely" — at or above every gate threshold below,
        | so the gates do not fire for them. Lower this (and seed new members below
        | it) only to subject new users to the caps. A stored per-member level
        | always overrides this baseline.
        */
        'default_trust_level' => 100,

        /*
        | The trust level a member is seeded at on first post when no row exists and
        | the host wants NEW users gated. null = do not auto-seed (the default: new
        | users inherit default_trust_level and are ungated). Set to e.g. 0 to place
        | first-time posters below the thresholds below.
        */
        'new_member_trust_level' => null,

        /*
        | ContentLimitsPipe — per-post caps on links / images / mentions for members
        | BELOW `below_trust_level`. Each cap is null = NO cap (disabled). A member
        | at or above below_trust_level is NEVER capped. Over a cap → a 422
        | MessageRejectedException with a machine reason (too_many_links /
        | too_many_images / too_many_mentions).
        */
        'content_limits' => [
            'below_trust_level' => 10,
            'max_links' => null,
            'max_images' => null,
            'max_mentions' => null,
        ],

        /*
        | ApprovalPolicyPipe — hold the first N posts of a below-threshold member for
        | moderator approval. require_approval_first_posts = 0 disables it (the
        | default). When > 0, a member BELOW below_trust_level whose visible post
        | count in the panel is under the threshold has their post persisted with
        | status Pending (held out of the public list, surfaced to moderators) rather
        | than Sent. A member at or above below_trust_level publishes normally.
        */
        'approval' => [
            'below_trust_level' => 10,
            'require_approval_first_posts' => 0,
        ],
    ],
];
