<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Data\SpaceId;
use LogicException;

final class PortViewContributor implements MessageViewContributor
{
    public static array $calls = [];

    public static array $fields = ['fixture_badge' => 'gold'];

    public function key(): string
    {
        return 'fixture.badge';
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
        return 'fixture.other';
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

final class PortContributorsPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('fixture.ports');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->messageContributor(PortViewContributor::class)->messageContributor(PortOtherContributor::class);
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
