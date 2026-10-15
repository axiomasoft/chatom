<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/tests/Support/ConfigurationFixtures.php';

use Chatom\VoiceMessage\Tests\TestCase;

uses(TestCase::class)->in(__DIR__.'/Unit', __DIR__.'/Feature');
