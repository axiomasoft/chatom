<?php

declare(strict_types=1);

use Chatom\Tests\TestCase;

require_once dirname(__DIR__).'/packages/core/tests/Support/ConfigurationFixtures.php';

uses(TestCase::class)->in('Integration', 'Regression', 'Performance', 'Golden');
uses(TestCase::class)->in('Feature');
