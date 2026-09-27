<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Audit\Audits;
use Chatom\Audit\DatabaseAuditRecorder;
use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Configuration\ConfigurationCompiler;
use Chatom\Configuration\RuntimeDefinitions;
use Chatom\Console\Commands\BackfillMessagePositionsCommand;
use Chatom\Console\Commands\DoctorCommand;
use Chatom\Console\Commands\InstallCommand;
use Chatom\Console\Commands\MakeExtensionCommand;
use Chatom\Console\Commands\MakePanelCommand;
use Chatom\Console\Commands\PanelMigrationsCommand;
use Chatom\Console\Commands\PruneCommand;
use Chatom\Console\Commands\RepairCommand;
use Chatom\Console\Commands\RestoreRehearseCommand;
use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Contracts\Attachments\AttachmentStoreRepository;
use Chatom\Contracts\Audit\AuditRecorder;
use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Drivers\PushDriver;
use Chatom\Contracts\Mentions\MentionRepository;
use Chatom\Contracts\Messages\MessageRepository;
use Chatom\Contracts\Operations\OperationReceiptStore;
use Chatom\Contracts\Pins\PinRepository;
use Chatom\Contracts\Presence\PresenceStore;
use Chatom\Contracts\Reactions\ReactionRepository;
use Chatom\Contracts\Recovery\RecoveryReader;
use Chatom\Contracts\Telemetry\SignalRecorder;
use Chatom\Contracts\Webhooks\OutboundEventSink;
use Chatom\Enums\Telemetry\ProjectionCode;
use Chatom\Exceptions\ChatomException;
use Chatom\Exceptions\Messages\MessageRejectedException;
use Chatom\Exceptions\RateLimitExceededException;
use Chatom\Http\Contract\ErrorStatus;
use Chatom\Http\Middleware\ResolveChatomUser;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Messages\Message;
use Chatom\Operations\ConnectionOperationReceiptStore;
use Chatom\Panels\PanelRegistry;
use Chatom\Policies\Channels\ChannelPolicy;
use Chatom\Policies\Messages\MessagePolicy;
use Chatom\Reactions\EloquentReactionRepository;
use Chatom\Repair\ActivityRebuilder;
use Chatom\Repair\MemberCountRebuilder;
use Chatom\Repair\ProjectionRepairRegistry;
use Chatom\Repair\PublicReadRebuilder;
use Chatom\Repair\ReactionRebuilder;
use Chatom\Repair\UnreadRebuilder;
use Chatom\Repair\VerifyOnlyRebuilder;
use Chatom\Repositories\Channels\EloquentChannelRepository;
use Chatom\Repositories\Mentions\EloquentMentionRepository;
use Chatom\Repositories\Messages\EloquentMessageRepository;
use Chatom\Repositories\Pins\EloquentPinRepository;
use Chatom\Repositories\Recovery\EloquentRecoveryReader;
use Chatom\Schema\IdStrategyResolver;
use Chatom\Support\Attachments\NullAttachmentProbe;
use Chatom\Support\Attachments\NullAttachmentStoreRepository;
use Chatom\Support\ChannelTypeRegistry;
use Chatom\Support\ExtensionRegistry;
use Chatom\Support\Webhooks\NullOutboundEventSink;
use Chatom\Telemetry\NullSignalRecorder;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * Minimal bootstrap provider (scaffold baseline).
 *
 * NOTE: this is the thin substrate. The full provider (model/driver/registry
 * bindings, ChatManager singleton, panel + channel-type registries, routes,
 * commands, gate/policies) is implemented in the dedicated provider phase.
 */
