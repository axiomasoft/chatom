<?php

declare(strict_types=1);

namespace Chatom\Realtime\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;

/**
 * The frozen channel names: the default space keeps `chatom.channel.{id}`, any other space publishes on
 * `chatom.space.{space}.channel.{id}`, and an actor on `chatom.user.{type}:{id}`. Laravel matches a `{param}` of a
 * channel pattern as `[^.]+`, so a dynamic segment outside `^[A-Za-z0-9_:@-]+$` is written as `~` + unpadded base64url
 * of its bytes; uuid7, ulid, bigint ids and `type:id` stay as they are. The JS client mirrors this namer.
 */
final readonly class DefaultChannelNamer implements ChannelNamer
{
    private const string DEFAULT_SPACE = 'default';

    public function channel(SpaceId $space, string $channelId): string
    {
        if ($space->value === self::DEFAULT_SPACE) {
            return 'chatom.channel.'.self::segment($channelId);
        }

        return 'chatom.space.'.self::segment($space->value).'.channel.'.self::segment($channelId);
    }

    public function presence(SpaceId $space, string $channelId): string
    {
        return $this->channel($space, $channelId);
    }

    public function user(ActorRef $actor): string
    {
        return 'chatom.user.'.self::segment((string) $actor);
    }

    /** One channel-name segment: as is when it is channel-pattern safe, otherwise `~` + unpadded base64url. */
    public static function segment(string $value): string
    {
        if (preg_match('/^[A-Za-z0-9_:@-]+$/', $value) === 1) {
            return $value;
        }

        return '~'.rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
