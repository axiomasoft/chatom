<?php

declare(strict_types=1);

namespace Chatom\Attachments\Tests;

use Chatom\Attachments\AttachmentsServiceProvider;
use Chatom\ChatomServiceProvider;
use Chatom\Testkit\PackageTestCase;

abstract class TestCase extends PackageTestCase
{
    protected function chatomProviders(): array
    {
        return [
            ChatomServiceProvider::class,
            AttachmentsServiceProvider::class,
        ];
    }
}
