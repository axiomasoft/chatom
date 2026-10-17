<?php

declare(strict_types=1);

use Chatom\Core\Tests\EndpointsTestCase;
use Chatom\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/Support/ConfigurationFixtures.php';
// Pest boots only this file: the modules' own bootstraps are pulled in here.
require_once dirname(__DIR__).'/modules/attachments/tests/Pest.php';
require_once dirname(__DIR__).'/modules/poll/tests/Pest.php';
require_once dirname(__DIR__).'/modules/voice-message/tests/Pest.php';
require_once dirname(__DIR__).'/modules/webhooks/tests/Pest.php';
require_once dirname(__DIR__).'/modules/forum/tests/Pest.php';

uses(RefreshDatabase::class)->in('Feature/BootTest.php', 'Feature/OutboxWriterTest.php');

uses(TestCase::class)->in('Unit', 'Feature', 'Broadcasting');
uses(EndpointsTestCase::class)->in('Presence', 'Search');
