<?php

declare(strict_types=1);

namespace Chatom\Poll\Internal\Handlers;

use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Contracts\ProvidesViewerProjection;
use Chatom\Documents\Data\ExtensionActionResult;
use Chatom\Documents\Data\NodeActionContext;
use Chatom\Documents\Data\NodeActionProjection;
use Chatom\Documents\Data\NodeActionReadContext;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Poll\Data\PollData;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\Support\StoredValue;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use stdClass;

/**
 * The server-authoritative vote round-trip for the `chatom.poll` extension — the
 * interactive worked example of the framework, modeled on ReactionService's
 * transition-or-noop discipline and core's CounterHandler fixture.
 *
 * It runs INSIDE ExtensionActionService's transaction (the service owns
 * DB::transaction; the handler never opens its own) and AFTER the service-level
 * gate (membership + InteractWithExtension) has already authorized the actor. It
 * still rejects an unknown optionId as defense-in-depth, exactly as the contract
 * asks: the payload describes content, the handler describes the state transition.
 *
 * The action contract:
 *   action_id = 'vote'
 *   value     = <optionId>            (single-select)
 *           or  [<optionId>, ...]     (multiselect)
 *
 * The vote write:
 *   - single-select: DELETE the actor's prior ballots for this instance, INSERT the
 *     chosen one (re-voting the SAME option is a no-op — same single row survives).
 *   - multiselect: TOGGLE each chosen option — insert it if absent, delete it if the
 *     actor already cast it.
 *
 * After the write the AGGREGATE { tallies, totalVotes } is recomputed from the
 * chatom_poll_votes rows (like reaction_summary) and written to the instance child
 * row `data` ONLY IF it changed (a no-op re-vote leaves `data` untouched), so the
 * service's wasChanged() gate fires `extension.updated` only on a real transition.
 * The return is the actor's PROJECTED state { tallies, totalVotes, voted } — the
 * actor's own ballots, the REST-response truth an optimistic UI reconciles against.
 */
