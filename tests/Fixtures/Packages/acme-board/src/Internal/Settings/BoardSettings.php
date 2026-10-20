<?php

declare(strict_types=1);

namespace Acme\Board\Internal\Settings;

final readonly class BoardSettings
{
    /**
     * @param  string  $idStrategy  key strategy of the board space: bigint, ulid or uuid7
     * @param  bool  $threads  topics are discussed through the threads package
     */
    public function __construct(public string $idStrategy, public bool $threads) {}
}
