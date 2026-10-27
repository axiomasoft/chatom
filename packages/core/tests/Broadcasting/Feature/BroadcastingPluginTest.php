<?php

declare(strict_types=1);

use Chatom\Broadcasting\Internal\BroadcastingPlugin;
use Chatom\Broadcasting\Internal\Drivers\LaravelEchoBroadcastDriver;
use Chatom\Broadcasting\Internal\Drivers\RedisBroadcastDriver;
use Chatom\Broadcasting\Internal\Services\BroadcastDelivery;
use Chatom\ChatManager;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;

it('compiles publication stages and resolves both plugin drivers', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;

    expect($graph->stageOwners['broadcasting.publish-message-created'])->toBe(BroadcastingPlugin::ID)
        ->and($graph->deliveries['core.broadcast']->handler)->toBe(BroadcastDelivery::class)
        ->and(app(ChatManager::class)->broadcastDriver('echo'))->toBeInstanceOf(LaravelEchoBroadcastDriver::class)
        ->and(app(ChatManager::class)->broadcastDriver('redis'))->toBeInstanceOf(RedisBroadcastDriver::class);
});

it('removes publication stages and drivers when broadcasting is disabled', function (): void {
    $definitions = app(DefinitionsLoader::class)->compileWith(['chatom.plugins.disabled' => [BroadcastingPlugin::ID]]);

    expect($definitions->plugins->drivers)->not->toHaveKey('broadcast')
        ->and($definitions->plugins->deliveries)->not->toHaveKey('core.broadcast')
        ->and($definitions->plugins->stageOwners)->toBe([])
        ->and($definitions->pipelines->get('message.send')->describe())->not->toContain('broadcasting.publish-message-created');
});
