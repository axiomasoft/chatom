<?php

declare(strict_types=1);

use Chatom\Testkit\Internal\Services\QueryTrace;

it('lists plain and parenthesised union selects and nothing else', function (): void {
    $row = static fn (string $sql): array => ['sql' => $sql, 'bindings' => [], 'time_ms' => 0.0];
    $trace = new QueryTrace([
        $row(' SELECT * from a'),
        $row('(select * from b where x = ?) union all (select * from b where y = ?)'),
        $row('insert into a (id) values (?)'),
        $row('update a set id = ? where id in (select id from b)'),
    ]);

    expect(array_column($trace->selects(), 'sql'))->toBe([
        ' SELECT * from a',
        '(select * from b where x = ?) union all (select * from b where y = ?)',
    ]);
});
