<?php

declare(strict_types=1);

use Chatom\Agents\Data\AgentDefinition;
use Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck;
use Chatom\Http\EndpointGroups;
use Chatom\Http\RouteContribution;
use Chatom\Http\RouteDependencyProfile;
use Chatom\Webhooks\Internal\Plugin\WebhookWorkerDoctorSlice;

it('preserves legacy agent defaults while carrying explicit durable handler versions', function (): void {
    $legacy = new AgentDefinition('bot', 'Handler', 'Trigger');
    $durable = new AgentDefinition('bot', 'Handler', 'Trigger', durable: true, handlerKey: 'host.bot', version: 2, supportedVersions: [1, 2]);
    expect([$legacy->durable, $legacy->handlerKey, $legacy->version, $legacy->supportedVersions])->toBe([false, null, 1, [1]])
        ->and([$durable->durable, $durable->handlerKey, $durable->version, $durable->supportedVersions])->toBe([true, 'host.bot', 2, [1, 2]]);
});

it('lets a host implement the route profile and declare the stable core dependency', function (): void {
    $host = new class implements RouteDependencyProfile
    {
        public function requiresEndpointGroups(): bool
        {
            return true;
        }
    };
    $route = new RouteContribution('host.http', __FILE__, requiresEndpointGroups: $host->requiresEndpointGroups() ? [EndpointGroups::CORE_API] : []);
    expect($route->requiresEndpointGroups)->toBe(['chatom.core.api']);
});

it('keeps the webhook worker doctor available when the database connection fails', function (): void {
    expect(is_subclass_of(WebhookWorkerDoctorSlice::class, ConnectionIndependentHealthCheck::class))->toBeTrue();
});
