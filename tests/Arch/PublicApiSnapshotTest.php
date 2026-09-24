<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\PublicApiSnapshot;
use Chatom\Tests\TestCase;

uses(TestCase::class);

test('public API surface matches the frozen golden (P02.4)', function (): void {
    $goldenPath = __DIR__.'/__snapshots__/api-surface.snapshot.php';
    $payload = PublicApiSnapshot::collect($this->app);

    if (getenv('CHATOM_UPDATE_API_SNAPSHOT') === '1') {
        PublicApiSnapshot::writeGoldenFile($payload, $goldenPath);
        expect(is_file($goldenPath))->toBeTrue();

        return;
    }

    expect(is_file($goldenPath))->toBeTrue('Missing golden snapshot — run composer test:api-snapshot:update after an intentional surface change.');
    expect($payload)->toEqual(require $goldenPath);
});
