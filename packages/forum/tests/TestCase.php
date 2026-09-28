<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Testkit\Internal\Providers\TestActorProvider;
use Chatom\Testkit\Internal\Services\TestDatabaseGuard;
use Chatom\Testkit\PackageTestCase;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            AttachmentsServiceProvider::class,
            ForumServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('chatom.actors.providers', [TestActorProvider::class]);

        if (getenv('CHATOM_TEST_FORUM_CONNECTION') === 'forum_testing') {
            $connection = $this->databaseConnection();
            $database = getenv('CHATOM_TEST_FORUM_DATABASE');

            if (is_string($database) && $database !== '') {
                $connection['database'] = $database;
            }
            TestDatabaseGuard::assertSafeForDestructiveWork($connection);
            $app['config']->set('database.connections.forum_testing', $connection);
            $app['config']->set('chatom-forum.connection', 'forum_testing');
        }
    }
}
