<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\DestinationReceipt;
use AgenTools\Chatom\Data\SourceReference;
use Chatom\Messages\Contracts\Messages;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use PDO;
use Throwable;

/**
 * Stateless destination adapter enforcing UNIQUE(client_message_id = delivery_id).
 *
 * Scheduling, response persistence and delivery state stay with AgenTools.
 */
final readonly class OutgoingDelivery
{
    public const string RECEIPTS_TABLE = 'agentools_delivery_receipts';

    public function __construct(
        private Messages $messages,
        private OwnerDeliveryGate $owner,
        private BridgeAccess $access,
        private ?PDO $receiptStore = null,
    ) {}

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
     * Deliver a response with explicit UNIQUE(client_message_id = delivery_id) guarantee.
     *
     * Replay with the same delivery_id and identical payload hash returns the previously
     * created message_id and revision without creating a duplicate. Replay with a different
     * body/hash throws BridgeFailure('DELIVERY_PAYLOAD_CONFLICT').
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
        $existing = $this->lookupReceipt($deliveryId);

        if ($existing !== null) {
            if (! hash_equals($existing['payload_hash'], $payloadHash)) {
                throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
            }

            return [
                'delivery_id' => $deliveryId,
                'message_id' => $existing['message_id'],
                'revision' => $existing['revision'],
                'receipt' => ReceiptCode::Replayed,
                'payload_hash' => $payloadHash,
            ];
        }

        $command = $intent->command($fence)->withClientMessageId($deliveryId);

        try {
            $result = $this->messages->send($command);
        } catch (ReceiptConflictException) {
            throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
        } catch (Throwable) {
            // send can throw AFTER destination commit. Even cancellation/not-found must not claim no effect here.
            throw new BridgeFailure('DELIVERY_UNKNOWN');
        }

        $recorded = $this->recordReceipt($deliveryId, $payloadHash, $result->message->id->value, $result->message->revision);

        return [
            'delivery_id' => $deliveryId,
            'message_id' => $recorded['message_id'],
            'revision' => $recorded['revision'],
            'receipt' => $recorded['replayed'] ? ReceiptCode::Replayed : $result->receipt,
            'payload_hash' => $payloadHash,
        ];
    }

    /**
     * @return array{payload_hash: string, message_id: string, revision: int}|null
     */
    private function lookupReceipt(string $deliveryId): ?array
    {
        if (! $this->receiptStore instanceof PDO) {
            return null;
        }

        $this->ensureReceiptTable($this->receiptStore);

        $stmt = $this->receiptStore->prepare(sprintf(
            'SELECT payload_hash, message_id, revision FROM %s WHERE client_message_id = :client_message_id LIMIT 1',
            self::RECEIPTS_TABLE,
        ));
        $stmt->execute([':client_message_id' => $deliveryId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (! is_array($row)) {
            return null;
        }

        return [
            'payload_hash' => (string) $row['payload_hash'],
            'message_id' => (string) $row['message_id'],
            'revision' => (int) $row['revision'],
        ];
    }

    /**
     * @return array{message_id: string, revision: int, replayed: bool}
     */
    private function recordReceipt(string $deliveryId, string $payloadHash, string $messageId, int $revision): array
    {
        if (! $this->receiptStore instanceof PDO) {
            return ['message_id' => $messageId, 'revision' => $revision, 'replayed' => false];
        }

        $this->ensureReceiptTable($this->receiptStore);

        $stmt = $this->receiptStore->prepare(sprintf(
            'INSERT INTO %s (client_message_id, payload_hash, message_id, revision)'
            .' VALUES (:client_message_id, :payload_hash, :message_id, :revision)'
            .' ON CONFLICT (client_message_id) DO NOTHING',
            self::RECEIPTS_TABLE,
        ));
        $stmt->execute([
            ':client_message_id' => $deliveryId,
            ':payload_hash' => $payloadHash,
            ':message_id' => $messageId,
            ':revision' => $revision,
        ]);

        if ($stmt->rowCount() > 0) {
            return ['message_id' => $messageId, 'revision' => $revision, 'replayed' => false];
        }

        $existing = $this->lookupReceipt($deliveryId);

        if ($existing === null || ! hash_equals($existing['payload_hash'], $payloadHash)) {
            throw new BridgeFailure('DELIVERY_PAYLOAD_CONFLICT');
        }

        return [
            'message_id' => $existing['message_id'],
            'revision' => $existing['revision'],
            'replayed' => true,
        ];
    }

    private function ensureReceiptTable(PDO $pdo): void
    {
        $pdo->exec(sprintf(
            'CREATE TABLE IF NOT EXISTS %s ('
            .' client_message_id VARCHAR(128) NOT NULL PRIMARY KEY,'
            .' payload_hash VARCHAR(64) NOT NULL,'
            .' message_id VARCHAR(128) NOT NULL,'
            .' revision BIGINT NOT NULL'
            .')',
            self::RECEIPTS_TABLE,
        ));
    }
}
