<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2).'/core/tests/Support/ConfigurationFixtures.php';

use Chatom\Broadcasting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->in('Feature/BootTest.php');

uses(TestCase::class)->in('Unit', 'Feature');
