<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Pipeline\MessageMutation;
use Chatom\Messages\Pipeline\SentMessage;
use Chatom\Operations\Data\MessageTransition;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use LogicException;

/**
 * The rerank stages of forum topics, one per (operation, phase): the mark of a new post (`forum.mark-rerank`, send,
 * Project), the mark of a deleted post (`forum.mark-rerank-deleted`, delete, Project) and the immediate rescore after
 * the delete commits (`forum.rescore-deleted`, delete, AfterCommit).
 */
final readonly class MarkTopicNeedsRerank implements Stage
{
    public function __construct(private ForumRankingStoreRepository $ranking, private RecomputeTopicScoresService $scores, private ForumSettings $settings, private ForumTopicReadRepository $topics) {}

    public function handle(OperationContext $context): void
    {
        if ($context->space()->value !== $this->settings->space) {
            return;
        }

        $operation = $context->operation();
        $phase = $context->phase();

        // Project of a send: marked in the transaction that stores the post, from the row core.persist-message wrote.
        if ($operation === 'message.send' && $phase === Phase::Project) {
            $this->ranking->markDirtyByChannel(StoredValue::string($context->get(SentMessage::class)->message->getAttribute('channel_id')));

            return;
        }

        // Project of a delete: marked in the transaction that removes the post, from the rows core.lock-message holds.
        if ($operation === 'message.delete' && $phase === Phase::Project) {
            $this->ranking->markDirtyByChannel(StoredValue::string($context->get(MessageTransition::class)->channel->getKey()));

            return;
        }

        // After the commit of a delete the post has left the stream: rescored at once, so the score never counts a post
        // no reader is shown; the rescore clears the mark, a failure leaves it for the next rerank.
        if ($operation === 'message.delete' && $phase === Phase::AfterCommit) {
            $this->scores->recompute($this->topics->ofChannel($context->get(MessageMutation::class)->message->channel->value));

            return;
        }

        throw new LogicException("The rerank stage is not defined for {$operation} in the {$phase->value} phase.");
    }
}
