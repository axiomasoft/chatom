<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Signals;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;

/** A tenant's own heartbeat is required; a healthy central poller proves nothing about it. */
final readonly class RelayDoctor
{
    public function __construct(
        private RelayHeartbeat $heartbeat,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private PluginContributions $plugins,
        private RelayTenant $tenants,
    ) {}

    /** @return array{0: list<DoctorFinding>, 1: array<string, mixed>} */
    public function slice(Space $space): array
    {
        $heartbeat = $this->heartbeat->read($space);
        $qualified = $heartbeat !== null && $heartbeat['explicit_mode'] && time() - $heartbeat['at'] <= 300;
        $findings = $qualified ? [] : [new DoctorFinding('DOC-RELAY-POLLING', Severity::Warning, 'DOC-RELAY',
            'This tenant and space have no recent relay heartbeat with an explicit deployment mode.',
            'Schedule chatom:relay --central, or initialize each tenant in the host scheduler and use --expect-tenant. Run at least every minute.')];
        $connection = $this->transactions->connection($space->spaceId());
        $table = DeliveryStorage::table($this->spaces, $space->spaceId());
        $oldest = null;
        $unsupported = null;
        $due = 0;
        $pending = 0;
        $dead = 0;
        $leased = 0;
        $expiredLeases = 0;
        $oldestLease = null;
        $stale = 0;
        $compiled = $this->compiled();

        if ($connection->getSchemaBuilder()->hasTable($table)) {
            $rows = $connection->table($table)->where('originating_space', $space->getId());
            $oldest = (clone $rows)->whereIn('status', ['pending', 'leased', 'dead'])->min('created_at');
            $due = (clone $rows)->where('status', 'pending')->where('available_at', '<=', DeliveryClock::now($connection))->count();
            $query = (clone $rows)->whereIn('status', ['pending', 'dead'])->whereNot(function (Builder $query): void {
                $query->whereRaw('1 = 0');
                foreach ($this->plugins->graph()->deliveries as $definition) {
                    if ($definition->key === 'core.agent') {
                        // Match claim eligibility; another recipient's version support cannot unblock this invocation.
                        foreach ($this->plugins->graph()->agents as $type => $agent) {
                            if ($agent->durable) {
                                $prefix = str_replace(['!', '_', '%'], ['!!', '!_', '!%'], $type).':%';
                                $query->orWhere(fn (Builder $q) => $q->where('consumer_key', 'core.agent')
                                    ->whereRaw("destination_key LIKE ? ESCAPE '!'", [$prefix])->whereIn('handler_version', $agent->supportedVersions));
                            }
                        }
                    } else {
                        $query->orWhere(fn (Builder $q) => $q->where('consumer_key', $definition->key)->whereIn('handler_version', $definition->supportedVersions));
                    }
                }
            });
            $unsupported = $query->min('created_at');
            $pending = (int) (clone $rows)->where('status', 'pending')->count();
            $dead = (int) (clone $rows)->where('status', 'dead')->count();
            $leased = (int) (clone $rows)->where('status', 'leased')->count();
            $expiredLeases = (int) (clone $rows)->where('status', 'leased')->where('leased_until', '<', DeliveryClock::now($connection))->count();
            $oldestLease = (clone $rows)->where('status', 'leased')->whereNotNull('leased_until')->min('leased_until');
            $stale = $this->staleScope($rows);
        }

        if ($unsupported !== null) {
            $findings[] = new DoctorFinding('DELIVERY_PAYLOAD_VERSION_UNSUPPORTED', Severity::Warning, 'DOC-RELAY',
                'Durable work has no compatible handler in this process.', 'Restore compatible supportedVersions and redrive the same dead row; do not replace the business event.');
        }

        if ($expiredLeases > 0) {
            $findings[] = new DoctorFinding('DOC-RELAY-LEASE', Severity::Warning, 'DOC-RELAY',
                'A leased delivery is past its lease deadline.',
                'Expired leases return to pending on the next chatom:relay run. Do not redrive a leased row.');
        }

        if ($dead > 0) {
            $findings[] = new DoctorFinding('DOC-RELAY-DEAD', Severity::Warning, 'DOC-RELAY',
                'Dead deliveries are waiting for an explicit operator decision.',
                'Inspect with chatom:outbox redrive --id=<delivery-id> (dry-run), then pass --apply only for that same id.');
        }

        if ($stale > 0) {
            $findings[] = new DoctorFinding('DELIVERY_SCOPE_STALE', Severity::Warning, 'DOC-RELAY',
                'A delivery scope does not match the captured tenant or originating space.',
                'Restore the captured tenant and originating space, then redrive the same delivery id. Do not substitute a destination.');
        }

        $age = ! is_string($oldest) ? 0 : max(0, DeliveryClock::read($connection)->getTimestamp() - (new DateTimeImmutable($oldest, new DateTimeZone('UTC')))->getTimestamp());
        resolve(Signals::class)->outboxAge($age, $due);

        return [$findings, ['polling_qualified' => $qualified, 'heartbeat' => $heartbeat,
            'oldest_required_at' => $oldest, 'oldest_required_age_seconds' => $age, 'due' => $due, 'oldest_unsupported_at' => $unsupported,
            'pending' => $pending, 'dead' => $dead, 'leased' => $leased, 'expired_leases' => $expiredLeases,
            'oldest_lease_until' => is_string($oldestLease) ? $oldestLease : null, 'stale_scope' => $stale, 'compiled' => $compiled]];
    }

    /** @param  Builder  $rows */
    private function staleScope(Builder $rows): int
    {
        $fingerprint = RelayTenant::fingerprint($this->tenants->current());
        $stale = 0;

        foreach ((clone $rows)->whereIn('status', ['pending', 'leased', 'dead'])->orderBy('created_at')->limit(500)->get(['scope', 'originating_space']) as $row) {
            $scope = is_string($row->scope) ? json_decode($row->scope, true) : null;
            $compatibility = is_array($scope) ? ($scope['compatibility_fingerprint'] ?? null) : null;

            if (! is_array($scope) || ($scope['tenant_fingerprint'] ?? null) !== $fingerprint
                || ($scope['originating_space'] ?? null) !== $row->originating_space
                || ! is_string($compatibility) || $compatibility === '') {
                $stale++;
            }
        }

        return $stale;
    }

    /** @return array{plugins: list<array{id: string, class: string}>, capabilities: list<array{id: string, default_enabled: bool}>, handlers: list<array{consumer: string, owner: string, handler: string, version: int, supported_versions: list<int>}>} */
    private function compiled(): array
    {
        $graph = $this->plugins->graph();
        $plugins = [];

        foreach ($graph->pluginClasses as $id => $class) {
            $plugins[] = ['id' => (string) $id, 'class' => $class];
        }
        usort($plugins, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
        $capabilities = [];

        foreach ($graph->capabilities as $capability) {
            $capabilities[] = ['id' => $capability->id, 'default_enabled' => $capability->defaultEnabled];
        }
        usort($capabilities, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
        $handlers = [];

        foreach ($graph->deliveries as $key => $definition) {
            $handlers[] = [
                'consumer' => $definition->key,
                'owner' => $graph->deliveryOwners[$key] ?? 'core',
                'handler' => $definition->handler,
                'version' => $definition->version,
                'supported_versions' => array_values($definition->supportedVersions),
            ];
        }
        usort($handlers, static fn (array $left, array $right): int => $left['consumer'] <=> $right['consumer']);

        return ['plugins' => $plugins, 'capabilities' => $capabilities, 'handlers' => $handlers];
    }
}
