<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Pipeline\Facts\ForumAuditEntry;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicStoreRepository;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\MessageVisibility;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Illuminate\Validation\ValidationException;

/**
 * forum.accept-answer / Persist: marks a single post as a topic's accepted answer.
 *
 * The pointer is SINGLE: a topic has at most one accepted answer, so accepting always REPLACES whatever was accepted
 * before (no history, no multi-accept in this slice — clearing is out of scope). The behaviour is therefore idempotent
 * by construction:
 *   - accepting the already-accepted post is a no-op re-stamp (same pointer, refreshed accepted_at /
 *     accepted_by_member_id);
 *   - accepting a different post switches the single pointer.
 *
 * Belonging guard: the post MUST belong to the topic's OWN channel. A foreign message (another topic's post, a
 * message from another channel) is rejected with a 422 — the pointer never leaves the topic's channel, so a client
 * cannot stamp an unrelated message as this topic's answer.
 *
 * The belonging check + pointer stamp + needs_rerank flag run in the operation's one transaction, so the pointer and
 * the re-rank flag move together. The audit row is recorded after commit (RecordForumAudit).
 */
final readonly class PersistAcceptAnswer implements Stage
{
    public function __construct(
        private ForumTopicStoreRepository $store,
        private MessageLookup $messages,
        private ActorDirectory $actors,
        private SpaceTransactions $transactions,
        private ForumActorGuard $guard,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof AcceptAnswerCommand);

        $found = $this->messages->find(id: $command->messageId, space: $context->space()->value)
            ?? throw MessageNotFoundException::forMessage("Unknown chatom message [{$command->messageId}].");
        $this->transactions->assertSame($context->space(), $found);

        $topic = ForumTopic::query()
            ->whereKey($command->topic->getKey())
            ->lockForUpdate()
            ->firstOrFail();
        // The locked topic, right before the write by its key: no stage after Reauthorize retargets the answer.
        $this->guard->assertInChannel($context, $topic, 'channel_id', $command->channel);

        $message = $found->newQuery()
            ->whereKey($found->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $acceptor = $this->actors->refOf($command->acceptor);

        $this->assertBelongsToTopic(topic: $topic, message: $message, requested: $command->messageId);
        $this->assertActorKey($topic, $acceptor);

        $context->put($this->store->acceptAnswer(
            topic: $topic,
            messageId: StoredValue::string($message->getKey()),
            acceptorId: $acceptor,
        ));
        $context->put(new ForumAuditEntry(
            action: AuditAction::Moderate,
            actor: $command->acceptor,
            target: [
                'channel_id' => StoredValue::string($command->topic->getKey()),
                'topic_id' => StoredValue::string($command->topic->getKey()),
                'message_id' => StoredValue::string($message->getKey()),
                'action' => 'accept',
            ],
        ));
    }

    /**
     * The post must live in this topic's channel and be shown in it. One in another topic, or one withheld from the
     * stream (pending, hidden), answers exactly like an unknown id: the 404 of a missing message keyed by the requested
     * id, so accepting is no probe for posts the caller cannot see.
     *
     * @throws MessageNotFoundException
     */
    private function assertBelongsToTopic(ForumTopic $topic, Message $message, string $requested): void
    {
        // An accepted answer is shared by every reader of the topic (its payload, "solved", the score): the stream.
        if (StoredValue::string($message->getAttribute('channel_id')) !== StoredValue::string($topic->getKey())
            || ! MessageVisibility::stream()->shows($message)) {
            throw MessageNotFoundException::forMessage("Unknown chatom message [{$requested}].");
        }
    }

    /**
     * The stored acceptor is the Actor key. A channel-membership row id is a different identity and is rejected
     * (DATA-ACTOR).
     */
    private function assertActorKey(ForumTopic $topic, ActorRef $acceptorId): void
    {
        // Actor ids belong to their provider and need not be UUID/ULID keys of membership rows.
        $membership = new ForumMember;

        if (! $membership->acceptsChatomKey($acceptorId->id)) {
            return;
        }

        $member = $membership->newQuery()->whereKey($acceptorId->id)->first();

        if ($member === null) {
            return;
        }

        if (StoredValue::string($member->getAttribute('channel_id')) === StoredValue::string($topic->getKey())
            && ! ActorRef::of(StoredValue::string($member->getAttribute('actor_type')), StoredValue::string($member->getAttribute('actor_id')))->equals($acceptorId)) {
            throw ValidationException::withMessages([
                'accepted_by_member_id' => ['The acceptor must be an actor key, not a membership row id.'],
            ]);
        }
    }
}
