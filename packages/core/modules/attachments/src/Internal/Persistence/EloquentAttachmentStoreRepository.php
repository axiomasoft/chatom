<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Persistence;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Attachments\Contracts\Internal\FinalizesValidatedAttachments;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Internal\Support\StoredValue;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Eloquent-backed attachment store, resolved space-aware. The model class
 * comes from the space's model map (a per-space subclass on its own attachments
 * table, or the shared default Attachment on chatom_attachments), so rows always
 * land in the right schema. Opens no transactions and dispatches no events — the
 * write runs inside the send pipeline's surrounding transaction.
 *
 * Attachments are keyed by message_id alone: the attachments table is per-space
 * (the component baseline creates it under the space's own table map) and carries no
 * space discriminator column — the space is encoded in the physical table, exactly
 * like messages and channels.
 */
final readonly class EloquentAttachmentStoreRepository implements FinalizesValidatedAttachments
{
    public function __construct(
        private SpaceDefinitions $spaces,
        private ActorDirectory $actors,
    ) {}

    public function storeForMessage(string $messageId, array $attachments, ?string $space = null): void
    {
        if ($attachments !== []) {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentOwnerRequired);
        }
    }

    public function finalizeForMessage(
        string $messageId,
        array $attachments,
        Actor $actor,
        string $channelId,
        ?string $space = null,
    ): void {
        $model = $this->query(space: $space);

        if ($attachments === []) {
            $model->newQuery()->where('message_id', $messageId)->delete();

            return;
        }

        if ($channelId === '') {
            throw new MessageRejectedException(reason: RejectionCode::AttachmentOwnerRequired);
        }

        $identity = $this->actors->refOf($actor);
        $strategy = $this->spaces->get(SpaceId::from($space ?? 'default'))->idStrategyKey();
        $kept = [];

        foreach ($attachments as $attachment) {
            if (! $this->validToken($attachment->url, $strategy)) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentNotValidated);
            }

            $staged = $model->newQuery()
                ->whereKey($attachment->url)
                ->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())
                ->first();

            if (! $staged instanceof Attachment
                // A bigint space reads its key columns back as integers; the command carries them as strings.
                || StoredValue::string($staged->channel_id) !== $channelId
                || $staged->actor_type !== $identity->type
                || $staged->actor_id !== $identity->id
                || $staged->type !== $attachment->type
                || $staged->size_bytes !== $attachment->sizeBytes
                || ! is_string($staged->storage_key)
                || $staged->storage_key === ''
                || ($staged->state !== MediaState::Validated
                    && ($staged->state !== MediaState::Finalized || StoredValue::string($staged->message_id) !== $messageId))) {
                throw new MessageRejectedException(reason: RejectionCode::AttachmentNotValidated);
            }

            if ($staged->state === MediaState::Validated) {
                $staged->fill([
                    'message_id' => $messageId,
                    'state' => MediaState::Finalized,
                    'url' => $this->publicLocator($staged, $space),
                ]);
                $staged->save();
            }

            $kept[] = StoredValue::string($staged->getKey());
        }

        $model->newQuery()
            ->where('message_id', $messageId)
            ->tap(static fn (Builder $query) => $query->getQuery()->whereNotIn($model->getKeyName(), $kept))
            ->delete();
    }

    /**
     * The public wire url of a finalized attachment: the driver's address for the
     * stored key, or the stored value itself when the driver cannot derive one or
     * the row still holds a url locator (written before keys were stored).
     */
    private function publicLocator(Attachment $staged, ?string $space): string
    {
        $key = (string) $staged->storage_key;

        if (str_contains($key, '://')) {
            return $key;
        }

        $name = (! in_array($staged->storage_driver, [null, '', '0'], true) ? $staged->storage_driver : null) ?? $this->spaces->get(SpaceId::from($space ?? 'default'))->driverOverride('storage');
        $driver = resolve(ChatManager::class)->storageDriver($name);

        return $driver instanceof AddressableStorageDriver ? $driver->locator($key) : $key;
    }

    private function validToken(string $token, string $strategy): bool
    {
        return match ($strategy) {
            'uuid7' => Str::isUuid($token),
            'ulid' => Str::isUlid($token),
            'bigint' => ctype_digit($token)
                && strlen($token) <= 19
                && (strlen($token) < 19 || strcmp($token, '9223372036854775807') <= 0),
            default => false,
        };
    }

    /**
     * A fresh model instance of the space's bound attachment class. Resolving the
     * class through the space registry (not a hardcoded::class) is what makes every
     * operation honour the per-space table/model map.
     */
    private function query(?string $space): Attachment
    {
        $spaceId = SpaceId::from($space ?? 'default');
        $resolved = $this->spaces->get($spaceId);

        /** @var class-string<Attachment> $class */
        $class = $resolved->model('attachment');
        $attachment = new $class;
        resolve(SpaceTransactions::class)->assertSame(space: $spaceId, model: $attachment);

        return $attachment;
    }
}
