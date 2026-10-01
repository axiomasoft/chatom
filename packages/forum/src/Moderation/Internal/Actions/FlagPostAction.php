<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Actions;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Moderation\Internal\Data\FlagPostCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
use Chatom\Forum\Topics\Internal\Persistence\ForumTopicReadRepository;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Validation\ValidationException;

/**
 * Records a community flag (report) on a forum post atomically and returns the
 * persisted flag row.
 *
 * Once-per-user semantics: a member may flag a given post ONCE. The flag is an
 * idempotent UPSERT keyed on the unique (message_id, flagger_member_id) pair — a
 * repeated flag by the same reporter updates their existing row (refreshing the reason
 * and re-opening it if it had been resolved) rather than stacking a second report. So a
 * reporter can never hold two live flags on one post; a second flag is not an error, it
 * is the same report refreshed. (Chosen over a hard 409 so the client's flag button
 * stays idempotent.)
 *
 * Topic guard: the post must live in a forum TOPIC (its channel must be a registered
 * forum_topics row). A message that is not part of a forum topic is a 422 — you cannot
 * flag a non-forum post through this endpoint. Resolution (404 on an unknown message)
 * is the controller's job; this guard is the domain rule.
 *
 * The single write runs in one DB::transaction (the Action is the transactional
 * boundary even for a single row, per canon), persisting through the store repository —
 * never Model::create directly.
 */
final readonly class FlagPostAction
{
    public function __construct(
        private ForumFlagStoreRepository $store,
        private ForumTopicReadRepository $topics,
        private readonly ForumSettings $forumSettings,
    ) {}

    public function execute(FlagPostCommand $command): ForumFlag
    {
        $this->assertBelongsToTopic($command);

        $messageId = (string) $command->message->getKey();
        $flaggerId = app(ActorDirectory::class)->refOf($command->flagger);

        $space = app(SpaceDefinitions::class)->get(SpaceId::from($this->forumSettings->space));

        return app(SpaceTransactions::class)->run(SpaceId::from(($space)->getId()), fn (): ForumFlag => $this->store->flag(
            messageId: $messageId,
            flaggerMemberId: $flaggerId,
            reason: $command->reason,
        ));
    }

    /**
     * The flagged post must belong to a forum topic — its channel must resolve to a
     * forum_topics row. A message outside any forum topic is a 422.
     *
     * @throws ValidationException
     */
    private function assertBelongsToTopic(FlagPostCommand $command): void
    {
        $channelId = (string) $command->message->getAttribute('channel_id');

        if ($this->topics->findByChannelId($channelId) === null) {
            throw ValidationException::withMessages([
                'message_id' => ['The post does not belong to a forum topic.'],
            ]);
        }
    }
}
