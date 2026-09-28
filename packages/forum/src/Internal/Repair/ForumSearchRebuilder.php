<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Repair;

use Chatom\Forum\Internal\Models\ForumMessage;
use Chatom\Forum\Search\Internal\Listeners\ProjectSearchDocument;
use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchStoreRepository;
use Chatom\Messages\Events\MessageEdited;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Panel;
use Chatom\Telemetry\Enums\ProjectionCode;

/**
 * PRJ-FORUM-SEARCH: rebuild the document from the post. Missing posts drop the doc.
 */
final readonly class ForumSearchRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private ProjectSearchDocument $projector,
        private ForumSearchStoreRepository $store,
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

    public function inspect(Panel $panel, RepairScope $scope): RepairManifest
    {
        if ($panel->getId() !== (string) config('chatom-forum.panel', 'forum')) {
            $ids = $scope->remainingIds();

            return new RepairManifest(
                projection: ProjectionCode::ForumSearch,
                panelId: $panel->getId(),
                ids: $ids,
                count: count($ids),
                drifted: 0,
                digest: RepairManifest::digestForScope($scope),
                outcome: RepairOutcome::DryRun,
                reason: 'wrong_panel',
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
            panelId: $panel->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Panel $panel, string $id): void
    {
        if ($panel->getId() !== (string) config('chatom-forum.panel', 'forum')) {
            throw new RepairRefusedException('wrong_panel');
        }

        $message = ForumMessage::query()->find($id);

        if (! $message instanceof ForumMessage) {
            $this->store->delete($id);

            return;
        }

        $this->projector->onEdited(new MessageEdited($message));
    }
}
