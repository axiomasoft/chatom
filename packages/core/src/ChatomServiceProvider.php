<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Internal\Http\Middleware\ResolveChatomUser;
use Chatom\Actors\Internal\Providers\EloquentUserProvider;
use Chatom\Actors\Internal\Services\ActorRegistry;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Audit\AuditIntents;
use Chatom\Audit\Audits;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Internal\AuditSection;
use Chatom\Audit\Internal\DatabaseAuditRecorder;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\ChannelPolicies;
use Chatom\Authorization\Contracts\MessageAccess;
use Chatom\Authorization\Internal\Policies\MessagePolicy;
use Chatom\Authorization\Internal\SenderAuthorization;
use Chatom\Authorization\Internal\Services\LockedMessageAccess;
use Chatom\Authorization\Internal\Services\MemberAuthorizer;
use Chatom\Authorization\Internal\Services\ReadChannelAccess;
use Chatom\Authorization\Internal\Services\ResolvingChannelPolicies;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Broadcasting\Internal\Sections\BroadcastingSection;
use Chatom\Capabilities\Contracts\Capabilities;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Capabilities\Internal\Services\RegistryCapabilities;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Contracts\ChannelSnapshotReader;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Internal\Persistence\EloquentChannelRepository;
use Chatom\Channels\Internal\Reads\SqlChannelListing;
use Chatom\Channels\Internal\Reads\SqlChannelSnapshots;
use Chatom\Channels\Internal\Services\ChannelsApi;
use Chatom\Channels\Internal\Services\RepositoryChannelLookup;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Configuration\Data\RouteSettings;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Console\ClearDefinitionsCommand;
use Chatom\Configuration\Internal\Console\OptimizeDefinitionsCommand;
use Chatom\Configuration\Internal\Sections\ActorsSection;
use Chatom\Configuration\Internal\Sections\ChannelTypesSection;
use Chatom\Configuration\Internal\Sections\ContentFiltersSection;
use Chatom\Configuration\Internal\Sections\DriversSection;
use Chatom\Configuration\Internal\Sections\ExtraDataSection;
use Chatom\Configuration\Internal\Sections\HttpSection;
use Chatom\Configuration\Internal\Sections\IdsSection;
use Chatom\Configuration\Internal\Sections\MessagesSection;
use Chatom\Configuration\Internal\Sections\MigrationsSection;
use Chatom\Configuration\Internal\Sections\OperationsSection;
use Chatom\Configuration\Internal\Sections\PaginationSection;
use Chatom\Configuration\Internal\Sections\PluginsSection;
use Chatom\Configuration\Internal\Sections\PresenceSection;
use Chatom\Configuration\Internal\Sections\PushSection;
use Chatom\Configuration\Internal\Sections\RouteSection;
use Chatom\Configuration\Internal\Sections\SpacesSection;
use Chatom\Configuration\Internal\Sections\StorageSection;
use Chatom\Configuration\Internal\Sections\TenancySection;
use Chatom\Configuration\Internal\Sections\UnsafeSection;
use Chatom\Configuration\Internal\Sections\WireSection;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Configuration\Internal\Settings\ActorSettings;
use Chatom\Configuration\Internal\Settings\HttpSettings;
use Chatom\Configuration\Internal\Settings\MigrationSettings;
use Chatom\Configuration\Internal\Settings\OperationRecorders;
use Chatom\Configuration\Internal\Settings\TenancySettings;
use Chatom\Diagnostics\Internal\Console\ChatomAboutCommand;
use Chatom\Diagnostics\Internal\Console\DoctorCommand;
use Chatom\Diagnostics\Internal\Services\AboutReport;
use Chatom\Documents\Contracts\Documents;
use Chatom\Documents\Internal\Console\UpgradeNodesCommand;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Documents\Internal\Services\DocumentsApi;
use Chatom\Documents\Testing\NodeRegistryView;
use Chatom\Errors\Enums\ErrorCode;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Contracts\IntegrationEvents;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\Internal\ContainerEventEnvelopeFactory;
use Chatom\Events\Internal\IntegrationEventRecorder;
use Chatom\Http\Enums\EndpointGroup;
use Chatom\Http\Internal\Contract\ErrorStatus;
use Chatom\Http\Internal\Contract\Problem;
use Chatom\Internal\Console\InstallCommand;
use Chatom\Internal\Console\PruneCommand;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Internal\Services\MembersApi;
use Chatom\Mentions\Contracts\Mentions;
use Chatom\Mentions\Internal\Contracts\MentionRepository;
use Chatom\Mentions\Internal\Persistence\EloquentMentionRepository;
use Chatom\Mentions\Internal\Services\MentionsApi;
use Chatom\Messages\Contracts\MessageListingScope;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\MessageStreamAggregates;
use Chatom\Messages\Contracts\MessageTransitions;
use Chatom\Messages\Contracts\MessageTransitionsV2;
use Chatom\Messages\Contracts\MessageViewerProjection;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Exceptions\RateLimitExceededException;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Internal\Contracts\RecoveryReader;
use Chatom\Messages\Internal\Persistence\EloquentMessageRepository;
use Chatom\Messages\Internal\Persistence\EloquentRecoveryReader;
use Chatom\Messages\Internal\Reads\SnapshotViewerProjection;
use Chatom\Messages\Internal\Reads\SqlMessageListing;
use Chatom\Messages\Internal\Reads\SqlMessageSnapshots;
use Chatom\Messages\Internal\Reads\SqlStreamAggregates;
use Chatom\Messages\Internal\Reads\SqlViewerMessages;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Internal\Reads\TransactionEventsServiceProvider;
use Chatom\Messages\Internal\Reads\TransactionReadLocks;
use Chatom\Messages\Internal\Services\MessagesApi;
use Chatom\Messages\Internal\Services\OperationMessageTransitions;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Messages\Internal\Services\RepositoryMessageLookup;
use Chatom\Messages\Internal\Services\RepositoryMessageTransitions;
use Chatom\Messages\Internal\Views\FilelessMessages;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Console\PipelinesCommand;
use Chatom\Operations\Internal\Contracts\IdempotencyReceiptStore;
use Chatom\Operations\Internal\Contracts\OperationTransactions;
use Chatom\Operations\Internal\OperationHandles;
use Chatom\Operations\Internal\Persistence\ConnectionIdempotencyReceiptStore;
use Chatom\Operations\Internal\Pipeline\ContainerStageResolver;
use Chatom\Operations\Internal\Pipeline\Contracts\ReceiptGate;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\SignalsOperationObserver;
use Chatom\Operations\Internal\Pipeline\StoreReceiptGate;
use Chatom\Operations\Internal\ReceiptChannelReads;
use Chatom\Operations\Internal\Services\PipelineOperations;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Outbox\Contracts\OutboundEventSink;
use Chatom\Outbox\Internal\Console\RelayCommand;
use Chatom\Outbox\OutboxWriter;
use Chatom\Pins\Contracts\Pins;
use Chatom\Pins\Internal\Contracts\PinRepository;
use Chatom\Pins\Internal\Persistence\EloquentPinRepository;
use Chatom\Pins\Internal\Services\PinsApi;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Plugins;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Reactions\Contracts\Reactions;
use Chatom\Reactions\Internal\Contracts\ReactionRepository;
use Chatom\Reactions\Internal\Persistence\EloquentReactionRepository;
use Chatom\Reactions\Internal\Services\ReactionsApi;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Internal\Services\ReadStateApi;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Realtime\Contracts\PresenceStore;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Internal\DefaultChannelNamer;
use Chatom\Realtime\Internal\Services\RealtimeApi;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Internal\Console\RepairCommand;
use Chatom\Repair\Internal\Console\RestoreRehearseCommand;
use Chatom\Repair\Internal\Services\ActivityRebuilder;
use Chatom\Repair\Internal\Services\MemberCountRebuilder;
use Chatom\Repair\Internal\Services\ProjectionRepairRegistry;
use Chatom\Repair\Internal\Services\PublicReadRebuilder;
use Chatom\Repair\Internal\Services\ReactionRebuilder;
use Chatom\Repair\Internal\Services\ThreadRootRebuilder;
use Chatom\Repair\Internal\Services\VerifyOnlyRebuilder;
use Chatom\Schema\Contracts\SchemaSpaceResolver;
use Chatom\Schema\Internal\Console\MigrationJournal;
use Chatom\Schema\Internal\Console\SchemaDoctorCommand;
use Chatom\Schema\Internal\Console\SchemaRepairCommand;
use Chatom\Schema\Internal\Console\SchemaStatusCommand;
use Chatom\Schema\Internal\Console\SchemaSyncCommand;
use Chatom\Schema\Internal\Console\SchemaUninstallCommand;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Data\SchemaPaths;
use Chatom\Schema\Internal\Services\CompiledSchemaSpaceResolver;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Search\Internal\SearchPlugin;
use Chatom\Search\Internal\SearchProjectionSection;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\Spaces;
use Chatom\Spaces\Contracts\SpaceSelector;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Internal\Console\MakeSpaceCommand;
use Chatom\Spaces\Internal\Services\ConnectionSpaceTransactions;
use Chatom\Spaces\Internal\Services\RegistrySpaceDefinitions;
use Chatom\Spaces\Internal\Services\SpacesApi;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Testing\SpaceRegistryView;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Internal\MediaProbes;
use Chatom\Support\Contracts\ScopedCursorCodec;
use Chatom\Support\Internal\HmacScopedCursorCodec;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\ProjectionCode;
use Chatom\Telemetry\Signals;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use WeakMap;