#[Internal]
final readonly class PollHandler implements ExtensionHandler, ProvidesViewerProjection
{
    public const string ACTION_VOTE = 'vote';

    public const string ACTION_CLOSE = 'close';

    public function __construct(
        private MessageReadLocks $locks,
        private Authorizer $authorizer,
        private SchemaSpaceResolver $spaces,
        private SpaceTransactions $transactions,
    ) {}

    /**
     * The result carries the actor projection and shared state after the action.
     */
    public function handle(NodeActionContext $context): ExtensionActionResult
    {
        $this->locks->assertValid($context->locks, $context->key->space, [$context->message->channel]);

        if (! in_array($context->actionId, [self::ACTION_VOTE, self::ACTION_CLOSE], true)) {
            throw ValidationException::withMessages([
                'action_id' => ["Unknown poll action [{$context->actionId}]."],
            ]);
        }

        if ($context->actionId === self::ACTION_CLOSE
            && ! $context->message->sender->equals($context->actor)
            && ! $this->authorizer->can($context->actor, ChannelAction::DeleteAnyMessage, $context->message->channel, $context->key->space)
        ) {
            throw ActionNotAllowedException::forMessage('Only the poll author or a channel moderator may close this poll.');
        }

        $instance = $this->instance($context, forUpdate: true);
        $before = $instance->data;
        $config = $this->config($context->message, $context->key->instanceId);

        if ($context->actionId === self::ACTION_CLOSE) {
            $this->close(instance: $instance);
        } else {
            $this->vote(space: $context->key->space, instance: $instance, actor: $context->actor, value: $context->value, config: $config);
        }

        $projection = $this->projection($instance, $context->actor, $config);

        return new ExtensionActionResult($this->canonical($before ?? []) !== $this->canonical($instance->data ?? []), $projection['response'], $this->data($instance), $projection['viewer']);
    }

    public function projectAction(NodeActionReadContext $context): NodeActionProjection
    {
        $this->locks->assertValid($context->locks, $context->key->space, [$context->message->channel]);
        $instance = $this->instance($context, forUpdate: false);
        $projection = $this->projection($instance, $context->actor, $this->config($context->message, $context->key->instanceId));

        return new NodeActionProjection($projection['response'], $context->state->data, $projection['viewer']);
    }

    /**
     * The READ-path generalization of the vote-response projection: the
     * viewer's own ballots for EVERY poll instance on the page, in ONE batched query
     * keyed by (message_id, instance_id) — no per-instance N+1.
     *
     * The ballots in chatom_poll_votes are keyed by the INSTANCE ROW pk
     * (poll_instance_id -> chatom_polls.id); each instance row is itself
     * keyed by (message_id, instance_id) because a document-node instance_id is
     * unique only WITHIN a message. So we match BOTH dimensions: keying by
     * instance_id alone would collapse two messages that reuse the same node id and
     * fabricate one's vote onto the other. A single join over chatom_polls
     * pulls every option_id the viewer cast across the page's instances at once
     * (whereIn message_id × whereIn instance_id, filtered to the exact requested
     * pairs, AND pv.actor_id = :viewer).
     *
     * The result is the per-viewer overlay only — { voted, option_ids } — leaving the
     * shared aggregate (tallies/totalVotes) to the resolved-extension data. An
     * instance the viewer never voted on is omitted (absence = not voted), so the
     * map stays sparse.
     *
     * @param  array<int, array{messageId: string, instanceId: string, space: string, actorType: string}>  $instances
     * @return array<string, array<string, array<string, mixed>>> messageId => instanceId => { voted, option_ids }
     */
    public function projectForViewer(string $viewerId, array $instances): array
    {
        if ($viewerId === '' || $instances === []) {
            return [];
        }
        $groups = [];
        $messageSpaces = [];
        foreach ($instances as $pair) {
            if (isset($messageSpaces[$pair['messageId']]) && $messageSpaces[$pair['messageId']] !== $pair['space']) {
                throw new InvalidArgumentException('A viewer projection cannot represent the same message id from different spaces.');
            }
            $messageSpaces[$pair['messageId']] = $pair['space'];
            $groups[$pair['space']."\0".$pair['actorType']][] = $pair;
        }

        if (count($groups) > 1) {
            /** @var array<string, array<string, array<string, mixed>>> $result */
            $result = [];
            foreach ($groups as $pairs) {
                foreach ($this->projectForViewer($viewerId, $pairs) as $messageId => $overlays) {
                    $result[$messageId] = array_replace($result[$messageId] ?? [], $overlays);
                }
            }

            return $result;
        }

        // The requested (message_id, instance_id) pairs — the child-row key.
        $wanted = [];
        $messageIds = [];
        $instanceIds = [];

        foreach ($instances as $instance) {
            $messageId = $instance['messageId'];
            $instanceId = $instance['instanceId'];

            if ($messageId === '' || $instanceId === '') {
                continue;
            }

            $wanted["{$messageId}\0{$instanceId}"] = true;
            $messageIds[$messageId] = $messageId;
            $instanceIds[$instanceId] = $instanceId;
        }

        if ($wanted === []) {
            return [];
        }

        $space = $this->spaces->resolve($instances[0]['space']);
        $votes = PollVote::forSpace($space);
        $votesTable = $votes->getTable();
        $instanceModel = PollExtension::forSpace($space);
        $instancesTable = $instanceModel->getTable();
        $boundMessageIds = [];
        foreach ($messageIds as $rawMessageId) {
            if (! $instanceModel->acceptsChatomKey($rawMessageId)) {
                continue;
            }
            $boundMessageIds[] = $instanceModel->getKeyType() === 'int' ? (int) $rawMessageId : $rawMessageId;
        }
        if ($boundMessageIds === []) {
            return [];
        }

        // The base query builder (not the model builder) carries no per-model column
        // typing, so a joined SELECT over qualified columns stays type-clean while
        // mapping the page's (message_id, instance_id) nodes to their ballot rows in
        // ONE go. whereIn × whereIn is a SUPERSET of the requested pairs; we keep only
        // the real pairs below so a shared instance_id across messages can't leak.
        $rows = $votes->newQuery()->getQuery()
            ->join($instancesTable, "{$instancesTable}.id", '=', "{$votesTable}.poll_instance_id")
            ->whereIn("{$instancesTable}.message_id", $boundMessageIds)
            ->whereIn("{$instancesTable}.instance_id", array_values($instanceIds))
            ->where("{$votesTable}.actor_type", $instances[0]['actorType'])->where("{$votesTable}.actor_id", $viewerId)
            ->orderBy("{$votesTable}.created_at")
            ->orderBy("{$votesTable}.id")
            ->get([
                "{$instancesTable}.message_id as message_id",
                "{$instancesTable}.instance_id as node_instance_id",
                "{$votesTable}.option_id as option_id",
            ]);

        /** @var array<string, array<string, array<int, string>>> $optionIds */
        $optionIds = [];

        /** @var Collection<int, object{message_id: int|string, node_instance_id: string, option_id: string}&stdClass> $rows */
        foreach ($rows as $row) {
            $messageId = (string) $row->message_id;
            $instanceId = $row->node_instance_id;

            if (! isset($wanted["{$messageId}\0{$instanceId}"])) {
                continue;
            }

            $optionIds[$messageId][$instanceId][] = $row->option_id;
        }

        $projection = [];

        foreach ($optionIds as $messageId => $byInstance) {
            foreach ($byInstance as $instanceId => $chosen) {
                $projection[$messageId][$instanceId] = [
                    'voted' => true,
                    'option_ids' => array_values($chosen),
                ];
            }
        }

        return $projection;
    }

    /**
     * Apply the actor's vote, then recompute and (transition-or-noop) persist the
     * aggregate tally. The poll config (options + allowMultiselect) is read from the
     * frozen document node, NOT the instance `data` — the instance `data` is strictly
     * the aggregate { tallies, totalVotes }, the broadcast shape.
     */
    private function instance(NodeActionContext|NodeActionReadContext $context, bool $forUpdate = false): PollExtension
    {
        $model = PollExtension::forSpace($this->spaces->resolve($context->key->space->value));
        $query = $model->newQuery()
            ->where('message_id', $model->getKeyType() === 'int' ? (int) $context->key->message->value : $context->key->message->value)
            ->where('instance_id', $context->key->instanceId);

        return ($forUpdate ? $query->lockForUpdate() : $query->sharedLock())->firstOrFail();
    }

    private function votes(PollExtension $instance): PollVote
    {
        return PollVote::forSpace($instance->schemaSpace());
    }

    private function close(PollExtension $instance): void
    {
        $data = $this->data(instance: $instance);

        if (($data['closed'] ?? false) === true) {
            return;
        }
        $data['closed'] = true;
        $instance->setAttribute('data', $data);
        $instance->save();
    }

    private function vote(SpaceId $space, PollExtension $instance, ActorRef $actor, mixed $value, PollData $config): void
    {
        if (($this->data(instance: $instance)['closed'] ?? false) === true) {
            throw ValidationException::withMessages([
                'value' => ['This poll is closed.'],
            ]);
        }

        $chosen = $this->normalizeChosen(value: $value, config: $config);

        $deltas = $this->writeVotes(
            space: $space,
            instance: $instance,
            actor: $actor,
            chosen: $chosen,
            allowMultiselect: $config->allowMultiselect,
        );

        $this->refreshAggregate(instance: $instance, config: $config, deltas: $deltas);
    }

    /**
     * Persist the actor's ballots in chatom_poll_votes and return net count deltas by optionId.
     *
     * @param  array<int, string>  $chosen  validated, non-empty option ids
     * @return array<string, int>
     */
    private function writeVotes(SpaceId $space, PollExtension $instance, ActorRef $actor, array $chosen, bool $allowMultiselect): array
    {
        $userId = $actor;

        if (! $allowMultiselect) {
            return $this->writeSingleSelect(space: $space, instance: $instance, userId: $userId, optionId: $chosen[0]);
        }

        $deltas = [];
        foreach ($chosen as $optionId) {
            $delta = $this->toggleVote(space: $space, instance: $instance, userId: $userId, optionId: $optionId);

            if ($delta !== 0) {
                $deltas[$optionId] = ($deltas[$optionId] ?? 0) + $delta;
            }
        }

        return $deltas;
    }

    /**
     * Single-select: the actor holds at most one ballot. Re-voting the same option is
     * a no-op; switching options replaces the prior ballot and returns net deltas.
     *
     * @return array<string, int>
     */
    private function writeSingleSelect(SpaceId $space, PollExtension $instance, ActorRef $userId, string $optionId): array
    {
        $deltas = [];
        $instanceKey = $this->instanceKey($instance);
        $actorVotes = $this->votes($instance)->newQuery()
            ->where('poll_instance_id', $instanceKey)
            ->where('actor_type', $userId->type)
            ->where('actor_id', $userId->id);

        /** @var list<string> $existing */
        $existing = $actorVotes->clone()->pluck('option_id')->all();

        if ($existing === [$optionId]) {
            return [];
        }

        $removedOptions = array_values(array_filter(
            $existing,
            static fn (string $id): bool => $id !== $optionId,
        ));

        if ($removedOptions !== []) {
            $actorVotes->where('option_id', '!=', $optionId)->delete();
            foreach ($removedOptions as $removed) {
                $deltas[$removed] = ($deltas[$removed] ?? 0) - 1;
            }
        }

        if (! in_array($optionId, $existing, true)) {
            $key = [
                'poll_instance_id' => $instanceKey,
                'actor_type' => $userId->type,
                'actor_id' => $userId->id,
                'option_id' => $optionId,
            ];

            if ($this->insertVoteSavepoint($space, $instance, $key)) {
                $deltas[$optionId] = ($deltas[$optionId] ?? 0) + 1;
            }
        }

        return array_filter($deltas, static fn (int $delta): bool => $delta !== 0);
    }

    /**
     * Multiselect: toggle a single option for the actor — remove the ballot if it
     * exists, otherwise add it — returning +1, -1, or 0 on concurrent no-op.
     */
    private function toggleVote(SpaceId $space, PollExtension $instance, ActorRef $userId, string $optionId): int
    {
        $key = [
            'poll_instance_id' => $this->instanceKey($instance),
            'actor_type' => $userId->type, 'actor_id' => $userId->id,
            'option_id' => $optionId,
        ];

        $deleted = StoredValue::integer($this->votes($instance)->newQuery()->where($key)->delete());

        if ($deleted > 0) {
            return -$deleted;
        }

        return $this->insertVoteSavepoint($space, $instance, $key) ? 1 : 0;
    }

    /**
     * Insert one ballot row inside a nested savepoint via SpaceTransactions so a
     * concurrent unique-key collision never aborts the outer transaction.
     *
     * @param  array<string, string|int>  $key
     */
    private function insertVoteSavepoint(SpaceId $space, PollExtension $instance, array $key): bool
    {
        $voteModel = $this->votes($instance);

        try {
            $this->transactions->run($space, static function () use ($voteModel, $key): void {
                $voteModel->newQuery()->create($key);
            });

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * Maintain the aggregate { tallies, totalVotes } incrementally in O(options)
     * when prior tallies are initialized, falling back to full ballot aggregation
     * only on first write or if a delta underflows.
     *
     * @param  array<string, int>  $deltas
     */
    private function refreshAggregate(PollExtension $instance, PollData $config, array $deltas): void
    {
        $current = $this->data(instance: $instance);
        $aggregate = $this->applyDeltas($current, $config, $deltas);

        $aggregate ??= $this->computeAggregate(instance: $instance, config: $config);

        if (($current['closed'] ?? false) === true) {
            $aggregate['closed'] = true;
        }

        if ($this->canonical($current) === $this->canonical($aggregate)) {
            return;
        }

        $instance->setAttribute('data', $aggregate);
        $instance->save();
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, int>  $deltas
     * @return array{tallies: array<string, int>, totalVotes: int}|null
     */
    private function applyDeltas(array $current, PollData $config, array $deltas): ?array
    {
        $existingTallies = $current['tallies'] ?? null;

        if (! is_array($existingTallies) || ! is_int($current['totalVotes'] ?? null)) {
            return null;
        }

        $tallies = [];
        $totalVotes = 0;

        foreach ($config->optionIds() as $optionId) {
            if (! is_int($existingTallies[$optionId] ?? null)) {
                return null;
            }

            $next = $existingTallies[$optionId] + ($deltas[$optionId] ?? 0);

            if ($next < 0) {
                return null;
            }

            $tallies[$optionId] = $next;
            $totalVotes += $next;
        }

        return [
            'tallies' => $tallies,
            'totalVotes' => $totalVotes,
        ];
    }

    /**
     * The denormalized aggregate the renderer and broadcast consume: a tally per
     * declared option id (zero-filled so every option is always present in a stable
     * order) plus the total ballot count.
     *
     * @return array{tallies: array<string, int>, totalVotes: int}
     */
    private function computeAggregate(PollExtension $instance, PollData $config): array
    {
        // Nonaggregate current reads work on PostgreSQL and escape old MySQL snapshots; keep memory bounded.
        $counts = $this->votes($instance)->newQuery()->toBase()
            ->where('poll_instance_id', $this->instanceKey($instance))
            ->select(['id', 'option_id'])->sharedLock()->lazyById(500)
            ->countBy(static fn (object $row): string => StoredValue::string($row->option_id))->all();

        $tallies = [];
        $totalVotes = 0;

        foreach ($config->optionIds() as $optionId) {
            $count = StoredValue::integer($counts[$optionId] ?? 0);
            $tallies[$optionId] = $count;
            $totalVotes += $count;
        }

        return [
            'tallies' => $tallies,
            'totalVotes' => $totalVotes,
        ];
    }

    /**
     * The actor's projected view: the shared aggregate plus THIS actor's own
     * ballots. `voted` is a single optionId (single-select), a list of optionIds
     * (multiselect) or null when the actor has not voted — the per-viewer projection
     * that never lives in a stored column or the broadcast.
     *
     *
     * @return array{response: array<string, mixed>, viewer: array<string, mixed>|null}
     */
    private function projection(PollExtension $instance, ActorRef $actor, PollData $config): array
    {
        $shared = $this->data($instance);
        $aggregate = ['tallies' => $shared['tallies'] ?? array_fill_keys($config->optionIds(), 0), 'totalVotes' => $shared['totalVotes'] ?? 0];

        /** @var array<int, string> $own The option_id column is a string. */
        $own = $this->votes($instance)->newQuery()->toBase()
            ->where('poll_instance_id', $this->instanceKey($instance))
            ->where('actor_type', $actor->type)->where('actor_id', $actor->id)->oldest()->orderBy('id')->sharedLock()
            ->pluck('option_id')
            ->all();

        return ['response' => [
            'instanceId' => $this->nodeInstanceId($instance),
            'tallies' => $aggregate['tallies'],
            'totalVotes' => $aggregate['totalVotes'],
            'closed' => ($shared['closed'] ?? false) === true,
            'voted' => $this->projectVoted(own: $own, allowMultiselect: $config->allowMultiselect),
        ], 'viewer' => $own === [] ? null : ['voted' => true, 'option_ids' => array_values($own)]];
    }

    /**
     * Shape the actor's own ballots for the projection: null when none, a single
     * optionId for single-select, the list for multiselect.
     *
     * @param  array<int, string>  $own
     * @return string|array<int, string>|null
     */
    private function projectVoted(array $own, bool $allowMultiselect): string|array|null
    {
        if ($own === []) {
            return null;
        }

        if ($allowMultiselect) {
            return array_values($own);
        }

        return $own[0];
    }

    /**
     * Validate the action `value` into the non-empty list of chosen option ids,
     * rejecting an unknown option or an empty/typeshape-wrong vote with a
     * ValidationException (422) — defense-in-depth behind the service gate.
     *
     * @return array<int, string>
     */
    private function normalizeChosen(mixed $value, PollData $config): array
    {
        $chosen = match (true) {
            $value === null, $value === false => [],
            is_array($value) => array_values(array_map($this->optionId(...), $value)),
            default => [$this->optionId($value)],
        };

        $chosen = array_values(array_unique(array_filter(
            $chosen,
            static fn (string $id): bool => $id !== '',
        )));

        if ($chosen === []) {
            throw ValidationException::withMessages([
                'value' => ['A vote must name at least one poll option.'],
            ]);
        }

        if (! $config->allowMultiselect && count($chosen) > 1) {
            throw ValidationException::withMessages([
                'value' => ['This poll accepts a single option per vote.'],
            ]);
        }

        foreach ($chosen as $optionId) {
            if (! $config->hasOption($optionId)) {
                throw ValidationException::withMessages([
                    'value' => ["Unknown poll option [{$optionId}]."],
                ]);
            }
        }

        return $chosen;
    }

    /**
     * The frozen poll CONFIG (question/options/allowMultiselect) for this instance,
     * read from the message document node whose instanceId matches — the durable
     * source of the option allowlist and the multiselect flag. Kept out of the
     * instance `data` so that column stays strictly the aggregate.
     */
    private function config(MessageSnapshot $message, string $instanceId): PollData
    {
        foreach ($message->content->extensionNodes() as $attrs) {
            if (($attrs['instanceId'] ?? null) === $instanceId && ($attrs['ext'] ?? null) === 'chatom.poll') {
                return PollData::fromArray($this->nodeData(attrs: $attrs));
            }
        }

        return PollData::fromArray([]);
    }

    private function instanceKey(PollExtension $instance): string|int
    {
        /** @var int|string|null $key Eloquent primary key, including a not-yet-persisted model. */
        $key = $instance->getKey();

        return $instance->getKeyType() === 'int' ? (int) $key : (string) $key;
    }

    private function nodeInstanceId(PollExtension $instance): string
    {
        /** @var string|null $id The polls instance_id column. */
        $id = $instance->getAttribute('instance_id');

        return (string) $id;
    }

    private function optionId(mixed $value): string
    {
        if (is_string($value) || is_int($value)) {
            return (string) $value;
        }

        throw ValidationException::withMessages(['value' => ['A vote must name scalar poll option ids.']]);
    }

    /**
     * @param  array<string, mixed>  $attrs
     * @return array<array-key, mixed>
     */
    private function nodeData(array $attrs): array
    {
        return is_array($attrs['data'] ?? null) ? $attrs['data'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function data(PollExtension $instance): array
    {
        $data = $instance->getAttribute('data');

        return is_array($data) ? StoredValue::map($data) : [];
    }

    /**
     * Preserve JSON scalar/list identity while ignoring database object-key ordering.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function canonical(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonical($value);
            }
        }

        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return $data;
    }
}
