<?php

declare(strict_types=1);

namespace Chatom\Attachments;

use Chatom\Attachments\Laravel\Registrars\AttachmentsBindingsRegistrar;
use Chatom\Attachments\Laravel\Registrars\AttachmentsExtensionRegistrar;
use Illuminate\Support\ServiceProvider;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Plugins\Contracts\Registry\PluginInspector;

/**
 * Attachments package service provider. Delegates wiring to focused PackageRegistrars.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class AttachmentsServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars;

    public const array CONFIG_SECTIONS = AttachmentsPlugin::CONFIG_SECTIONS;

    /** @var list<class-string> */
    protected const array REGISTRARS = [
        AttachmentsExtensionRegistrar::class,
        AttachmentsBindingsRegistrar::class,
    ];

    public function register(): void
    {
        $this->registerPackageRegistrars();
    }

    public function boot(): void
    {
        $this->bootPackageRegistrars();
        if ($this->app->make('config')->get('packman.schema.auto_load_migrations', true) === true
            && $this->app->make(PluginInspector::class)->facetsOf(AttachmentsPlugin::ID) !== null) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/chatom-attachments.php' => $this->app->configPath('chatom-attachments.php')], 'chatom-attachments-config');
        }
    }
}
