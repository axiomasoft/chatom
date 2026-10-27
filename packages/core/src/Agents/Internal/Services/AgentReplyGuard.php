<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Agents\Data\AgentInvocation;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;

/** Every journal transaction locks its current delivery token before touching outcomes. */
final readonly class AgentReplyGuard
{
    public function __construct(private DeliveryClaim $claim, private AgentInvocation $invocation,
        private SpaceTransactions $transactions, private SpaceDefinitions $spaces,
        private AgentEligibility $eligibility, private RelayTenant $tenants) {}

    public function fence(): void
    {
        $this->tenants->verify($this->claim->tenant);
        $connection = $this->transactions->connection($this->invocation->space);
        $row = $connection->table(DeliveryStorage::table($this->spaces, $this->invocation->space))
            ->where('delivery_id', $this->claim->record->deliveryId->value)->where('originating_space', $this->invocation->space->value)
            ->where('status', 'leased')->where('lease_token', $this->claim->token)
            ->where('leased_until', '>', DeliveryClock::now($connection))->whereNull('cancel_requested_at')->lockForUpdate()->first(['delivery_id']);

        if ($row === null) {
            throw new AgentReplyException('AGENT_INVOCATION_LEASE_LOST');
        }
    }

    public function authorize(): void
    {
        $connection = $this->transactions->connection($this->invocation->space);
        // A concurrent hide/delete serializes with publishing a new reply, including on repeatable-read databases.
        $trigger = $connection->table(DeliveryStorage::table($this->spaces, $this->invocation->space, 'messages'))
            ->where('id', $this->invocation->message->id->value)->where('channel_id', $this->invocation->channel->value)
            ->whereNull('deleted_at')->lockForUpdate()->first(['status']);

        if ($trigger === null || in_array($trigger->status, ['pending', 'hidden'], true)) {
            throw new AgentReplyException('AGENT_TRIGGER_NOT_VISIBLE');
        }

        if (($reason = $this->eligibility->refusal($this->invocation)) !== null) {
            throw new AgentReplyException($reason);
        }
    }
}
