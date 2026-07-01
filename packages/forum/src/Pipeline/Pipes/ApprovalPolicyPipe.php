<?php

declare(strict_types=1);

namespace Chatom\Forum\Pipeline\Pipes;

use Chatom\Contracts\Messages\MessagePipe;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Data\Messages\SendMessageData;
use Chatom\Enums\Messages\MessageStatus;
use Chatom\Forum\Pipeline\Concerns\GatesForumPosts;
use Chatom\Forum\Repositories\Moderation\ForumPostCountReadRepository;
use Chatom\Forum\Services\Moderation\ForumTrust;
use Chatom\Pipeline\SendContext;
use Closure;

/**
 * Pre-publish gate — holds the FIRST N posts of a below-threshold member for moderator
 * approval. Registered on the forum_topic type's extra_pipes; it runs AFTER
 * PersistMessage (the boundary), because it does not REJECT the post — it re-statuses
 * the just-persisted message from Sent to Pending so it lands in the moderation queue
 * instead of the public stream. It reads the persisted message from the per-send
 * SendContext (the same handle the core side-effect pipes use) and updates it through
 * the panel-aware MessageRepository — no direct Eloquent.
 *
 * CONFIG-HONESTY (F4) — DEFAULT-OFF: require_approval_first_posts defaults to 0, so the
 * gate is a no-op and every forum post publishes as Sent exactly as before. It also
 * passes through for:
 *   - non-forum-panel or non-regular sends (GatesForumPosts::gatesThisSend);
 *   - a member AT OR ABOVE approval.below_trust_level (trusted — publishes normally);
 *   - a member who already has >= N PUBLISHED posts (past their approval window).
 * Only a below-threshold member still inside their first-N window has the post held.
 *
 * Pending is a MODERATION-gate status core defines but never assigns itself; the forum
 * post read excludes Pending (like Hidden) for non-moderators and keeps it for
 * moderators, so a held post is out of the public list and in the moderation surface.
 *
 * DEFERRED (documented, not built): auto-promoting a member out of the approval window
 * by engagement — the band is administered, so a member leaves the window only by
 * publishing approved posts or by an admin raising their level.
 */
final readonly class ApprovalPolicyPipe implements MessagePipe
{
    use GatesForumPosts;

    public function __construct(
        private ForumTrust $trust,
        private ForumPostCountReadRepository $posts,
        private MessageRepository $messages,
        private SendContext $context,
    ) {}

    public function handle(SendMessageData $data, Closure $next): mixed
    {
        if ($this->shouldHold($data)) {
            $this->hold($data);
        }

        return $next($data);
    }

    /**
     * Whether this post must be held for approval: a gate-relevant forum post, the
     * policy is enabled (N > 0), the sender is BELOW the trust threshold, and they are
     * still inside their first-N published-posts window.
     */
    private function shouldHold(SendMessageData $data): bool
    {
        if (! $this->gatesThisSend($data) || ! $this->context->hasMessage()) {
            return false;
        }

        $requiredFirstPosts = (int) config('forum.moderation.approval.require_approval_first_posts', 0);

        if ($requiredFirstPosts <= 0) {
            return false;
        }

        $memberId = (string) $data->sender->getChatomId();

        $threshold = (int) config('forum.moderation.approval.below_trust_level', 0);

        if ($this->trust->isAtLeast(memberId: $memberId, threshold: $threshold)) {
            return false;
        }

        return $this->publishedBefore(data: $data, memberId: $memberId) < $requiredFirstPosts;
    }

    /**
     * The member's published-post count on the panel BEFORE this send — the just-persisted
     * message is excluded so it never counts itself toward clearing its own window.
     */
    private function publishedBefore(SendMessageData $data, string $memberId): int
    {
        return $this->posts->publishedCountForMember(
            memberId: $memberId,
            excludeMessageId: (string) $this->context->message()->getKey(),
            panel: $data->panel,
        );
    }

    /**
     * Move the just-persisted message out of the public stream into the moderation queue
     * by re-statusing it Pending, through the panel-aware repository.
     */
    private function hold(SendMessageData $data): void
    {
        $this->messages->update(
            message: $this->context->message(),
            attributes: ['status' => MessageStatus::Pending],
        );
    }
}
