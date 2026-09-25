<?php

declare(strict_types=1);

namespace Chatom\Forum\Actions\Topics;

use Chatom\Contracts\Audit\AuditRecorder;
use Chatom\Data\Audit\AuditRecord;
use Chatom\Enums\Audit\AuditAction;
use Chatom\Forum\Data\Topics\AcceptAnswerCommand;
use Chatom\Forum\Models\Topics\ForumTopic;
use Chatom\Forum\Repositories\Topics\ForumTopicStoreRepository;
use Illuminate\Support\Facades\DB;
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
 * one DB::transaction so the pointer and the re-rank flag move together.
 */
final readonly class AcceptAnswerAction
{
    public function __construct(
        private ForumTopicStoreRepository $store,
        private AuditRecorder $recorder,
    ) {}

    public function execute(AcceptAnswerCommand $command): ForumTopic
    {
        $this->assertBelongsToTopic($command);

        $topic = DB::transaction(fn (): ForumTopic => $this->store->acceptAnswer(
            topic: $command->topic,
            messageId: (string) $command->message->getKey(),
            acceptorId: $command->acceptor->getChatomId(),
        ));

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
    private function assertBelongsToTopic(AcceptAnswerCommand $command): void
    {
        $topicChannelId = (string) $command->topic->getKey();
        $messageChannelId = (string) $command->message->getAttribute('channel_id');

        if ($messageChannelId !== $topicChannelId) {
            throw ValidationException::withMessages([
                'message_id' => ['The post does not belong to this topic.'],
            ]);
        }
    }
}