/**
 * Minimal bootstrap provider (scaffold baseline).
 *
 * NOTE: this is the thin substrate. The full provider (model/driver/registry
 * bindings, ChatManager scoped binding, space + channel-type registries, routes,
 * commands, gate/policies) is implemented in the dedicated provider phase.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ChatomServiceProvider extends ServiceProvider
{
    public const array CONFIG_SECTIONS = [
        UnsafeSection::class,
        RouteSection::class,
        ActorsSection::class,
        StorageSection::class,
        IdsSection::class,
        DriversSection::class,
        PushSection::class,
        SearchProjectionSection::class,
        AuditSection::class,
        PresenceSection::class,
        BroadcastingSection::class,
        WireSection::class,
        PaginationSection::class,
        ExtraDataSection::class,
        MigrationsSection::class,
        SpacesSection::class,
        MessagesSection::class,
        ContentFiltersSection::class,
        ChannelTypesSection::class,
        OperationsSection::class,
        PluginsSection::class,
        TenancySection::class,
        HttpSection::class,
    ];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom.php', 'chatom');
        SectionRegistrar::register($this->app, ...self::CONFIG_SECTIONS);
        // Core adapters: class-strings only, no I/O. The host picks a driver by name (`chatom.drivers.*`).
        Plugins::add($this->app, BroadcastingPlugin::class, PresencePlugin::class, SearchPlugin::class);
        $this->app->bind(DefinitionsLoader::class);

        $this->app->bind(static function (Application $app): ActorDirectory {
            $classes = $app->make(ActorSettings::class)->providers;

            if ($classes === []) {
                $classes = [EloquentUserProvider::class];
            }

            $providers = array_map(
                static function (mixed $class) use ($app): ActorProvider {
                    $provider = $app->make($class);

                    if (! $provider instanceof ActorProvider) {
                        throw InvalidConfigurationException::forMessage(
                            "Actor provider [{$class}] must implement ActorProvider.",
                        );
                    }

                    return $provider;
                },
                $classes,
            );

            return new ActorRegistry($providers);
        });

        $this->app->singleton(
            RuntimeDefinitions::class,
            static fn (Application $app): RuntimeDefinitions => $app->make(DefinitionsLoader::class)->load(),
        );

        $this->app->bind(GraphView::class, static fn (Application $app): GraphView => $app->make(RuntimeDefinitions::class)->plugins);
        $this->app->bind(NodeRegistryView::class, static fn (Application $app): NodeRegistryView => $app->make(NodeRegistry::class));
        $this->app->bind(SpaceRegistryView::class, static fn (Application $app): SpaceRegistryView => $app->make(SpaceRegistry::class));

        $this->app->bind(
            CompiledSchema::class,
            static fn (Application $app): CompiledSchema => $app->make(RuntimeDefinitions::class)->compiledSchema,
        );
        $this->app->bind(
            SchemaStepRunner::class,
            static fn (Application $app): SchemaStepRunner => new SchemaStepRunner($app->make(CompiledSchema::class), $app->make('db')),
        );
        $this->app->bind(
            SchemaPaths::class,
            static fn (Application $app): SchemaPaths => new SchemaPaths(
                $app->make(MigrationSettings::class)->path ?? $app->databasePath('migrations/chatom'),
            ),
        );
        $this->app->bind(
            MigrationJournal::class,
            static fn (Application $app): MigrationJournal => new MigrationJournal(
                $app->make('migrator'),
                $app->make('migration.repository'),
                $app->databasePath('migrations'),
            ),
        );

        $this->app->singleton(
            SpaceRegistry::class,
            static fn (Application $app): SpaceRegistry => $app->make(RuntimeDefinitions::class)->spaces,
        );
        $this->app->bind(SchemaSpaceResolver::class, CompiledSchemaSpaceResolver::class);
        $this->app->bind(
            SpaceDefinitions::class,
            static fn (Application $app): SpaceDefinitions => new RegistrySpaceDefinitions($app),
        );
        $this->app->bind(
            SpaceTransactions::class,
            static fn (Application $app): SpaceTransactions => new ConnectionSpaceTransactions(
                $app->make(SpaceDefinitions::class),
                $app->make(DatabaseManager::class),
            ),
        );
        $this->app->alias(SpaceTransactions::class, OperationTransactions::class);
        // One per request or job: its current() scope spans a Reauthorize phase or a replay, whoever reads a seat.
        $this->app->scoped(SenderAuthorization::class);
        $this->app->bind(ReceiptGate::class, static fn (Application $app): StoreReceiptGate => new StoreReceiptGate(
            store: $app->make(IdempotencyReceiptStore::class),
            spaces: $app->make(SpaceDefinitions::class),
            currentReads: self::currentReads($app),
        ));

        $this->app->bind(OperationRunner::class, static fn (Application $app): OperationRunner => new OperationRunner(
            pipelines: $app->make(RuntimeDefinitions::class)->pipelines,
            resolver: new ContainerStageResolver($app),
            transactions: $app->make(OperationTransactions::class),
            receipts: $app->make(ReceiptGate::class),
            observer: $app->make(SignalsOperationObserver::class),
            reasons: $app->make(RejectionReasons::class),
            currentReads: self::currentReads($app),
            handles: $app->make(OperationHandles::class),
            tenants: $app->make(TenantContext::class),
            complete: static function (OperationContext $context) use ($app): void {
                if ($context->has(PersistedMessage::class)) {
                    $message = $app->make(MessageRepository::class)->findWithTrashed(
                        $context->get(PersistedMessage::class)->message->id->value, $context->space()->value,
                    );

                    if ($message === null) {
                        throw new LogicException('Persisted message is unavailable at completion.');
                    }
                    $context->put(new CompletedMessage($app->make(MessageViewMapper::class)->map($message, $app->make(SpaceDefinitions::class)->get($context->space()))));
                }
            },
        ));

        $this->app->bind(
            RejectionReasons::class,
            static fn (Application $app): RejectionReasons => new RejectionReasons($app->make(RuntimeDefinitions::class)->plugins->order),
        );

        // Driver factories and resolved instances belong to the current request or job.
        $this->app->scoped(
            ChatManager::class,
            static fn (Application $app): ChatManager => new ChatManager(drivers: $app->make(DriverSettings::class), container: $app),
        );

        $this->app->singleton(
            CapabilityRegistry::class,
            static fn (Application $app): CapabilityRegistry => $app->make(RuntimeDefinitions::class)->capabilities,
        );
        $this->app->singleton(
            Capabilities::class,
            static fn (Application $app): Capabilities => new RegistryCapabilities($app->make(CapabilityRegistry::class)),
        );
        $this->app->bind(Authorizer::class, MemberAuthorizer::class);
        $this->app->bind(ChannelPolicies::class, ResolvingChannelPolicies::class);
        $this->app->bind(ChannelLookup::class, RepositoryChannelLookup::class);
        $this->app->bind(MessageLookup::class, RepositoryMessageLookup::class);
        $this->app->bind(MessageSnapshotReader::class, SqlMessageSnapshots::class);
        $this->app->bind(ChannelSnapshotReader::class, SqlChannelSnapshots::class);
        $this->app->bind(ScopedCursorCodec::class, HmacScopedCursorCodec::class);
        $this->app->bind(ChannelListingScope::class, SqlChannelListing::class);
        $this->app->bind(ChannelAccess::class, ReadChannelAccess::class);
        $this->app->bind(MessageAccess::class, LockedMessageAccess::class);
        $this->app->bind(MessageListingScope::class, SqlMessageListing::class);
        $this->app->bind(ViewerMessageReader::class, SqlViewerMessages::class);
        $this->app->bind(MessageViewerProjection::class, SnapshotViewerProjection::class);
        $this->app->bind(MessageReadLocks::class, TransactionReadLocks::class);
        $this->app->bind(MessageStreamAggregates::class, SqlStreamAggregates::class);
        $this->app->register(TransactionEventsServiceProvider::class);
        $this->app->singleton(TransactionEpochs::class);
        $this->app->scoped(ReceiptChannelReads::class);
        $this->app->scoped(OperationHandles::class);
        $this->app->bind(MessageTransitionsV2::class, OperationMessageTransitions::class);
        $this->app->bind(MessageTransitions::class, RepositoryMessageTransitions::class);

        // Stateless resolver obtains immutable settings from the current definitions.
        $this->app->singleton(EventFamilyRegistry::class, static fn (Application $app): EventFamilyRegistry => new EventFamilyRegistry([
            ...EventFamilyRegistry::withDefaults()->all(),
            ...$app->make(RuntimeDefinitions::class)->plugins->eventFamilies,
        ]));
        $this->app->singleton(EventEnvelopeFactory::class, ContainerEventEnvelopeFactory::class);
        $this->app->scoped(IntegrationEvents::class, IntegrationEventRecorder::class);
        $this->app->bind(PluginContributions::class, static fn (Application $app): PluginContributions => new PluginContributions($app));
        $this->app->bind(MediaProbes::class, static fn (Application $app): MediaProbes => $app->make(PluginContributions::class)->mediaProbes());
        $this->app->singleton(FilelessMessages::class);
        $this->app->bind(MediaProbe::class, static fn (Application $app): MediaProbe => $app->make(MediaProbes::class));
        // One registry per definitions snapshot, like every settings object: resetting the snapshot resets it.
        $this->app->bind(static function (Application $app): NodeRegistry {
            /** @var WeakMap<RuntimeDefinitions, NodeRegistry> $registries */
            static $registries = new WeakMap;
            $definitions = $app->make(RuntimeDefinitions::class);

            return $registries[$definitions] ??= NodeRegistry::fromGraph($definitions->plugins);
        });
        $this->app->bind(Operations::class, PipelineOperations::class);

        // Read/store repositories (the swap seam for a non-Eloquent store at
        // extreme scale): the default space-aware Eloquent implementations.
        $this->app->bind(MessageRepository::class, EloquentMessageRepository::class);
        $this->app->bind(ChannelRepository::class, EloquentChannelRepository::class);
        $this->app->bind(ReactionRepository::class, EloquentReactionRepository::class);
        $this->app->bind(PinRepository::class, EloquentPinRepository::class);
        $this->app->bind(MentionRepository::class, EloquentMentionRepository::class);
        $this->app->bind(OutboundEventSink::class, OutboxWriter::class);
        $this->app->bind(IdempotencyReceiptStore::class, ConnectionIdempotencyReceiptStore::class);
        $this->app->bind(RecoveryReader::class, EloquentRecoveryReader::class);

        $this->app->bind(Spaces::class, SpacesApi::class);
        $this->app->bind(Channels::class, ChannelsApi::class);
        $this->app->bind(Members::class, MembersApi::class);
        $this->app->bind(Messages::class, MessagesApi::class);
        $this->app->bind(Reactions::class, ReactionsApi::class);
        $this->app->bind(Pins::class, PinsApi::class);
        $this->app->bind(Mentions::class, MentionsApi::class);
        $this->app->bind(ReadState::class, ReadStateApi::class);
        $this->app->bind(Documents::class, DocumentsApi::class);
        $this->app->bind(Realtime::class, RealtimeApi::class);

        $this->app->singleton(
            static function (Application $app): SignalRecorder {
                $class = $app->make(OperationRecorders::class)->signalRecorder;

                return Values::makeAs($app, $class, SignalRecorder::class);
            },
        );
        $this->app->singleton(
            static function (Application $app): AuditRecorder {
                $class = $app->make(OperationRecorders::class)->auditRecorder;

                return Values::makeAs($app, $class, AuditRecorder::class);
            },
        );
        $this->app->when(DatabaseAuditRecorder::class)
            ->needs(ConnectionInterface::class)
            ->give(static fn (Application $app) => $app->make('db')->connection(($app->make(CompiledSchema::class)->space('default') ?? throw new LogicException('Missing default schema space.'))->connection));
        $this->app->when(DatabaseAuditRecorder::class)->needs('$table')
            ->give(static fn (Application $app): string => ($app->make(CompiledSchema::class)->space('default') ?? throw new LogicException('Missing default schema space.'))->table('audit_records'));
        $this->app->singleton(Signals::class);
        $this->app->singleton(Audits::class);
        $this->app->singleton(AuditIntents::class);

        // Server-authoritative metadata enrichment for uploads (never trust the
        // client for facts like a voice message's duration). The default is an
        // identity pass-through so core behaviour is byte-identical; a companion
        // package (axiomasoft/chatom-voice-message) binds a real probe over this default.

        // PresenceStore / PushDriver are resolved through the ChatManager driver
        // registry; bind the contracts to the configured driver so pipes and
        // services can depend on the contract directly.
        $this->app->bind(
            PresenceStore::class,
            static fn (Application $app): PresenceStore => $app->make(ChatManager::class)->presenceStore(),
        );

        $this->app->bind(
            PushDriver::class,
            static fn (Application $app): PushDriver => $app->make(ChatManager::class)->pushDriver(),
        );

        // Realtime channel names: broadcast drivers publish on them, hosts authorize them; a host may rebind the namer.
        $this->app->bind(ChannelNamer::class, DefaultChannelNamer::class);

        // Tenancy-neutral seams: the host's tenancy library and the HTTP space choice, both config-cache safe class-strings.
        // Not shared: current() is asked on every use, never kept between requests or jobs.
        $this->app->bind(
            TenantContext::class,
            static fn (Application $app): TenantContext => Values::makeAs($app, $app->make(TenancySettings::class)->context, TenantContext::class),
        );
        $this->app->bind(
            SpaceSelector::class,
            static fn (Application $app): SpaceSelector => Values::makeAs($app, $app->make(HttpSettings::class)->spaceSelector, SpaceSelector::class),
        );

        // The public facade owns services that capture scoped drivers, so it must
        // be rebuilt alongside them for each request or daemon job.
        $this->app->scoped(Chatom::class);
        $this->app->alias(Chatom::class, 'chatom');

        $this->registerRepair();
    }

    public function boot(): void
    {
        $this->app->make(RuntimeDefinitions::class);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $spaceMigrations = $this->app->make(SchemaPaths::class)->spaceMigrations;

        if (is_dir($spaceMigrations)) {
            $this->loadMigrationsFrom($spaceMigrations);
        }

        // After every provider has added its paths: a disabled plugin contributes no migration directory.
        $this->app->booted(fn () => $this->callAfterResolving('migrator', $this->withoutDisabledMigrations(...)));

        $this->registerHttpStack();
        $this->registerPolicies();
        $this->registerExceptionRendering();

        if ($this->app->runningInConsole()) {
            $this->commands([OptimizeDefinitionsCommand::class, ClearDefinitionsCommand::class, PipelinesCommand::class]);
            $this->optimizes(optimize: 'chatom:optimize', clear: 'chatom:clear', key: 'chatom');
            $this->publishes([
                __DIR__.'/../config/chatom.php' => $this->app->configPath('chatom.php'),
            ], 'chatom-config');

            $this->commands($this->app->make(RuntimeDefinitions::class)->plugins->commands);
            AboutCommand::add('Chatom', fn (): array => $this->app->make(AboutReport::class)->summary());
            $this->commands([
                InstallCommand::class,
                SchemaSyncCommand::class,
                SchemaStatusCommand::class,
                SchemaDoctorCommand::class,
                SchemaRepairCommand::class,
                SchemaUninstallCommand::class,
                UpgradeNodesCommand::class,
                MakeSpaceCommand::class,
                PruneCommand::class,
                DoctorCommand::class,
                ChatomAboutCommand::class,
                RepairCommand::class,
                RestoreRehearseCommand::class,
                RelayCommand::class,
            ]);
        }
    }

    /**
     * Core PRJ-* rebuilders (tagged); plugin rebuilders come from the plugin graph (PluginRegistrar::rebuilder()).
     */
    private function registerRepair(): void
    {
        $this->app->tag([
            MemberCountRebuilder::class,
            ActivityRebuilder::class,
            ReactionRebuilder::class,
            PublicReadRebuilder::class,
            ThreadRootRebuilder::class,
        ], 'chatom.repair.rebuilders');

        foreach ([
            ProjectionCode::Position,
            ProjectionCode::Revision,
            ProjectionCode::Receipt,
            ProjectionCode::Attempt,
        ] as $code) {
            $bound = $code;
            $abstract = 'chatom.repair.verify.'.$bound->value;
            $this->app->singleton($abstract, static fn (): VerifyOnlyRebuilder => new VerifyOnlyRebuilder($bound));
            $this->app->tag([$abstract], 'chatom.repair.rebuilders');
        }

        $this->app->singleton(
            ProjectionRepairRegistry::class,
            static fn (Application $app): ProjectionRepairRegistry => new ProjectionRepairRegistry([
                ...self::projectionRebuilders($app->tagged('chatom.repair.rebuilders')),
                ...$app->make(PluginContributions::class)->rebuilders(),
            ]),
        );
    }

    /** @param iterable<mixed> $rebuilders
     * @return list<ProjectionRebuilder>
     */
    private static function projectionRebuilders(iterable $rebuilders): array
    {
        $result = [];
        foreach ($rebuilders as $rebuilder) {
            if (! $rebuilder instanceof ProjectionRebuilder) {
                throw new LogicException('Invalid tagged projection rebuilder.');
            }
            $result[] = $rebuilder;
        }

        return $result;
    }

    /**
     * Wire the HTTP access layer: alias the chatom.user middleware that
     * resolves the acting Actor, and load the REST routes.
     */
    /**
     * A plugin that is registered but disabled has no compiled component, so its generated steps would fail on a
     * database that has not run them yet. Its migration directory (`database/migrations` next to the declared resource
     * root) is taken off the migrator, so `migrate` skips the steps and enabling the plugin later applies them.
     */
    private function withoutDisabledMigrations(Migrator $migrator): void
    {
        $disabled = $this->app->make(RuntimeDefinitions::class)->plugins->disabled;
        $directories = [];

        foreach (Plugins::registered($this->app) as $class) {
            $manifest = (new $class)->manifest();

            if ($manifest->resourceRoot !== null && in_array($manifest->id, $disabled, true)) {
                $directories[] = $this->realPath(dirname($manifest->resourceRoot).'/database/migrations');
            }
        }

        if ($directories === []) {
            return;
        }

        $kept = array_values(array_filter(
            $migrator->paths(),
            fn (string $path): bool => ! in_array($this->realPath($path), $directories, true),
        ));

        // The migrator offers no way to drop a path it was given.
        (function () use ($kept): void {
            $this->paths = $kept;
        })->call($migrator);
    }

    private function realPath(string $path): string
    {
        $real = realpath($path);

        return $real === false ? $path : $real;
    }

    private function registerHttpStack(): void
    {
        /** @var Router $router */
        $router = $this->app->make('router');

        $router->aliasMiddleware('chatom.user', ResolveChatomUser::class);

        $settings = $this->app->make(RouteSettings::class);

        if (! $settings->enabled) {
            return;
        }

        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');

        $routes = [
            ...$this->app->make(RuntimeDefinitions::class)->plugins->routes,
            ...array_map(static fn (EndpointGroup $group): string => __DIR__.'/../routes/endpoints/'.$group->value.'.php', $settings->endpoints),
        ];

        if ($routes !== [] && ! call_user_func([$this->app, 'routesAreCached'])) {
            new RouteRegistrar($router)->prefix($settings->prefix)
                ->middleware([...$settings->middleware, 'chatom.user'])
                ->name('chatom.')
                ->group(static function (Router $router) use ($routes): void {
                    foreach ($routes as $file) {
                        $router->group([], $file);
                    }
                });
        }
    }

    /**
     * Register the default channel/message policies on the Gate as a generic
     * fallback: it lets a consumer whose actor is also Authenticatable use
     * Gate::authorize. The headless controller path resolves the policy per space
     * (SpacePolicyResolver), so a space's policy override applies there, not on the
     * Gate binding — acceptable for v1.
     */
    private function registerPolicies(): void
    {
        Gate::policy(Channel::class, ChannelPolicy::class);
        Gate::policy(Message::class, MessagePolicy::class);
    }

    /** @param array<array-key, mixed> $errors
     * @return array<string, list<string>>
     */
    private static function validationErrors(array $errors): array
    {
        $result = [];
        foreach ($errors as $key => $messages) {
            $result[(string) $key] = Values::strings($messages);
        }

        return $result;
    }

    /**
     * Map the domain exceptions to their HTTP status codes (Appendix C). The
     * exceptions stay status-agnostic; the mapping lives here as RFC 9457
     * Problem Details, with Retry-After on rate limiting.
     */
    private function registerExceptionRendering(): void
    {
        $this->app->afterResolving(
            ExceptionHandler::class,
            static function (object $handler): void {
                if (! is_callable([$handler, 'renderable'])) {
                    return;
                }

                call_user_func([$handler, 'renderable'], static function (Throwable $exception, Request $request): ?Response {
                    if (! self::isChatomHttp($request)) {
                        return null;
                    }

                    if ($exception instanceof ChatomException) {
                        return self::renderChatomException($exception, $request);
                    }

                    $code = match (true) {
                        $exception instanceof AuthenticationException => ErrorCode::Unauthenticated,
                        $exception instanceof AuthorizationException, $exception instanceof AccessDeniedHttpException => ErrorCode::Unauthorized,
                        $exception instanceof ValidationException => ErrorCode::ValidationFailed,
                        $exception instanceof ModelNotFoundException, $exception instanceof NotFoundHttpException => ErrorCode::NotFound,
                        $exception instanceof MethodNotAllowedHttpException => ErrorCode::MethodNotAllowed,
                        $exception instanceof ThrottleRequestsException => ErrorCode::RateLimitExceeded,
                        $exception instanceof HttpExceptionInterface => match ($exception->getStatusCode()) {
                            401 => ErrorCode::Unauthenticated,
                            403 => ErrorCode::Unauthorized,
                            404 => ErrorCode::NotFound,
                            405 => ErrorCode::MethodNotAllowed,
                            413 => ErrorCode::RequestTooLarge,
                            503 => ErrorCode::ServiceUnavailable,
                            422 => ErrorCode::ValidationFailed,
                            429 => ErrorCode::RateLimitExceeded,
                            default => $exception->getStatusCode() >= 500 ? ErrorCode::InternalError : ErrorCode::RequestFailed,
                        },
                        default => ErrorCode::InternalError,
                    };
                    $extra = $exception instanceof ValidationException ? ['errors' => Problem::errors(self::validationErrors($exception->errors()))] : [];
                    $headers = $exception instanceof HttpExceptionInterface ? self::responseHeaders($exception->getHeaders()) : [];

                    $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : ErrorStatus::http($code->category());

                    return Problem::json($code->value, $status, match ($code) {
                        ErrorCode::RequestFailed => 'The request could not be completed.',
                        ErrorCode::RequestTooLarge => 'The request payload is too large.',
                        ErrorCode::ServiceUnavailable => 'The service is unavailable.',
                        ErrorCode::Unauthenticated => 'Authentication is required.',
                        ErrorCode::Unauthorized => 'This action is unauthorized.',
                        ErrorCode::ValidationFailed => 'The given data was invalid.',
                        ErrorCode::NotFound => 'The requested resource was not found.',
                        ErrorCode::MethodNotAllowed => 'The request method is not allowed.',
                        ErrorCode::RateLimitExceeded => 'Too many requests.',
                        default => 'An internal error occurred.',
                    }, $extra, $request, $headers);
                });
            },
        );
    }

    /**
     * @param  array<mixed>  $headers
     * @return array<string, string|list<string>>
     */
    private static function responseHeaders(array $headers): array
    {
        $result = [];
        foreach (Values::record($headers) as $name => $value) {
            $result[$name] = is_array($value) ? Values::strings($value) : Values::string($value);
        }

        return $result;
    }

    /**
     * Package routes own package errors regardless of mount prefix or Accept
     * variant. Foreign Laravel routes are never intercepted.
     */
    private static function isChatomHttp(Request $request): bool
    {
        $route = $request->route();

        if ($route !== null) {
            $name = $route->getName();

            return is_string($name) && str_starts_with($name, 'chatom.');
        }
        // A 405 is raised before route binding; match registered route paths without method.
        foreach (resolve('router')->getRoutes()->getRoutes() as $candidate) {
            $name = $candidate->getName();

            if (is_string($name) && str_starts_with($name, 'chatom.') && $candidate->matches($request, false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the JSON error response for a chatom exception, status-mapped by category.
     */
    private static function renderChatomException(ChatomException $exception, Request $request): JsonResponse
    {
        if ($exception instanceof MessageRejectedException) {
            $problem = resolve(RejectionReasons::class)->problem($exception->reason());

            if ($problem !== null) {
                // An unowned reason never reaches the wire: report it and answer like any other server fault.
                report(PipelineViolationException::because('-', '-', $problem));

                return Problem::json(ErrorCode::InternalError->value, 500, 'An internal error occurred.', [], $request);
            }
        }

        $extra = $exception instanceof MessageRejectedException ? ['reason' => $exception->reason()->code()] : [];
        $headers = $exception instanceof RateLimitExceededException ? ['Retry-After' => (string) $exception->retryAfter()] : [];

        $status = ErrorStatus::http($exception->category());
        $detail = $status >= 500 && ! app()->hasDebugModeEnabled() ? 'An internal error occurred.' : $exception->getMessage();

        return Problem::json($exception->errorCode(), $status, $detail, $extra, $request, $headers);
    }

    /**
     * Runs work in a decision frame of the request's SenderAuthorization: every seat read there is locked and current.
     *
     * @return Closure(Closure(): mixed): mixed
     */
    private static function currentReads(Application $app): Closure
    {
        return static fn (Closure $work): mixed => $app->make(SenderAuthorization::class)->deciding($work);
    }
}
