<?php

declare(strict_types=1);

namespace Acme\Threads\Internal\Settings;

final readonly class ThreadsSettings
{
    /** @param  list<string>  $channelTypes  channel types whose messages get tree nodes */
    public function __construct(public array $channelTypes) {}
}
