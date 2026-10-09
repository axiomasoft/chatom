<?php

declare(strict_types=1);

use Chatom\Support\Internal\CanonicalJson;
use Chatom\Tests\TestCase;
use Pest\Expectation;

require_once dirname(__DIR__).'/packages/core/tests/Support/ConfigurationFixtures.php';

uses(TestCase::class)->in('Integration', 'Regression', 'Performance', 'Golden');
uses(TestCase::class)->in('Feature');

// Decoded JSON compared strictly (types and values) but regardless of object key order, which MySQL normalises.
expect()->extend('toBeSameJson', function (array $expected): Expectation {
    expect(CanonicalJson::of($this->value))->toBe(CanonicalJson::of($expected));

    return $this;
});
