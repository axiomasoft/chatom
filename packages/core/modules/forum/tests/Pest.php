<?php

declare(strict_types=1);

use Chatom\Forum\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->in(__DIR__.'/Feature/BootTest.php');

uses(TestCase::class)->in(__DIR__.'/Unit', __DIR__.'/Feature');
