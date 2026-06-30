<?php

declare(strict_types=1);

namespace Chatom\Forum\Services\Topics;

use Chatom\Enums\ChannelTypes\ChannelAction;
use Chatom\Enums\Members\MemberRole;
use Chatom\Support\ChannelTypeRegistry;

/**
 * Read-only evaluator for the forum create gate. A topic has no channel yet at
 * creation time, so the usual member+grant check (SenderAuthorization, which needs
 * an existing ChannelMember) cannot run. Instead the decision flows through the
 * SAME forum_topic grant matrix every other forum action uses: the CreateTopic
 * grant is evaluated for the role the author would be SEATED with (config
 * forum.creator_role). So a deployment that drops CreateTopic from the creator
 * role — or seats authors as guest — turns topic creation off without any ad-hoc
 * role check in the controller.
 *
 * No persistence, no Request — a pure evaluator (canon: *Service read-only).
 */
final readonly class ForumTopicAuthorization
{
    /**
     * The channel type the forum owns; the grant matrix is read from its
     * definition.
     */
    private const TYPE = 'forum_topic';

    public function __construct(
        private ChannelTypeRegistry $types,
    ) {}

    /**
     * Whether the configured creator role is granted CreateTopic in the
     * forum_topic type. Drives the POST /forum/topics 403.
     */
    public function canCreateTopic(): bool
    {
        return $this->types->get(self::TYPE)->allows(
            role: $this->creatorRole(),
            action: ChannelAction::CreateTopic,
        );
    }

    /**
     * Whether the configured creator role is granted ManageTags in the forum_topic
     * type. A topic has no channel yet at creation time, so applying a RESTRICTED
     * tag while opening a topic is gated by THIS grant (the same matrix every forum
     * action uses). Lacking it while a restricted tag is requested is a 403 — never
     * a silent drop, never a visibility change. Unrestricted tags do not consult this
     * gate at all.
     */
    public function canManageTagsAsCreator(): bool
    {
        return $this->types->get(self::TYPE)->allows(
            role: $this->creatorRole(),
            action: ChannelAction::ManageTags,
        );
    }

    /**
     * The MemberRole a topic author is seated with (config-driven, defaults to
     * Member). Falls back to Member when the config value is not a known role.
     */
    public function creatorRole(): MemberRole
    {
        $configured = config('forum.creator_role', MemberRole::Member->value);

        return MemberRole::tryFrom(is_string($configured) ? $configured : '') ?? MemberRole::Member;
    }
}
