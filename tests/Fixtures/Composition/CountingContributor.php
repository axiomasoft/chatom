<?php

declare(strict_types=1);

namespace Chatom\Tests\Fixtures\Composition;

use Chatom\Messages\Contracts\MessageViewContributor;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Spaces\Data\SpaceId;

/** A message contributor that records every hydrate() call: the space and the ids of the page it was asked for. */
final class CountingContributor implements MessageViewContributor
{
    /** @var list<array{string, list<string>}> */
    public static array $calls = [];

    /** @var array<string, mixed> fields added to every message of the page */
    public static array $fields = ['badge' => 'gold'];

    public function key(): string
    {
        return 'counting';
    }

    public function hydrate(SpaceId $space, array $messages): array
    {
        $ids = array_map(static fn (MessageSnapshot $message): string => $message->id->value, $messages);
        self::$calls[] = [$space->value, $ids];

        $owned = [];

        foreach ($ids as $id) {
            $owned[$id] = self::$fields;
        }

        return $owned;
    }
}
