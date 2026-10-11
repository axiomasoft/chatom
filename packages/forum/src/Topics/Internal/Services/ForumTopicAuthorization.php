<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Members\Enums\MemberRole;
use Chatom\Spaces\Data\SpaceId;

/**
 * Read-only evaluator for the forum topic gates. Two decision shapes live here:
 *
 *   - CREATE: a topic has no channel yet at creation time, so the usual member+grant
 *     check (SenderAuthorization, which needs an existing ChannelMember) cannot run.
 *     The decision flows through the SAME forum_topic grant matrix every other forum
 *     action uses: the CreateTopic grant is evaluated for the role the author would be
 *     SEATED with (config forum.creator_role). So a deployment that drops CreateTopic
 *     from the creator role — or seats authors as guest — turns topic creation off
 *     without any ad-hoc role check in the controller.
 *
 *   - ACCEPT-ANSWER: the topic already has a channel, so accepting a post as its answer
 *     goes through the SAME member+grant path the votes slice uses (core's
 *     SenderAuthorization): the acceptor must be an active MEMBER of the topic channel
 *     AND their seat role must be granted ForumAction::AcceptAnswer (and not be muted).
 *     A non-member or a member lacking the grant is denied — NOT the creator-role
 *     shortcut, NOT an ad-hoc role check.
 *
 * No persistence, no Request — a pure evaluator (canon: *Service read-only).
 */
final readonly class ForumTopicAuthorization
{
    /**
     * The channel type the forum owns; the grant matrix is read from its
     * definition.
     */
    private const string TYPE = 'forum_topic';

    public function __construct(
        private ChannelTypeRegistry $types,
        private Authorizer $authorization,
        private ActorDirectory $actors,
        private ForumSettings $forumSettings,
        private ForumActorGuard $guard,
    ) {}

    /**
     * Whether the configured creator role is granted CreateTopic in the
     * forum_topic type. Drives the POST /forum/topics 403.
     */
    public function canCreateTopic(): bool
    {
        return $this->types->get(self::TYPE)->allows(
            role: $this->creatorRole(),
            action: ForumAction::CreateTopic,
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
            action: ForumAction::ManageTags,
        );
    }

    /**
     * Whether $actor may accept a post as $channel's answer: they must be an active
     * member of the topic channel AND their seat role must be granted
     * ForumAction::AcceptAnswer (and not be muted). Reuses core's SenderAuthorization
     * — the exact member+grant path the votes gate uses — so a non-member has no
     * ChannelMember and is denied (the controller turns that into a 403
     * ActionNotAllowedException). No creator-role shortcut, no ad-hoc role check. $locked (Reauthorize) locks the
     * rows first.
     */
    public function canAcceptAnswer(Channel $channel, Actor $actor, bool $locked = false): bool
    {
        if ($locked) {
            if (! $this->guard->lockedAllows(channel: $channel, actor: $actor, action: ForumAction::AcceptAnswer, write: true)) {
                return false;
            }
        } else {
            $this->guard->assertOpen($channel, write: true);
        }

        $space = $this->spaceOf($channel);

        return $this->authorization->can(
            $this->actors->refOf($actor),
            ForumAction::AcceptAnswer,
            ChannelId::from(StoredValue::string($channel->getKey())),
            SpaceId::from($space),
        );
    }

    /**
     * The space the channel lives on, read from its model storage owner, so the
     * membership lookup hits the RIGHT per-space roster (forum_members on the forum
     * space) rather than the default chatom_channel_members. Null = the default space.
     */
    private function spaceOf(Channel $channel): string
    {
        return $channel->chatomSpaceId();
    }

    /**
     * The MemberRole a topic author is seated with (config-driven, defaults to
     * Member). Falls back to Member when the config value is not a known role.
     */
    public function creatorRole(): MemberRole
    {
        return MemberRole::from($this->forumSettings->creatorRole);
    }
}
