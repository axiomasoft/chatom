<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

pest()->group('database-free');

test('golden rename maps apply cumulatively and verify the resulting fixtures without writes', function (): void {
    $directory = sys_get_temp_dir().'/chatom-golden-map-'.bin2hex(random_bytes(8));
    mkdir($directory.'/rest', 0777, true);
    mkdir($directory.'/schema', 0777, true);
    $map = [
        'schema' => 'chatom-golden-rename-map/v1',
        'keys' => ['legacy_scope' => 'scope', 'legacy_scope_id' => 'scope', 'before' => 'result'],
        'values' => ['legacy-kind' => 'current-kind', 'legacy_index' => 'current_index'],
        'tables' => ['legacy_table' => 'current_table'],
        'columns' => ['legacy_scope_id' => 'scope'],
        'routes' => ['legacy.route' => 'current.route'],
        'event_types' => [],
    ];
    $writeMap = function () use ($directory, &$map): void {
        file_put_contents($directory.'/rename-map.json', json_encode($map, JSON_THROW_ON_ERROR));
    };
    $run = function (string $command) use ($directory): Process {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/golden.php', $command, '--dir='.$directory], env: ['CI' => false]);
        $process->run();

        return $process;
    };

    try {
        $writeMap();
        file_put_contents($directory.'/manifest.json', json_encode(['rest' => ['exempt' => (object) []]], JSON_THROW_ON_ERROR));
        file_put_contents($directory.'/rest/legacy.route.success.json', '{"legacy_scope":"legacy-kind","nested":{"legacy_scope_id":"x"},"before":[{"message_id":"<id:1>"}],"members":[{"id":"<id:2>"}],"messages":[{"id":"<id:1>","body":"Actor <id:2>"}]}');
        file_put_contents($directory.'/schema/test.json', '{"table_name":"legacy_table","column_name":"legacy_scope_id","indexdef":"CREATE INDEX legacy_index ON legacy_table (legacy_scope_id)","columns":[{"table_name":"legacy_table","column_name":"legacy_scope_id"},{"table_name":"legacy_table","column_name":"middle"}]}');

        $unapplied = $run('check-map');
        expect($unapplied->isSuccessful())->toBeFalse();
        expect($unapplied->getErrorOutput())->toContain('Unapplied rename-map entry');
        expect($run('apply-map')->isSuccessful())->toBeTrue();
        $fixture = $directory.'/rest/current.route.success.json';
        expect(is_file($fixture))->toBeTrue();
        $before = file_get_contents($fixture);
        $identities = json_decode($before, true, flags: JSON_THROW_ON_ERROR);
        expect($identities['members'][0]['id'])->toBe('<id:1>')
            ->and($identities['messages'][0]['id'])->toBe('<id:2>')
            ->and($identities['result'][0]['message_id'])->toBe('<id:2>')
            ->and($identities['messages'][0]['body'])->toBe('Actor <id:1>');
        $verified = $run('check-map');
        expect($verified->isSuccessful())->toBeTrue($verified->getErrorOutput());
        expect(file_get_contents($fixture))->toBe($before);
        $schema = json_decode((string) file_get_contents($directory.'/schema/test.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($schema['indexdef'])->toBe('CREATE INDEX current_index ON current_table (scope)');
        expect(array_column($schema['columns'], 'column_name'))->toBe(['middle', 'scope']);

        $map['values']['x'] = 'y';
        $writeMap();
        $cumulative = $run('apply-map');
        expect($cumulative->isSuccessful())->toBeTrue($cumulative->getErrorOutput());
        expect($run('check-map')->isSuccessful())->toBeTrue();
        $once = file_get_contents($fixture);
        expect($run('apply-map')->isSuccessful())->toBeTrue();
        expect(file_get_contents($fixture))->toBe($once);
        $ci = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/golden.php', 'apply-map', '--dir='.$directory], env: ['CI' => 'true']);
        $ci->run();
        expect($ci->isSuccessful())->toBeFalse();
        expect($ci->getErrorOutput())->toContain('Golden writing is forbidden in CI');
        $map['values']['absent-old'] = 'absent-new';
        $writeMap();
        $dead = $run('check-map');
        expect($dead->isSuccessful())->toBeFalse();
        expect($dead->getErrorOutput())->toContain('Dead rename-map entry values.absent-old');
        unset($map['values']['absent-old']);
        $writeMap();
        file_put_contents($fixture, '{"legacy_scope":"x","scope":"y"}');
        $collision = $run('apply-map');
        expect($collision->isSuccessful())->toBeFalse();
        expect($collision->getErrorOutput())->toContain('Rename key collision');
    } finally {
        foreach (glob($directory.'/*/*') as $file) {
            unlink($file);
        }
        foreach (glob($directory.'/*') as $file) {
            is_dir($file) ? rmdir($file) : unlink($file);
        }
        rmdir($directory);
    }
});
