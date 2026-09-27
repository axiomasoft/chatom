<?php

declare(strict_types=1);

use Chatom\Core\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature/BootTest.php', 'Feature/OutboxWriterTest.php');
uses(TestCase::class)->in('Feature/MigrationTest.php', 'Feature/AbsentContributionTest.php');
