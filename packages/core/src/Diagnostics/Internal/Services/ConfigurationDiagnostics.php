<?php

declare(strict_types=1);

namespace Chatom\Diagnostics\Internal\Services;

use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Data\CapabilityDiagnostic;

/**
 * No-I/O configuration/readiness diagnostics from the compiled snapshot (P03.5).
 */
final class ConfigurationDiagnostics
{
    /**
     * @return list<CapabilityDiagnostic>
     */
    public static function collect(RuntimeDefinitions $definitions): array
    {
        $out = [];

        foreach ($definitions->unsafePaths as $path) {
            $out[] = new CapabilityDiagnostic(
                code: 'CFG-UNSAFE-001',
                severity: 'warning',
                scope: "configuration:{$path}",
                message: "Unsafe configuration [{$path}] is enabled; its safety limits are disabled.",
                remediation: 'Disable this unsafe setting to restore safety limits. Production requires explicit acceptance with chatom.unsafe.allow_in_production / CHATOM_ALLOW_UNSAFE=true.',
            );
        }

        foreach ($definitions->capabilities->all() as $spaceId => $capabilities) {
            foreach ($capabilities->all() as $name => $state) {
                if ($state === CapabilityState::Misconfigured) {
                    $out[] = new CapabilityDiagnostic(
                        code: self::code($name),
                        severity: 'error',
                        scope: "space:{$spaceId}",
                        message: "Capability [{$name}] is declared but incomplete for space [{$spaceId}].",
                        remediation: self::remediation($name),
                    );
                }

                if ($state === CapabilityState::Disabled && self::warnWhenDisabled($name)) {
                    $out[] = new CapabilityDiagnostic(
                        code: self::disabledCode($name),
                        severity: 'info',
                        scope: "space:{$spaceId}",
                        message: "Capability [{$name}] is disabled for space [{$spaceId}]; read paths must not touch its storage.",
                        remediation: 'Enable the space feature and provision schema before relying on this capability.',
                    );
                }
            }
        }

        return $out;
    }

    /**
     * @return list<array{code: string, severity: string, scope: string, message: string, remediation: string}>
     */
    public static function collectArrays(RuntimeDefinitions $definitions): array
    {
        return array_map(
            static fn (CapabilityDiagnostic $row): array => $row->toArray(),
            self::collect($definitions),
        );
    }

    private static function code(string $capabilityName): string
    {
        return match ($capabilityName) {
            Capability::Attachments->value => 'CAP-ATT-001',
            Capability::Reactions->value => 'CAP-REA-001',
            Capability::Pins->value => 'CAP-PIN-001',
            Capability::ExtensionChildStorage->value => 'CAP-EXT-001',
            default => 'CAP-UNK-001',
        };
    }

    private static function disabledCode(string $capabilityName): string
    {
        return match ($capabilityName) {
            Capability::Attachments->value => 'CAP-ATT-010',
            Capability::Reactions->value => 'CAP-REA-010',
            Capability::Pins->value => 'CAP-PIN-010',
            Capability::ExtensionChildStorage->value => 'CAP-EXT-010',
            default => 'CAP-UNK-010',
        };
    }

    private static function remediation(string $capabilityName): string
    {
        return match ($capabilityName) {
            Capability::Attachments->value => 'Set chatom.models.attachment to an existing model class or disable attachments on the space.',
            Capability::Reactions->value => 'Set chatom.models.reaction or disable reactions on the space.',
            Capability::Pins->value => 'Set chatom.models.pin or disable pins on the space.',
            Capability::ExtensionChildStorage->value => 'Register stateful nodes with a valid Eloquent model or remove child_table kinds.',
            default => 'Fix the compiled capability inputs for this generation.',
        };
    }

    private static function warnWhenDisabled(string $capabilityName): bool
    {
        return in_array($capabilityName, [
            Capability::Attachments->value,
            Capability::ExtensionChildStorage->value,
        ], true);
    }
}
