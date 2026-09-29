<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Configuration\Internal\Settings\PipelineSettings;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Pipeline\SendContext;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Operations\Exceptions\ReceiptIntentException;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Data\MessageSendResult;
use Chatom\Operations\Internal\Data\ReceiptCompletion;
use Chatom\Operations\Internal\Data\ReceiptIntent;
use Chatom\Operations\Internal\Data\ReceiptResult;
use Chatom\Operations\Internal\Models\IdempotencyReceipt;
use Chatom\Operations\Internal\Services\MessageReplayGuard;
use Chatom\Operations\Internal\Services\MessageSendFingerprint;
use Chatom\Operations\Internal\Services\ReceiptActorNamespace;
use Chatom\Operations\Pipeline\OperationSnapshot;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Internal\SpaceTransaction;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Container\Container;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs a SendMessageInput command through the configured send pipeline and
 * returns the persisted message with an explicit receipt outcome. The pipeline is composed per send:
 *   base pipes (space pipeline override ?? config chatom.pipeline.send_message)
 *   + the channel type's extraPipes
 *   + the space's extraPipes
 *
 * Mandatory stages (D07) are validated, authorization and persist. Class presence
 * is checked before the transaction; a marker interface is not the proof.
 *
 * A fresh SendContext is constructed per send and injected into pipe constructors.
 * It is never installed on the container, so a nested send cannot overwrite it.
 */
