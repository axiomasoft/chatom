<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Plugins\Contracts\ChatomExtension;
use Chatom\Plugins\Data\MessageContributorDefinition;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Data\SpaceId;
use LogicException;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest as PackmanPluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar as PackmanPluginRegistrar;

final class PortViewContributor implements MessageViewContributor
{
    public static array $calls = [];

    public static array $fields = ['fixture_badge' => 'gold'];

    public function key(): string
    {
        return 'fixture.ports.view';
    }

    public function hydrate(SpaceId $space, array $messages): array
    {
        self::$calls[] = [$space, $messages];
        $result = [];
        foreach ($messages as $message) {
            if (! $message instanceof MessageSnapshot) {
                throw new LogicException('Expected snapshots.');
            }
            $result[$message->id->value] = self::$fields;
        }

        return $result;
    }
}

final class PortOtherContributor implements MessageViewContributor
{
    public static array $fields = [];

    public function key(): string
    {
        return 'fixture.ports.other';
    }

    public function hydrate(SpaceId $space, array $messages): array
    {
        $result = [];
        foreach ($messages as $message) {
            $result[$message->id->value] = self::$fields;
        }

        return $result;
    }
}

final class PortContributorsPlugin implements ChatomExtension, ExtensionPlugin
{
    public function manifest(): PackmanPluginManifest
    {
        return new PackmanPluginManifest('fixture.ports');
    }

    public function register(PackmanPluginRegistrar $registrar): void {}

    public function contribute(PluginRegistrar $registrar): void
    {
        $registrar
            ->messageContributorDefinition(new MessageContributorDefinition('fixture.ports.view', PortViewContributor::class, ['fixture_badge']))
            ->messageContributorDefinition(new MessageContributorDefinition('fixture.ports.other', PortOtherContributor::class, []));
    }
}

trait WithPortContributors
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        Plugins::add($app, PortContributorsPlugin::class);
    }
}
