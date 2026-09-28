<?php

declare(strict_types=1);

namespace Chatom\Forum\Pipeline\Pipes;

use Chatom\Documents\ChatomDocument;
use Chatom\Forum\Pipeline\Concerns\GatesForumPosts;
use Chatom\Forum\Services\Moderation\ForumDocumentInventory;
use Chatom\Forum\Services\Moderation\ForumTrust;
use Chatom\Messages\Contracts\MessagePipe;
use Chatom\Messages\Data\SendMessageData;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Closure;

/**
 * Pre-publish gate — caps the links / mentions a BELOW-TRUST member may put in a
 * single forum post. (Images are not capped here: image nodes are not in the v1
 * DocumentValidator allowlist, so ValidateContent rejects them before this pipe ever
 * runs — an images cap could never fire.) Runs BEFORE PersistMessage (registered on the forum_topic
 * type's extra_pipes, which append after the base pipeline whose last synchronous step
 * is PersistMessage — see note below), so an over-cap post is REJECTED with a 422
 * MessageRejectedException before anything is written.
 *
 * CONFIG-HONESTY (F4) — DEFAULT-OFF: every cap is null by default, so the gate is a
 * no-op out of the box and forum posting is unchanged. It also passes through, without
 * any config read mattering, for:
 *   - non-forum-panel or non-regular sends (GatesForumPosts::gatesThisSend);
 *   - a member AT OR ABOVE content_limits.below_trust_level (trusted enough — never
 *     capped), so a trusted member is unaffected even when caps are set.
 * Only a member BELOW the threshold, with a cap configured and exceeded, is rejected.
 *
 * NOTE on ordering: extra_pipes append AFTER the base send_message pipeline. The base
 * pipeline's PersistMessage is its boundary, but the pre-persist REJECTION guarantee
 * still holds because this gate throws from within the SAME DB::transaction the runner
 * opens — a throw rolls the transaction back, so a rejected post leaves no row even
 * though PersistMessage ran earlier in the list. (Content limits are a REJECT gate, not
 * a status gate, so rejecting-after-persist-in-the-same-tx is equivalent to
 * rejecting-before-persist: nothing commits.)
 *
 * DEFERRED (documented, not built): a spam classifier / link-and-media reputation
 * policy — this gate is purely count-based caps.
 */
final readonly class ContentLimitsPipe implements MessagePipe
{
    use GatesForumPosts;

    public function __construct(
        private ForumTrust $trust,
        private ForumDocumentInventory $inventory,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->applies($data)) {
            $this->enforce(document: $this->documentOf($data));
        }

        return $next($data);
    }

    /**
     * Whether the caps apply to this send: a gate-relevant forum post whose sender is
     * BELOW the configured trust threshold. A trusted member (>= threshold) is skipped.
     */
    private function applies(SendMessageData $data): bool
    {
        if (! $this->gatesThisSend($data)) {
            return false;
        }

        $threshold = (int) config('chatom-forum.moderation.content_limits.below_trust_level', 0);

        return ! $this->trust->isAtLeast(
            memberId: (string) $data->sender->getChatomId(),
            threshold: $threshold,
        );
    }

    /**
     * Reject the send when the document exceeds any configured cap. Each cap is null =
     * no cap (skipped); a set cap that is exceeded throws a 422 with a machine reason.
     */
    private function enforce(ChatomDocument $document): void
    {
        $this->assertUnderCap(
            actual: $this->inventory->linkCount($document),
            cap: $this->cap('max_links'),
            reason: 'too_many_links',
        );

        $this->assertUnderCap(
            actual: $this->inventory->mentionCount($document),
            cap: $this->cap('max_mentions'),
            reason: 'too_many_mentions',
        );
    }

    /**
     * @throws MessageRejectedException when a set cap is exceeded
     */
    private function assertUnderCap(int $actual, ?int $cap, string $reason): void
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

    /**
     * A configured cap, or null when unset / not a positive-or-zero integer (disabled).
     */
    private function cap(string $key): ?int
    {
        $value = config("chatom-forum.moderation.content_limits.{$key}");

        if ($value === null) {
            return null;
        }

        return (int) $value;
    }
}
