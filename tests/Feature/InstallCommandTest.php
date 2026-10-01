<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;

beforeEach(function (): void {
    $this->publishedConfig = $this->app->configPath('chatom.php');
    $this->hadConfig = is_file($this->publishedConfig);
});

afterEach(function (): void {
    if (! $this->hadConfig) {
        (new Filesystem)->delete($this->publishedConfig);
    }
});

it('syncs the schema files instead of publishing migrations', function (): void {
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'no')
        ->expectsOutputToContain('chatom:schema:sync')
        ->doesntExpectOutputToContain('chatom-migrations')
        ->assertSuccessful();
});

it('names the sync and migrate follow-up in the next steps', function (): void {
    $this->artisan('chatom:install')
        ->expectsChoice('Primary key strategy?', 'uuid7', ['uuid7', 'ulid', 'bigint'])
        ->expectsConfirmation('Run migrations now?', 'no')
        ->expectsOutputToContain('chatom:schema:sync && php artisan migrate')
        ->assertSuccessful();
});

it('registers no migration publish group in any package', function (): void {
    Artisan::call('vendor:publish', ['--tag' => 'chatom-migrations']);

    expect(Artisan::output())->toContain('No publishable resources');
});
