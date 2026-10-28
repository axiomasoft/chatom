<?php

declare(strict_types=1);

namespace Chatom\Tests\Unit\Plugins\Identity;

use Carbon\CarbonInterface;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\DurableAgentReply;
use Chatom\Agents\Contracts\TriggerPolicy;
use Chatom\Agents\Data\AgentInvocation;
use Chatom\Audit\Contracts\IdempotentAuditSink;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAppendResult;
use Chatom\Channels\Contracts\GrantableAction;
use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Documents\Contracts\MessageNodePayload;
use Chatom\Documents\Contracts\NodeCodec;
use Chatom\Events\Contracts\IntegrationEventHandler;
use Chatom\Events\EventDelivery;
use Chatom\Messages\Contracts\MessagePurgeMemberV2;
use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Contracts\OutboxConsumer;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Retention\Contracts\RetentionPruner;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Search\Contracts\SearchProjectionSink;
use Chatom\Search\Data\SearchProjectionMutation;
use Chatom\Search\Enums\ProjectionWriteResult;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Contracts\MessageFileSource;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Tests\Unit\Plugins\Support\FixturePlugin;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use LogicException;

final class OwnerPlugin extends FixturePlugin {}
final class OtherPlugin extends FixturePlugin {}

trait ConstructorProbe
{
    public static int $constructed = 0;

    public static bool $forbidden = false;

    public function __construct()
    {
        self::$constructed++;

        if (self::$forbidden) {
            throw new LogicException('Runtime constructor ran during compilation.');
        }
    }
}

enum FixtureProjection: string implements Projection
{
    case Example = 'PRJ-FIXTURE';
}

class Handler implements HealthCheck, MessagePurgeMemberV2, MessageViewContributor, OutboxConsumer, ProjectionRebuilder, RetentionPruner
{
    use ConstructorProbe;

    public function key(): string
    {
        return 'fixture.handler';
    }

    public function code(): string
    {
        return 'fixture.health';
    }

    public function slice(Space $space): array
    {
        return [[], ['status' => 'ok']];
    }

    public function consume(Space $space, OutboxRecord $record): bool
    {
        return false;
    }

    public function hydrate(SpaceId $space, array $messages): array
    {
        return [];
    }

    public function blocksPurge(SpaceId $space, MessageId $message): bool
    {
        return false;
    }

    public function purge(SpaceId $space, MessageSnapshot $message): void {}

    public function retentionDays(): int
    {
        return 7;
    }

    public function prune(SpaceDefinitions $spaces, CarbonInterface $cutoff): string
    {
        return 'pruned';
    }

    public function projection(): Projection
    {
        return FixtureProjection::Example;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return false;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        throw new LogicException('Unused');
    }

    public function applyOne(Space $space, string $id): void {}
}

final class OtherHandler extends Handler {}
final class ReservedHandler extends Handler
{
    public function code(): string
    {
        return 'DOC-STORED';
    }

    public function key(): string
    {
        return 'core.integration';
    }
}

final readonly class Settings {}
class Section implements ConfigSection
{
    use ConstructorProbe;

    public function key(): string
    {
        return 'fixture.config';
    }

    public function settingsClass(): string
    {
        return Settings::class;
    }

    public function compile(ConfigReader $config): object
    {
        return new Settings;
    }
}

class Schema implements SchemaComponent
{
    use ConstructorProbe;

    public function id(): string
    {
        return 'fixture';
    }

    public function tables(): array
    {
        return [];
    }

    public function steps(): array
    {
        return [];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}

class ConsoleCommand extends Command
{
    use ConstructorProbe;

    protected $signature = 'fixture:command';
}

class Provider extends ChatSpaceProvider
{
    use ConstructorProbe;

    public function space(Space $space): Space
    {
        return $space->id('fixture');
    }
}

class Entity extends Model {}
final class OtherEntity extends Model {}

final readonly class WriteCommand {}

final class RuntimeStage implements Stage
{
    use ConstructorProbe;

    public static array $phases = [];

    public function handle(OperationContext $context): void
    {
        self::$phases[] = $context->phase();
    }
}

enum Actions: string implements GrantableAction
{
    case Example = 'fixture_action';
}

final class Codec implements NodeCodec
{
    use ConstructorProbe;

    public function decode(array $data): MessageNodePayload
    {
        throw new LogicException('Unused');
    }

    public function encode(MessageNodePayload $payload): array
    {
        return [];
    }
}

final class Ports implements DeliveryHandler, DriverFactory, DurableAgentHandler, IdempotentAuditSink, MediaProbe, MessageFileSource, SearchProjectionSink, TriggerPolicy
{
    use ConstructorProbe;

    public function make(Container $container, DriverKind $kind, string $name): object
    {
        throw new LogicException('Unused');
    }

    public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
    {
        return $current;
    }

    public function files(Space $space, array $messageIds): array
    {
        return [];
    }

    public function apply(SearchProjectionMutation $mutation): ProjectionWriteResult
    {
        throw new LogicException('Unused');
    }

    public function append(AuditRecord $record, string $contentHash): AuditAppendResult
    {
        throw new LogicException('Unused');
    }

    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void {}

    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return false;
    }

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        throw new LogicException('Unused');
    }
}

final class SubscriptionHandler implements IntegrationEventHandler
{
    use ConstructorProbe;

    public function deliver(EventDelivery $event): DeliveryResult
    {
        throw new LogicException('Unused');
    }
}

function registerOperation(PluginRegistrar $registrar): void
{
    $registrar->operation(OperationDefinition::make('identity.write')->command(WriteCommand::class));
    foreach ([Phase::Authorize, Phase::Reauthorize, Phase::Persist] as $phase) {
        $registrar->stage(StageDefinition::make('fixture.'.$phase->value)->for('identity.write')->in($phase)
            ->effects($phase === Phase::Persist ? Effects::Db : Effects::None)
            ->handledBy(RuntimeStage::class));
    }
}
