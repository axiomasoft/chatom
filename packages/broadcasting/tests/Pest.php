<?php

declare(strict_types=1);

use Chatom\Broadcasting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(TestCase::class, RefreshDatabase::class)->in('Feature/BootTest.php');
uses(TestCase::class)->in('Feature/MigrationTest.php');
