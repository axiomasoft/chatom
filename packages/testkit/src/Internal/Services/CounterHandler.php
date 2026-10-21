<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelNotFoundException;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProjectsActionState;
use Chatom\Members\Data\MemberView;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\Internal\Support\StoredValue;
use Illuminate\Database\Eloquent\Model;
use UnexpectedValueException;

/**
 * The interactive handler for the in-tests `test.counter` kind. It makes
 * the counter fixture exercise the FULL action round-trip — authz -> idempotent
 * transition -> actor projection -> broadcast — without shipping a stateful handler
 * in core src (the poll implementation is a separate package).
 *
 * It models the poll-vote discipline at counter scale: action_id='increment' adds
 * the actor to a per-user voter set stored in the child row `data` and recomputes
 * the `count` tally. The transition is IDEMPOTENT — a user who already incremented
 * leaves the row untouched (no double-count), so ExtensionActionService sees no
 * wasChanged() and fires no event. The return is the actor's PROJECTED state
 * ({count, voted}) — the REST response truth for the actor's own view.
 *
 * AUTHORIZATION lives here, not in the transport (the Matrix lesson): the actor must
 * be an active member of the instance's channel AND hold the InteractWithExtension
 * grant, resolved through the public Authorizer used by the application.
 */
final readonly class CounterHandler implements ExtensionHandler, ProjectsActionState
{
    public function __construct(
        private ChannelLookup $channels,
        private Authorizer $authorization,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(string $actionId, mixed $value, Model $instance, Actor $actor): array
    {
        $this->authorize(instance: $instance, actor: $actor);

        if ($actionId === 'increment') {
            $this->increment(instance: $instance, actor: $actor);
        }

        return $this->projectAction(instance: $instance, actor: $actor);
    }

    public function projectAction(Model $instance, Actor $actor): array
    {
        return $this->projection(instance: $instance, actor: $actor);
    }

    /**
     * Add the actor to the voter set and recompute the tally, idempotently: a repeat
     * increment by the same actor is a no-op (the row is not re-saved), so the
     * service fires no ExtensionUpdated — exactly the reaction add discipline.
     */
    private function increment(Model $instance, Actor $actor): void
    {
        $data = $this->data(instance: $instance);
        $voters = $this->voters(data: $data);
        $actorId = (string) $actor->getChatomId();

        if (in_array($actorId, $voters, strict: true)) {
            return;
        }

        $voters[] = $actorId;

        $instance->setAttribute('data', [
            ...$data,
            'voters' => array_values($voters),
            'count' => count($voters),
        ]);

        $instance->save();
    }

    /**
     * The actor's projected view: the shared tally plus THIS actor's `voted` bit —
     * the per-viewer projection that never lives in a stored column or the broadcast.
     *
     * @return array<string, mixed>
     */
    private function projection(Model $instance, Actor $actor): array
    {
        $data = $this->data(instance: $instance);
        $voters = $this->voters(data: $data);

        return [
            'instanceId' => StoredValue::string($instance->getAttribute('instance_id')),
            'count' => count($voters),
            'voted' => in_array((string) $actor->getChatomId(), $voters, strict: true),
        ];
    }

    /**
     * Membership + grant gate (NotAMember -> 403, member-without-grant -> 403),
     * resolving the instance's channel and type first.
     */
    private function authorize(Model $instance, Actor $actor): void
    {
        $message = $instance->getAttribute('message') ?? $instance->getRelationValue('message');

        if (! $message instanceof Message) {
            throw new UnexpectedValueException('Counter instance has no message.');
        }
        $channelId = StoredValue::string($message->getAttribute('channel_id'));
        $space = $this->spaceOf(instance: $instance);

        $channel = $this->channels->find($channelId, $space);

        if (! $channel instanceof Channel) {
            throw ChannelNotFoundException::forMessage("Unknown chatom channel [{$channelId}].");
        }

        $reference = resolve(ActorDirectory::class)->refOf($actor);
        $id = ChannelId::from($channelId);
        $spaceId = $space === null ? null : SpaceId::from($space);
        $member = $this->authorization->memberOf($id, $reference, $spaceId);

        if (! $member instanceof MemberView) {
            throw NotAMemberException::forMessage("Actor [{$actor->getChatomId()}] is not a member of channel [{$channelId}].");
        }

        if (! $this->authorization->can($reference, ChannelAction::InteractWithExtension, $id, $spaceId)) {
            throw ActionNotAllowedException::forMessage("Actor [{$actor->getChatomId()}] may not interact with nodes in channel [{$channelId}].");
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Model $instance): array
    {
        $data = $instance->getAttribute('data');

        return is_array($data) ? StoredValue::map($data) : [];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    private function voters(array $data): array
    {
        $voters = $data['voters'] ?? [];

        if (! is_array($voters)) {
            return [];
        }

        return array_values(array_map(StoredValue::string(...), $voters));
    }

    private function spaceOf(Model $instance): ?string
    {
        if (! method_exists($instance, 'chatomSpaceId')) {
            throw new UnexpectedValueException('Counter model must resolve its Chatom space.');
        }
        $space = $instance->chatomSpaceId();

        return is_string($space) && $space !== '' ? $space : null;
    }
}
