<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;

it('orders default baseline files before the forum companion steps', function (): void {
    $root = dirname(__DIR__, 3);
    $files = app('migrator')->getMigrationFiles(app('migrator')->paths());
    $default = array_filter($files, static fn (string $path): bool => str_starts_with($path, $root.'/packages/'));
    expect($default)->toHaveCount(17);
    $expected = array_map(static fn ($step): string => $step->migration, app(CompiledSchema::class)->plan('default'));
    expect(array_keys($default))->toBe($expected);
    $forum = array_filter(app(CompiledSchema::class)->plan('forum'), static fn ($step): bool => $step->component === 'forum');
    expect($forum)->toHaveCount(15);
    foreach ($forum as $step) {
        expect(substr($step->step, 11, 6))->toBeGreaterThan('000302');
    }
});
