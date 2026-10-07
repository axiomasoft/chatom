<?php

declare(strict_types=1);

use Chatom\Tests\Support\Performance\PlanAssert;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\ExpectationFailedException;

it('requires the expected leading filter column in the named PostgreSQL index condition', function (string $condition, bool $expected): void {
    $json = json_encode([['Plan' => ['Node Type' => 'Index Scan', 'Index Name' => 'test_idx', 'Index Cond' => $condition]]]);
    expect(PlanAssert::pgServes($json, 'test_idx', 'filter', 'channel_id'))->toBe($expected);
})->with([
    ['(channel_id = $1)', true], ['("m"."channel_id" = $1)', true],
    ['(position > 12)', false], ['(other_channel_id = $1)', false], ['', false],
]);

it('does not accept MySQL scans or another naturally chosen index', function (string $key, string $access, bool $expected): void {
    $json = json_encode(['query_block' => ['table' => ['table_name' => 'messages', 'key' => $key, 'access_type' => $access]]]);
    expect(PlanAssert::mysqlServes($json, 'messages', 'history_idx'))->toBe($expected);
})->with([['history_idx', 'ref', true], ['history_idx', 'ALL', false], ['history_idx', 'index', false], ['other_idx', 'range', false]]);

it('fails a natural MySQL scan after exactly one EXPLAIN of unchanged owner SQL', function (): void {
    $sql = 'select * from `messages` where `channel_id` = ?';
    $db = Mockery::mock(Connection::class);
    $db->shouldReceive('select')->once()->with('ANALYZE TABLE `messages`')->andReturn([]);
    $db->shouldReceive('statement')->once()->with('SET SESSION explain_json_format_version = 1')->andReturnTrue();
    $db->shouldReceive('selectOne')->once()->with('EXPLAIN FORMAT=JSON '.$sql, ['channel'])
        ->andReturn((object) ['EXPLAIN' => json_encode(['table' => ['table_name' => 'messages', 'access_type' => 'ALL']])]);
    DB::swap($db);

    try {
        expect(fn () => PlanAssert::mysqlChoice($sql, ['channel'], 'messages', 'history_idx', 'filter'))
            ->toThrow(ExpectationFailedException::class, 'natural choice');
    } finally {
        Mockery::close();
        DB::clearResolvedInstance('db');
    }
});
