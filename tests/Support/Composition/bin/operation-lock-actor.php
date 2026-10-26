<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\ChatomServiceProvider;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$payload = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$case = new class('operation-lock-actor') extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class];
    }

    public function boot(): void
    {
        $this->createApplication();
    }
};
$case->boot();
config(['database.connections.testing' => $payload['connection'], 'database.default' => 'testing']);
DB::purge('testing');
$space = (new Space)->id('lock-proof')->connection('testing')->tablePrefix($payload['prefix'])->idStrategy($payload['strategy']);

if ($payload['mapped']) {
    $space->tables(['channels' => $payload['table']]);
}
app()->instance(SpaceRegistry::class, new SpaceRegistry([...app(SpaceRegistry::class)->all(), 'lock-proof' => $space]));
$driver = DB::connection()->getDriverName();

if ($driver === 'pgsql') {
    DB::statement("set lock_timeout = '10s'");
    DB::statement('set enable_seqscan = '.($payload['access'] === 'index' ? 'off' : 'on'));
    DB::statement('set enable_indexscan = '.($payload['access'] === 'index' ? 'on' : 'off'));
    DB::statement('set enable_bitmapscan = '.($payload['access'] === 'index' ? 'on' : 'off'));
} else {
    DB::statement('set session innodb_lock_wait_timeout = 10');
    DB::statement("set optimizer_switch = 'index_merge=".($payload['access'] === 'index' ? 'on' : 'off')."'");
}
$id = $driver === 'pgsql' ? DB::selectOne('select pg_backend_pid() as id')->id : DB::selectOne('select connection_id() as id')->id;
echo json_encode(['started' => $id])."\n";
flush();
DB::listen(function (QueryExecuted $query) use ($payload): void {
    if (str_contains($query->sql, $payload['table']) && str_contains(strtolower($query->sql), 'for update')) {
        echo json_encode(['locked' => $query->bindings])."\n";
        flush();
    }
});

try {
    DB::transaction(fn () => app(MessageReadLocks::class)->forTransaction(SpaceId::from('lock-proof'), array_map(ChannelId::from(...), $payload['ids'])));
    echo json_encode(['done' => true])."\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage());
    exit(1);
}
