<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @return list<string> */
function dbTestEnvironmentArguments(string $engine, ?string $fast, ?string $tmpfs, string $postgresImage = 'postgres:18'): array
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
            'MYSQL_IMAGE' => 'mysql:9.7',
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
        '--health-interval=1s', '--health-timeout=3s', '--health-retries=90', 'postgres:18', ...$serverArguments,
    ]);
})->with([
    'unset knobs' => [null, null, [], []],
    'legacy DB_FAST=0' => ['0', null, [], []],
    'legacy DB_FAST=1' => [
        '1', null,
        ['--tmpfs', '/var/lib/postgresql:rw,mode=1777'],
        ['-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off'],
    ],
    'tmpfs with server durability defaults' => [
        '0', '1',
        ['--tmpfs', '/var/lib/postgresql:rw,mode=1777'], [],
    ],
    'disk with fast server arguments' => [
        '1', '0', [],
        ['-c', 'fsync=off', '-c', 'synchronous_commit=off', '-c', 'full_page_writes=off'],
    ],
    'disk with server durability defaults' => ['0', '0', [], []],
    'explicit tmpfs with fast server arguments' => [
        '1', '1',
        ['--tmpfs', '/var/lib/postgresql:rw,mode=1777'],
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

it('selects a writable bind mount user and propagates runner startup failures', function (string $securityOptions, string $expectedUser, int $startStatus = 0): void {
    $process = new Process([
        'bash', '--noprofile', '--norc', '-c', <<<'BASH'
set -euo pipefail
source "$1"
id() { if [[ "$1" == -u ]]; then printf '1001'; else printf '1002'; fi; }
docker() {
    case "$1" in
        image) return 0 ;;
        info) printf '%s\n' "$test_security_options" ;;
        create)
            while [[ "$1" != -u ]]; do shift; done
            [[ "$2" == "$expected_user" ]] || return 97
            printf '%s\n' owned-php-container
            ;;
        start) return "$test_start_status" ;;
        inspect) printf '0\n' ;;
        *) return 98 ;;
    esac
}
DB_NETWORK_ID=owned-network
DB_CONNECTION=pgsql
_db_php chatom-unit-php php vendor/bin/pest
BASH,
        'db-runner-user', dirname(__DIR__, 3).'/scripts/db-test-env.sh',
    ], dirname(__DIR__, 3), ['BASH_ENV' => false, 'test_security_options' => $securityOptions, 'expected_user' => $expectedUser, 'test_start_status' => (string) $startStatus]);
    $process->run();

    expect($process->getExitCode())->toBe($startStatus, $process->getErrorOutput());
})->with([
    'rootful retains host ownership' => ['["name=seccomp,profile=builtin","name=cgroupns"]', '1001:1002'],
    'rootless root maps to host ownership' => ['["name=seccomp,profile=builtin","name=rootless","name=cgroupns"]', '0:0'],
    'unrelated rootless label retains host ownership' => ['["name=seccomp,profile=rootless"]', '1001:1002'],
    'failed start cannot pass with an unstarted container exit code' => ['[]', '1001:1002', 7],
]);

it('does not start a PHP runner when Docker security options cannot be inspected', function (): void {
    $process = new Process([
        'bash', '--noprofile', '--norc', '-c', <<<'BASH'
set -euo pipefail
source "$1"
docker() {
    case "$1" in
        image) return 0 ;;
        info) return 3 ;;
        *) return 98 ;;
    esac
}
DB_NETWORK_ID=owned-network
DB_CONNECTION=pgsql
_db_php chatom-unit-php php vendor/bin/pest
BASH,
        'db-runner-user-failure', dirname(__DIR__, 3).'/scripts/db-test-env.sh',
    ], dirname(__DIR__, 3), ['BASH_ENV' => false]);
    $process->run();

    expect($process->getExitCode())->toBe(3);
});

