<?php

declare(strict_types=1);

namespace Chatom\Forum\Tests\Arch\Fixtures\InternalCore;

use Chatom\Messages\Internal\Persistence\EloquentMessageRepository;

final class Violation
{
    public function __construct(private readonly EloquentMessageRepository $messages) {}
}
