<?php

declare(strict_types=1);

namespace Chatom\Tests\Audit;

use Chatom\Audit\Data\AuditId;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Audit\Internal\ForumFlagAuditConsumer;
use Chatom\Forum\Internal\Models\ForumMember;
use Chatom\Forum\Moderation\Internal\Models\ForumFlag;
use Chatom\Forum\Tests\Support\ForumEventTestCase;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Spaces\Space;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Audit\AuditSinkPlugin;
use Chatom\Tests\Fixtures\Audit\FaultAuditSink;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;
use RuntimeException;

final class ForumFlagAuditIntentTest extends ForumEventTestCase
{
    public function test_typed_consumer_cold_and_cached_graph_stage_exactly_one_audit_intent(): void
    {
        $this->prepare('flag.created');
        $graph = app(PluginContributions::class)->graph();
        $codec = new DefinitionsCodec;
        $cached = $codec->decode($codec->encode($graph));
        foreach ([$graph, $cached] as $candidate) {
            expect($candidate->identities['outboxConsumers']['chatom.forum.flag-audit'])->toMatchArray([
                'owner' => 'chatom.forum', 'handler' => ForumFlagAuditConsumer::class,
            ])->and(array_count_values($candidate->outboxConsumers)[ForumFlagAuditConsumer::class])->toBe(1);
        }
        $this->perform('flag.created');
        $this->replay('flag.created');
        expect($this->auditRows()->count())->toBe(1);
    }

    private function auditRows(): Builder
    {
        return $this->rows('outbox_deliveries')->where('consumer_key', 'core.audit');
    }

