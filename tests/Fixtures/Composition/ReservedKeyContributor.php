<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Spaces\Space;

/** A contributor whose key is the core field `body`: the plugin graph must not compile. */
final class ReservedKeyContributor implements MessageContributor
{
    public function key(): string
    {
        return 'body';
    }

    public function sendRules(): array
    {
        return [];
    }

    public function contentKey(): string
    {
        return 'body';
    }

    public function fromValidated(array $validated): array
    {
        return [];
    }

    public function hydrate(Space $space, array $messages): array
    {
        return [];
    }
}
