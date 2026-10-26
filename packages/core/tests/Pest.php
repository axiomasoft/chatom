<?php

declare(strict_types=1);

use Chatom\Core\Tests\EndpointsTestCase;
use Chatom\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->in(__DIR__.'/Feature/BootTest.php', __DIR__.'/Feature/OutboxWriterTest.php');

uses(TestCase::class)->in(__DIR__.'/Unit', __DIR__.'/Feature', __DIR__.'/Broadcasting');
uses(EndpointsTestCase::class)->in(__DIR__.'/Presence', __DIR__.'/Search');
