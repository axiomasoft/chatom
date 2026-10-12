<?php

declare(strict_types=1);

namespace Chatom\Authorization\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Data\ChannelTypeDefinition;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Support\Internal\Values;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;

/**
 * Read-only evaluator of "may this actor do this action in this channel" — the
 * single place the membership + grant + mute/ban rules live (read-side, no
 * persistence, no Request). The AuthorizeSender pipe uses it for sending; the
 * ReactionService reuses canReact() so the reaction rule is not
 * duplicated.
 *
 * Reactions: adding a reaction requires BOTH the channel-type
 * `reactions` flag to be on AND the role to be granted ChannelAction::AddReaction
 * — checking only the grant would let reactions through on a type that disabled
 * them, and checking only the flag would ignore the role matrix.
 */
final class SenderAuthorization
{
    /** Inside current(): seat reads lock the row and read it as committed now. */
    private bool $current = false;

    /** Collaborators are resolved per call: one instance serves a whole request or job (scoped), while registries may be rebuilt. */
    public function __construct(private readonly Container $app) {}

    /**
     * The active membership of the actor, or null when they are not a member. Inside current() the seat is read with
     * a lock, as committed now.
     */
    public function memberOf(string $channelId, ActorRef $userId, ?string $space = null): ?ChannelMember
    {
        return $this->current
            ? $this->channels()->lockMemberForReadMark(channelId: $channelId, userId: $userId, space: $space)
            : $this->channels()->memberOf(channelId: $channelId, userId: $userId, space: $space);
    }

    /**
     * Run $work with every seat read current: the runner wraps the Reauthorize phase and a receipt replay in it, so
     * every membership, role and mute decision there — by a stage, a policy or the Authorizer — reads the seat with a
     * lock (after the operation's channel lock: channel, then seat). A plain read inside a transaction the host opened
     * before could answer from that transaction's snapshot (MySQL repeatable read) and miss a revoke, demotion or mute
     * committed since.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function current(Closure $work): mixed
    {
        $previous = $this->current;
        $this->current = true;

        try {
            return $work();
        } finally {
            $this->current = $previous;
        }
    }

    /**
     * Whether the member's role is granted the action by the channel type, and
     * the member is not currently muted. Membership itself is the caller's
     * precondition (a non-member has no ChannelMember to pass here).
     */
    public function allows(ChannelMember $member, GrantableAction $action, string $channelType): bool
    {
        if ($this->isMuted($member)) {
            return false;
        }

        return $this->definition($channelType)->allows(role: $member->channel_role, action: $action);
    }

    /**
     * Whether the member may add a reaction: BOTH the type-level reactions flag
     * AND the AddReaction grant must hold (and the member must not be muted).
     */
    public function canReact(ChannelMember $member, string $channelType): bool
    {
        if (! $this->definition($channelType)->reactions) {
            return false;
        }

        return $this->allows(member: $member, action: ChannelAction::AddReaction, channelType: $channelType);
    }

    /**
     * Whether the member may interact with an interactive extension (poll vote,
     * button press, …): the role must be granted ChannelAction::InteractWithExtension
     * and the member must not be muted. Reused by an ExtensionHandler so the
     * interaction rule is not duplicated per kind. Unlike reactions there
     * is no type-level on/off flag — an extension's presence in the document is the
     * opt-in, so only the grant gates it.
     */
    public function canInteract(ChannelMember $member, string $channelType): bool
    {
        return $this->allows(member: $member, action: ChannelAction::InteractWithExtension, channelType: $channelType);
    }

    /**
     * Archived channels are read-only for content writes: sends, edits, reactions and pins
     * answer 409 `channel_archived`. Reading, read receipts, message deletion, unarchive and
     * channel deletion stay open. Callers pass the channel row their lock stage holds, so a
     * write cannot commit after a concurrent archive.
     *
     * @throws ChannelArchivedException when the channel is archived
     */
    public function assertNotArchived(Channel $channel): void
    {
        if ($channel->archived_at !== null) {
            $channelId = Values::string($channel->getKey());

            throw ChannelArchivedException::forMessage("Chatom channel [{$channelId}] is archived.", ['channel_id' => $channelId]);
        }
    }

    /**
     * Whether the member is currently muted (muted_until in the future).
     */
    public function isMuted(ChannelMember $member): bool
    {
        $mutedUntil = $member->muted_until;

        return $mutedUntil instanceof Carbon && $mutedUntil->isFuture();
    }

    private function channels(): ChannelRepository
    {
        return $this->app->make(ChannelRepository::class);
    }

    private function definition(string $channelType): ChannelTypeDefinition
    {
        return $this->app->make(ChannelTypeRegistry::class)->get($channelType);
    }
}
