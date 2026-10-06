<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Bench\Console\Concerns\ResolvesRun;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Names;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use Throwable;

/** `bench:explain`: natural-choice plans (no planner switches) of the owner queries on the seeded database. */
final class ExplainCommand extends Command
{
    use ResolvesRun;

    protected $signature = 'bench:explain {--tier=ci}';

    protected $description = 'EXPLAIN the owner queries on the seeded dataset and print the index each one picks';

    public function handle(SpaceDefinitions $spaces, SpaceTransactions $transactions): int
    {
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
            'channels of a user' => ["select channel_id from {$members} where user_type = 'user' and user_id = ? and left_at is null", [$layout->actorId()]],
            'roster page' => ["select * from {$members} where channel_id = ? order by id limit 50", [$hot]],
            'outbox due' => ["select * from {$space->table('outbox')} where status in ('open', 'pending') and available_at <= now() order by available_at limit 100", []],
        ];
        $report = [];

        foreach ($queries as $name => [$sql, $bindings]) {
            try {
                /** @var array<string, mixed> $plan */
                $plan = json_decode((string) $db->selectOne('explain (format json) '.$sql, $bindings)->{'QUERY PLAN'}, true, 64, JSON_THROW_ON_ERROR)[0]['Plan'];
                $indexes = $this->indexes($plan);
                $report[$name] = ['nodes' => $this->nodes($plan), 'indexes' => $indexes];
                $this->line(sprintf('%-24s %s', $name, $indexes === [] ? 'NO INDEX ('.implode(' > ', $report[$name]['nodes']).')' : implode(', ', $indexes)));
            } catch (Throwable $e) {
                $this->components->error($name.': '.$e->getMessage());
            }
        }

        file_put_contents($this->resultsDir().'/explain-'.$tier->name.'.json', json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<string>
     */
    private function indexes(array $plan): array
    {
        $found = isset($plan['Index Name']) ? [(string) $plan['Index Name']] : [];

        foreach ((array) ($plan['Plans'] ?? []) as $child) {
            $found = [...$found, ...$this->indexes($child)];
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<string>
     */
    private function nodes(array $plan): array
    {
        $nodes = [(string) $plan['Node Type']];

        foreach ((array) ($plan['Plans'] ?? []) as $child) {
            $nodes = [...$nodes, ...$this->nodes($child)];
        }

        return $nodes;
    }
}
