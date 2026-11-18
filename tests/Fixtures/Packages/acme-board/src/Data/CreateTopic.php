<?php

declare(strict_types=1);

namespace Acme\Board\Data;

use Packman\Attributes\Api;

/** Opens a topic of the board. `reference` names the host object the topic discusses (a post, a product, an order). */
#[Api(since: '1.0')]
final readonly class CreateTopic
{
    public function __construct(public string $title, public string $reference) {}
}
