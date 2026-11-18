<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Plugins\Contracts;

use Chatom\Documents\NodeDefinition;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

class ValidPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('tests.fixture');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void {}
}

final class FixtureProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, ValidPlugin::class);
    }
}

final class DuplicatePlugin extends ValidPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('tests.duplicate');
    }

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar->node(NodeDefinition::make('tests.same'))
            ->node(NodeDefinition::make('tests.same'));
    }
}

final readonly class StageFact
{
    public function __construct(public string $value) {}
}

final class CorrectStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        $context->put(new StageFact('expected'));
    }
}

final class IncorrectStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        $context->put(new StageFact('wrong'));
    }
}
