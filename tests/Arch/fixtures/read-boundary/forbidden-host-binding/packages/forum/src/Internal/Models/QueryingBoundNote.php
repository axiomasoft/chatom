<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Models;

use Chatom\Messages\Models\Message;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;

/** Source probe: a "binding" that smuggles a foreign query into the definition. Never executed. */
final class QueryingBoundNote extends Message
{
    use HasChatomSpace;

    protected string $chatomEntity = 'messages';

    protected function chatomSpaceName(): string
    {
        return 'forum';
    }

    public function recent(): mixed
    {
        return static::query()->latest()->get();
    }
}
