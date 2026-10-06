<?php

declare(strict_types=1);

use Chatom\Bench\Results\HostProfile;
use Chatom\Tests\Support\Bench\ResultFixture;

function hostProfile(array $profiles = []): HostProfile
{
    return HostProfile::fromArray([
        'schema' => HostProfile::SCHEMA,
        'id' => 'test-xeon',
        'label' => 'Test Xeon',
        'host' => [
            'cpu_model' => 'Intel(R) Xeon(R) CPU E5-2683 v4 @ 2.10GHz',
            'cpus' => 32,
            'mem_gib' => 31,
        ],
        'profiles' => $profiles,
    ]);
}

it('identifies the local baseline directory and defaults profiles to gates', function (): void {
    $profile = hostProfile();

    expect($profile->id())->toBe('test-xeon')
        ->and($profile->mode('H-SEND-MANY'))->toBe('gate')
        ->and($profile->baselineDirectory('/repo/bench', 'ref'))->toBe('/repo/bench/baselines/local/test-xeon/ref');
});

it('allows an overload profile to be an explicit local ceiling', function (): void {
    $profile = hostProfile([
        'H-HOT-SEND' => [
            'mode' => 'ceiling',
            'reason' => 'The closed ladder reaches this machine queue ceiling.',
        ],
    ]);

    expect($profile->mode('H-HOT-SEND'))->toBe('ceiling')
        ->and($profile->reason('H-HOT-SEND'))->toContain('queue ceiling');
});

it('rejects a result captured on another host', function (): void {
    $result = ResultFixture::make();
    $result['environment']['host']['cpus'] = 28;

    expect(hostProfile()->resultViolations($result))
        ->toHaveCount(1)
        ->and(hostProfile()->resultViolations($result)[0])->toContain('host differs');
});

it('requires a reason for a ceiling profile', function (): void {
    hostProfile(['H-HISTORY' => ['mode' => 'ceiling']]);
})->throws(RuntimeException::class, 'reason is required');
