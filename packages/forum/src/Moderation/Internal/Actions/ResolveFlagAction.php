<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Actions;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationStoreRepository;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Resolves a single community flag from the moderation queue atomically:
 *   1. stamps the flag resolved_at + resolved_by (only if still open — resolving an
 *      already-resolved flag is a 422, there is nothing to resolve);
 *   2. records ONE append-only forum_moderation audit row (action resolve_flag, no
 *      status transition — resolving a report changes no message status).
 *
 * The whole sequence runs in one DB::transaction so the flag stamp and the audit row
 * move together. The flag is resolved WITHOUT hiding the post — resolve is the "no
 * action needed / dismissed" outcome; a moderator who wants the post gone hides it
 * (which resolves its flags as a side effect).
 */
final readonly class ResolveFlagAction
{
    public function __construct(
        private ForumFlagStoreRepository $store,
        private ForumModerationStoreRepository $audit,
        private readonly ForumSettings $forumSettings,
    ) {}

    public function execute(ForumFlag $flag, Actor $resolver): void
    {
        $flagId = (string) $flag->getKey();
        $messageId = (string) $flag->getAttribute('message_id');
        $resolverId = app(ActorDirectory::class)->refOf($resolver);

        $space = app(SpaceDefinitions::class)->get(SpaceId::from($this->forumSettings->space));

        app(SpaceTransactions::class)->run(SpaceId::from(($space)->getId()), function () use ($flagId, $messageId, $resolverId): void {
            $resolved = $this->store->resolve(
                flagId: $flagId,
                resolverMemberId: $resolverId,
                resolvedAt: Carbon::now(),
            );

            if ($resolved === 0) {
                throw ValidationException::withMessages([
                    'flag' => ['The flag is already resolved.'],
                ]);
            }

            $this->audit->record(
                messageId: $messageId,
                action: ForumModerationAction::ACTION_RESOLVE_FLAG,
                actorId: $resolverId,
            );
        });
    }
}
