<?php

declare(strict_types=1);

namespace Chatom\Tests\Feature\Testkit;

use Chatom\Channels\Models\Channel;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\PackageTestCase;
use Closure;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDO;
use PHPUnit\Framework\Attributes\Depends;

final class PackageSchemaReuseTest extends PackageTestCase
{
    use RefreshDatabase;

    private ?Closure $afterRollback = null;

    protected function beforeRefreshingDatabase(): void
    {
        $this->beforeApplicationDestroyed(function (): void {
            if ($this->afterRollback !== null) {
                ($this->afterRollback)();
            }
        });
    }

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    protected function databaseConnection(): array
    {
        return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true];
    }

    /** @return array{pdo: PDO, schema_version: int, channel_id: string} */
    public function test_writes_inside_the_first_refresh_database_transaction(): array
    {
        $connection = $this->application()->make('db')->connection();
        self::assertGreaterThan(0, $connection->transactionLevel());
        $channel = Channel::query()->create([
            'type' => 'messaging', 'created_by_type' => 'user',
            'created_by_id' => '0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e01',
        ]);
        self::assertSame(1, Channel::query()->whereKey($channel->getKey())->count());

        return [
            'pdo' => $connection->getPdo(),
            'schema_version' => (int) $connection->getPdo()->query('PRAGMA schema_version')->fetchColumn(),
            'channel_id' => (string) $channel->getKey(),
        ];
    }

    /** @param array{pdo: PDO, schema_version: int, channel_id: string} $previous */
    #[Depends('test_writes_inside_the_first_refresh_database_transaction')]
    public function test_reuses_the_schema_after_teardown_but_rolls_back_the_previous_test_rows(array $previous): void
    {
        $connection = $this->application()->make('db')->connection();

        self::assertSame($previous['pdo'], $connection->getPdo());
        self::assertSame($previous['schema_version'], (int) $connection->getPdo()->query('PRAGMA schema_version')->fetchColumn());
        self::assertGreaterThan(0, $connection->transactionLevel());
        self::assertFalse(Channel::query()->whereKey($previous['channel_id'])->exists());

        $channel = Channel::query()->create([
            'type' => 'messaging', 'created_by_type' => 'user',
            'created_by_id' => '0199e7a2-6c1e-7b3a-9f4e-2d5c8a1b3e01',
        ]);
        self::assertSame(1, Channel::query()->whereKey($channel->getKey())->count());
    }

    /** @return array{pdo: PDO, schema_version: int, missing_migration: string} */
    #[Depends('test_reuses_the_schema_after_teardown_but_rolls_back_the_previous_test_rows')]
    public function test_leaves_a_stale_journal_on_the_retained_connection_after_rollback(): array
    {
        $connection = $this->application()->make('db')->connection();
        $pdo = $connection->getPdo();
        $migrations = $this->application()->make(Migrator::class)->getRepository()->getRan();
        self::assertNotEmpty($migrations);
        self::assertGreaterThan(0, $connection->transactionLevel());
        $migration = $migrations[0];

        // The hook registers before RefreshDatabase, so Testbench runs the rollback before this fixture.
        $this->afterRollback = static function () use ($pdo, $migration): void {
            self::assertFalse($pdo->inTransaction());
            $delete = $pdo->prepare('delete from migrations where migration = ?');
            $delete->execute([$migration]);
            self::assertSame(1, $delete->rowCount());
        };

        return [
            'pdo' => $pdo,
            'schema_version' => (int) $pdo->query('PRAGMA schema_version')->fetchColumn(),
            'missing_migration' => $migration,
        ];
    }

    /** @param array{pdo: PDO, schema_version: int, missing_migration: string} $previous */
    #[Depends('test_leaves_a_stale_journal_on_the_retained_connection_after_rollback')]
    public function test_rebuilds_the_schema_when_the_retained_journal_is_stale(array $previous): void
    {
        $connection = $this->application()->make('db')->connection();

        self::assertTrue(
            $connection->getPdo() !== $previous['pdo']
            || (int) $connection->getPdo()->query('PRAGMA schema_version')->fetchColumn() > $previous['schema_version'],
            'A stale migration journal must trigger a schema rebuild.',
        );
        self::assertContains($previous['missing_migration'], $this->application()->make(Migrator::class)->getRepository()->getRan());
        self::assertGreaterThan(0, $connection->transactionLevel());
        self::assertSame(0, Channel::query()->count());
    }
}
