<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\DestinationReceipt;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessageResult;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Illuminate\Database\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use stdClass;
use Throwable;

/**
 * Destination adapter enforcing mandatory atomic UNIQUE(client_message_id = delivery_id).
 *
 * Claims `client_message_id` with its complete delivery-intent payload hash durably BEFORE
 * calling {@see Messages::send()}, couples the claim with the destination write inside the
 * space transaction when space-backed, reconciles uncertain prior claims durably, and replays
 * the original committed `message_id` and `revision`.
 */
final readonly class OutgoingDelivery
{
    public const string RECEIPTS_TABLE = AgentRoutesSchema::DELIVERY_RECEIPTS_TABLE;

    private const string STATE_CLAIMED = 'claimed';

    private const string STATE_COMMITTED = 'committed';

    private const int MAX_BEGIN_RETRIES = 5;

    private const int INITIAL_MESSAGE_REVISION = 1;

    private string $table;

    /**
     * @param  (Closure(SpaceId, string): ?int)|null  $creationRevisionResolver
     */
    public function __construct(
        private Messages $messages,
        private OwnerDeliveryGate $owner,
        private BridgeAccess $access,
        private ?PDO $receiptStore = null,
        private ?SpaceTransactions $transactions = null,
        private ?SpaceDefinitions $spaces = null,
        string $table = self::RECEIPTS_TABLE,
        private ?Closure $creationRevisionResolver = null,
    ) {
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table) !== 1) {
            throw new InvalidArgumentException('Invalid delivery receipts table identifier.');
        }

        $hasPdo = $receiptStore instanceof PDO;
        $hasSpace = $transactions instanceof SpaceTransactions && $spaces instanceof SpaceDefinitions;

        if (! $hasPdo && ! $hasSpace) {
            throw new InvalidArgumentException(
                'OutgoingDelivery requires a durable receipt store (PDO or SpaceTransactions + SpaceDefinitions).',
            );
        }

        $this->table = $table;
    }

    /**
     * @param  (Closure(SpaceId, string): ?int)|null  $creationRevisionResolver
     */
    public static function forSpace(
        Messages $messages,
        OwnerDeliveryGate $owner,
        BridgeAccess $access,
        SpaceTransactions $transactions,
        SpaceDefinitions $spaces,
        string $table = self::RECEIPTS_TABLE,
        ?Closure $creationRevisionResolver = null,
    ): self {
        return new self(
            messages: $messages,
            owner: $owner,
            access: $access,
            receiptStore: null,
            transactions: $transactions,
            spaces: $spaces,
            table: $table,
            creationRevisionResolver: $creationRevisionResolver,
        );
    }

    /**
     * @param  (Closure(SpaceId, string): ?int)|null  $creationRevisionResolver
     */
    public static function fromPdo(
        Messages $messages,
        OwnerDeliveryGate $owner,
        BridgeAccess $access,
        PDO $receiptStore,
        string $table = self::RECEIPTS_TABLE,
        ?Closure $creationRevisionResolver = null,
    ): self {
        return new self(
            messages: $messages,
            owner: $owner,
            access: $access,
            receiptStore: $receiptStore,
            transactions: null,
            spaces: null,
            table: $table,
            creationRevisionResolver: $creationRevisionResolver,
        );
    }

    public function deliver(DeliveryIntent $intent, string $fence): DestinationReceipt
    {
        $delivered = $this->deliverWithDeliveryId($intent, $fence, $intent->key());

        return new DestinationReceipt(
            $delivered['delivery_id'],
            $delivered['payload_hash'],
            SourceReference::fromArray([
                'owner' => 'chatom',
                'id' => $delivered['message_id'],
                'channel_id' => $intent->destination->value,
            ]),
            $delivered['receipt'],
        );
    }

    /**
     * Deliver a response with mandatory pre-send UNIQUE(client_message_id = delivery_id) claim.
     *
     * - Replay with the same delivery_id and identical payload hash returns the previously
     *   persisted message_id and original revision without creating a duplicate.
     * - Replay or concurrent attempt with a different payload hash throws
     *   BridgeFailure('DELIVERY_PAYLOAD_CONFLICT') BEFORE calling Messages::send().
     * - Uncertain commit leaves a durable 'claimed' row that reconciles safely on retry with
     *   the identical payload hash and continues blocking any conflicting payload hash.
     *
     * @return array{delivery_id: string, message_id: string, revision: int, receipt: ReceiptCode, payload_hash: string}
     */
    public function deliverWithDeliveryId(DeliveryIntent $intent, string $fence, string $deliveryId): array
    {
        if (trim($deliveryId) === '' || trim($deliveryId) !== $deliveryId || strlen($deliveryId) > 128) {
            throw new BridgeFailure('DELIVERY_ID_INVALID');
        }

        $this->owner->assertCurrent($intent, $fence);
        $this->access->assertSource(
            $intent->tenant,
            $intent->input->origin,
            $intent->space,
            $intent->response->assistant,
            $intent->input->source,
            $intent->input->revision,
        );

        $payloadHash = $intent->hash();

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            return $this->deliverInSpaceTransaction($intent, $fence, $deliveryId, $payloadHash);
        }

        assert($this->receiptStore instanceof PDO);

        return $this->deliverWithPdoClaim($this->receiptStore, $intent, $fence, $deliveryId, $payloadHash);
    }

    /**
     * Transactional coupling: claim, destination send, and committed receipt update run in one space transaction.
     *
     * @return array{delivery_id: string, message_id: string, revision: int, receipt: ReceiptCode, payload_hash: string}
     */
    private function deliverInSpaceTransaction(
        DeliveryIntent $intent,
        string $fence,
        string $deliveryId,
        string $payloadHash,
    ): array {
        $transactions = $this->transactions;
        $spaces = $this->spaces;
        assert($transactions instanceof SpaceTransactions && $spaces instanceof SpaceDefinitions);

        $completionState = new stdClass;
        $completionState->completed = false;

        try {
            return $transactions->run($intent->space, function () use ($transactions, $spaces, $intent, $fence, $deliveryId, $payloadHash, $completionState): array {
                $completionState->completed = false;
                $connection = $transactions->connection($intent->space);
                $physicalTable = $spaces->get($intent->space)->table($this->table);

                $claimed = $connection->table($physicalTable)->insertOrIgnore([
                    'client_message_id' => $deliveryId,
                    'payload_hash' => $payloadHash,
                    'state' => self::STATE_CLAIMED,
                    'space_id' => $intent->space->value,
                    'channel_id' => $intent->destination->value,
                    'message_id' => null,
                    'revision' => null,
                ]);

                if ($claimed === 0) {
                    $existing = $this->readSpaceReceipt($connection, $physicalTable, $deliveryId);
                    if ($existing === null || ! hash_equals($existing['payload_hash'], $payloadHash)) {
                        throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
                    }

                    if ($existing['state'] === self::STATE_COMMITTED
                        && $existing['message_id'] !== null
                        && $existing['revision'] !== null) {
                        $this->assertCommittedDestinationAvailable($intent, $existing['message_id']);

                        $completionState->completed = true;

                        return [
                            'delivery_id' => $deliveryId,
                            'message_id' => $existing['message_id'],
                            'revision' => $existing['revision'],
                            'receipt' => ReceiptCode::Replayed,
                            'payload_hash' => $payloadHash,
                        ];
                    }
                }

                $result = $this->sendCommand($intent, $fence, $deliveryId);
                $creationRevision = $this->resolveCreationRevision($intent->space, $result);

                $connection->table($physicalTable)
                    ->where('client_message_id', $deliveryId)
                    ->where('payload_hash', $payloadHash)
                    ->where('state', self::STATE_CLAIMED)
                    ->update([
                        'state' => self::STATE_COMMITTED,
                        'message_id' => $result->message->id->value,
                        'revision' => $creationRevision,
                    ]);

                $persisted = $this->readSpaceReceipt($connection, $physicalTable, $deliveryId);
                if ($persisted === null || ! hash_equals($persisted['payload_hash'], $payloadHash)
                    || $persisted['message_id'] === null || $persisted['revision'] === null) {
                    throw new BridgeFailure('DELIVERY_UNKNOWN');
                }

                $completionState->completed = true;

                return [
                    'delivery_id' => $deliveryId,
                    'message_id' => $persisted['message_id'],
                    'revision' => $persisted['revision'],
                    'receipt' => $claimed === 0 ? ReceiptCode::Replayed : $result->receipt,
                    'payload_hash' => $payloadHash,
                ];
            });
        } catch (BridgeFailure $failure) {
            if ($completionState->completed === true) {
                // Commit or after-commit callback threw a BridgeFailure AFTER the callback completed.
                throw new BridgeFailure('DELIVERY_UNKNOWN');
            }

            throw $failure;
        } catch (Throwable) {
            // Outer transaction commit or after-commit callback may fail AFTER destination commit.
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }
    }

    /**
     * Durable pre-send claim + reconciliation protocol on a standalone PDO receipt store.
     *
     * @return array{delivery_id: string, message_id: string, revision: int, receipt: ReceiptCode, payload_hash: string}
     */
    private function deliverWithPdoClaim(
        PDO $pdo,
        DeliveryIntent $intent,
        string $fence,
        string $deliveryId,
        string $payloadHash,
    ): array {
        // Standalone PDO mode must control its own durable claim commit before any destination effect;
        // an ambient caller transaction could roll back the receipt after Messages::send() commits.
        if ($this->isInTransaction($pdo)) {
            throw new BridgeFailure('RECEIPT_STORE_AMBIENT_TRANSACTION');
        }

        // Step 1: Atomically claim UNIQUE(client_message_id) and verify COMMIT BEFORE calling Messages::send().
        try {
            $this->ensureReceiptTable($pdo);
            $claimResult = $this->claimOnPdo($pdo, $deliveryId, $payloadHash, $intent);
        } catch (BridgeFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            throw new BridgeFailure('RECEIPT_STORE_FAILED');
        }

        if ($claimResult['status'] === 'conflict') {
            throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
        }

        if ($claimResult['status'] === 'committed') {
            $this->assertCommittedDestinationAvailable($intent, $claimResult['message_id']);

            return [
                'delivery_id' => $deliveryId,
                'message_id' => $claimResult['message_id'],
                'revision' => $claimResult['revision'],
                'receipt' => ReceiptCode::Replayed,
                'payload_hash' => $payloadHash,
            ];
        }

        $reconciling = $claimResult['status'] === 'reconcile';

        // Step 2: Send to destination. On any uncertain failure, the durable 'claimed' row remains
        // persisted so retries with identical payload reconcile and conflicting payloads fail closed.
        $result = $this->sendCommand($intent, $fence, $deliveryId);
        $creationRevision = $this->resolveCreationRevision($intent->space, $result);

        // Step 3: Settle the durable claim to 'committed' preserving original message_id and creation revision.
        try {
            $settled = $this->commitOnPdo($pdo, $deliveryId, $payloadHash, $result->message->id->value, $creationRevision);
        } catch (BridgeFailure $failure) {
            throw $failure;
        } catch (Throwable) {
            // Destination send already succeeded; keep durable 'claimed' row intact and report uncertain delivery.
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }

        return [
            'delivery_id' => $deliveryId,
            'message_id' => $settled['message_id'],
            'revision' => $settled['revision'],
            'receipt' => ($reconciling || $settled['already_committed']) ? ReceiptCode::Replayed : $result->receipt,
            'payload_hash' => $payloadHash,
        ];
    }

    private function assertCommittedDestinationAvailable(DeliveryIntent $intent, string $messageId): void
    {
        try {
            $found = $this->messages->find(new FindMessage(
                message: MessageId::from($messageId),
                space: $intent->space,
                includeContributions: false,
            ));
        } catch (Throwable) {
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }

        if ($found->id->value !== $messageId || $found->channel->value !== $intent->destination->value) {
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }
    }

    private function sendCommand(DeliveryIntent $intent, string $fence, string $deliveryId): SendMessageResult
    {
        $command = $intent->command($fence)->withClientMessageId($deliveryId);

        try {
            return $this->messages->send($command);
        } catch (ReceiptConflictException) {
            throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
        } catch (Throwable) {
            // send can throw AFTER destination commit. Never claim no effect or delete the durable claim.
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }
    }

    /**
     * Resolve the immutable creation revision of a destination message.
     *
     * On ReceiptCode::Created, the returned revision is the exact creation revision.
     * On ReceiptCode::Replayed, Chatom's SendMessageReceipts reads the mutable current row state
     * (which may have been advanced by edits or moderation); recover the immutable creation revision
     * from authoritative creation evidence (resolver / space outbox `message.created:<id>`) or
     * Chatom's unconditional creation invariant (revision = 1), never recording a mutable replay revision.
     */
    private function resolveCreationRevision(SpaceId $space, SendMessageResult $result): int
    {
        if ($result->message->revision < self::INITIAL_MESSAGE_REVISION) {
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }

        if ($result->receipt === ReceiptCode::Created) {
            return $result->message->revision;
        }

        $messageId = $result->message->id->value;

        if ($this->creationRevisionResolver instanceof Closure) {
            $resolved = ($this->creationRevisionResolver)($space, $messageId);
            if (is_int($resolved) && $resolved >= self::INITIAL_MESSAGE_REVISION && $resolved <= $result->message->revision) {
                return $resolved;
            }
        }

        if ($this->transactions instanceof SpaceTransactions && $this->spaces instanceof SpaceDefinitions) {
            try {
                $connection = $this->transactions->connection($space);
                $outboxTable = $this->spaces->get($space)->table('outbox');
                $rawPayload = $connection->table($outboxTable)
                    ->where('event_id', 'message.created:'.$messageId)
                    ->where('event', 'message.created')
                    ->value('payload');

                $decoded = is_string($rawPayload) && $rawPayload !== ''
                    ? json_decode($rawPayload, true, flags: JSON_THROW_ON_ERROR)
                    : (is_array($rawPayload) ? $rawPayload : null);

                $evidenceRevision = is_array($decoded) ? ($decoded['__resource_revision'] ?? null) : null;
                if (is_int($evidenceRevision) && $evidenceRevision >= self::INITIAL_MESSAGE_REVISION && $evidenceRevision <= $result->message->revision) {
                    return $evidenceRevision;
                }
            } catch (Throwable) {
                // Fall through to Chatom's unconditional creation revision invariant.
            }
        }

        return self::INITIAL_MESSAGE_REVISION;
    }

    /**
     * @return array{payload_hash: string, state: string, message_id: ?string, revision: ?int}|null
     */
    private function readSpaceReceipt(Connection $connection, string $physicalTable, string $deliveryId): ?array
    {
        $query = $connection->table($physicalTable)->where('client_message_id', $deliveryId);
        if ($connection->transactionLevel() > 0 && $connection->getDriverName() !== 'sqlite') {
            $query->lockForUpdate();
        }
        $row = $query->first(['payload_hash', 'state', 'message_id', 'revision']);

        if ($row === null) {
            return null;
        }

        return [
            'payload_hash' => (string) $row->payload_hash,
            'state' => (string) $row->state,
            'message_id' => $row->message_id === null ? null : (string) $row->message_id,
            'revision' => $row->revision === null ? null : (int) $row->revision,
        ];
    }

    /**
     * @return array{status: 'claimed'|'reconcile'|'conflict'}|array{status: 'committed', message_id: string, revision: int}
     */
    private function claimOnPdo(PDO $pdo, string $deliveryId, string $payloadHash, DeliveryIntent $intent): array
    {
        $this->beginWriteTransaction($pdo);

        try {
            $stmt = $this->prepareOrThrow($pdo, sprintf(
                'INSERT INTO %s (client_message_id, payload_hash, state, space_id, channel_id, message_id, revision)'
                .' VALUES (:client_message_id, :payload_hash, :state, :space_id, :channel_id, NULL, NULL)'
                .' ON CONFLICT (client_message_id) DO NOTHING',
                $this->table,
            ));
            $this->executeOrThrow($stmt, [
                ':client_message_id' => $deliveryId,
                ':payload_hash' => $payloadHash,
                ':state' => self::STATE_CLAIMED,
                ':space_id' => $intent->space->value,
                ':channel_id' => $intent->destination->value,
            ]);

            if ($stmt->rowCount() > 0) {
                $this->commitOrThrow($pdo);

                return ['status' => 'claimed'];
            }

            $existing = $this->readPdoReceipt($pdo, $deliveryId);
            $this->commitOrThrow($pdo);

            if ($existing === null || ! hash_equals($existing['payload_hash'], $payloadHash)) {
                return ['status' => 'conflict'];
            }

            if ($existing['state'] === self::STATE_COMMITTED
                && $existing['message_id'] !== null
                && $existing['revision'] !== null) {
                return [
                    'status' => 'committed',
                    'message_id' => $existing['message_id'],
                    'revision' => $existing['revision'],
                ];
            }

            return ['status' => 'reconcile'];
        } catch (Throwable $exception) {
            $this->rollbackQuietly($pdo);

            throw $exception;
        }
    }

    /**
     * @return array{message_id: string, revision: int, already_committed: bool}
     */
    private function commitOnPdo(PDO $pdo, string $deliveryId, string $payloadHash, string $messageId, int $revision): array
    {
        $this->beginWriteTransaction($pdo);

        try {
            $stmt = $this->prepareOrThrow($pdo, sprintf(
                'UPDATE %s SET state = :committed, message_id = :message_id, revision = :revision'
                .' WHERE client_message_id = :client_message_id AND payload_hash = :payload_hash AND state = :claimed',
                $this->table,
            ));
            $this->executeOrThrow($stmt, [
                ':committed' => self::STATE_COMMITTED,
                ':message_id' => $messageId,
                ':revision' => $revision,
                ':client_message_id' => $deliveryId,
                ':payload_hash' => $payloadHash,
                ':claimed' => self::STATE_CLAIMED,
            ]);

            $updated = $stmt->rowCount() > 0;
            $persisted = $this->readPdoReceipt($pdo, $deliveryId);
            $this->commitOrThrow($pdo);

            if ($persisted === null || ! hash_equals($persisted['payload_hash'], $payloadHash)
                || $persisted['message_id'] === null || $persisted['revision'] === null) {
                throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
            }

            return [
                'message_id' => $persisted['message_id'],
                'revision' => $persisted['revision'],
                'already_committed' => ! $updated,
            ];
        } catch (Throwable $exception) {
            $this->rollbackQuietly($pdo);

            throw $exception;
        }
    }

    /**
     * @return array{payload_hash: string, state: string, message_id: ?string, revision: ?int}|null
     */
    private function readPdoReceipt(PDO $pdo, string $deliveryId): ?array
    {
        $stmt = $this->prepareOrThrow($pdo, sprintf(
            'SELECT payload_hash, state, message_id, revision FROM %s WHERE client_message_id = :client_message_id LIMIT 1',
            $this->table,
        ));
        $this->executeOrThrow($stmt, [':client_message_id' => $deliveryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (! is_array($row)) {
            return null;
        }

        return [
            'payload_hash' => (string) $row['payload_hash'],
            'state' => (string) $row['state'],
            'message_id' => $row['message_id'] === null ? null : (string) $row['message_id'],
            'revision' => $row['revision'] === null ? null : (int) $row['revision'],
        ];
    }

    /**
     * Open a dedicated write transaction using BEGIN IMMEDIATE on SQLite (retry on SQLITE_BUSY ONLY at BEGIN).
     * Ambient transactions are rejected so claim durability cannot be rolled back by an outer caller.
     */
    private function beginWriteTransaction(PDO $pdo): void
    {
        if ($this->isInTransaction($pdo)) {
            throw new BridgeFailure('RECEIPT_STORE_AMBIENT_TRANSACTION');
        }

        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'sqlite' ? 'BEGIN IMMEDIATE' : 'BEGIN';

        for ($attempt = 1; $attempt <= self::MAX_BEGIN_RETRIES; $attempt++) {
            try {
                $this->execOrThrow($pdo, $sql);
                if (! $this->isInTransaction($pdo)) {
                    throw new PDOException('PDO failed to enter write transaction.');
                }

                return;
            } catch (PDOException $exception) {
                $isBusy = $driver === 'sqlite'
                    && (str_contains(strtolower($exception->getMessage()), 'locked')
                        || str_contains(strtolower($exception->getMessage()), 'busy'));

                if (! $isBusy || $attempt === self::MAX_BEGIN_RETRIES) {
                    throw $exception;
                }

                usleep($attempt * 5000);
            }
        }
    }

    private function ensureReceiptTable(PDO $pdo): void
    {
        $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $sql = $driver === 'pgsql'
            ? sprintf(
                'CREATE TABLE IF NOT EXISTS %s ('
                .' client_message_id VARCHAR(128) NOT NULL PRIMARY KEY,'
                .' payload_hash VARCHAR(64) NOT NULL,'
                ." state VARCHAR(16) NOT NULL CHECK (state IN ('claimed', 'committed')),"
                .' space_id VARCHAR(64) NOT NULL,'
                .' channel_id VARCHAR(64) NOT NULL,'
                .' message_id VARCHAR(128) NULL,'
                .' revision BIGINT NULL'
                .')',
                $this->table,
            )
            : sprintf(
                'CREATE TABLE IF NOT EXISTS %s ('
                .' client_message_id TEXT NOT NULL PRIMARY KEY,'
                .' payload_hash TEXT NOT NULL,'
                ." state TEXT NOT NULL CHECK (state IN ('claimed', 'committed')),"
                .' space_id TEXT NOT NULL,'
                .' channel_id TEXT NOT NULL,'
                .' message_id TEXT NULL,'
                .' revision INTEGER NULL'
                .')',
                $this->table,
            );

        $this->execOrThrow($pdo, $sql);
    }

    /** @phpstan-impure */
    private function isInTransaction(PDO $pdo): bool
    {
        return $pdo->inTransaction();
    }

    /** @phpstan-impure */
    private function execOrThrow(PDO $pdo, string $sql): int
    {
        $result = $pdo->exec($sql);
        if ($result === false) {
            $info = $pdo->errorInfo();
            $message = is_string($info[2] ?? null) && $info[2] !== '' ? $info[2] : 'PDO exec failed.';

            throw new PDOException($message);
        }

        return $result;
    }

    private function prepareOrThrow(PDO $pdo, string $sql): PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        if (! $stmt instanceof PDOStatement) {
            $info = $pdo->errorInfo();
            $message = is_string($info[2] ?? null) && $info[2] !== '' ? $info[2] : 'PDO prepare failed.';

            throw new PDOException($message);
        }

        return $stmt;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function executeOrThrow(PDOStatement $stmt, array $params): void
    {
        if (! $stmt->execute($params)) {
            $info = $stmt->errorInfo();
            $message = is_string($info[2] ?? null) && $info[2] !== '' ? $info[2] : 'PDO execute failed.';

            throw new PDOException($message);
        }
    }

    private function commitOrThrow(PDO $pdo): void
    {
        $this->execOrThrow($pdo, 'COMMIT');

        if ($this->isInTransaction($pdo)) {
            throw new PDOException('PDO transaction remained active after COMMIT.');
        }
    }

    private function rollbackQuietly(PDO $pdo): void
    {
        if (! $this->isInTransaction($pdo)) {
            return;
        }

        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable) {
            // Preserve the original failure.
        }
    }
}
