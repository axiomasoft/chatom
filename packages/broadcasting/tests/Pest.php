<?php

declare(strict_types=1);

use Chatom\Broadcasting\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->in('Feature/BootTest.php');

uses(TestCase::class)->in('Unit', 'Feature');
