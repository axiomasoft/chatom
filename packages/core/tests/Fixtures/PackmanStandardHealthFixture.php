<?php

declare(strict_types=1);

namespace Acme\PackmanHealth;

use Chatom\Diagnostics\Data\HealthCheckDefinition;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Packman\Doctor\Contracts\HealthCheck as PackmanHealthCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Packman\Plugins\Concerns\RegistersNothing;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;

final readonly class PackmanCoreStandardHealthCheck implements PackmanHealthCheck
{
    public function code(): string
    {
        return 'acme.packman-health.check';
    }

    public function requiresDatabase(): bool
    {
        return false;
    }

    public function slice(DoctorContext $context): array
    {
        return [
            [
                DoctorFinding::ok(
                    code: 'acme.packman.ok',
                    message: 'Standard Packman health check executed.',
                    slice: 'acme.packman-health.check',
                ),
            ],
            ['status' => 'healthy', 'checked' => $context->probeStorage],
        ];
    }
}

final readonly class PackmanCoreStandardHealthPlugin implements ChatomExtension, ExtensionPlugin
{
    use RegistersNothing;

    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest(id: 'acme.packman-health');
    }

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->healthCheckDefinition(new HealthCheckDefinition(
            'acme.packman-health.check',
            PackmanCoreStandardHealthCheck::class,
        ));
    }
}
