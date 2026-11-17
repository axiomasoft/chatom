<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Compatibility;

use Chatom\Channels\Contracts\ChannelLookup;
use Chatom\Channels\Internal\Services\RepositoryChannelLookup;
use Chatom\Messages\Contracts\MessageContributor;
use Chatom\Messages\Contracts\MessageLookup;
use Chatom\Messages\Internal\Services\RepositoryMessageLookup;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Space;
use Illuminate\Contracts\Container\Container;
use Packman\Attributes\Internal;

/** Retained host model APIs delegate to owner implementations; first-party readers use owned contracts. */
#[Internal]
final class LegacyHostReadAdapters
{
    public static function register(Container $container): void
    {
        $container->bind(ChannelLookup::class, RepositoryChannelLookup::class);
        $container->bind(MessageLookup::class, RepositoryMessageLookup::class);
    }

    /**
     * @param  list<Message>  $messages
     * @return array<string, array<string, mixed>>
     */
    public static function hydrate(MessageContributor $contributor, Space $space, array $messages): array
    {
        return $contributor->hydrate($space, $messages);
    }
}
