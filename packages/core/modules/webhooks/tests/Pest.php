<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3).'/tests/Support/ConfigurationFixtures.php';

use Chatom\Webhooks\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->in(__DIR__.'/Feature/BootTest.php');

uses(TestCase::class)->in(__DIR__.'/Unit', __DIR__.'/Feature');
