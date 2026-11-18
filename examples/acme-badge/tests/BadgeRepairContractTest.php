<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests;

use Acme\ChatomBadge\BadgeServiceProvider;
use Acme\ChatomBadge\Operations\AwardBadgeCommand;
use Acme\ChatomBadge\Repair\BadgeAwardsRebuilder;
use Acme\ChatomBadge\Repair\BadgeProjection;
use Acme\ChatomBadge\Tests\Support\BadgeActors;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Operations\Contracts\Operations;
use Chatom\Repair\Data\RepairScope;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Schema\Testing\SchemaTesting;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Support\Facades\Http;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class BadgeRepairContractTest extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BadgeServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [BadgeActors::class]);
    }

    public function test_inspect_is_read_only_and_apply_restores_deleted_and_stale_projection_without_delivery(): void
    {
        Http::preventStrayRequests();
        $actor = ActorRef::of('badge_user', 'owner');
        $channel = $this->app->make(Channels::class)->create(new CreateChannel(type: 'messaging', createdBy: $actor));
        $message = $this->app->make(Messages::class)->send(new SendMessage(
            channel: $channel->id, sender: $actor,
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hello']]]]]),
        ))->message->id->value;
        $this->app->make(Operations::class)->run('acme.badge.award', SpaceId::from('default'), $actor, new AwardBadgeCommand($message, 'badge-1', 'Gold', 'repair-1'));
        $space = $this->app->make(SpaceDefinitions::class)->default();
        $db = $this->app['db']->connection($space->connectionName());
        $awards = $db->table($space->table('badge_awards'))->get()->all();
        $deliveries = $db->table($space->table('outbox_deliveries'))->get()->all();
        $projection = $db->table($space->table('badge_award_projection'));
        $expected = (clone $projection)->get()->all();
        // Existing installations already have authoritative awards when the additive step runs.
        $db->getSchemaBuilder()->drop($space->table('badge_award_projection'));
        SchemaTesting::table(new SchemaSpace(
            $space->getId(), true, $space->connectionName(), $db->getTablePrefix(),
            IdStrategy::from($space->idStrategyKey()), $space->tablePrefixValue(), $space->tableOverrides(),
        ), $db->getConfig(), [], 'badge_award_projection');
        self::assertEquals($expected, (clone $projection)->get()->all(), 'The additive projection step backfills existing awards.');
        $rebuilder = $this->app->make(BadgeAwardsRebuilder::class);
        $scope = new RepairScope($space->getId(), BadgeProjection::Awards, [$message], $actor);
        foreach (['deleted', 'stale'] as $damage) {
            $damage === 'deleted' ? (clone $projection)->delete() : (clone $projection)->update(['title' => 'wrong']);
            $before = (clone $projection)->get()->all();
            self::assertSame(1, $rebuilder->inspect($space, $scope)->drifted);
            self::assertEquals($before, (clone $projection)->get()->all(), 'inspect writes nothing');
            $rebuilder->applyOne($space, $message);
            $rebuilder->applyOne($space, $message);
            self::assertEquals($expected, (clone $projection)->get()->all());
            self::assertSame(0, $rebuilder->inspect($space, $scope)->drifted);
        }
        self::assertEquals($awards, $db->table($space->table('badge_awards'))->get()->all());
        self::assertEquals($deliveries, $db->table($space->table('outbox_deliveries'))->get()->all());
        Http::assertNothingSent();
    }

    public function test_consumer_sources_use_only_declared_classified_core_dependencies(): void
    {
        $package = dirname(__DIR__);
        $manifest = json_decode((string) file_get_contents($package.'/vendor/axiomasoft/chatom/resources/contracts/php-api.json'), true, flags: JSON_THROW_ON_ERROR);
        $composer = json_decode((string) file_get_contents($package.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('axiomasoft/chatom', $composer['require']);
        $symbols = $manifest['symbols'] ?? $manifest['types'] ?? [];
        $references = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($package.'/src')) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/use ((?:Chatom|Packman)\\\\[A-Za-z0-9_\\\\]+);/', $source, $imports);
            foreach ($imports[1] as $type) {
                self::assertStringNotContainsString('\\Internal\\', $type, $file->getPathname());
                if (str_starts_with($type, 'Chatom\\')) {
                    self::assertArrayHasKey($type, $symbols, $file->getPathname());
                }
                $references++;
            }
        }
        self::assertGreaterThan(20, $references);
    }
}
