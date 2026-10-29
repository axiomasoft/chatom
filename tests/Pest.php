<?php

declare(strict_types=1);

use Chatom\Core\Tests\EndpointsTestCase;
use Chatom\Support\Internal\CanonicalJson;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Composition\VoiceMessageTestCase;
use Chatom\Tests\TestCase;
use ChatomTooling\Quality\ZoneMap;
use Pest\Expectation;

require_once dirname(__DIR__).'/scripts/quality/ZoneMap.php';
// Pest boots only this file: the modules' own bootstraps are pulled in here.
require_once dirname(__DIR__).'/packages/core/tests/Pest.php';
require_once dirname(__DIR__).'/packages/attachments/tests/Pest.php';
require_once dirname(__DIR__).'/packages/poll/tests/Pest.php';
require_once dirname(__DIR__).'/packages/voice-message/tests/Pest.php';
require_once dirname(__DIR__).'/packages/webhooks/tests/Pest.php';
require_once dirname(__DIR__).'/packages/forum/tests/Pest.php';

/** Optional composition-root observer; package suites remain independent of root architecture helpers. */
function chatomConformanceProof(string $proof, string $version, array $observations, ?string $dataset = null): void
{
    ConformanceProofControl::verify($proof, $version, $observations, $dataset);
}

$integration = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/Integration', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile() && str_ends_with($file->getPathname(), 'Test.php') && ! str_contains($file->getPathname(), '/Composition/Packages/')) {
        $integration[] = $file->getPathname();
    }
}
uses(TestCase::class)->in(...$integration);
uses(TestCase::class)->in('Regression', 'Performance', 'Golden');

$composition = __DIR__.'/Integration/Composition/Packages';
uses(Chatom\Core\Tests\TestCase::class)->in($composition.'/core/Feature', $composition.'/core/Unit');
uses(EndpointsTestCase::class)->in($composition.'/core/Search');
uses(Chatom\Attachments\Tests\TestCase::class)->in($composition.'/attachments');
uses(Chatom\Poll\Tests\TestCase::class)->in($composition.'/poll/Feature');
uses(VoiceMessageTestCase::class)->in($composition.'/voice-message/Feature');
uses(Chatom\Webhooks\Tests\TestCase::class)->in($composition.'/webhooks');
uses(Chatom\Forum\Tests\TestCase::class)->in($composition.'/forum/Feature');
uses(TestCase::class)->in('Feature');

// Decoded JSON compared strictly (types and values) but regardless of object key order, which MySQL normalises.
expect()->extend('toBeSameJson', function (array $expected): Expectation {
    expect(CanonicalJson::of($this->value))->toBe(CanonicalJson::of($expected));

    return $this;
});

/*
 * Zone groups from tests/zones.json: `zone:<name>` for the zone a test file belongs to, `database` for the files whose
 * result depends on the database engine, and `database:<name>` for that slice of one zone. `scripts/t --changed` selects
 * by these groups. The groups only label tests; they never change which tests exist.
 */
$zoneMap = ZoneMap::load(dirname(__DIR__));
$testFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS));

foreach ($testFiles as $testFile) {
    $relative = 'tests/'.substr($testFile->getPathname(), strlen(__DIR__) + 1);

    if (! str_ends_with($relative, 'Test.php')) {
        continue;
    }

    $zone = $zoneMap->zoneOfTest($relative);

    if ($zone === null) {
        continue;
    }

    pest()->group("zone:{$zone}")->in(substr($relative, strlen('tests/')));

    if ($zoneMap->isDatabase($relative)) {
        pest()->group('database', "database:{$zone}")->in(substr($relative, strlen('tests/')));
    }
}
