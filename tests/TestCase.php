<?php

declare(strict_types=1);

namespace Chatom\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\Broadcasting\BroadcastingServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Contracts\Attachments\AttachmentProbe;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Poll\PollServiceProvider;
use Chatom\Presence\PresenceServiceProvider;
use Chatom\Search\SearchServiceProvider;
use Chatom\Tests\Support\Database\TestDatabaseGuard;
use Chatom\Voice\Testing\FakeAttachmentProbe;
use Chatom\Voice\VoiceServiceProvider;
use Chatom\Webhooks\WebhooksServiceProvider;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * The test app boots EXACTLY like a real consumer that installed both the core
     * package and the axiomasoft/chatom-poll companion: ChatomServiceProvider wires the domain,
     * PollServiceProvider then PUSHES the chatom.poll definition into chatom.extensions
     * (before the ExtensionRegistry singleton lazily hydrates from config) and
     * loadMigrationsFrom() its two migrations, so RefreshDatabase applies
     * chatom_poll_extensions + chatom_poll_votes alongside core's default-panel schema.
     *
     * Adding the companion provider here keeps the harness conventions intact (one
     * shared TestCase, no parallel base-class hierarchy) and is inert for the core
     * suites: it only adds the chatom.poll slug to the registry (no core test asserts
     * an exact registry size) and two extra tables (no core test asserts an exact
     * table count). Provider order matters — PollServiceProvider must register so its
     * register() runs before anything resolves ExtensionRegistry; Testbench registers
     * both before the first boot, so this declared order is the only requirement.
     *
     * ForumServiceProvider joins on the same terms on the channel-type axis: its
     * register() PUSHES the forum_topic definition onto chatom.channel_types before
     * the ChannelTypeRegistry singleton lazily hydrates from config, and boot()
     * loadMigrationsFrom()/loadRoutesFrom() its (currently empty) schema and route
     * group. It is inert for the core suites: it only adds the forum_topic type (no
     * core test asserts an exact channel-type count) and no tables yet.
     *
     * VoiceServiceProvider joins on the extension axis like PollServiceProvider: its
     * register() PUSHES the chatom.voice definition onto chatom.extensions and binds
     * a real AttachmentProbe (FfprobeAttachmentProbe) over core's Null default. It
     * ships no migration; suites that upload voice re-bind FakeAttachmentProbe so no
     * ffprobe binary is needed.
     *
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            ChatomServiceProvider::class,
            WebhooksServiceProvider::class, BroadcastingServiceProvider::class,
            AttachmentsServiceProvider::class,
            PresenceServiceProvider::class,
            SearchServiceProvider::class,
            PollServiceProvider::class,
            ForumServiceProvider::class,
            VoiceServiceProvider::class,
        ];
    }

    /**
     * Wire the `testing` connection. Defaults to SQLite in-memory (the fast,
     * zero-dependency path every local/CI run uses). When DB_CONNECTION=pgsql is
     * present (the Postgres CI job), the suite runs against the real Postgres
     * service instead — proving the package's Postgres-first portability (D5).
     *
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        tap($app['config'], function ($config): void {
            $config->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
            $config->set('database.default', 'testing');
            $config->set('database.connections.testing', $this->databaseConnection());

            if (getenv('CHATOM_TEST_FORUM_CONNECTION') === 'forum_testing') {
                $forumDatabase = getenv('CHATOM_TEST_FORUM_DATABASE');
                $forumConnection = $this->databaseConnection();

                if (is_string($forumDatabase) && $forumDatabase !== '') {
                    $forumConnection['database'] = $forumDatabase;
                }

                TestDatabaseGuard::assertSafeForDestructiveWork($forumConnection);
                $config->set('database.connections.forum_testing', $forumConnection);
                $config->set('chatom-forum.connection', 'forum_testing');
            }
        });

        // VoiceServiceProvider binds the real FfprobeAttachmentProbe app-wide, which
        // would need an ffprobe binary (and real audio bytes) to run. The suite has
        // neither, so swap in the deterministic FakeAttachmentProbe: a Voice upload
        // gets a canned duration_ms and any other type passes through untouched —
        // keeping the whole suite (including the core attachment path) hermetic.
        $app->bind(AttachmentProbe::class, FakeAttachmentProbe::class);
    }

    /**
     * The `testing` connection config: a real Postgres connection from the DB_*
     * environment when DB_CONNECTION=pgsql, otherwise SQLite in-memory.
     *
     * @return array<string, mixed>
     */
    private function databaseConnection(): array
    {
        $config = TestDatabaseGuard::connectionConfigFromEnvironment();

        if (in_array($config['driver'] ?? '', ['pgsql', 'mysql'], true)) {
            TestDatabaseGuard::assertSafeForDestructiveWork($config);
        }

        return $config;
    }
}
