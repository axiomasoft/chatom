<?php

declare(strict_types=1);

namespace Chatom\Audit;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Data\AuditId;
use Chatom\Audit\Data\AuditIntent;
use Chatom\Audit\Internal\AuditContent;
use Chatom\Audit\Internal\AuditSettings;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Audit\Internal\LegacyHostAuditAdapter;
use Chatom\Audit\Internal\Services\RecordingAuditRecorder;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use LogicException;

/** Required first-party audit. Success promises local intent; a remote destination row is eventual. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AuditIntents
{
    private AuditSettings $settings;

    private PluginContributions $plugins;

    public function __construct(
        private SpaceTransactions $transactions,
        private DeliveryWriter $deliveries,
        private TenantContext $tenants,
        Container $container,
    ) {
        $this->settings = Values::makeAs($container, AuditSettings::class, AuditSettings::class);
        $this->plugins = Values::makeAs($container, PluginContributions::class, PluginContributions::class);
    }

    public function enabled(): bool
    {
        return $this->settings->enabled;
    }

    /** Requires the owning transaction. Invocation ID/time must be allocated outside transaction retries. */
    public function record(AuditIntent $intent): AuditId
    {
        if (! $this->enabled()) {
            return $intent->id;
        }
        $definition = $this->plugins->graph()->auditSinks[$this->settings->destination]
            ?? throw new LogicException('IDEMPOTENT_AUDIT_SINK_REQUIRED');
        $record = AuditContent::capture($intent);
        $hash = AuditContent::hash($record);
        $this->deliveries->stage($intent->space, DeliverySource::audit($intent->id->value), 'core.audit', $definition->destinationId, [
            'version' => $definition->schemaVersion, 'destination_revision' => (string) $definition->schemaVersion,
            'audience_policy' => 'audit.system', 'record' => $record->toArray(), 'content_hash' => $hash,
            'event_id' => $intent->eventId?->value, 'tenant' => $this->tenants->current()?->value,
        ]);

        // Only the known local database adapter may share the caller's commit. Arbitrary host sinks are remote.
        // The optional test adapter observes local intents; it never replaces their durable ledger truth.
        if ($definition->destinationId === 'core.database') {
            $sink = LegacyHostAuditAdapter::sink(resolve(Container::class));

            if (! $sink instanceof IdempotentAuditSink) {
                throw new LogicException('IDEMPOTENT_AUDIT_SINK_REQUIRED');
            }

            if (($sink instanceof DatabaseAuditRecorder && $sink->usesConnection($this->transactions->connection($intent->space)))
                || $sink instanceof RecordingAuditRecorder) {
                $sink->append($record, $hash);
            }
        }

        return $intent->id;
    }
}