it('cleans exactly the owned PHP and database IDs registered inside streaming subshells', function (): void {
    $process = new Process([
        'bash', '--noprofile', '--norc', '-c', <<<'BASH'
set -euo pipefail
source "$1"
removed_ids=()
network_removed=0
docker() {
    case "$1" in
        rm)
            [[ "$2" == -fv && ( "$3" == owned-database || "$3" == owned-php ) ]] || return 97
            removed_ids+=("$3")
            ;;
        network)
            [[ "$2" == rm && "$3" == owned-network ]] || return 97
            network_removed=1
            ;;
        *) return 98 ;;
    esac
}
ledger=$(mktemp)
DB_OWN_IDS_FILE="$ledger"
DB_NETWORK_ID=owned-network
_db_register_owned owned-database
(_db_register_owned owned-php)
[[ "${DB_OWN_IDS[*]}" == owned-database ]]
db_cleanup
[[ ! -e "$ledger" && -z "$DB_OWN_IDS_FILE" && -z "$DB_NETWORK_ID" && "${#DB_OWN_IDS[@]}" == 0 ]]
[[ "${removed_ids[*]}" == 'owned-database owned-php' && "$network_removed" == 1 ]]
BASH,
        'db-owned-subshell-cleanup', dirname(__DIR__, 3).'/scripts/db-test-env.sh',
    ], dirname(__DIR__, 3), ['BASH_ENV' => false, 'DB_KEEP' => '0']);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getErrorOutput())->toBe('');
});

it('shuts down only its disposable MySQL before removal and preserves kept engines', function (string $keep): void {
    $process = new Process([
        'bash', '--noprofile', '--norc', '-c', <<<'BASH'
set -euo pipefail
source "$1"
shutdown_seen=0
removed_ids=()
docker() {
    case "$1" in
        exec)
            [[ "$DB_KEEP" == 0 && "$4" == owned-mysql && "$5" == mysqladmin && "$*" == *' -h 127.0.0.1 -uroot shutdown' ]] || return 97
            shutdown_seen=1
            ;;
        rm)
            if [[ "$3" == owned-mysql ]]; then [[ "$DB_KEEP" == 0 && "$shutdown_seen" == 1 ]] || return 97; fi
            removed_ids+=("$3")
            ;;
        network) [[ "$DB_KEEP" == 0 ]] || return 97 ;;
        *) return 98 ;;
    esac
}
DB_NETWORK_ID=owned-network
DB_ENGINE_IDS[mysql]=owned-mysql
if [[ "$DB_KEEP" == 0 ]]; then _db_register_owned owned-mysql; fi
_db_register_owned owned-php
db_cleanup
[[ "$shutdown_seen" == "$((1 - DB_KEEP))" ]]
if [[ "$DB_KEEP" == 0 ]]; then
    [[ "${removed_ids[*]}" == 'owned-mysql owned-php' ]]
else
    [[ "${removed_ids[*]}" == owned-php ]]
fi
BASH,
        'db-mysql-owned-shutdown', dirname(__DIR__, 3).'/scripts/db-test-env.sh',
    ], dirname(__DIR__, 3), ['BASH_ENV' => false, 'DB_KEEP' => $keep]);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getErrorOutput())->toBe('');
})->with(['disposable' => ['0'], 'kept' => ['1']]);

it('uses local TCP for every MySQL setup query independently of the image socket path', function (): void {
    $process = new Process([
        'bash', '--noprofile', '--norc', '-c', <<<'BASH'
set -euo pipefail
source "$1"
date() { printf '123'; }
docker() {
    case "$1" in
        network) printf '%s\n' owned-network ;;
        run) printf '%s\n' owned-mysql-container ;;
        inspect) printf '%s\n' healthy ;;
        exec)
            if [[ "$*" == *' mysqladmin '* ]]; then return 0; fi
            [[ "$*" == *' mysql -h 127.0.0.1 -uroot '* ]] || return 97
            printf 'mysql-tcp-query\n'
            ;;
        rm) return 0 ;;
        *) return 98 ;;
    esac
}
db_setup mysql
db_cleanup
BASH,
        'db-mysql-local-tcp', dirname(__DIR__, 3).'/scripts/db-test-env.sh',
    ], dirname(__DIR__, 3), ['BASH_ENV' => false, 'DB_KEEP' => '0', 'DB_PARALLEL' => '2']);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(substr_count($process->getOutput(), 'mysql-tcp-query'))->toBe(3);
});

it('selects MySQL tmpfs independently of server durability and preserves legacy arguments', function (?string $fast, ?string $tmpfs, array $mount, array $serverArguments): void {
    expect(dbTestEnvironmentArguments('mysql', $fast, $tmpfs))->toBe([
        'run', '-d', '--network', 'unit-network', '--network-alias', 'mysql', ...$mount,
        '-e', 'MYSQL_DATABASE=chatom_unit_test', '-e', 'MYSQL_USER=chatom', '-e', 'MYSQL_PASSWORD=unit password',
        '-e', 'MYSQL_ROOT_PASSWORD=design_root', '--health-cmd=mysqladmin ping -h 127.0.0.1 -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --silent',
        '--health-interval=1s', '--health-timeout=3s', '--health-retries=90', 'mysql:9.7', '--log-bin-trust-function-creators=1', ...$serverArguments,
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
