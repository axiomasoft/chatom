<?php

declare(strict_types=1);

require __DIR__.'/bootstrap.php';

use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Services\ConnectionSpaceTransactions;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationTransactions;
use Illuminate\Database\DatabaseTransactionsManager;

// P03 renames Panel to Space. Alias uses the real current implementation of connectionName(), no fake connection.
class_alias(Chatom\Panels\Panel::class, 'Chatom\\Spaces\\Space');
$db = databaseManager();
$driver = $argv[1] ?? 'sqlite';
$connection = $db->connection($driver);
isolated($connection);
$connection->setTransactionManager(new DatabaseTransactionsManager);
$space = new Chatom\Spaces\Space(id: 'a-space-not-a-connection', connection: $driver, frozen: true);
$definitions = new class($space) implements SpaceDefinitions {
    public function __construct(private Chatom\Spaces\Space $space) {}
    public function get(SpaceId $space): Chatom\Spaces\Space { demand($this->has($space), 'Unknown space'); return $this->space; }
    public function has(SpaceId $space): bool { return $space->value === 'a-space-not-a-connection'; }
    public function all(): array { return [$this->space]; }
    public function default(): Chatom\Spaces\Space { return $this->space; }
};
$adapter = new ConnectionSpaceTransactions($definitions, $db);
demand($adapter instanceof SpaceTransactions && $adapter instanceof OperationTransactions, 'Dual port load failed');
$id = SpaceId::from('a-space-not-a-connection');
$seen = [];
$callback = static function (string $name) use (&$seen): Closure { return static function () use (&$seen, $name): void { $seen[] = $name; }; };
$adapter->run($id, function () use ($adapter, $id, $driver, &$seen, $callback): void {
    $adapter->afterCommit($id, $callback('space'));
    $adapter->afterCommitOnConnection($driver, $callback('connection'));
    try {
        $adapter->run($id, function () use ($adapter, $id, $driver, $callback): void {
            $adapter->afterCommit($id, $callback('discard-space'));
            $adapter->afterCommitOnConnection($driver, $callback('discard-connection'));
            throw new RuntimeException('rollback-savepoint');
        });
    } catch (RuntimeException $e) { demand($e->getMessage() === 'rollback-savepoint', $e->getMessage()); }
    demand($seen === [], 'Callback ran before outer commit');
});
demand($seen === ['space', 'connection'], 'Nested rollback did not discard callbacks');
demand($adapter->level($driver) === 0, 'Leaked transaction');
demand($db->getDefaultConnection() === 'unrelated_default', 'Changed default connection');
try {
    $adapter->transaction($driver, function () use ($adapter, $id, $driver, $callback): void {
        $adapter->afterCommit($id, $callback('discard-outer-space'));
        $adapter->afterCommitOnConnection($driver, $callback('discard-outer-connection'));
        throw new RuntimeException('rollback-outer');
    });
} catch (RuntimeException $e) { demand($e->getMessage() === 'rollback-outer', $e->getMessage()); }
demand($seen === ['space', 'connection'], 'Outer rollback did not discard callbacks');
$adapter->afterCommit($id, $callback('immediate'));
demand($seen === ['space', 'connection', 'immediate'], 'No-tx callback failed');
echo "{$driver}: real dual-port adapter, outer commit/rollback, nested rollback, explicit routing, immediate callback OK\n";
