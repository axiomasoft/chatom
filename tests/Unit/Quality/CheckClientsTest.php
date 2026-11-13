<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** @return list<string> */
function checkClientsCommands(string $mode): array
{
    $directory = sys_get_temp_dir().'/chatom-check-clients-'.bin2hex(random_bytes(6));
    $filesystem = new Filesystem;
    $filesystem->mkdir($directory, 0700);
    $record = $directory.'/argv';
    file_put_contents($directory.'/pnpm', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($record)."\n");
    file_put_contents($directory.'/node', "#!/bin/sh\nprintf 'node %s\\n' \"\$*\" >> ".escapeshellarg($record)."\n");
    chmod($directory.'/pnpm', 0700);
    chmod($directory.'/node', 0700);

    try {
        $process = new Process(['bash', dirname(__DIR__, 3).'/scripts/check-clients.sh', ...($mode === 'full' ? [] : ['--after-quality'])], dirname(__DIR__, 3), [
            'PATH' => $directory.':'.getenv('PATH'),
            'BASH_ENV' => false,
        ]);
        $process->mustRun();

        return array_values(array_filter(explode("\n", (string) file_get_contents($record))));
    } finally {
        $filesystem->remove($directory);
    }
}

it('runs the whole client gate unless package quality already passed', function (): void {
    $full = checkClientsCommands('full');
    $after = checkClientsCommands('after-quality');

    expect($full)->toContain('install --frozen-lockfile', '-r --if-present build', '-r lint', 'typecheck', 'test', 'lint:packages')
        ->and($after)->toContain(
            'generate:wire --check',
            '--filter ./apps/playground build',
            '--filter ./apps/playground --filter ./examples/acme-badge test',
            'size',
        )
        ->and($after)->not->toContain('install --frozen-lockfile', '-r --if-present build', '-r lint', 'typecheck', 'test', 'lint:packages');
});

it('refuses an unknown client-gate mode', function (): void {
    $process = new Process(['bash', dirname(__DIR__, 3).'/scripts/check-clients.sh', '--fast'], dirname(__DIR__, 3));
    $process->run();

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('--fast');
});
