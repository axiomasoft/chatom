<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Channels\Models\Channel;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Operations::run() is public: it takes the space and the principal from the caller. Every forum Authorize stage
 * starts at assertOperation(), so the operation runs on the forum's storage space and as the principal named inside
 * the command, which keeps the grant checks below it about one and the same person and the same rows.
 *
 * The same stages run again in Reauthorize, inside the space transaction, where this guard locks the channel row and
 * then the actor's seat and decides on those rows (lockedAllows), so a revoke, mute, role change, archive or delete
 * that commits before the lock is seen, and one that comes later waits for this operation.
 */
final readonly class ForumActorGuard
{
    public function __construct(
        private ActorDirectory $actors,
        private ChannelTypeRegistry $types,
        private SpaceDefinitions $spaces,
        private ForumCompanionContext $forum,
        private MessageLookup $messages,
    ) {}

    /**
     * Forum stages lock and write forum-bound rows, so an operation started on another space (ids repeat across
     * spaces) would be authorized against that space's channel and written to the forum's.
     *
     * @throws ActionNotAllowedException
     */
    public function assertOperation(OperationContext $context, Actor $principal): void
    {
        $this->assertAllowed($this->storageSpace($context->space()->value) === $this->storageSpace($this->forum->space()->getId()));

        if (! $this->actors->refOf($principal)->equals($context->actor())) {
            throw ActionNotAllowedException::forMessage('The command actor is not the operation actor.');
        }
    }

    /** @throws ActionNotAllowedException */
    public function assertAllowed(bool $allowed): void
    {
        if (! $allowed) {
            throw ActionNotAllowedException::forMessage('This action is unauthorized.');
        }
    }

    /**
     * Operations::run() takes the command's rows as models: a channel, post, topic or flag of another space (ids
     * repeat across spaces) would be authorized and locked there while the operation writes in its own space.
     *
     * @throws ActionNotAllowedException
     */
    public function assertInSpace(OperationContext $context, Model ...$rows): void
    {
        $space = $this->storageSpace($context->space()->value);

        foreach ($rows as $row) {
            $this->assertAllowed(method_exists($row, 'chatomSpaceId') && $this->storageSpace(StoredValue::string($row->chatomSpaceId())) === $space);
        }
    }

    /**
     * Operations::run() takes the target row and its channel separately: a post, topic or flag of another channel —
     * or of the same channel id in another space — would be authorized against one channel and written to another.
     * The forum Authorize stages check this and the Persist stages again, right before they write by the row's key.
     *
     * @throws ActionNotAllowedException
     */
    public function assertInChannel(OperationContext $context, Model $row, string $column, Channel $channel): void
    {
        $this->assertInSpace($context, $channel, $row);
        $this->assertAllowed($this->stored($row, $column) === StoredValue::string($channel->getKey()));
    }

    /**
     * The post a flag reports, required in $channel: a flag of another channel or space is not resolved under this
     * channel's rights, and a flag whose post is gone matches no channel.
     *
     * @throws ActionNotAllowedException
     */
    public function flaggedPostIn(OperationContext $context, ForumFlag $flag, Channel $channel): Message
    {
        $this->assertInSpace($context, $flag);
        $post = $this->messages->find(id: $this->stored($flag, 'message_id'), space: $context->space()->value);
        $this->assertAllowed($post instanceof Message);
        assert($post instanceof Message);
        $this->assertInChannel($context, $post, 'channel_id', $channel);

        return $post;
    }

    /**
     * The post, locked and re-read inside the transaction. The route resolved it before the lock, so a delete or a
     * hide that committed since is seen here: the post must still be one $visibility shows (a deleted post never is;
     * a pending or hidden one only to a moderator). Otherwise it answers like a missing id.
     *
     * @throws MessageNotFoundException
     */
    public function lockShownPost(Message $post, MessageVisibility $visibility): Message
    {
        $locked = $post->newQuery()->withTrashed()->whereKey($post->getKey())->lockForUpdate()->first();

        if (! $locked instanceof Message || ! $visibility->shows($locked)) {
            throw MessageNotFoundException::forMessage('Unknown chatom message ['.StoredValue::string($post->getKey()).'].');
        }

        return $locked;
    }

    public function locked(OperationContext $context): bool
    {
        return $context->phase() === Phase::Reauthorize;
    }

    /**
     * The lifecycle rule every forum decision applies to the channel row it has: a deleted channel admits nothing, an
     * archived one no content write (votes, accepted answers), like core's read-only archive.
     *
     * @throws ActionNotAllowedException|ChannelArchivedException
     */
    public function assertOpen(Channel $channel, bool $write): void
    {
        $this->assertAllowed(! $channel->trashed());

        if ($write && $channel->getAttribute('archived_at') !== null) {
            $id = StoredValue::string($channel->getKey());

            throw ChannelArchivedException::forMessage("Chatom channel [{$id}] is archived.", ['channel_id' => $id]);
        }
    }

    /**
     * Reauthorize: lock the channel row, then the actor's seat — the order of every core membership and channel
     * transition — and decide on those rows as they are now: the lifecycle rule, an active seat, and for an action
     * no mute and the role's grant on the channel type (the rules of Authorizer::can). No plain read is trusted
     * here: inside an enclosing REPEATABLE READ transaction it could return a snapshot older than the lock.
     */
    public function lockedAllows(Channel $channel, Actor $actor, ?GrantableAction $action, bool $write): bool
    {
        $locked = $channel->newQuery()->withTrashed()->whereKey($channel->getKey())->lockForUpdate()->first();

        if (! $locked instanceof Channel) {
            return false;
        }

        $this->assertOpen($locked, $write);
        $ref = $this->actors->refOf($actor);
        $seat = ForumMember::query()
            ->where('channel_id', $locked->getKey())
            ->where('actor_type', $ref->type)->where('actor_id', $ref->id)
            ->whereNull('left_at')
            ->lockForUpdate()
            ->first();

        if (! $seat instanceof ChannelMember) {
            return false;
        }

        if (! $action instanceof GrantableAction) {
            return true;
        }

        $mutedUntil = $seat->muted_until;

        return (! $mutedUntil instanceof Carbon || ! $mutedUntil->isFuture())
            && $this->types->get(StoredValue::string($locked->getAttribute('type')))->allows(role: $seat->channel_role, action: $action);
    }

    /**
     * A command carries live models, which a contributed stage could alter in place after Authorize: a binding is
     * decided on the column as stored for the row's key. The columns read here (the channel of a post or topic, the
     * post of a flag) never change, so the plain read holds in Reauthorize and Persist too.
     */
    private function stored(Model $row, string $column): string
    {
        return StoredValue::string($row->newQueryWithoutScopes()->whereKey($row->getKey())->value($column));
    }

    /** The space whose rows an id stands for: an alias shares its target's storage, as chatomSpaceId() resolves it. */
    private function storageSpace(string $id): string
    {
        $space = SpaceId::from($id);

        return $this->spaces->has($space) ? ($this->spaces->get($space)->aliasOfId() ?? $id) : $id;
    }
}
