<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Tests\Support\Schema\CompilesTestSpaces;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    CompilesTestSpaces::reset();
    CompilesTestSpaces::bind($this->app);
    $this->directory = CompilesTestSpaces::directory($this->app);
    $this->app['migrator']->path($this->directory);
});

afterEach(function (): void {
    CompilesTestSpaces::reset();
    (new Filesystem)->deleteDirectory($this->directory);
});

function syncCommand(array $options = []): array
{
    $code = Artisan::call('chatom:schema:sync', $options);

    return [$code, Artisan::output()];
}

it('fails the check before writing and passes after', function (): void {
    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(1)->and($output)->toContain('would-write')->toContain('{"would-write":3}')
        ->and(glob($this->directory.'/*.php') ?: [])->toBe([]);

    [$code, $output] = syncCommand();

    expect($code)->toBe(0)->and($output)->toContain('{"written":3}')
        ->and(glob($this->directory.'/*.php'))->toHaveCount(3);

    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(0)->and($output)->toContain('{"present":3}');
});

it('limits the work to one space', function (): void {
    CompilesTestSpaces::bind($this->app, ['sales', 'crm']);

    [, $output] = syncCommand(['--space' => 'crm']);

    expect($output)->toContain('{"written":3}')
        ->and(glob($this->directory.'/*_chatom_crm_*.php'))->toHaveCount(3)
        ->and(glob($this->directory.'/*_chatom_sales_*.php') ?: [])->toBe([]);
});

it('reports a changed file as a conflict and leaves it alone', function (): void {
    syncCommand();
    $file = $this->directory.'/2026_10_01_000002_chatom_sales_core_create_fixture.php';
    file_put_contents($file, "<?php\n// edited by hand\n");

    [$code, $output] = syncCommand();

    expect($code)->toBe(1)->and($output)->toContain('conflict')
        ->and(file_get_contents($file))->toBe("<?php\n// edited by hand\n");
});

it('has nothing to write while no schema component is registered', function (): void {
    $this->app->forgetInstance(CompiledSchema::class);
    $this->app->bind(CompiledSchema::class, static fn (): CompiledSchema => new CompiledSchema([], [], []));

    [$code, $output] = syncCommand(['--check' => true]);

    expect($code)->toBe(0)->and($output)->toContain('chatom:schema:sync []');
});
