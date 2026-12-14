<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Bridge;

use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\TranscriptNodes;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Spaces\Data\SpaceId;

/**
 * Idempotent text response publisher built on top of {@see OutgoingDelivery}.
 *
 * Sets `client_message_id = $deliveryId` and attaches canonical AgenTools transcript nodes:
 * - `agentools.response` (`response_version`, `supersedes`)
 * - `agentools.ai-citation`
 * - `agentools.artifact-ref`
 * - `agentools.action-ref`
 *
 * Replaying with the same `delivery_id` and identical body/hash returns the previously
 * created `message_id` and `revision` without creating a duplicate; replaying with a
 * different body/hash throws {@see BridgeFailure} (`DELIVERY_PAYLOAD_CONFLICT`).
 */
final readonly class TextResponsePublisher
{
    public function __construct(private OutgoingDelivery $delivery) {}

    /**
     * Build a canonical MessageDocument with plain text body and AgenTools extension nodes.
     *
     * @param  list<array{source: SourceReference, revision?: int, instance?: string}>  $citations
     * @param  list<array{source: SourceReference, instance?: string}>  $artifacts
     * @param  list<array{source: SourceReference, instance?: string}>  $actions
     */
    public static function buildDocument(
        string $body,
        ResponseIdentity $response,
        array $citations = [],
        array $artifacts = [],
        array $actions = [],
    ): MessageDocument {
        $nodes = [
            ...MessageDocument::fromPlainText($body)->content,
            TranscriptNodes::response($response, 'response'),
        ];

        foreach ($citations as $index => $citation) {
            $instance = $citation['instance'] ?? 'citation-'.($index + 1);
            $nodes[] = isset($citation['revision'])
                ? TranscriptNodes::citation($citation['source'], $citation['revision'], $instance)
                : TranscriptNodes::reference('agentools.ai-citation', $citation['source'], $instance);
        }

        foreach ($artifacts as $index => $artifact) {
            $instance = $artifact['instance'] ?? 'artifact-'.($index + 1);
            $nodes[] = TranscriptNodes::reference('agentools.artifact-ref', $artifact['source'], $instance);
        }

        foreach ($actions as $index => $action) {
            $instance = $action['instance'] ?? 'action-'.($index + 1);
            $nodes[] = TranscriptNodes::reference('agentools.action-ref', $action['source'], $instance);
        }

        return new MessageDocument(1, $nodes);
    }

    /**
     * Publish a pre-built DeliveryIntent under `client_message_id = $deliveryId`.
     *
     * @return array{delivery_id: string, message_id: string, revision: int, receipt: ReceiptCode, payload_hash: string}
     */
    public function publish(string $deliveryId, DeliveryIntent $intent, string $fence): array
    {
        return $this->delivery->deliverWithDeliveryId($intent, $fence, $deliveryId);
    }

    /**
     * Compose the canonical transcript document (response + citations + artifacts + actions)
     * and publish idempotently via OutgoingDelivery using `client_message_id = $deliveryId`.
     *
     * @param  list<array{source: SourceReference, revision?: int, instance?: string}>  $citations
     * @param  list<array{source: SourceReference, instance?: string}>  $artifacts
     * @param  list<array{source: SourceReference, instance?: string}>  $actions
     * @return array{delivery_id: string, message_id: string, revision: int, receipt: ReceiptCode, payload_hash: string}
     */
    public function publishText(
        string $deliveryId,
        ?string $tenant,
        SpaceId $space,
        ChannelId $destination,
        string $responseRef,
        ResponseIdentity $response,
        string $body,
        IncomingInput $input,
        string $policyRevision,
        string $fence,
        array $citations = [],
        array $artifacts = [],
        array $actions = [],
    ): array {
        $document = self::buildDocument($body, $response, $citations, $artifacts, $actions);
        $intent = new DeliveryIntent(
            tenant: $tenant,
            space: $space,
            destination: $destination,
            responseRef: $responseRef,
            response: $response,
            content: $document,
            input: $input,
            policyRevision: $policyRevision,
        );

        return $this->publish($deliveryId, $intent, $fence);
    }
}