final readonly class SendMessagePipeline
{
    /**
     * @var list<class-string>
     */
    public const array MANDATORY_STAGES = [
        ValidateContent::class,
        AuthorizeSender::class,
        PersistMessage::class,
    ];

    public function __construct(
        private PipelineSettings $pipeline,
        private Container $container,
        private SpaceRegistry $spaces,
        private ChannelTypeRegistry $types,
        private IdempotencyReceiptStore $receipts,
        private MessageRepository $messages,
        private MessageReplayGuard $replays,
        private ChannelRepository $channels,
        private Signals $signals,
    ) {}

    public function send(SendMessageInput $data): MessageSendResult
    {
        $classes = $this->pipeClasses(data: $data);
        self::assertMandatoryStages($classes);

        $spaceId = $data->space ?? 'default';
        $space = $this->spaces->get($spaceId);
        $connection = $space->connectionName();
        SpaceTransaction::assertDeclared($connection);
        $context = new SendContext(new OperationSnapshot(
            operationId: (string) Str::uuid(),
            spaceId: $space->getId(),
            connection: $connection,
            actor: $data->sender,
            channelId: $data->channelId,
        ));
        $pipes = $this->instantiate(classes: $classes, context: $context);
        $boundary = (int) array_search(PersistMessage::class, $classes, true);
        $authorize = $pipes[(int) array_search(AuthorizeSender::class, $classes, true)];
        $normalized = $this->run($data, array_slice($pipes, 0, $boundary));

        if (! $normalized instanceof SendMessageInput) {
            throw InvalidPipelineException::forMessage('pipeline.send_message normalization must return the send command.');
        }

        $clientKey = $normalized->clientMessageId;

        if ($clientKey === null || $clientKey === '') {
            $context->setOutcome(ReceiptCode::Created);
            DB::connection($connection)->transaction(function () use ($normalized, $pipes, $boundary, $authorize): void {
                $this->channels->lockChannelForSend(channelId: $normalized->channelId, space: $normalized->space);
                $this->run($normalized, [$authorize]);
                $this->run($normalized, array_slice($pipes, $boundary));
            });

            $this->signals->corr(operationId: $context->operation->operationId, operation: 'message.send');

            return new MessageSendResult(
                message: $context->message(),
                code: ReceiptCode::Created,
                data: $normalized,
            );
        }

        $result = SpaceTransaction::run($space, function () use ($space, $normalized, $clientKey, $pipes, $boundary, $context, $authorize): ReceiptResult {
            // The channel lock must precede the receipt savepoint and the final
            // authorization read. Membership transitions take the same lock.
            $this->channels->lockChannelForSend(channelId: $normalized->channelId, space: $normalized->space);

            return $this->receipts->execute(
                space: $space,
                intent: $this->intent(data: $normalized, space: $space, clientKey: $clientKey),
                work: function () use ($normalized, $pipes, $boundary, $context, $authorize): ReceiptCompletion {
                    $this->run($normalized, [$authorize]);
                    $context->setOutcome(ReceiptCode::Created);
                    $this->run($normalized, array_slice($pipes, $boundary));

                    return new ReceiptCompletion(
                        outcome: ReceiptCode::Created,
                        resourceType: 'message',
                        resourceId: (string) $context->message()->getKey(),
                        deliveryIntentId: $context->deliveryIntentId(),
                    );
                },
            );
        });

        if ($result->code === ReceiptCode::RolledBack) {
            $cause = $result->cause;

            if (! $cause instanceof Throwable) {
                throw ReceiptIntentException::forMessage('Rolled-back send receipt has no cause.');
            }

            throw $cause;
        }

        if ($result->code->conflicts()) {
            $this->signals->corr(operationId: $context->operation->operationId, operation: 'message.send');

            throw ReceiptConflictException::fromCode($result->code);
        }

        if ($result->code === ReceiptCode::InFlight) {
            throw new ReceiptContentionException(
                sqlstate: '40001',
                message: 'Send receipt is still in flight.',
            );
        }

        if ($result->code === ReceiptCode::Created) {
            $this->signals->corr(operationId: $context->operation->operationId, operation: 'message.send');

            return new MessageSendResult(
                message: $context->message(),
                code: ReceiptCode::Created,
                data: $normalized,
            );
        }

        $receipt = $result->receipt;

        if (! $receipt instanceof IdempotencyReceipt) {
            throw ReceiptIntentException::forMessage('Committed send receipt has no message.');
        }

        $resourceId = $receipt->resource_id;
        $message = is_string($resourceId) && $resourceId !== ''
            ? $this->messages->findWithTrashed(id: $resourceId, space: $space->getId())
            : null;
        $visible = $this->replays->message(
            space: $space,
            actor: $normalized->sender,
            channelId: $normalized->channelId,
            message: $message,
            receipt: $receipt,
        );

        $context->setMessage($visible);
        $context->setOutcome($result->code);
        $this->signals->corr(operationId: $context->operation->operationId, operation: 'message.send');

        return new MessageSendResult(
            message: $visible,
            code: $result->code,
            data: $normalized,
        );
    }

    private function intent(SendMessageInput $data, Space $space, string $clientKey): ReceiptIntent
    {
        $actor = ReceiptActorNamespace::for($data->sender);

        return new ReceiptIntent(
            actorNamespace: $actor['namespace'],
            actorId: $actor['id'],
            operation: 'message.send',
            targetKey: 'channel:'.$data->channelId,
            clientKey: $clientKey,
            fingerprint: MessageSendFingerprint::version1($data, $space->getId()),
        );
    }

    /**
     * @param  array<int, object>  $pipes
     */
    private function run(SendMessageInput $data, array $pipes): mixed
    {
        return $this->container->make(Pipeline::class)
            ->send($data)
            ->through($pipes)
            ->thenReturn();
    }

    /**
     * @param  array<int, class-string>  $pipes
     */
    public static function assertMandatoryStages(array $pipes, string $key = 'pipeline.send_message'): void
    {
        $positions = [];

        foreach (self::MANDATORY_STAGES as $stage) {
            $index = array_search($stage, $pipes, true);

            if ($index === false) {
                throw InvalidPipelineException::forMessage(
                    "{$key} must include mandatory stage [{$stage}] before the transaction opens.",
                );
            }

            $positions[] = $index;
        }

        $ordered = $positions;
        sort($ordered);

        if ($positions !== $ordered) {
            throw InvalidPipelineException::forMessage(
                "{$key} must run ValidateContent, then AuthorizeSender, then PersistMessage.",
            );
        }
    }

    /**
     * @return array<int, class-string>
     */
    private function pipeClasses(SendMessageInput $data): array
    {
        $space = $this->spaces->get($data->space ?? 'default');

        $typePipes = $this->types->has($space->channelTypeKey())
            ? $this->types->get($space->channelTypeKey())->extraPipes
            : [];

        return [
            ...($space->pipelineOverride() ?? $this->pipeline->sendMessage),
            ...$typePipes,
            ...$space->extraPipes(),
        ];
    }

    /**
     * @param  array<int, class-string>  $classes
     * @return array<int, object>
     */
    private function instantiate(array $classes, SendContext $context): array
    {
        return array_map(
            fn (string $class): object => $this->container->make($class, ['context' => $context]),
            $classes,
        );
    }
}