final class ChatomServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chatom.php', 'chatom');

        $this->app->singleton(
            RuntimeDefinitions::class,
            static fn (): RuntimeDefinitions => ConfigurationCompiler::compile(
                config: config('chatom', []),
                attachmentsInstalled: config('chatom-attachments.installed', false) === true,
            ),
        );

        $this->app->singleton(
            PanelRegistry::class,
            static fn (Application $app): PanelRegistry => $app->make(RuntimeDefinitions::class)->panels,
        );

        // The driver registry (ADR-004) is shared per app: it caches resolved
        // driver instances, so a single instance must own that cache.
        $this->app->singleton(
            ChatManager::class,
            static fn (Application $app): ChatManager => new ChatManager(container: $app),
        );

        // Channel-type definitions (ADR-005) are hydrated once from config
        // presets; the resolved registry is read-only and shared per app.
        $this->app->singleton(
            ChannelTypeRegistry::class,
            static fn (Application $app): ChannelTypeRegistry => $app->make(RuntimeDefinitions::class)->channelTypes,
        );

        // Extension-type definitions (ADR, Part A1) are hydrated once from the
        // in-core presets with the config block layered on top; the resolved
        // registry is read-only and shared per app and doubles as the document
        // node allowlist consulted by the DocumentValidator.
        $this->app->singleton(
            ExtensionRegistry::class,
            static fn (Application $app): ExtensionRegistry => $app->make(RuntimeDefinitions::class)->extensions,
        );

        $this->app->singleton(
            CapabilityRegistry::class,
            static fn (Application $app): CapabilityRegistry => $app->make(RuntimeDefinitions::class)->capabilities,
        );

        // Zero-config resolver (no own state), bound explicitly for consistency
        // with the other registry singletons and to keep one instance per app.
        $this->app->singleton(IdStrategyResolver::class);

        // Read/store repositories (the swap seam for a non-Eloquent store at
        // extreme scale): the default panel-aware Eloquent implementations.
        $this->app->bind(MessageRepository::class, EloquentMessageRepository::class);
        $this->app->bind(ChannelRepository::class, EloquentChannelRepository::class);
        $this->app->bind(ReactionRepository::class, EloquentReactionRepository::class);
        $this->app->bind(PinRepository::class, EloquentPinRepository::class);
        $this->app->bind(MentionRepository::class, EloquentMentionRepository::class);
        $this->app->bind(AttachmentStoreRepository::class, NullAttachmentStoreRepository::class);
        $this->app->bind(OutboundEventSink::class, NullOutboundEventSink::class);
        $this->app->bind(OperationReceiptStore::class, ConnectionOperationReceiptStore::class);
        $this->app->bind(RecoveryReader::class, EloquentRecoveryReader::class);

        $this->app->singleton(
            SignalRecorder::class,
            static function (Application $app): SignalRecorder {
                $class = $app->make('config')->get('chatom.operations.signal_recorder', NullSignalRecorder::class);

                return $app->make(is_string($class) && $class !== '' ? $class : NullSignalRecorder::class);
            },
        );
        $this->app->singleton(
            AuditRecorder::class,
            static function (Application $app): AuditRecorder {
                $class = $app->make('config')->get('chatom.operations.audit_recorder', DatabaseAuditRecorder::class);

                return $app->make(is_string($class) && $class !== '' ? $class : DatabaseAuditRecorder::class);
            },
        );
        $this->app->when(DatabaseAuditRecorder::class)
            ->needs(ConnectionInterface::class)
            ->give(static fn (Application $app) => $app->make('db')->connection());
        $this->app->singleton(Signals::class);
        $this->app->singleton(Audits::class);

        // Server-authoritative metadata enrichment for uploads (never trust the
        // client for facts like a voice message's duration). The default is an
        // identity pass-through so core behaviour is byte-identical; a companion
        // package (axiomasoft/chatom-voice) binds a real probe over this default.
        $this->app->bind(AttachmentProbe::class, NullAttachmentProbe::class);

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

        // The public root manager / façade target (Appendix C): one object handing
        // out the orchestration services and the panel registry. Bound as a
        // singleton under both the FQCN and the 'chatom' alias the Facade resolves.
        $this->app->singleton(Chatom::class);
        $this->app->alias(Chatom::class, 'chatom');

        $this->registerRepair();
    }

    public function boot(): void
    {
        $this->app->make(RuntimeDefinitions::class);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->registerHttpStack();
        $this->registerPolicies();
        $this->registerExceptionRendering();

        // Bridge the post-commit domain facts (edit/delete, reaction add/remove,
        // member add/remove, read cursor) to the realtime transport. message.created
        // is owned by the send pipeline's BroadcastMessage pipe, not this subscriber.
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/chatom.php' => $this->app->configPath('chatom.php'),
            ], 'chatom-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'chatom-migrations');

            $this->commands([
                InstallCommand::class,
                MakeExtensionCommand::class,
                MakePanelCommand::class,
                PanelMigrationsCommand::class,
                PruneCommand::class,
                DoctorCommand::class,
                BackfillMessagePositionsCommand::class,
                RepairCommand::class,
                RestoreRehearseCommand::class,
            ]);
        }
    }

    /**
     * Tagged PRJ-* rebuilders. Companions append to the same tag in register().
     */
    private function registerRepair(): void
    {
        $this->app->tag([
            MemberCountRebuilder::class,
            ActivityRebuilder::class,
            ReactionRebuilder::class,
            UnreadRebuilder::class,
            PublicReadRebuilder::class,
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
            static fn (Application $app): ProjectionRepairRegistry => new ProjectionRepairRegistry(
                $app->tagged('chatom.repair.rebuilders'),
            ),
        );
    }

    /**
     * Wire the HTTP access layer (Unit 9c): alias the chatom.user middleware that
     * resolves the acting Chatable, and load the REST routes.
     */
    private function registerHttpStack(): void
    {
        /** @var Router $router */
        $router = $this->app->make('router');

        $router->aliasMiddleware('chatom.user', ResolveChatomUser::class);

        $this->loadRoutesFrom(__DIR__.'/../routes/api.php');
    }

    /**
     * Register the default channel/message policies on the Gate as a generic
     * fallback: it lets a consumer whose actor is also Authenticatable use
     * Gate::authorize. The headless controller path resolves the policy per panel
     * (PanelPolicyResolver), so a panel's policy override applies there, not on the
     * Gate binding — acceptable for v1.
     */
    private function registerPolicies(): void
    {
        Gate::policy(Channel::class, ChannelPolicy::class);
        Gate::policy(Message::class, MessagePolicy::class);
    }

    /**
     * Map the domain exceptions to their HTTP status codes (Appendix C). The
     * exceptions stay status-agnostic; the mapping lives here as JSON
     * {error, message} responses, with Retry-After on rate limiting.
     */
    private function registerExceptionRendering(): void
    {
        $this->app->afterResolving(
            ExceptionHandler::class,
            static function (ExceptionHandler $handler): void {
                if (! method_exists($handler, 'renderable')) {
                    return;
                }

                $handler->renderable(static function (ChatomException $exception, Request $request): ?Response {
                    if (! self::isChatomHttp($request)) {
                        return null;
                    }

                    return self::renderChatomException($exception);
                });
            },
        );
    }

    /**
     * Package routes own package errors regardless of mount prefix or Accept
     * variant. Foreign Laravel routes are never intercepted.
     */
    private static function isChatomHttp(Request $request): bool
    {
        $name = $request->route()?->getName();

        return is_string($name) && str_starts_with($name, 'chatom.');
    }

    /**
     * Build the JSON error response for a chatom exception, status-mapped by code.
     */
    private static function renderChatomException(ChatomException $exception): JsonResponse
    {
        $data = [
            'error' => $exception->errorCode()->value,
            'message' => $exception->getMessage(),
        ];

        if ($exception instanceof MessageRejectedException) {
            $data['reason'] = $exception->reason();
        }

        $response = new JsonResponse(data: $data, status: ErrorStatus::http($exception->errorCode()));

        if ($exception instanceof RateLimitExceededException) {
            $response->headers->set('Retry-After', (string) $exception->retryAfter());
        }

        return $response;
    }
}
