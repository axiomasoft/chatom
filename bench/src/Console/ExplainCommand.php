<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Console\Concerns\ResolvesRun;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Results\Values;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/** `bench:explain`: natural-choice plans (no planner switches) of the owner queries on the seeded database. */
final class ExplainCommand extends Command
{
    use ResolvesRun;

    protected $signature = 'bench:explain {--tier=ci} {--catalog : Full owner catalog via the isolated repository test harness}';

    protected $description = 'EXPLAIN the owner queries on the seeded dataset and print the index each one picks';

    public function handle(SpaceDefinitions $spaces, SpaceTransactions $transactions): int
    {
        if ((bool) $this->option('catalog')) {
            if (Values::string($this->option('tier')) !== 'ci' || getenv('DB_CONNECTION') !== 'pgsql' || ! str_ends_with(Values::environment('DB_DATABASE', ''), '_test')) {
                $this->components->error('The nightly owner catalog requires tier=ci and an isolated PostgreSQL *_test database.');

                return self::FAILURE;
            }
            $root = dirname(__DIR__, 3);
            $process = new Process([PHP_BINARY, $root.'/vendor/bin/pest', $root.'/tests/Performance/QueryPlan/NaturalChoiceReportTest.php'], $root, ['BENCH_EXPLAIN_CATALOG' => '1']);
            $process->setTimeout(600);
            $process->run(function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });

            return $process->getExitCode() ?? self::FAILURE;
        }
        $space = $spaces->get(SpaceId::from(Names::SPACE_A));
        $db = $transactions->connection($space->spaceId());

        if ($db->getDriverName() !== 'pgsql') {
            $this->components->warn('EXPLAIN (FORMAT JSON) of the natural choice is PostgreSQL-only.');

            return self::SUCCESS;
        }

        $tier = $this->tier();
        $layout = new Layout($tier, $this->seedOf($tier));
        $hot = $layout->channelId(Names::HOT_CHANNEL);
        $messages = $space->table('messages');
        $members = $space->table('members');
        $queries = [
            'history by position' => ["select * from {$messages} where channel_id = ? order by position desc, id desc limit 50", [$hot]],
            'unread after position' => ["select count(*) from {$messages} where channel_id = ? and position > ?", [$hot, $tier->hotMessages - 1000]],
            'channels of a user' => ["select channel_id from {$members} where actor_type = 'user' and actor_id = ? and left_at is null", [$layout->actorId()]],
            'roster page' => ["select * from {$members} where channel_id = ? order by id limit 50", [$hot]],
            'outbox due' => ["select * from {$space->table('outbox')} where status in ('open', 'pending') and available_at <= now() order by available_at limit 100", []],
        ];
        $report = [];
        $failed = false;

        foreach ($queries as $name => [$sql, $bindings]) {
            try {
                /** @var array<string, mixed> $plan */
                $row = $db->selectOne('explain (format json) '.$sql, $bindings);

                if (! is_object($row)) {
                    throw new RuntimeException('Missing PostgreSQL EXPLAIN row.');
                }
                $decoded = json_decode(Values::string(get_object_vars($row)['QUERY PLAN']), true, 64, JSON_THROW_ON_ERROR);

                if (! is_array($decoded)) {
                    throw new RuntimeException('Invalid PostgreSQL EXPLAIN JSON.');
                }
                $first = Values::record($decoded[0]);
                $plan = Values::record($first['Plan']);
                $indexes = $this->indexes($plan);
                $report[$name] = ['nodes' => $this->nodes($plan), 'indexes' => $indexes];
                $this->line(sprintf('%-24s %s', $name, $indexes === [] ? 'NO INDEX ('.implode(' > ', $report[$name]['nodes']).')' : implode(', ', $indexes)));
            } catch (Throwable $e) {
                $failed = true;
                $this->components->error($name.': '.$e->getMessage());
            }
        }

        file_put_contents($this->resultsDir().'/explain-'.$tier->name.'.json', json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<string>
     */
    private function indexes(array $plan): array
    {
        $found = isset($plan['Index Name']) ? [Values::string($plan['Index Name'])] : [];

        foreach ((array) ($plan['Plans'] ?? []) as $child) {
            $found = [...$found, ...$this->indexes(Values::record($child))];
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<string>
     */
    private function nodes(array $plan): array
    {
        $nodes = [Values::string($plan['Node Type'])];

        foreach ((array) ($plan['Plans'] ?? []) as $child) {
            $nodes = [...$nodes, ...$this->nodes(Values::record($child))];
        }

        return $nodes;
    }
}
