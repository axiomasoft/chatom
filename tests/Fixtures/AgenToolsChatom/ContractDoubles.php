<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\AgenToolsChatom;

use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Contracts\RevisionedOwnerVisibility;
use AgenTools\Chatom\Data\AssistantActor;
use AgenTools\Chatom\Data\ResponseIdentity;
use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Data\SpaceId;
use Composer\Autoload\ClassLoader;
use Illuminate\Http\Request;

// The root workspace does not install this candidate consumer. Its standalone manifest owns the PSR-4 mapping.
foreach (ClassLoader::getRegisteredLoaders() as $loader) {
    $loader->addPsr4('AgenTools\\Chatom\\', dirname(__DIR__, 3).'/integrations/agentools-chatom/src');
}

/** EXTERNAL CONTRACT DOUBLE: no AgenTools persistence/API, Files or host identity service is exercised here. */
final class OwnerContractsDouble implements AssistantDirectory, ResponseAuthority, RevisionedOwnerVisibility
{
    public const string ASSISTANT = '00000000-0000-4000-8000-000000000002';

    public array $grants = [];

    public array $responses = [];

    public bool $enabled = true;

    public array $assistantIds = [self::ASSISTANT];

    public bool $revokeAfterVisibility = false;

    public int $visibilityCalls = 0;

    public array $currentRevisions = [];

    public function revisions(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $result = [];
        foreach ($sources as $source) {
            $result[$source->key()] = ($this->grants[$space->value][(string) $viewer][$source->key()] ?? false)
                ? ($this->currentRevisions[$source->key()] ?? null) : null;
        }

        return $result;
    }

    public function resolveMany(array $ids): array
    {
        $actors = [];
        foreach ($this->enabled ? array_intersect($ids, $this->assistantIds) : [] as $id) {
            $actors[$id] = new AssistantActor($id, 'Assistant');
        }

        return $actors;
    }

    public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
    {
        $this->visibilityCalls++;
        $result = [];
        foreach ($sources as $source) {
            $result[$source->key()] = $this->grants[$space->value][(string) $viewer][$source->key()] ?? false;
        }

        if ($this->revokeAfterVisibility) {
            $this->grants = [];
        }

        return $result;
    }

    public function permits(SpaceId $space, ChannelId $channel, ActorRef $actor, ResponseIdentity $response, MessageDocument $content): bool
    {
        return isset($this->responses[hash('sha256', json_encode([$space->value, $channel->value, (string) $actor, $response->toArray(), $content->toArray()], JSON_THROW_ON_ERROR))]);
    }

    public function attest(SpaceId $space, ChannelId $channel, ActorRef $actor, ResponseIdentity $response, MessageDocument $content): void
    {
        $this->responses[hash('sha256', json_encode([$space->value, $channel->value, (string) $actor, $response->toArray(), $content->toArray()], JSON_THROW_ON_ERROR))] = true;
    }
}

final readonly class HumanActor implements Actor
{
    public function __construct(public string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Human';
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

final class HumanProvider implements ActorProvider
{
    public function type(): string
    {
        return 'user';
    }

    public function kind(): ActorKind
    {
        return ActorKind::Human;
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof HumanActor;
    }

    public function resolveMany(array $ids): array
    {
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = new HumanActor($id);
        }

        return $result;
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-I2-Actor');

        return is_string($id) && $id !== '' ? new HumanActor($id) : null;
    }
}

/** Late-plugin Testbench fixture: execute the real compiled schema step on each storage space, never a fake table. */
function migrateLifecycleForTests(): void
{
    foreach (app(CompiledSchema::class)->spaces as $id => $space) {
        $schema = app('db')->connection($space->connection)->getSchemaBuilder();
        if (! $schema->hasTable($space->table('agentools_sources'))) {
            app(SchemaStepRunner::class)->up($id, 'agentools_chatom', '2026_10_31_000001_create_agentools_lifecycle');
        }
        if (! $schema->hasTable($space->table(\AgenTools\Chatom\Schema\AgentRoutesSchema::ROUTES_TABLE))) {
            app(SchemaStepRunner::class)->up(
                $id,
                \AgenTools\Chatom\Schema\AgentRoutesSchema::COMPONENT_ID,
                \AgenTools\Chatom\Schema\AgentRoutesSchema::STEP_ID,
            );
        }
    }
}
