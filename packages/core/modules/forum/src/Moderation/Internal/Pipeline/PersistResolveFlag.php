<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Pipeline;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Forum\Internal\Services\ForumActorGuard;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Moderation\Internal\Data\ResolveFlagCommand;
use Chatom\Forum\Moderation\Internal\Models\ForumModerationAction;
use Chatom\Forum\Moderation\Internal\Persistence\ForumFlagStoreRepository;
use Chatom\Forum\Moderation\Internal\Persistence\ForumModerationStoreRepository;
use Chatom\Messages\Exceptions\MessageNotFoundException;
use Chatom\Messages\MessageVisibility;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;

/**
 * forum.resolve-flag / Persist: stamps one open community flag resolved and appends the resolve audit row, in the
 * operation's one transaction. An already-resolved flag is a 422 and writes nothing.
 */
final readonly class PersistResolveFlag implements Stage
{
    public function __construct(
        private ForumFlagStoreRepository $store,
        private ForumModerationStoreRepository $audit,
        private ActorDirectory $actors,
        private ForumActorGuard $guard,
    ) {}

    public function handle(OperationContext $context): void
    {
        $command = $context->command();
        assert($command instanceof ResolveFlagCommand);
        // Again right before the write by the flag's key: no stage after Reauthorize retargets the resolution.
        $post = $this->guard->flaggedPostIn($context, $command->flag, $command->channel);

        // The post locked and as committed now: one deleted since (a plain read may answer from an older snapshot)
        // is shown to nobody, so its flag answers like a missing one. The resolver's moderator right was decided on
        // the rows the Reauthorize stage locked (AuthorizeModeration), so withheld posts stay resolvable.
        try {
            $post = $this->guard->lockShownPost($post, MessageVisibility::decided(true));
        } catch (MessageNotFoundException) {
            throw MessageNotFoundException::forMessage('Unknown forum flag ['.StoredValue::string($command->flag->getKey()).'].');
        }

        $resolverId = $this->actors->refOf($command->resolver);

        $resolved = $this->store->resolve(
            flagId: StoredValue::string($command->flag->getKey()),
            resolverMemberId: $resolverId,
            resolvedAt: Date::now(),
        );

        if ($resolved === 0) {
            throw ValidationException::withMessages([
                'flag' => ['The flag is already resolved.'],
            ]);
        }

        $this->audit->record(
            messageId: StoredValue::string($post->getKey()),
            action: ForumModerationAction::ACTION_RESOLVE_FLAG,
            actorId: $resolverId,
        );
    }
}
