<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Configuration\Internal\Services\DefinitionsCodec;
use Chatom\Documents\Internal\Compatibility\FirstPartyOwners;
use Chatom\Events\Contracts\IntegrationEventHandler;
use Chatom\Events\EventDelivery;
use Chatom\Forum\Audit\Internal\ForumFlagAuditConsumer;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\Internal\Console\RerankTopicsCommand;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Internal\Compilation\ContributionCatalogue;
use Chatom\Plugins\Internal\PluginGraphCompiler;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Poll\PollPlugin;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Search\Internal\SearchPlugin;
use Chatom\Support\Data\Page;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Chatom\Webhooks\WebhooksPlugin;

function cataloguePlugins(): array
{
    return [AttachmentsPlugin::class, BroadcastingPlugin::class, ForumPlugin::class, PollPlugin::class, PresencePlugin::class, SearchPlugin::class, VoiceMessagePlugin::class, WebhooksPlugin::class];
}

it('covers every registrar slot with identity cardinality ordering availability type and cache controls', function (): void {
    $slots = [];
    $observed = [];
    foreach (cataloguePlugins() as $class) {
        $plugin = new $class;

        if ($plugin instanceof ChatomExtension) {
            $registrar = new PluginRegistrar($plugin->manifest()->id);
            $plugin->contribute($registrar);
            $declarations = $registrar->declarations();
        } else {
            [, $declarations] = new ReflectionMethod(PluginGraphCompiler::class, 'compileExtensionPlugin')->invoke(new PluginGraphCompiler, $plugin);
        }

        foreach ($declarations as $slot => $values) {
            expect(ContributionCatalogue::SLOTS)->toHaveKey($slot);
            $contract = ContributionCatalogue::SLOTS[$slot];
            expect($contract)->toHaveCount(4);
            foreach ($contract as $field) {
                expect($field)->toBeString()->not->toBeEmpty();
            }
            foreach ($values as $value) {
                if (isset(ContributionCatalogue::DEFINITIONS[$slot])) {
                    expect($value)->toBeInstanceOf(ContributionCatalogue::DEFINITIONS[$slot][0]);
                }
            }
            $slots[$slot] = true;
            $observed[$plugin->manifest()->id][$slot] = ['contract' => $contract, 'types' => array_map(static fn ($value): string => is_object($value) ? $value::class : get_debug_type($value), $values)];
        }
    }
    expect(array_keys(ContributionCatalogue::DEFINITIONS))->toContain('outboxConsumers', 'healthChecks', 'rebuilders', 'messageContributors');
    $source = file_get_contents(dirname(__DIR__, 2).'/packages/core/src/Plugins/PluginRegistrar.php');
    preg_match_all('/\$this->declarations\[\'([^\']+)\'\]/', $source, $matches);
    $declared = array_values(array_unique($matches[1]));
    $catalogued = array_keys(ContributionCatalogue::SLOTS);
    sort($declared);
    sort($catalogued);
    expect($catalogued)->toBe($declared);
    $graph = (new PluginGraphCompiler)->compile(cataloguePlugins());
    expect($graph->identities['outboxConsumers']['chatom.forum.flag-audit'])->toMatchArray(['owner' => ForumPlugin::ID, 'handler' => ForumFlagAuditConsumer::class])
        ->and($graph->identities['healthChecks'])->toHaveKey('chatom.poll.stored-sources')
        ->and($graph->identities['healthChecks'])->not->toHaveKey('DOC-STORED')
        ->and($graph->identities['healthChecks'])->not->toHaveKey('DOC-WORKER');
    ConformanceProofControl::verify('tests/Arch/ContributionCatalogueCoverageTest.php::covers every registrar slot with identity cardinality ordering availability type and cache controls', 'contribution-catalogue/v1', ['declarations' => $observed, 'slots' => $catalogued, 'audit' => $graph->identities['outboxConsumers']['chatom.forum.flag-audit'], 'health_keys' => array_keys($graph->identities['healthChecks']), 'outcome' => $catalogued === $declared ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

it('derives exact first-party owners from package manifests and preserves every declaration through the cache', function (): void {
    $expected = [];
    foreach (glob(dirname(__DIR__, 2).'/packages/*/composer.json') as $file) {
        $manifest = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        array_push($expected, ...$manifest['extra']['chatom']['owns']['plugin-ids']);
    }
    sort($expected);
    $graph = (new PluginGraphCompiler)->compile(cataloguePlugins());
    expect($graph->order)->toBe($expected);
    $known = FirstPartyOwners::ids();
    sort($known);
    $withCore = [...$expected, 'core'];
    sort($withCore);
    expect($known)->toBe($withCore);
    $codec = new DefinitionsCodec;
    $encoded = $codec->encode($graph);
    expect($codec->encode($codec->decode($encoded)))->toBe($encoded);
    foreach ([array_reverse(cataloguePlugins()), [...array_slice(cataloguePlugins(), 3), ...array_slice(cataloguePlugins(), 0, 3)]] as $shuffled) {
        expect($codec->encode((new PluginGraphCompiler)->compile($shuffled)))->toBe($encoded);
    }
    ConformanceProofControl::verify('tests/Arch/ContributionCatalogueCoverageTest.php::derives exact first-party owners from package manifests and preserves every declaration through the cache', 'contribution-catalogue/v1', ['order' => $graph->order, 'owners' => $known, 'identities' => $graph->identities, 'cache_matches' => $codec->encode($codec->decode($encoded)) === $encoded, 'outcome' => $graph->order === $expected ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

it('omits disabled owner contributions from every compiled family', function (): void {
    $graph = (new PluginGraphCompiler)->compile(cataloguePlugins(), [ForumPlugin::ID]);
    expect($graph->order)->not->toContain(ForumPlugin::ID)
        ->and($graph->operations)->toBe([])
        ->and($graph->routes)->not->toContain(dirname(__DIR__, 2).'/packages/forum/src/../routes/api.php')
        ->and($graph->commands)->not->toContain(RerankTopicsCommand::class)
        ->and($graph->eventFamilies)->toBe([])
        ->and($graph->schemaOwners)->not->toContain(ForumPlugin::ID);
    $identityOwners = [];
    foreach ($graph->identities as $family => $claims) {
        expect(array_column($claims, 'owner'))->not->toContain(ForumPlugin::ID);
        $identityOwners[$family] = array_values(array_unique(array_column($claims, 'owner')));
        sort($identityOwners[$family]);
    }
    $root = dirname(__DIR__, 2).'/';
    $leaked = array_values(array_filter([...$graph->order, ...array_column($graph->identities['outboxConsumers'] ?? [], 'owner'), ...$graph->schemaOwners], static fn ($owner): bool => $owner === ForumPlugin::ID));
    ConformanceProofControl::verify('tests/Arch/ContributionCatalogueCoverageTest.php::omits disabled owner contributions from every compiled family', 'contribution-catalogue/v1',
        ['order' => $graph->order, 'operations' => array_map(static fn ($operation): string => $operation->command, $graph->operations),
            'routes' => array_map(static fn ($route): string => str_replace($root, '', (string) $route), $graph->routes), 'commands' => $graph->commands,
            'event_families' => $graph->eventFamilies, 'schema_owners' => $graph->schemaOwners, 'identity_owners' => $identityOwners,
            'outcome' => $leaked === [] ? 'accepted' : 'rejected', 'diagnostic' => implode("\n", $leaked)], $this->dataName() === '' ? null : $this->dataName());
});

it('keeps operation commands bounded query ports and delivery handlers in their typed mechanisms', function (): void {
    $graph = (new PluginGraphCompiler)->compile(cataloguePlugins());
    foreach ($graph->operations as $operation) {
        expect((new ReflectionClass($operation->command))->isReadOnly())->toBeTrue();
    }
    $read = new ReflectionMethod(ViewerMessageReader::class, 'history');
    expect((string) $read->getParameters()[0]->getType())->toBe(ViewerMessageHistory::class)
        ->and((string) $read->getReturnType())->toBe(Page::class)
        ->and((new ReflectionClass(ViewerMessageHistory::class))->isReadOnly())->toBeTrue();
    $delivery = new ReflectionMethod(IntegrationEventHandler::class, 'deliver');
    expect((string) $delivery->getParameters()[0]->getType())->toBe(EventDelivery::class)
        ->and((string) $delivery->getReturnType())->toBe(DeliveryResult::class);
    ConformanceProofControl::verify('tests/Arch/ContributionCatalogueCoverageTest.php::keeps operation commands bounded query ports and delivery handlers in their typed mechanisms', 'contribution-catalogue/v1', ['commands_readonly' => array_map(static fn ($operation): bool => (new ReflectionClass($operation->command))->isReadOnly(), $graph->operations), 'query_parameter' => (string) $read->getParameters()[0]->getType(), 'query_result' => (string) $read->getReturnType(), 'delivery_parameter' => (string) $delivery->getParameters()[0]->getType(), 'delivery_result' => (string) $delivery->getReturnType(), 'outcome' => (string) $delivery->getReturnType() === DeliveryResult::class ? 'accepted' : 'rejected', 'diagnostic' => '']);

});

it('keeps legacy registrar signatures and offers nondeprecated typed identity methods', function (): void {
    $methods = [
        'config' => 'configDefinitions', 'schema' => 'schemaDefinition', 'commands' => 'commandDefinitions',
        'space' => 'spaceDefinition', 'rebuilder' => 'rebuilderDefinition', 'healthCheck' => 'healthCheckDefinition',
        'pruner' => 'prunerDefinition', 'purgeMemberV2' => 'purgeMemberDefinition',
        'outboxConsumer' => 'outboxConsumerDefinition', 'messageContributor' => 'messageContributorDefinition',
    ];
    foreach ($methods as $legacy => $typed) {
        $old = new ReflectionMethod(PluginRegistrar::class, $legacy);
        $new = new ReflectionMethod(PluginRegistrar::class, $typed);
        expect((string) $old->getParameters()[0]->getType())->toBe('string')
            ->and($old->getDocComment())->toContain('@deprecated 1.0', $typed.'()')
            ->and($new->getDocComment())->not->toContain('@deprecated')
            ->and((new ReflectionClass((string) $new->getParameters()[0]->getType()))->isReadOnly())->toBeTrue();
    }
});
