<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\Internal\Settings\ForumContentLimits;
use Chatom\Forum\Moderation\Internal\Services\ForumDocumentInventory;
use Chatom\Forum\Moderation\Internal\Services\ForumTrust;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ContentLimitsStage implements Stage
{
    use GatesForumPosts;

    public function __construct(
        private ForumTrust $trust,
        private ForumDocumentInventory $inventory,
        private ForumContentLimits $limits,
        private ActorDirectory $actors,
    ) {}

    public function handle(OperationContext $context): void
    {
        $data = $context->command();
        assert($data instanceof MessagePipeData);

        if ($this->applies($data)) {
            $this->enforce(document: $this->documentOf($data));
        }

    }

    /**
     * Whether the caps apply to this send: a gate-relevant forum post whose sender is
     * BELOW the configured trust threshold. A trusted member (>= threshold) is skipped.
     */
    private function applies(MessagePipeData $data): bool
    {
        if ($this->limits->maxLinks === null && $this->limits->maxMentions === null) {
            return false;
        }

        if (! $this->gatesThisSend($data)) {
            return false;
        }

        $threshold = $this->limits->belowTrustLevel;

        return ! $this->trust->isAtLeast(
            memberId: $this->actors->refOf($data->sender()),
            threshold: $threshold,
        );
    }

    /**
     * Reject the send when the document exceeds any configured cap. Each cap is null =
     * no cap (skipped); a set cap that is exceeded throws a 422 with a machine reason.
     */
    private function enforce(MessageDocument $document): void
    {
        $this->assertUnderCap(
            actual: $this->inventory->linkCount($document),
            cap: $this->limits->maxLinks,
            reason: RejectionCode::TooManyLinks,
        );

        $this->assertUnderCap(
            actual: $this->inventory->mentionCount($document),
            cap: $this->limits->maxMentions,
            reason: RejectionCode::TooManyMentions,
        );
    }

    /**
     * @throws MessageRejectedException when a set cap is exceeded
     */
    private function assertUnderCap(int $actual, ?int $cap, RejectionCode $reason): void
    {
        if ($cap === null) {
            return;
        }

        if ($actual > $cap) {
            throw new MessageRejectedException(
                reason: $reason,
                message: "This post exceeds the allowed limit ({$cap}) for a new member.",
            );
        }
    }
}
