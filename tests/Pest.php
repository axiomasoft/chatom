<?php

declare(strict_types=1);

use Chatom\Support\Internal\CanonicalJson;
use Chatom\Tests\TestCase;
use Pest\Expectation;

require_once dirname(__DIR__).'/packages/core/tests/Support/ConfigurationFixtures.php';

// Parallel workers (TEST_TOKEN) each get their own Testbench skeleton: some suites publish or cache files under the
// application base path, which must not leak into another worker's booting application.
if (is_string($token = getenv('TEST_TOKEN')) && $token !== '' && ! isset($_ENV['APP_BASE_PATH'])) {
    $skeleton = sys_get_temp_dir().'/chatom-skeleton-'.getmypid().'-'.$token;
    (new Filesystem)->copyDirectory(Orchestra\Testbench\default_skeleton_path(), $skeleton);
    $_ENV['APP_BASE_PATH'] = $skeleton;
}

uses(TestCase::class)->in('Integration', 'Regression', 'Performance', 'Golden');
uses(TestCase::class)->in('Feature');

// Decoded JSON compared strictly (types and values) but regardless of object key order, which MySQL normalises.
expect()->extend('toBeSameJson', function (array $expected): Expectation {
    expect(CanonicalJson::of($this->value))->toBe(CanonicalJson::of($expected));

    return $this;
});
