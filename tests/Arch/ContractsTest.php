<?php

declare(strict_types=1);

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Audit\Exceptions\AuditContentConflict;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Search\Exceptions\ProjectionContentConflict;
use Chatom\Testkit\Exceptions\BarrierTimeoutException;
use Chatom\Testkit\Exceptions\SharedConnectionDetectedException;
use Chatom\Testkit\Exceptions\UnsafeTestDatabaseException;
use Chatom\Tests\Arch\Support\ApiSurface;
use PHPUnit\Framework\Assert;

it('keeps public Contracts namespaces restricted to interfaces', function (): void {
    $allowedClasses = [
        AgentTrigger::class,
    ];
    $violations = [];

    foreach (array_keys(ApiSurface::fromRoot(dirname(__DIR__, 2))->types()) as $fqcn) {
        if (ApiSurface::isInternal($fqcn) || ! str_contains($fqcn, '\\Contracts\\')) {
            continue;
        }
        if (str_starts_with($fqcn, 'Chatom\\Testkit\\Contracts\\') && str_ends_with($fqcn, 'ContractTestCase')) {
            continue;
        }
        if (in_array($fqcn, $allowedClasses, true)) {
            continue;
        }
        if (! interface_exists($fqcn)) {
            $violations[] = $fqcn;
        }
    }

    Assert::assertSame([], $violations, 'Non-interface found in a public Contracts namespace.');
});

it('keeps public Enums namespaces restricted to enums', function (): void {
    $violations = [];

    foreach (array_keys(ApiSurface::fromRoot(dirname(__DIR__, 2))->types()) as $fqcn) {
        if (ApiSurface::isInternal($fqcn) || ! str_contains($fqcn, '\\Enums\\')) {
            continue;
        }
        if (! enum_exists($fqcn)) {
            $violations[] = $fqcn;
        }
    }

    Assert::assertSame([], $violations, 'Non-enum found in a public Enums namespace.');
});

it('keeps public Exceptions namespaces on ChatomException or explicitly approved base exceptions', function (): void {
    $allowedNonChatom = [
        AuditContentConflict::class,
        DeliveryIntentConflict::class,
        ProjectionContentConflict::class,
        NodePayloadException::class,
        BarrierTimeoutException::class,
        SharedConnectionDetectedException::class,
        UnsafeTestDatabaseException::class,
    ];
    $violations = [];

    foreach (array_keys(ApiSurface::fromRoot(dirname(__DIR__, 2))->types()) as $fqcn) {
        if (ApiSurface::isInternal($fqcn) || ! str_contains($fqcn, '\\Exceptions\\')) {
            continue;
        }
        if ($fqcn === ChatomException::class || in_array($fqcn, $allowedNonChatom, true)) {
            continue;
        }
        if (! is_subclass_of($fqcn, ChatomException::class)) {
            $violations[] = $fqcn;
        }
    }

    Assert::assertSame([], $violations, 'Public exception does not extend ChatomException.');
});
