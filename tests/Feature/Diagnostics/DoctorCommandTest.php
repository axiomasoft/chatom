<?php

declare(strict_types=1);

use Chatom\Diagnostics\Enums\Severity;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/** @return list<array{code: string, severity: string, slice: string, message: string, remediation: string}> */
function doctorFindings(): array
{
    Artisan::call('chatom:doctor', ['--json' => true]);

    return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['findings'];
}

it('folds the unverifiable schema details into one note instead of one warning each', function (): void {
    $findings = doctorFindings();
    $codes = array_column($findings, 'code');
    $summary = array_values(array_filter($findings, static fn (array $finding): bool => $finding['code'] === 'schema.definitions-unverified'));

    expect(array_filter($codes, static fn (string $code): bool => str_ends_with($code, '-definition-unverified')))->toBe([]);

    if (DB::connection()->getDriverName() === 'sqlite') {
        expect($summary)->toHaveCount(1)
            ->and($summary[0]['severity'])->toBe(Severity::Info->value)
            ->and($summary[0]['message'])->toMatch('/\d+ (column|index)(e?s)?\b/')->and($summary[0]['message'])->not->toContain('indexs')
            ->and($summary[0]['remediation'])->toContain('chatom:schema:doctor --space=default');
    }
});

it('does not report normal facts or plugin concerns from core', function (): void {
    $codes = array_column(doctorFindings(), 'code');

    expect($codes)->not->toContain('DOC-CONNECT-010')
        ->and($codes)->not->toContain('DOC-INDEX-010')
        ->and($codes)->not->toContain('DOC-BACKLOG-010');
});

it('suggests scheduling chatom:prune until it is scheduled', function (): void {
    expect(array_column(doctorFindings(), 'code'))->toContain('DOC-WORKER-010');

    app(Schedule::class)->command('chatom:prune')->daily();

    expect(array_column(doctorFindings(), 'code'))->not->toContain('DOC-WORKER-010');
});

it('warns that webhooks are not delivered when endpoints are active and the relay is not scheduled', function (): void {
    expect(array_column(doctorFindings(), 'code'))->not->toContain('DOC-BACKLOG-002');

    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.example/path',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_EkdrAhn+udDaiTAUONIYkj/Fo+dMTfpr0l4AV5ewFRI=',
        'is_active' => true,
    ]);
    $relay = array_values(array_filter(doctorFindings(), static fn (array $finding): bool => $finding['code'] === 'DOC-BACKLOG-002'));

    expect($relay)->toHaveCount(1)->and($relay[0]['severity'])->toBe(Severity::Warning->value);

    app(Schedule::class)->command('chatom:relay')->everyMinute();

    expect(array_column(doctorFindings(), 'code'))->not->toContain('DOC-BACKLOG-002');
});

it('prints findings with their fix and a summary, without internal requirement ids', function (): void {
    expect(Artisan::call('chatom:doctor'))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('chatom doctor, space [default]')
        ->and($output)->toContain('Fix:')
        ->and($output)->toMatch('/0 error\(s\), \d+ warning\(s\), \d+ note\(s\)\./')
        ->and($output)->not->toMatch('/\b(STORE|SIG|E-DOCTOR)-|\bL[0-2]\b/');
});

it('reports the requested space in JSON', function (): void {
    expect(Artisan::call('chatom:doctor', ['--space' => 'default', '--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)['space'])->toBe('default');
});
