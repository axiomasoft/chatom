<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Authorization\Data\LockedChannel;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Ranking\Internal\Services\RecomputeTopicScoresService;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\Contracts\SpaceTransactions;
use LogicException;
use Throwable;

/** Dirty marks are synchronous; deletion rescoring reuses the operation's channel lock. */
final readonly class MarkTopicNeedsRerank implements Stage
{
    public function __construct(private ForumRankingStoreRepository $ranking, private RecomputeTopicScoresService $scores, private ForumSettings $settings, private ForumTopicReadRepository $topics) {}

    public function handle(OperationContext $context): void
    {
        if ($context->space()->value !== $this->settings->space) {
            return;
        }

        if ($context->operation() === 'message.send' && $context->phase() === Phase::Project) {
            $this->ranking->markDirtyByChannel($context->get(PersistedMessage::class)->message->channel->value);

            return;
        }

        if ($context->operation() === 'message.delete' && $context->phase() === Phase::Project) {
            $channel = $context->get(LockedChannel::class);
            $this->ranking->markDirtyByChannel($channel->snapshot->id->value);

            try {
                resolve(SpaceTransactions::class)->run($context->space(), function () use ($context, $channel): void {
                    $scope = resolve(MessageReadLocks::class)->fromOperation($context, [$channel]);
                    $this->scores->recompute($this->topics->lockOfChannel($channel->snapshot->id->value), $scope);
                });
            } catch (Throwable $error) {
                // Preserve delete's recoverable rescore contract: the synchronous dirty mark survives.
                report($error);
            }

            return;
        }

        // Retain the existing contributed stage ID. Rescoring completed atomically before commit.
        if ($context->operation() === 'message.delete' && $context->phase() === Phase::AfterCommit) {
            return;
        }

        throw new LogicException('Unsupported Forum ranking stage.');
    }
}
