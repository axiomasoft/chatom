<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\AgenToolsChatom;

use AgenTools\Chatom\Bridge\BridgeFailure;
use AgenTools\Chatom\Data\DeliveryIntent;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Voice\DeliveryEvidence;
use AgenTools\Chatom\Voice\EvidenceConsumer;
use AgenTools\Chatom\Voice\EvidenceOwner;
use Closure;
use RuntimeException;

/** EXTERNAL CONTRACT DOUBLE: synthetic explicit-part owner facts, no media or durable summary store. */
final class ExternalEvidenceContractDouble implements EvidenceConsumer, EvidenceOwner
{
    public array $attested = [];

    public array $accepted = [];

    public array $played = [];

    public bool $closed = false;

    public bool $loseAck = false;

    public ?Closure $beforeAccept = null;

    public function assertCurrent(DeliveryIntent $intent, DeliveryEvidence $evidence, string $fence): void
    {
        if (! isset($this->attested[$evidence->hash()]) || $this->closed) {
            throw new BridgeFailure('EVIDENCE_OWNER_REJECTED');
        }
    }

    public function accept(IncomingInput $source, DeliveryEvidence $evidence, string $fence): string
    {
        ($this->beforeAccept ?? static fn () => null)();

        if ($this->closed) {
            throw new BridgeFailure('SOURCE_CLOSED');
        }
        $this->accepted[$evidence->hash()] = true;
        foreach ($evidence->played as $part) {
            $this->played[$evidence->intentKey][$evidence->media][$part] = true;
        }

        if ($this->loseAck) {
            throw new RuntimeException('PRIVATE-OWNER-ACK');
        }

        return $evidence->hash();
    }
}
