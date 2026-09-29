<?php

declare(strict_types=1);

namespace Chatom\Tests\Lifecycle;

use Chatom\ChatManager;

final readonly class CapturesScoped
{
    public function __construct(private ChatManager $manager) {}
}
