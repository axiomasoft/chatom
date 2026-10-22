<?php

declare(strict_types=1);

use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Diagnostics\Internal\Services\AboutReport;
use Illuminate\Support\Facades\Artisan;

it('prints a JSON report of the running chatom', function (): void {
    expect(Artisan::call('chatom:about', ['--json' => true]))->toBe(0);

    $data = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($data)->toBe(app(AboutReport::class)->toArray())
        ->and(array_keys($data))->toBe(['version', 'packages', 'plugins', 'disabled', 'spaces', 'capabilities', 'tenant', 'cache', 'digest'])
        ->and($data['tenant'])->toBeNull()
        ->and($data['spaces'])->toContain('default')
        ->and($data['packages'])->toHaveKey('axiomasoft/chatom');
});

it('lists plugins in graph order', function (): void {
    $definitions = app(RuntimeDefinitions::class);

    expect(app(AboutReport::class)->toArray()['plugins'])->toBe(array_values($definitions->plugins->order));
});

it('prints the text report', function (): void {
    $this->artisan('chatom:about')
        ->expectsOutputToContain('Definitions cache')
        ->assertSuccessful();
});

it('adds a Chatom section to php artisan about', function (): void {
    expect(Artisan::call('about', ['--only' => 'chatom', '--json' => true]))->toBe(0);

    expect(Artisan::output())->toContain('"chatom"')->toContain('"version"');
});