    private function replay(string $family, ?array $payload = null): void
    {
        $row = $this->rows()->where('event', 'chatom.forum.'.$family)->orderByDesc('id')->first();
        $space = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));
        app(SpaceTransactions::class)->run($space->spaceId(), fn () => app(ForumFlagAuditConsumer::class)->consume($space,
            new OutboxRecord($row->event_id, $row->event, $payload ?? json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), $row->topic)));
    }

    public function test_fresh_refresh_reopen_resolution_and_noops_have_exact_sanitized_audit_identities(): void
    {
        $this->prepare('flag.created');
        $this->perform('flag.created');
        expect($this->auditRows()->count())->toBe(1);
        $first = $this->auditRows()->sole();
        $payload = json_decode($first->payload, true, flags: JSON_THROW_ON_ERROR);
        $event = $this->facts('flag.created')[0];
        $target = $payload['record']['target'];
        $targetKeys = array_keys($target);
        sort($targetKeys);
        $fresh = ['target_keys' => $targetKeys, 'reopened' => $target['reopened'], 'status' => $target['status'],
            'actor_is_member' => $payload['record']['actor_id'] === (string) $this->member->getChatomId(), 'event_id_matches' => $payload['event_id'] === $event['id'],
            'tenant' => $payload['tenant'], 'originating_space' => $first->originating_space,
            'source_id_is_derived' => $first->source_id === AuditId::derive(null, SpaceId::from('forum'), $event['id'], 'chatom.forum.flag-audit')->value,
            'leaked_private_text' => array_values(array_filter(['secret reason', 'private body', 'moderator_list'], static fn (string $needle): bool => str_contains($first->payload, $needle)))];
        expect(array_keys($target))->toEqualCanonicalizing(['flag_id', 'topic_id', 'message_id', 'status', 'reopened'])
            ->and($target['reopened'])->toBeFalse()->and($target['status'])->toBe('open')
            ->and($payload['record']['actor_id'])->toBe((string) $this->member->getChatomId())
            ->and($payload['event_id'])->toBe($event['id'])->and($payload['tenant'])->toBeNull()
            ->and($first->originating_space)->toBe('forum')
            ->and($first->source_id)->toBe(AuditId::derive(null, SpaceId::from('forum'), $event['id'], 'chatom.forum.flag-audit')->value)
            ->and($first->payload)->not->toContain('secret reason', 'private body', 'moderator_list');
        $this->perform('flag.created');
        $this->replay('flag.created');
        $counts = ['after_fresh_and_replay' => $this->auditRows()->count()];
        expect($this->auditRows()->count())->toBe(1);
        $this->perform('flag.resolved');
        $counts['after_resolved'] = $this->auditRows()->count();
        expect($this->auditRows()->count())->toBe(2);
        $resolved = json_decode($this->auditRows()->orderByDesc('id')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $resolution = ['actor_is_owner' => $resolved['record']['actor_id'] === (string) $this->owner->getChatomId(), 'status' => $resolved['record']['target']['status']];
        expect($resolved['record']['actor_id'])->toBe((string) $this->owner->getChatomId())
            ->and($resolved['record']['target']['status'])->toBe('resolved');
        $this->perform('flag.created');
        $counts['after_reopen'] = $this->auditRows()->count();
        expect($this->auditRows()->count())->toBe(3);
        $reopened = json_decode($this->auditRows()->orderByDesc('id')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $reopen = ['reopened' => $reopened['record']['target']['reopened']];
        expect($reopened['record']['target']['reopened'])->toBeTrue();
        $this->perform('flag.created');
        $counts['after_noop_perform'] = $this->auditRows()->count();
        $counts['created_facts'] = count($this->facts('flag.created'));
        expect($this->auditRows()->count())->toBe(3)->and($this->facts('flag.created'))->toHaveCount(2);
        $row = $this->rows()->where('event_id', $event['id'])->sole();
        app(OutboxWriter::class)->stage(app(SpaceDefinitions::class)->get(SpaceId::from('forum')), $row->event,
            $row->event_id, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), $row->topic);
        $counts['after_restage'] = $this->auditRows()->count();
        expect($this->auditRows()->count())->toBe(3);
        ConformanceProofControl::verify('tests/Integration/Outbox/ForumFlagAuditIntentTest.php::test_fresh_refresh_reopen_resolution_and_noops_have_exact_sanitized_audit_identities', 'outbox-forum-flag-audit/v1', ['fresh' => $fresh, 'resolution' => $resolution, 'reopen' => $reopen, 'counts' => $counts,
            'outcome' => $counts['after_restage'] === 3 ? 'accepted' : 'rejected', 'diagnostic' => ''], $this->dataName() === '' ? null : $this->dataName());
    }

    public function test_flag_mutation_event_and_audit_roll_back_together(): void
    {
        $this->prepare('flag.created');
        expect(fn () => app(SpaceTransactions::class)->run(SpaceId::from('forum'), function (): void {
            $this->perform('flag.created');
            expect($this->auditRows()->count())->toBe(1);

            throw new RuntimeException('rollback flag');
        }))->toThrow(RuntimeException::class, 'rollback flag');
        expect(ForumFlag::query()->count())->toBe(0)->and($this->facts('flag.created'))->toBe([])
            ->and($this->auditRows()->count())->toBe(0)->and($this->rows()->getConnection()->table('chatom_audit_records')->count())->toBe(0);
    }

    public function test_disabled_audit_has_no_obligation_and_missing_actor_or_changed_content_fails_staging(): void
    {
        $this->prepare('flag.created');
        ChatomConfig::set('chatom.audit.enabled', false);
        $this->perform('flag.created');
        expect($this->auditRows()->count())->toBe(0);
        ChatomConfig::set('chatom.audit.enabled', true);
        $this->replay('flag.created');
        $payload = json_decode($this->rows()->where('event', 'chatom.forum.flag.created')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $bad = $payload;
        unset($bad['__integration']['actor']);
        expect(fn () => $this->replay('flag.created', $bad))->toThrow(InvalidArgumentException::class, 'FORUM_FLAG_AUDIT_ACTOR_REQUIRED');
        $bad = $payload;
        $bad['envelope']['data']['message_id'] = 'changed';
        expect(fn () => $this->replay('flag.created', $bad))->toThrow(DeliveryIntentConflict::class);
        expect($this->auditRows()->count())->toBe(1);
    }

    public function test_runtime_rejects_duplicate_consumer_keys_with_existing_class_only_registration(): void
    {
        $this->prepare('flag.created');
        $previous = Plugins::registered(app());
        app()->instance('chatom.plugins', [...$previous, DuplicateFlagPlugin::class]);
        ChatomConfig::set('chatom.audit.enabled', true);

        try {
            expect(fn () => app(PluginContributions::class)->outboxConsumers())
                ->toThrow(InvalidPluginGraphException::class, 'PLUGIN_DUPLICATE_CONTRIBUTION');
        } finally {
            app()->instance('chatom.plugins', $previous);
        }
    }

    public function test_captured_tenant_named_actor_and_originating_space_are_preserved_without_a_moderator_snapshot(): void
    {
        app()->instance(TenantContext::class, new class implements TenantContext
        {
            public function current(): ?TenantKey
            {
                return TenantKey::from('tenant-a');
            }
        });
        $this->prepare('flag.created');
        $this->perform('flag.created');
        $row = $this->auditRows()->sole();
        $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
        $event = $this->facts('flag.created')[0];
        expect($payload['tenant'])->toBe('tenant-a')->and($row->originating_space)->toBe('forum')
            ->and($payload['record']['actor_id'])->toBe((string) $this->member->getChatomId())
            ->and($row->source_id)->toBe(AuditId::derive(TenantKey::from('tenant-a'), SpaceId::from('forum'), $event['id'], 'chatom.forum.flag-audit')->value)
            ->and($row->source_id)->not->toBe(AuditId::derive(TenantKey::from('tenant-b'), SpaceId::from('forum'), $event['id'], 'chatom.forum.flag-audit')->value);
        $bad = json_decode($this->rows()->where('event', 'chatom.forum.flag.created')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $bad['__integration']['tenant'] = 'tenant-b';
        expect(fn () => $this->replay('flag.created', $bad))->toThrow(InvalidArgumentException::class, 'FORUM_FLAG_AUDIT_SCOPE_INVALID');
    }

    public function test_revoking_the_initiating_moderator_does_not_erase_required_historical_audit(): void
    {
        app()->instance('chatom.plugins', [...Plugins::registered(app()), AuditSinkPlugin::class]);
        ChatomConfig::set('chatom.audit.destination', 'test.audit');
        $sink = new FaultAuditSink;
        app()->instance(FaultAuditSink::class, $sink);
        $this->prepare('flag.resolved');
        $this->perform('flag.resolved');
        ForumMember::query()->where('actor_id', $this->owner->getChatomId())->update(['channel_role' => 'member', 'left_at' => now()]);
        app(DeliveryRelay::class)->processSpace(SpaceId::from('forum'), 10);
        expect($sink->database->table('audit')->count())->toBe(2)
            ->and($this->auditRows()->where('status', 'succeeded')->count())->toBe(2);
    }
}

final class DuplicateFlagConsumer implements OutboxConsumer
{
    public function key(): string
    {
        return 'chatom.forum.flag-audit';
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        return false;
    }
}

final class DuplicateFlagPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('test.duplicate');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->outboxConsumerDefinition(new OutboxConsumerDefinition('chatom.forum.flag-audit', DuplicateFlagConsumer::class));
    }
}
