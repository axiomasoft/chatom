<?php

declare(strict_types=1);

namespace Chatom;

use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Audit\Internal\AuditSection;
use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Broadcasting\Internal\Sections\BroadcastingSection;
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
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Internal\Services\SectionRegistrar;
use Chatom\Diagnostics\Internal\Console\ChatomAboutCommand;
use Chatom\Diagnostics\Internal\Console\DoctorCommand;
use Chatom\Diagnostics\Internal\Services\AboutReport;
use Chatom\Documents\Internal\Console\UpgradeNodesCommand;
use Chatom\Http\Internal\Bootstrap\HttpBootstrap;
use Chatom\Http\Internal\Rendering\ChatomExceptionRenderer;
use Chatom\Internal\Bootstrap\CoreBindings;
use Chatom\Internal\Console\InstallCommand;
use Chatom\Internal\Console\PruneCommand;
use Chatom\Operations\Internal\Console\PipelinesCommand;
use Chatom\Outbox\Internal\Console\OutboxCommand;
use Chatom\Outbox\Internal\Console\RelayCommand;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Plugins\Plugins;
use Chatom\Presence\Internal\PresencePlugin;
use Chatom\Repair\Internal\Console\RepairCommand;
use Chatom\Repair\Internal\Console\RestoreRehearseCommand;
use Chatom\Schema\Internal\Bootstrap\SchemaBootstrap;
use Chatom\Schema\Internal\Console\SchemaDoctorCommand;
use Chatom\Schema\Internal\Console\SchemaRepairCommand;
use Chatom\Schema\Internal\Console\SchemaStatusCommand;
use Chatom\Schema\Internal\Console\SchemaSyncCommand;
use Chatom\Schema\Internal\Console\SchemaUninstallCommand;
use Chatom\Search\Internal\SearchPlugin;
use Chatom\Search\Internal\SearchProjectionSection;
use Chatom\Spaces\Internal\Console\MakeSpaceCommand;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Support\ServiceProvider;

/**
 * Composition root. register() and boot() delegate to internal helpers.
 * CONFIG_SECTIONS and the chatom-config publish group stay on this provider.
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
        CoreBindings::register($this->app);
    }

    public function boot(): void
    {
        // Definitions are resolved here, not during register().
        $this->app->make(RuntimeDefinitions::class);

        SchemaBootstrap::boot($this->app, __DIR__.'/../database/migrations', function (string $path): void {
            $this->loadMigrationsFrom($path);
        });
        // `__DIR__/../routes` keeps the historical path string the route loader already used.
        HttpBootstrap::boot($this->app, __DIR__.'/../routes', function (string $path): void {
            $this->loadRoutesFrom($path);
        });
        ChatomExceptionRenderer::register($this->app);

        if ($this->app->runningInConsole()) {
            $this->commands([OptimizeDefinitionsCommand::class, ClearDefinitionsCommand::class, PipelinesCommand::class]);
            $this->optimizes(optimize: 'chatom:optimize', clear: 'chatom:clear', key: 'chatom');
            $this->publishes([
                __DIR__.'/../config/chatom.php' => $this->app->configPath('chatom.php'),
            ], 'chatom-config');

            $this->commands($this->app->make(PluginContributions::class)->commands());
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
                OutboxCommand::class,
            ]);
        }
    }
}
