<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @return list<string> */
function dbTestEnvironmentArguments(string $engine, ?string $fast, ?string $tmpfs, string $postgresImage = 'postgres:17'): array
{
    $directory = sys_get_temp_dir().'/chatom-db-test-env-'.getmypid().'-'.bin2hex(random_bytes(8));
    $filesystem = new Filesystem;
    $filesystem->mkdir($directory, 0700);

    try {
        $process = new Process([
            'bash', '--noprofile', '--norc', '-c', <<<'BASH'
set -euo pipefail
capture="$2"
# Only the fake function can handle Docker calls; no external programs are available.
PATH="${capture%/*}"
docker() {
    printf '%s\0' "$@" >> "$capture"
    printf '%s\n' fake-container-id
}
source "$1"
DB_NETWORK_ID=unit-network
DB_DATABASE=chatom_unit_test
DB_USERNAME=chatom
DB_PASSWORD='unit password'
_db_start "$3"
[[ "${DB_ENGINE_IDS[$3]}" == fake-container-id ]]
BASH,
            'db-test-environment', dirname(__DIR__, 3).'/scripts/db-test-env.sh', $directory.'/argv', $engine,
        ], dirname(__DIR__, 3), [
            'BASH_ENV' => false,
            'DB_FAST' => $fast ?? false,
            'DB_TMPFS' => $tmpfs ?? false,
            'DB_KEEP' => '0',
            'PG_IMAGE' => $postgresImage,
            'MYSQL_IMAGE' => 'mysql:8.4',
        ]);
        $process->run();

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

        return explode("\0", rtrim($filesystem->readFile($directory.'/argv'), "\0"));
    } finally {
        $filesystem->remove($directory);
    }
}

it('selects PostgreSQL tmpfs independently of server durability and preserves legacy arguments', function (?string $fast, ?string $tmpfs, array $mount, array $serverArguments): void {
    expect(dbTestEnvironmentArguments('pgsql', $fast, $tmpfs))->toBe([
        'run', '-d', '--network', 'unit-network', '--network-alias', 'postgres', ...$mount,
        '-e', 'POSTGRES_DB=chatom_unit_test', '-e', 'POSTGRES_USER=chatom', '-e', 'POSTGRES_PASSWORD=unit password',
        '--health-cmd=pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"',
        '--health-interval=1s', '--health-timeout=3s', '--health-retries=90', 'postgres:17', ...$serverArguments,
    ]);
})->with([
    'unset knobs' => [null, null, [], []],
    'legacy DB_FAST=0' => ['0', null, [], []],
    'legacy DB_FAST=1' => [
        '1', null,
        ['--tmpfs', '/var/lib/postgresql/data:rw,mode=1777'],
        ['-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off'],
    ],
    'tmpfs with server durability defaults' => [
        '0', '1',
        ['--tmpfs', '/var/lib/postgresql/data:rw,mode=1777'], [],
    ],
    'disk with fast server arguments' => [
        '1', '0', [],
        ['-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off'],
    ],
    'disk with server durability defaults' => ['0', '0', [], []],
    'explicit tmpfs with fast server arguments' => [
        '1', '1',
        ['--tmpfs', '/var/lib/postgresql/data:rw,mode=1777'],
        ['-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off'],
    ],
]);

