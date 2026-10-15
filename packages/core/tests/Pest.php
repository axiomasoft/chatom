<?php

declare(strict_types=1);

use Chatom\Core\Tests\EndpointsTestCase;
use Chatom\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/Support/ConfigurationFixtures.php';

uses(RefreshDatabase::class)->in('Feature/BootTest.php', 'Feature/OutboxWriterTest.php');

uses(TestCase::class)->in('Unit', 'Feature', 'Broadcasting');
uses(EndpointsTestCase::class)->in('Presence', 'Search');
