<?php

declare(strict_types=1);

namespace Chatom\Search;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Outbox\OutboxWriter;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Search\Data\SearchProjectionDefinition;
use Chatom\Search\Internal\SearchProjectionPrivacy;
use Chatom\Search\Internal\SearchProjectionSettings;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** Local intent only: never constructs a destination adapter. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class SearchProjectionWriter
{
    private SearchProjectionSettings $settings;

    private PluginContributions $plugins;

    private SearchProjectionPrivacy $privacy;

    public function __construct(private DeliveryWriter $deliveries, private OutboxWriter $outbox,
        private SpaceDefinitions $spaces, Container $container)
    {
        $this->settings = Values::makeAs($container, SearchProjectionSettings::class, SearchProjectionSettings::class);
        $this->plugins = Values::makeAs($container, PluginContributions::class, PluginContributions::class);
        $this->privacy = Values::makeAs($container, SearchProjectionPrivacy::class, SearchProjectionPrivacy::class);
    }

    public function definition(): ?SearchProjectionDefinition
    {
        if ($this->settings->destination === null) {
            return null;
        }

        return $this->plugins->graph()->searchProjections[$this->settings->destination]
            ?? throw new InvalidArgumentException('SEARCH_PROJECTION_SINK_REQUIRED');
    }

    public function channelPolicy(SpaceId $space, string $channel): ?string
    {
        return $this->privacy->policy($space, $channel);
    }

    public function generation(): int
    {
        return $this->settings->generation;
    }

    /** @param array<string, mixed> $payload Complete immutable, explicitly selected document and source watermark. */
    public function stage(SpaceId $space, string $sourceId, array $payload): void
    {
        $definition = $this->definition() ?? throw new InvalidArgumentException('SEARCH_PROJECTION_SINK_REQUIRED');
        // A body-free internal process fact; never fabricates a public message mutation.
        $this->outbox->stage($this->spaces->get($space), 'search.projection.changed', $sourceId, [
            'document_id' => $payload['document_id'], 'generation' => $payload['generation'],
            'revision' => $payload['revision'], 'kind' => $payload['kind'],
        ]);
        $this->deliveries->stage($space, DeliverySource::event($sourceId), 'core.search', $definition->destinationId, [
            ...$payload, 'version' => 1, 'schema_version' => $definition->schemaVersion,
            'destination_revision' => $definition->schemaVersion.':'.Values::integer($payload['generation'] ?? null),
            'audience_policy' => 'forum-stream-v1',
        ]);
    }
}