it('mounts the PostgreSQL 18 and newer data parent while keeping server knobs independent', function (string $image, ?string $fast, ?string $tmpfs, array $mount, array $serverArguments): void {
    expect(dbTestEnvironmentArguments('pgsql', $fast, $tmpfs, $image))->toBe([
        'run', '-d', '--network', 'unit-network', '--network-alias', 'postgres', ...$mount,
        '-e', 'POSTGRES_DB=chatom_unit_test', '-e', 'POSTGRES_USER=chatom', '-e', 'POSTGRES_PASSWORD=unit password',
        '--health-cmd=pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"',
        '--health-interval=1s', '--health-timeout=3s', '--health-retries=90', $image, ...$serverArguments,
    ]);
})->with([
    'PG18 fast defaults' => ['postgres:18', '1', null, ['--tmpfs', '/var/lib/postgresql:rw,mode=1777'], ['-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off']],
    'PG18 minor alpine with durability' => ['postgres:18.6-alpine', '0', '1', ['--tmpfs', '/var/lib/postgresql:rw,mode=1777'], []],
    'PG19 registry and digest' => ['registry.example:5000/library/postgres:19@sha256:0123456789abcdef', '0', '1', ['--tmpfs', '/var/lib/postgresql:rw,mode=1777'], []],
    'untagged registry port is not mistaken for PG18+' => ['registry.example:5000/library/postgres@sha256:0123456789abcdef', '0', '1', ['--tmpfs', '/var/lib/postgresql/data:rw,mode=1777'], []],
    'PG18 disk' => ['postgres:18', '1', '0', [], ['-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off']],
]);

it('prints the owned server startup log before an unhealthy setup fails', function (): void {
    $process = new Process([
        'bash', '--noprofile', '--norc', '-c', <<<'BASH'
set -euo pipefail
source "$1"
docker() {
    case "$1" in
        inspect) printf '%s\n' unhealthy ;;
        logs)
            [[ "$2" == owned-pg-container ]] || return 99
            printf '%s\n' 'simulated PostgreSQL startup failure'
            ;;
        *) return 98 ;;
    esac
}
DB_ENGINE_IDS[pgsql]=owned-pg-container
_db_wait pgsql
BASH,
        'db-startup-diagnostic', dirname(__DIR__, 3).'/scripts/db-test-env.sh',
    ], dirname(__DIR__, 3), ['BASH_ENV' => false]);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('pgsql', 'owned-pg-container', 'unhealthy', 'simulated PostgreSQL startup failure');
});

it('selects MySQL tmpfs independently of server durability and preserves legacy arguments', function (?string $fast, ?string $tmpfs, array $mount, array $serverArguments): void {
    expect(dbTestEnvironmentArguments('mysql', $fast, $tmpfs))->toBe([
        'run', '-d', '--network', 'unit-network', '--network-alias', 'mysql', ...$mount,
        '-e', 'MYSQL_DATABASE=chatom_unit_test', '-e', 'MYSQL_USER=chatom', '-e', 'MYSQL_PASSWORD=unit password',
        '-e', 'MYSQL_ROOT_PASSWORD=design_root', '--health-cmd=mysqladmin ping -h 127.0.0.1 -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --silent',
        '--health-interval=1s', '--health-timeout=3s', '--health-retries=90', 'mysql:8.4', '--log-bin-trust-function-creators=1', ...$serverArguments,
    ]);
})->with([
    'unset knobs' => [null, null, [], []],
    'legacy DB_FAST=0' => ['0', null, [], []],
    'legacy DB_FAST=1' => [
        '1', null,
        ['--tmpfs', '/var/lib/mysql:rw,mode=1777'],
        ['--innodb-flush-log-at-trx-commit=0', '--sync-binlog=0', '--skip-log-bin', '--innodb-doublewrite=0'],
    ],
    'tmpfs with server durability defaults' => [
        '0', '1',
        ['--tmpfs', '/var/lib/mysql:rw,mode=1777'], [],
    ],
    'disk with fast server arguments' => [
        '1', '0', [],
        ['--innodb-flush-log-at-trx-commit=0', '--sync-binlog=0', '--skip-log-bin', '--innodb-doublewrite=0'],
    ],
    'disk with server durability defaults' => ['0', '0', [], []],
    'explicit tmpfs with fast server arguments' => [
        '1', '1',
        ['--tmpfs', '/var/lib/mysql:rw,mode=1777'],
        ['--innodb-flush-log-at-trx-commit=0', '--sync-binlog=0', '--skip-log-bin', '--innodb-doublewrite=0'],
    ],
]);
