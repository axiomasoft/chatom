<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Spaces\Space;

/** A message contributor that records every hydrate() call: the space and the ids of the page it was asked for. */
final class CountingContributor implements MessageContributor
{
    /** @var list<array{string, list<string>}> */
    public static array $calls = [];

    /** @var array<string, mixed> fields added to every message of the page */
    public static array $fields = ['badge' => 'gold'];

    public function key(): string
    {
        return 'counting';
    }

    public function sendRules(): array
    {
        return [];
    }

    public function contentKey(): string
    {
        return 'counting';
    }

    public function fromValidated(array $validated): array
    {
        return [];
    }

    public function hydrate(Space $space, array $messages): array
    {
        $ids = array_map(static fn ($message): string => (string) $message->getKey(), $messages);
        self::$calls[] = [$space->getId(), $ids];

        $owned = [];

        foreach ($ids as $id) {
            $owned[$id] = self::$fields;
        }

        return $owned;
    }
}
