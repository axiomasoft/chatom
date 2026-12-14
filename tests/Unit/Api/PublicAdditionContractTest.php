<?php

declare(strict_types=1);

use Chatom\Agents\Data\AgentDefinition;
use Chatom\Diagnostics\Contracts\ConnectionIndependentHealthCheck;
use Chatom\Http\EndpointGroups;
use Chatom\Http\RouteContribution;
use Chatom\Http\RouteDependencyProfile;
use Chatom\Webhooks\Internal\Plugin\WebhookWorkerDoctorSlice;

it('carries explicit durable agent handler versions and key metadata', function (): void {
    $definition = new AgentDefinition('bot', 'Handler', 'Trigger', handlerKey: 'host.bot', version: 2, supportedVersions: [1, 2]);
    expect([$definition->handlerKey, $definition->version, $definition->supportedVersions])->toBe(['host.bot', 2, [1, 2]]);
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
