<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Repair;

use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchStoreRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;

/**
 * PRJ-FORUM-SEARCH: rebuild the document from the post. Missing posts drop the doc.
 */
final readonly class ForumSearchRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private ForumSearchStoreRepository $store,
        private MessageSnapshotReader $snapshots,
        private ForumSettings $forumSettings,
        private ForumTopicReadRepository $topics,
    ) {}

    public function projection(): Projection
    {
        return ForumProjection::Search;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        if ($space->getId() !== $this->forumSettings->space) {
            $ids = $scope->remainingIds();

            return new RepairManifest(
                projection: ForumProjection::Search,
                spaceId: $space->getId(),
                ids: $ids,
                count: count($ids),
                drifted: 0,
                digest: RepairManifest::digestForScope($scope),
                outcome: RepairOutcome::DryRun,
                reason: 'wrong_space',
            );
        }

        $ids = $scope->remainingIds();
        $drifted = 0;

        foreach ($ids as $messageId) {
            $message = $this->snapshots->find(SpaceId::from($space->getId()), MessageId::from($messageId));
            $doc = ForumSearchDocument::query()->whereKey($messageId)->first();

            if (! $message instanceof MessageSnapshot) {
                if ($doc instanceof ForumSearchDocument) {
                    $drifted++;
                }

                continue;
            }

            $body = $message->body;

            if (! $doc instanceof ForumSearchDocument || $doc->body_text !== $body) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ForumProjection::Search,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        if ($space->getId() !== $this->forumSettings->space) {
            throw RepairRefusedException::forMessage('wrong_space');
        }

        $message = $this->snapshots->find(SpaceId::from($space->getId()), MessageId::from($id));

        if (! $message instanceof MessageSnapshot) {
            $this->store->delete($id);

            return;
        }

        $topic = $this->topics->findByChannelId($message->channel->value);

        if ($topic instanceof ForumTopic) {
            $this->store->upsert(messageId: $message->id->value, channelId: $message->channel->value,
                categoryId: $topic->category_id === null ? null : (string) $topic->category_id, authorId: $message->sender, bodyText: $message->body, createdAt: $message->createdAt);
        }
    }
}
