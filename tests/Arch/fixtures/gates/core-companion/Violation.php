<?php

declare(strict_types=1);

namespace Chatom\Tests\Arch\Fixtures\Gates\CoreCompanion;

use Chatom\Forum\ForumServiceProvider;

final class Violation
{
    public function provider(): string
    {
        return ForumServiceProvider::class;
    }
}
