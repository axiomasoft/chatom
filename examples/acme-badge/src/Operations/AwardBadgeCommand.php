<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Operations;

use InvalidArgumentException;

/** Transport independent input; actor and space come from the server's operation context. */
final readonly class AwardBadgeCommand
{
    public string $title;

    public function __construct(public string $messageId, public string $instanceId, string $title, public string $clientKey)
    {
        $this->title = trim($title);

        if ($messageId === '' || preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $instanceId) !== 1
            || $this->title === '' || mb_strlen($this->title) > 80 || $clientKey === '' || strlen($clientKey) > 128) {
            throw new InvalidArgumentException('BADGE_INPUT_INVALID');
        }
    }
}
