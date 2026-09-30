<?php

declare(strict_types=1);

namespace Chatom\Arch\Fixture;

use Chatom\Messages\Events\MessageSent;

Event::listen(MessageSent::class, static fn (): null => null);
