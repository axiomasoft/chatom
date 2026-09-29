<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Repair;

use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Search\Internal\Listeners\ProjectSearchDocument;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchStoreRepository;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * PRJ-FORUM-SEARCH: rebuild the document from the post. Missing posts drop the doc.
 */
final readonly class ForumSearchRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private ProjectSearchDocument $projector,
        private ForumSearchStoreRepository $store,
        private Messages $messages,
        private readonly ForumSettings $forumSettings,
    ) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::ForumSearch;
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
                projection: ProjectionCode::ForumSearch,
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
            $message = ForumMessage::query()->find($messageId);
            $doc = ForumSearchDocument::query()->whereKey($messageId)->first();

            if (! $message instanceof ForumMessage) {
                if ($doc instanceof ForumSearchDocument) {
                    $drifted++;
                }

                continue;
            }

            $body = (string) ($message->getAttribute('body') ?? '');

            if (! $doc instanceof ForumSearchDocument || (string) $doc->body_text !== $body) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::ForumSearch,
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

        $message = ForumMessage::query()->find($id);

        if (! $message instanceof ForumMessage) {
            $this->store->delete($id);

            return;
        }

        $this->projector->onEdited(new MessageEdited(space: SpaceId::from($space->getId()), message: $this->messages->find(new FindMessage(message: MessageId::from($message->getKey()), space: SpaceId::from($space->getId())))));
    }
}
