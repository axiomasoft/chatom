<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Actions;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Internal\Services\ForumCompanionContext;
use Chatom\Forum\Topics\Internal\Data\AcceptAnswerCommand;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicStoreRepository;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;

/**
 * Marks a single post as a topic's accepted answer atomically.
 *
 * The pointer is SINGLE: a topic has at most one accepted answer, so accepting always
 * REPLACES whatever was accepted before (no history, no multi-accept in this slice —
 * clearing is out of scope). The behaviour is therefore idempotent by construction:
 *   - accepting the already-accepted post is a no-op re-stamp (same pointer, refreshed
 *     accepted_at / accepted_by_member_id);
 *   - accepting a different post switches the single pointer.
 *
 * Belonging guard: the post MUST belong to the topic's OWN channel. A foreign message
 * (another topic's post, a message from another channel) is rejected with a 422 — the
 * pointer never leaves the topic's channel, so a client cannot stamp an unrelated
 * message as this topic's answer.
 *
 * The whole sequence — belonging check + pointer stamp + needs_rerank flag — runs in
 * one forum-space transaction so the pointer and the re-rank flag move together.
 */
final readonly class AcceptAnswerAction
{
    public function __construct(
        private ForumTopicStoreRepository $store,
        private ForumCompanionContext $context,
        private AuditRecorder $recorder,
    ) {}

    public function execute(AcceptAnswerCommand $command): ForumTopic
    {
        app(SpaceTransactions::class)->assertSame(space: SpaceId::from(($this->context->space())->getId()), model: $command->message);

        $topic = app(SpaceTransactions::class)->run(SpaceId::from(($this->context->space())->getId()), function () use ($command): ForumTopic {
            $topic = ForumTopic::query()
                ->whereKey($command->topic->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $message = $command->message->newQuery()
                ->whereKey($command->message->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertBelongsToTopic(topic: $topic, message: $message);
            $this->assertActorKey($topic, app(ActorDirectory::class)->refOf($command->acceptor));

            return $this->store->acceptAnswer(
                topic: $topic,
                messageId: (string) $message->getKey(),
                acceptorId: app(ActorDirectory::class)->refOf($command->acceptor),
            );
        });

        $this->recorder->record(AuditRecord::forActor(
            action: AuditAction::Moderate,
            actor: $command->acceptor,
            target: [
                'channel_id' => (string) $command->topic->getKey(),
                'topic_id' => (string) $command->topic->getKey(),
                'message_id' => (string) $command->message->getKey(),
                'action' => 'accept',
            ],
            outcome: 'created',
        ));

        return $topic;
    }

    /**
     * The post must belong to the topic's own channel — the topic and the channel share
     * the same key (channel_id is the topic's primary key). A message from any other
     * channel is a 422: you cannot accept a foreign message as this topic's answer.
     *
     * @throws ValidationException
     */
    private function assertBelongsToTopic(ForumTopic $topic, Message $message): void
    {
        $topicChannelId = (string) $topic->getKey();
        $messageChannelId = (string) $message->getAttribute('channel_id');

        if ($messageChannelId !== $topicChannelId) {
            throw ValidationException::withMessages([
                'message_id' => ['The post does not belong to this topic.'],
            ]);
        }
    }

    /**
     * The stored acceptor is the Actor key. A channel-membership row id is a
     * different identity and is rejected (D23 DATA-ACTOR).
     */
    private function assertActorKey(ForumTopic $topic, ActorRef $acceptorId): void
    {
        $member = ForumMember::query()->whereKey($acceptorId->id)->first();

        if ($member === null) {
            return;
        }

        if ((string) $member->getAttribute('channel_id') === (string) $topic->getKey()
            && ! ActorRef::of((string) $member->getAttribute('user_type'), (string) $member->getAttribute('user_id'))->equals($acceptorId)) {
            throw ValidationException::withMessages([
                'accepted_by_member_id' => ['The acceptor must be an actor key, not a membership row id.'],
            ]);
        }
    }
}
